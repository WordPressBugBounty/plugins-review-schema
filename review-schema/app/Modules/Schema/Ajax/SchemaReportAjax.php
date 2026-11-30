<?php
/**
 * Schema Report AJAX handler.
 *
 * Provides the AJAX endpoint to validate manually-generated schema
 * and return a report (valid/invalid, score, errors, warnings)
 * plus optional quality evaluation (pro).
 *
 * @package Rtrs\Modules\Schema\Ajax
 * @since   1.0.0
 */

namespace Rtrs\Modules\Schema\Ajax;

use Rtrs\AI\AIInit;
use Rtrs\AI\SchemaRenderer;
use Rtrs\Controllers\Admin\Meta\AddMetaBox;
use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Helpers\ReportSnapshot;
use Rtrs\Modules\Schema\Helpers\SchemaEvaluation;
use Rtrs\Modules\Schema\Models\Schema;
use Rtrs\Modules\Seo\Analyzers\SeoAnalyzer;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SchemaReportAjax
 *
 * Handles the `rtrs_get_schema_report` AJAX action used by the
 * Schema tab in the post editor metabox.
 */
class SchemaReportAjax {

	use SingletonTrait;

	/**
	 * Register AJAX actions.
	 */
	private function __construct() {
		// The report also carries the SEO/AEO/GEO analysis, so it is available
		// while either module is ON (booted from ModulesInit). Saving schema
		// fields belongs to the Schema module only.
		add_action( 'wp_ajax_rtrs_get_schema_report', [ $this, 'get_schema_report' ] );
		if ( Functions::schema_enabled() ) {
			add_action( 'wp_ajax_rtrs_save_and_validate_schema', [ $this, 'save_and_validate' ] );
		}
	}

