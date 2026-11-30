<?php
/**
 * Ability: schemaengine/get-schema-report.
 *
 * Read-only structured-data health and SEO/AEO/GEO report for one post, built
 * from the same SchemaReportAjax::build_report() used by the editor surfaces.
 *
 * Side effects: none on content, settings or post meta, and no AI provider
 * calls. The SEO heading check may make one HTTP request to the post's own
 * public URL to detect a theme-rendered H1 (3 s timeout, D20) and caches the
 * verdict in a transient (rtrs_theme_h1_*, 6 hours; a failure 1 hour as
 * "unknown"). Editor page loads never make this request.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Helpers\ElementorRoute;
use Rtrs\Modules\Seo\Analysis\ThemeH1Detector;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\AI\AiSchemaOutput;
use Rtrs\AI\RestApi;
use Rtrs\Modules\Schema\Ajax\SchemaReportAjax;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SchemaReportAbility
 */
class SchemaReportAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/get-schema-report';

	/**
	 * Ability name.
	 *
	 * @return string
	 */
	public function name() {
		return self::NAME;
	}

	/**
	 * Registration arguments.
	 *
	 * @return array
	 */
	protected function definition() {
		return [
			'label'         => __( 'Get SchemaEngine AI report', 'review-schema' ),
			'description'   => $this->post_identity_note() . ' ' . __( 'Returns the SchemaEngine AI report for one post: structured-data validation, schema quality evaluation (SchemaEngine AI Pro only), SEO, AEO and GEO scores with criteria and suggestions, and the focus keyword with where it is set (source), or null. Each suggestion (channels and schema) names its fix: criterion, target (the suggest-seo-fix target, or null), fix_tool (the tool to call, e.g. schemaengine/suggest-seo-fix with that target, schemaengine/generate-faq or schemaengine/generate-schema, or null when it is fixed by hand) and fix_available (false when the tool needs Pro, the module is off, the installed suggest-seo-fix does not offer that target yet, or — for copy fixes — the page is built with Elementor); fix_note "Available with SchemaEngine AI Pro." when the tool needs Pro and Pro is not active. It does not change content or settings; it only updates the post\'s saved score snapshot (post meta _rtrs_report_scores) used by get-site-report. The SEO heading check may request the post\'s own public URL once to detect a theme-rendered H1 and cache the result for 6 hours. Each SEO / AEO / GEO channel gives score (the headline, the same in the editor and get-site-report), deterministic_score (the analysis alone) and ai_review (state, reason, source, reviewed_at, score, and the AI service that made it, when stored): state fresh means a saved AI review made for the saved content and the current analysis set score (scored_by ai); stale means the review is kept but the content (reason content_changed) or the analysis (reason analysis_updated) changed since, so score is the deterministic score until someone runs Review with AI again in the editor; none means no saved review. The theme H1 check never makes a review stale.', 'review-schema' ) . ' ' . AiSchemaOutput::render_notice_instruction(),
			'input_schema'  => $this->input_schema(),
			'output_schema' => $this->output_schema(),
			'annotations'   => [
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
			'mcp_public'    => true,
		];
	}

	/**
	 * Build the report.
	 *
	 * @param array $input Ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		$post = $this->resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// D13: the approval card names the post (required, checked like the write tools).
		$identity = $this->verify_post_identity( $input, $post->ID );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		$pro_active = function_exists( 'rtrsp' );

		$report = $this->isolated(
			static function () use ( $post ) {
				// D20: MCP may check the theme's H1 inline (3 s timeout, cached).
				$report = ThemeH1Detector::with_probe(
					static function () use ( $post ) {
						return SchemaReportAjax::build_report(
							$post->ID,
							// Saved "Verify with AI" results are produced by Pro's verifier; never surface them without it.
							[
								'restore_ai_verify' => function_exists( 'rtrsp' ) && has_filter( 'rtrs_seo_ai_verify' ),
								// Scored also while the editors hide the scores (Analysis off).
								'scores'            => true,
							]
						);
					}
				);
				if ( is_array( $report ) ) {
					// Focus keyword the SEO channel scores, and where it is set.
					$report['focus_keyword'] = ReportFormatter::focus_keyword( $post->ID );
				}

				return $report;
			}
		);

		if ( ! is_array( $report ) ) {
			return new \WP_Error( 'rtrs_report_failed', __( 'The report could not be generated.', 'review-schema' ) );
		}

		// D21.1: an Elementor page says so up front, with the route and the guidance once.
		return ElementorRoute::with_notice( $this->format( $post, $report, $pro_active ), (int) $post->ID, true );
	}

	/**
	 * Map the raw report onto the stable ability response.
	 *
	 * @param \WP_Post $post       Analyzed post.
	 * @param array    $report     build_report() payload.
	 * @param bool     $pro_active Whether SchemaEngine AI Pro is active.
	 *
	 * @return array
	 */
	protected function format( \WP_Post $post, array $report, $pro_active ) {
		// Which fix tools this post can use right now (shared by every suggestion).
		$available = SuggestionTargets::availability( (int) $post->ID );

		$channels = [];
		foreach ( [ 'seo', 'aeo', 'geo' ] as $key ) {
			$section          = isset( $report[ $key ] ) && is_array( $report[ $key ] ) ? $report[ $key ] : [];
			$channels[ $key ] = ReportFormatter::is_unavailable( $section ) ? ReportFormatter::unavailable( $section ) : ReportFormatter::channel( $section, $available );
		}

		$schema_section = isset( $report['schema'] ) ? $report['schema'] : null;

		return [
			'post_id'       => (int) $post->ID,
			'post_type'     => (string) $post->post_type,
			'pro_active'    => (bool) $pro_active,
			'schema'        => ReportFormatter::is_unavailable( $schema_section ) ? ReportFormatter::unavailable( $schema_section ) : ReportFormatter::schema_section(
				isset( $report['validation'] ) ? $report['validation'] : null,
				isset( $report['evaluation'] ) ? $report['evaluation'] : null,
				isset( $report['detected_types'] ) ? $report['detected_types'] : [],
				$available
			),
			'channels'      => $channels,
			'focus_keyword' => isset( $report['focus_keyword'] ) ? $report['focus_keyword'] : null,
			'seo_notes'     => array_map( [ ReportFormatter::class, 'text' ], SeoMeta::description_notes( (int) $post->ID ) ),
			'faq'                      => FaqSources::printed_info( $post ),
			'untrusted_content_notice' => ReportFormatter::untrusted_notice(),
		] + ReportFormatter::identity( (int) $post->ID ) + AiSchemaOutput::render_state( AiSchemaOutput::has_ai_schema( $post->ID ) );
	}

	/**
	 * Input JSON schema.
	 *
	 * @return array
	 */
	protected function input_schema() {
		return [
			'type'                 => 'object',
			'properties'           => [
				'post_id' => [
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of the post, page or supported custom post to analyze (the post itself, not one of its revisions).', 'review-schema' ),
				],
				'post_title' => PostTitleCheck::read_schema(),
				'post_url'   => PostTitleCheck::read_url_schema(),
			],
			'required'             => [ 'post_id', 'post_title', 'post_url' ],
			'additionalProperties' => false,
		];
	}

	/**
	 * Output JSON schema.
	 *
	 * @return array
	 */
	protected function output_schema() {
		$strings = ReportFormatter::strings_schema();
		$channel = ReportFormatter::channel_schema();

		// A channel is the formatted channel, or the placeholder of a disabled module.
		$channel_or_unavailable = [ 'anyOf' => [ $channel, ReportFormatter::unavailable_schema() ] ];

		return [
			'type'       => 'object',
			'properties' => [
				'post_id'    => [ 'type' => 'integer' ],
				'post_type'  => [ 'type' => 'string' ],
				'pro_active' => [ 'type' => 'boolean' ],
				'schema'     => array_merge(
					ReportFormatter::schema_section_schema(),
					[ 'anyOf' => [ ReportFormatter::unavailable_schema(), [ 'type' => 'object' ] ] ]
				),
				'channels'   => [
					'type'       => 'object',
					'properties' => [
						'seo' => $channel_or_unavailable,
						'aeo' => $channel_or_unavailable,
						'geo' => $channel_or_unavailable,
					],
				],
				'focus_keyword' => ReportFormatter::focus_keyword_schema(),
				'seo_notes'     => [
					'type'        => 'array',
					'items'       => [ 'type' => 'string' ],
					'description' => 'Plain notes about the SEO output, e.g. "{plugin}\'s description box is empty; SchemaEngine AI\'s description is printed."',
				],
				'faq'                      => [
					'type'        => 'object',
					'description' => 'Where the page\'s FAQPage comes from (source: block | elementor_widget | divi | saved_faq | schema_tab | third_party, or null when none prints) and, for an on-page FAQ, a note that its own FAQ schema switch prints it and "Render AI-generated Schema" does not affect it.',
				],
				'untrusted_content_notice' => [ 'type' => 'string' ],
			] + ReportFormatter::identity_schema() + AiSchemaOutput::render_state_schema() + ElementorRoute::notice_schema(),
			'required'   => [ 'post_id', 'post_type', 'pro_active', 'schema', 'channels', 'focus_keyword', 'render_ai' ],
		];
	}
}
