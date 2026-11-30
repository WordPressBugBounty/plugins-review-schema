<?php
/**
 * REST controller for the GEO report (per-post, keyed by ID).
 *
 * Mirrors the SEO / AEO report routes. Deterministic only — no provider calls.
 * Accepts an optional live `content` override so the editor can re-analyze on
 * change without a save or reload.
 *
 * @package Rtrs\Modules\Geo\Rest
 * @since   1.0.0
 */

namespace Rtrs\Modules\Geo\Rest;

use Rtrs\Modules\Geo\Analyzers\GeoAnalyzer;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GeoRestController
 */
class GeoRestController {

	use SingletonTrait;

	/**
	 * REST namespace (matches the plugin's existing AI routes).
	 */
	const REST_NAMESPACE = 'rtrs-ai/v1';

	/**
	 * Register hooks.
	 */
	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register the GEO report route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/geo/(?P<post_id>\d+)',
			[
				'methods'             => [ 'GET', 'POST' ],
				'callback'            => [ $this, 'get_report' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'post_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'content' => [
						'required'          => false,
						'sanitize_callback' => 'wp_kses_post',
					],
					'verify'  => [
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'clear'   => [
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
				],
			]
		);
	}

	/**
	 * Permission check — the user must be able to edit the target post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function check_permission( $request ) {
		$post_id = absint( $request['post_id'] );
		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Build the GEO report for a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_report( $request ) {
		$post_id = absint( $request['post_id'] );

		// AI review on Elementor-built posts belongs in the Elementor editor
		// (workflow guard). Deterministic analysis and "Remove AI review"
		// (clear) are not AI calls and stay available everywhere.
		if ( ! empty( $request['verify'] ) && empty( $request['clear'] ) ) {
			$elementor_guard = \Rtrs\AI\AIInit::elementorEditorGuard( $request, $post_id );
			if ( is_wp_error( $elementor_guard ) ) {
				return $elementor_guard;
			}

			// AI off: "Review with AI" makes no provider call.
			if ( ! \Rtrs\AI\AIInit::ai_enabled() ) {
				return \Rtrs\AI\AIInit::ai_disabled_error();
			}
		}

		// Review with AI always analyses the saved post (D30): live content is ignored.
		$saved_only = ! empty( $request['verify'] ) && empty( $request['clear'] );
		$opts       = [];
		// The saved content sent back unchanged is no override (D30: one headline).
		$live_content = ! $saved_only && $request->has_param( 'content' ) ? AnalysisContext::live_override( $post_id, (string) $request['content'] ) : null;
		if ( null !== $live_content ) {
			$opts['content'] = $live_content;
		}

		$channel = GeoAnalyzer::analyze( $post_id, $opts );

		$live = isset( $opts['content'] );
		if ( ! empty( $request['clear'] ) ) {
			// Remove any saved AI review — revert to the deterministic channel.
			$channel = \Rtrs\AI\AiVerifyStore::after_clear( 'geo', $post_id, $channel, $live );
		} elseif ( ! empty( $request['verify'] ) && has_filter( 'rtrs_geo_ai_verify' ) ) {
			// Optional AI verification (Pro layers a bounded re-score on the hook).
			$context  = new AnalysisContext( $post_id );
			$verified = apply_filters( 'rtrs_geo_ai_verify', $channel, $post_id, $context );
			if ( is_wp_error( $verified ) ) {
				return $verified; // Surface the provider error to the editor.
			}
			// Stored (Pro), then read back through the one headline rule.
			$channel = \Rtrs\AI\AiVerifyStore::after_review( 'geo', $post_id, $channel, $verified );
		} else {
			// The saved review: fresh (applied), stale (kept, deterministic headline) or none.
			$channel = \Rtrs\AI\AiVerifyStore::restore_channel( 'geo', $post_id, $channel, [ 'live' => $live ] );
		}

		return rest_ensure_response(
			[
				'post_id' => $post_id,
				'geo'     => $channel,
			]
		);
	}
}