	/**
	 * Save schema meta fields and then validate.
	 *
	 * Accepts the serialized metabox form data, saves it to post meta,
	 * then generates and validates the schema — providing real-time report.
	 * With `skip_report` set (block editor, scores in the sidebar) it only saves.
	 *
	 * @return void Sends JSON response and dies.
	 */
	public function save_and_validate() {
		if ( ! wp_verify_nonce( Functions::get_nonce(), rtrs()->getNonceId() ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Invalid nonce.', 'review-schema' ) ] );
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Permission denied.', 'review-schema' ) ] );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Invalid post ID.', 'review-schema' ) ] );
		}

		$post_obj = get_post( $post_id );
		if ( ! $post_obj ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Post not found.', 'review-schema' ) ] );
		}

		// Save the schema meta fields using AddMetaBox's save logic (nonce and
		// edit_post verified above).
		// Only the Schema tab is posted: other tabs' fields stay unchanged.
		( new AddMetaBox() )->save_fields( $post_id, $post_obj, 'schema' );

		// Block editor: the scores live in the sidebar, so the metabox only saves.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( ! empty( $_POST['skip_report'] ) ) {
			wp_send_json_success( [ 'saved' => true ] );
		}

		// Now generate and validate.
		$this->get_schema_report();
	}

	/**
	 * Generate schema for a post, validate it, and return the report.
	 *
	 * @return void Sends JSON response and dies.
	 */
	public function get_schema_report() {
		if ( ! wp_verify_nonce( Functions::get_nonce(), rtrs()->getNonceId() ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Invalid nonce.', 'review-schema' ) ] );
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Permission denied.', 'review-schema' ) ] );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Invalid post ID.', 'review-schema' ) ] );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Permission denied.', 'review-schema' ) ] );
		}

		// D20: the report panel's own request (after the editor loaded) may check the theme's H1 inline (3 s, cached).
		$report = \Rtrs\Modules\Seo\Analysis\ThemeH1Detector::with_probe(
			static function () use ( $post_id ) {
				return self::build_report( $post_id );
			}
		);

		if ( is_wp_error( $report ) ) {
			wp_send_json_error( [ 'message' => $report->get_error_message() ] );
		}

		wp_send_json_success( $report );
	}

	/**
	 * Build the full analysis report (validation, evaluation, SEO/AEO/GEO) for a post.
	 *
	 * Shared by the admin-ajax handler and the REST `report/{id}` route so both
	 * surfaces return an identical payload. Callers are responsible for the
	 * capability check; this method assumes the current user may edit the post.
	 *
	 * @param int   $post_id The post ID to analyze.
	 * @param array $args    {
	 *     Optional. Report options.
	 *
	 *     @type bool $restore_ai_verify Re-apply saved "Verify with AI" results onto the
	 *                                   SEO/AEO/GEO channels. Default true.
	 *     @type bool $scores            Score the SEO/AEO/GEO channels. Default: whether
	 *                                   the editors show them (SEO/AEO/GEO Analysis);
	 *                                   MCP always scores them.
	 * }
	 *
	 * @return array|\WP_Error Report payload on success, WP_Error on failure.
	 */
	public static function build_report( $post_id, $args = [] ) {
		$post_id           = absint( $post_id );
		$restore_ai_verify = ! isset( $args['restore_ai_verify'] ) || (bool) $args['restore_ai_verify'];

		if ( ! $post_id ) {
			return new \WP_Error( 'rtrs_invalid_post', esc_html__( 'Invalid post ID.', 'review-schema' ) );
		}

		$post_obj = get_post( $post_id );
		if ( ! $post_obj ) {
			return new \WP_Error( 'rtrs_post_not_found', esc_html__( 'Post not found.', 'review-schema' ) );
		}

		// Setup global post context for schema generators.
		global $post;
		$post = $post_obj; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		// Schema is optional: a post may carry no structured data yet but still
		// gets an SEO/AEO/GEO report. When schema is present we add the validation
		// + readiness section; otherwise these stay null and the report renders the
		// content channels alone — keeping every surface (metabox, Elementor panel,
		// Gutenberg sidebar) consistent and always showing the report from this
		// single shared source.
		$validation     = null;
		$evaluation     = null;
		$detected_types = [];

		// Analyse what the page ACTUALLY prints: the shared evaluation renders
		// the post through the front-end output path (AI, manual or automatic
		// schema, with every render-time gate) and judges that full printed
		// graph. Every surface (block sidebar, classic panel, Elementor drawer,
		// MCP) uses it, so one post gets one score and one set of suggestions.
		// Module switches: a disabled module's section is reported unavailable
		// (ModuleSwitch::unavailable_section()) and its code does not run.
		$schema_on   = \Rtrs\Helpers\Functions::schema_enabled();
		$analysis_on = isset( $args['scores'] ) ? (bool) $args['scores'] : \Rtrs\Helpers\ModuleSwitch::analysis_enabled();

		wp_reset_postdata();

		if ( $schema_on ) {
			$printed        = SchemaEvaluation::for_post( $post_id );
			$validation     = $printed['validation'];
			$evaluation     = $printed['evaluation'];
			$detected_types = $printed['detected_types'];
		}

		if ( ! $analysis_on ) {
			$unavailable = \Rtrs\Helpers\ModuleSwitch::unavailable_section( 'seo_analysis' );

			return self::with_snapshot(
				$post_id,
				[
					'validation'     => $validation,
					'evaluation'     => $evaluation,
					'detected_types' => $detected_types,
					'schema'         => $schema_on ? [ 'status' => 'available' ] : \Rtrs\Helpers\ModuleSwitch::unavailable_section( 'schema' ),
					'output'         => \Rtrs\AI\AiSchemaOutput::editor_data( $post_id ),
					'seo'            => $unavailable,
					'aeo'            => $unavailable,
					'geo'            => $unavailable,
				]
			);
		}

		$channels = [
			'seo' => SeoAnalyzer::analyze( $post_id ),
			'aeo' => \Rtrs\Modules\Aeo\Analyzers\AeoAnalyzer::analyze( $post_id ),
			'geo' => \Rtrs\Modules\Geo\Analyzers\GeoAnalyzer::analyze( $post_id ),
		];

		foreach ( $channels as $key => $channel ) {
			// D30: one headline rule — Pro re-applies a fresh saved review; every
			// channel carries deterministic_score and ai_review.
			$channels[ $key ] = \Rtrs\AI\AiVerifyStore::restore_channel( $key, $post_id, $channel, [ 'restore' => $restore_ai_verify ] );
		}

		return self::with_snapshot(
			$post_id,
			[
				'validation'     => $validation,
				'evaluation'     => $evaluation,
				'detected_types' => $detected_types,
				'schema'         => $schema_on ? [ 'status' => 'available' ] : \Rtrs\Helpers\ModuleSwitch::unavailable_section( 'schema' ),
				'output'         => \Rtrs\AI\AiSchemaOutput::editor_data( $post_id ),
				'seo'            => $channels['seo'],
				'aeo'            => $channels['aeo'],
				'geo'            => $channels['geo'],
			]
		);
	}

	/**
	 * Store the report's score snapshot for the site-wide report
	 * (ReportSnapshot: published, eligible posts only; post meta only), then
	 * return the report unchanged.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $report  Report payload.
	 * @return array
	 */
	private static function with_snapshot( $post_id, array $report ) {
		ReportSnapshot::store( $post_id, $report );

		return $report;
	}

	/**
	 * The traditional (manual / automatic) schema @graph the page prints when the
	 * saved AI schema is not the live output.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array|null Flat array of @graph nodes, or null when nothing prints.
	 */
	public static function traditional_graph( $post_id ) {
		$schema       = new Schema( $post_id );
		$rich_snippet = $schema->remove_script_wrappers( $schema->header_schema_data() );

		if ( empty( $rich_snippet ) ) {
			return null;
		}

		$decoded = json_decode( $rich_snippet, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return null;
		}

		return isset( $decoded['@graph'] ) ? $decoded['@graph'] : $decoded;
	}

	/**
	 * Build the AI-generated schema @graph (content schema + global nodes) for a
	 * post, exactly as the AI renderer emits it on the frontend, so the report
	 * scores the SAME graph the site actually outputs — and never ignores the
	 * AI-generated schema.
	 *
	 * Mirrors the frontend contract in SchemaRenderer / SchemaFrontend: the AI
	 * graph renders (and the traditional output is suppressed) only while the
	 * saved AI schema is the live output (AiSchemaOutput::is_live()). Returns
	 * null otherwise so the caller falls back to the traditional Schema model graph.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array|null Flat array of @graph nodes, or null when no AI schema.
	 */
	private static function ai_schema_graph( $post_id ) {
		if ( ! \Rtrs\AI\AiSchemaOutput::is_live( $post_id ) ) {
			return null;
		}

		$content_schemas = AIInit::normalizeSchemaData( get_post_meta( $post_id, AIInit::META_KEY, true ) );

		if ( empty( $content_schemas ) ) {
			return null;
		}

		$renderer       = new SchemaRenderer();
		$global_schemas = $renderer->build_global_schemas( $post_id, $content_schemas );
		$graph          = array_merge( $content_schemas, $global_schemas );
		$graph          = apply_filters( 'rtrs_ai_schema_before_render', $graph, $post_id );

		return is_array( $graph ) ? $graph : null;
	}
}