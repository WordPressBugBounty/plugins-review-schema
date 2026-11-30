<?php
/**
 * REST controller for the SEO report (per-post, keyed by ID).
 *
 * Exposes the deterministic Title & Meta analysis under the plugin's existing
 * REST namespace. The AI refinement is a separately-triggered path: it only
 * runs when `?ai=true` is requested AND a provider key is configured — the
 * baseline never calls the provider.
 *
 * @package Rtrs\Modules\Seo\Rest
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Rest;

use Rtrs\AI\AiVerifyStore;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;
use Rtrs\Modules\Seo\Analysis\Grade;
use Rtrs\Modules\Seo\Analysis\SeoSuggestions;
use Rtrs\Modules\Seo\Analyzers\HeadingHierarchyAnalyzer;
use Rtrs\Modules\Seo\Analyzers\InternalLinksAnalyzer;
use Rtrs\Modules\Seo\Analyzers\SeoAnalyzer;
use Rtrs\Modules\Seo\Analyzers\TitleMetaAnalyzer;
use Rtrs\Modules\Seo\Helpers\SeoMeta;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SeoRestController
 */
class SeoRestController {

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
	 * Register the SEO report route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/seo/(?P<post_id>\d+)',
			[
				'methods'             => [ 'GET', 'POST' ],
				'callback'            => [ $this, 'get_report' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'post_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'ai'      => [
						'required'          => false,
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'verify'  => [
						'required'          => false,
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'clear'   => [
						'required'          => false,
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'title'   => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					],
					'meta'    => [
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
					],
					// `meta` came from SchemaEngine AI's own field: blank means cleared.
					'meta_own' => [
						'required'          => false,
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
					'content' => [
						'required'          => false,
						'sanitize_callback' => 'wp_kses_post',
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
	 * Build the SEO report for a post.
	 *
	 * Returns the full SEO channel plus the Title & Meta dimension. When `title`
	 * and/or `meta` are supplied, those live (unsaved) values are scored instead
	 * of the saved ones and the whole channel is recomputed — this powers the
	 * editor's "re-analyze on change" with no save and no reload. A blank `meta`
	 * falls back to the saved SchemaEngine AI / AIOSEO / SEOPress description
	 * unless `meta_own=true` (the value was read from SchemaEngine AI's own
	 * field, so blank means the user cleared it). When `ai=true`
	 * and a key is configured, the Title & Meta dimension is refined within a
	 * bounded range.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_report( $request ) {
		$post_id = absint( $request['post_id'] );
		$want_ai = rest_sanitize_boolean( $request['ai'] );

		// AI refine / AI review on Elementor-built posts belong in the Elementor
		// editor (workflow guard). Deterministic analysis and "Remove AI review"
		// (clear) are not AI calls and stay available everywhere.
		$wants_ai_call = $want_ai || ( rest_sanitize_boolean( $request['verify'] ) && ! rest_sanitize_boolean( $request['clear'] ) );
		if ( $wants_ai_call ) {
			$elementor_guard = \Rtrs\AI\AIInit::elementorEditorGuard( $request, $post_id );
			if ( is_wp_error( $elementor_guard ) ) {
				return $elementor_guard;
			}
		}

		// AI off: no provider call. "Review with AI" is refused; the implicit
		// Title & Meta refine is skipped (the deterministic report is returned).
		if ( $wants_ai_call && ! \Rtrs\AI\AIInit::ai_enabled() ) {
			if ( rest_sanitize_boolean( $request['verify'] ) && ! rest_sanitize_boolean( $request['clear'] ) ) {
				return \Rtrs\AI\AIInit::ai_disabled_error();
			}
			$want_ai = false;
		}

		// Review with AI always analyses the saved post (D30): its basis is the
		// saved content, title, meta and keyword, so live overrides are ignored.
		$want_verify = rest_sanitize_boolean( $request['verify'] );
		$want_clear  = rest_sanitize_boolean( $request['clear'] );
		$saved_only  = $want_verify && ! $want_clear;

		// Live overrides — render any Yoast/Rank Math template tokens first so
		// the measured length matches what actually renders.
		$opts = [];
		if ( ! $saved_only && ( $request->has_param( 'title' ) || $request->has_param( 'meta' ) ) ) {
			$title = $request->has_param( 'title' )
				? SeoMeta::render_template( (string) $request['title'], $post_id )
				: SeoMeta::resolve_title( $post_id )['value'];
			// No SEO plugin: the live title is the post title, and the page prints
			// WordPress's document title built from it (as the saved report scores).
			if ( $request->has_param( 'title' ) && '' === SeoMeta::active_seo_plugin() ) {
				$title = SeoMeta::document_title( $post_id, (string) $request['title'] );
			}
			$meta  = $request->has_param( 'meta' )
				? SeoMeta::render_template( (string) $request['meta'], $post_id )
				: SeoMeta::resolve_description( $post_id )['value'];

			// AIOSEO (own table) and SEOPress (lazy-rendered metabox tab) cannot be
			// reliably read by the editor's live reader, so an empty posted value
			// would wrongly read as "not set" on load. When the posted value is
			// blank, fall back to the saved resolved value if its source is AIOSEO
			// or SEOPress. Yoast/Rank Math send their live store value, so their
			// blank means intentionally cleared and is left as-is.
			$dom_backed = [ 'aioseo', 'seopress' ];
			if ( '' === trim( $title ) ) {
				$resolved_title = SeoMeta::resolve_title( $post_id );
				if ( in_array( $resolved_title['source'], $dom_backed, true ) ) {
					$title = $resolved_title['value'];
				}
			}
			// A reader that cannot see SchemaEngine AI's own description posts it
			// blank, so a blank value falls back to it too when SchemaEngine AI owns
			// the description (source `plugin`). A reader that did read the field
			// sends `meta_own`: its blank is a real "cleared" and is scored as such.
			if ( '' === trim( $meta ) && ! $request['meta_own'] ) {
				$resolved_meta = SeoMeta::resolve_description( $post_id );
				if ( in_array( $resolved_meta['source'], array_merge( $dom_backed, [ 'plugin' ] ), true ) ) {
					$meta = $resolved_meta['value'];
				}
			}

			$opts['title_meta'] = [
				'title' => $title,
				'meta'  => $meta,
			];

			// A description managed outside SchemaEngine AI is not scored from the
			// editor's live value either (the saved report would not score it).
			$saved_meta = SeoMeta::resolve_description( $post_id );
			if ( 'external' === $saved_meta['source'] ) {
				$opts['title_meta']['meta_source'] = 'external';
				$opts['title_meta']['meta_owner']  = isset( $saved_meta['name'] ) ? (string) $saved_meta['name'] : '';
				$opts['title_meta']['meta_reason'] = isset( $saved_meta['reason'] ) ? (string) $saved_meta['reason'] : '';
			}
		}

		// Live (unsaved) content for the content-based checks (headings, links).
		// The saved content sent back unchanged is no override (D30: one headline).
		$content_override = ! $saved_only && $request->has_param( 'content' ) ? AnalysisContext::live_override( $post_id, (string) $request['content'] ) : null;
		if ( null !== $content_override ) {
			$opts['content'] = $content_override;
		}

		$channel = SeoAnalyzer::analyze( $post_id, $opts );

		$title_meta = isset( $opts['title_meta'] )
			? TitleMetaAnalyzer::analyze_strings(
				$opts['title_meta']['title'],
				$opts['title_meta']['meta'],
				isset( $opts['title_meta']['meta_source'] ) ? $opts['title_meta']['meta_source'] : 'live',
				isset( $opts['title_meta']['meta_owner'] ) ? $opts['title_meta']['meta_owner'] : '',
				isset( $opts['title_meta']['meta_reason'] ) ? $opts['title_meta']['meta_reason'] : ''
			)
			: TitleMetaAnalyzer::analyze( $post_id );

		// AI is a Pro feature: free defines the seam (`rtrs_seo_ai_refine`) and ships
		// the buttons locked; Pro hooks the filter to do the bounded refinement.
		if ( $want_ai ) {
			$ai_context = new AnalysisContext( $post_id, $content_override );
			$title_meta = apply_filters( 'rtrs_seo_ai_refine', $title_meta, $post_id, $ai_context );

			// Reflect an AI-refined Title & Meta into the rendered channel + score.
			if ( isset( $title_meta['scored_by'] ) && 'ai' === $title_meta['scored_by'] ) {
				$channel = self::apply_ai_title_meta( $channel, $title_meta );
			}
		}

		// Optional channel-level AI verification (Pro layers a bounded re-score).
		// Live content changes the channel's content fingerprint; live title / meta
		// do not (the fingerprint reads the saved ones), so only content counts.
		$live = null !== $content_override;
		if ( $want_clear ) {
			// Remove any saved AI review — revert to the deterministic channel.
			$channel = AiVerifyStore::after_clear( 'seo', $post_id, $channel, $live );
		} elseif ( $want_verify && has_filter( 'rtrs_seo_ai_verify' ) ) {
			$verify_context = new AnalysisContext( $post_id );
			$verified       = apply_filters( 'rtrs_seo_ai_verify', $channel, $post_id, $verify_context );
			if ( is_wp_error( $verified ) ) {
				return $verified; // Surface the provider error to the editor.
			}
			// Stored (Pro), then read back through the one headline rule.
			$channel = AiVerifyStore::after_review( 'seo', $post_id, $channel, $verified );
		} elseif ( ! $want_ai ) {
			// The saved review: fresh (applied), stale (kept, deterministic headline) or none.
			$channel = AiVerifyStore::restore_channel( 'seo', $post_id, $channel, [ 'live' => $live ] );
		} else {
			// Refine with AI scores live values: no saved review is applied.
			$channel = AiVerifyStore::restore_channel( 'seo', $post_id, $channel, [ 'restore' => false ] );
		}

		return rest_ensure_response(
			[
				'post_id'    => $post_id,
				'seo'        => $channel,
				'dimensions' => [
					'title_meta'        => $title_meta,
					'heading_hierarchy' => HeadingHierarchyAnalyzer::analyze( $post_id, $content_override ),
					'internal_links'    => InternalLinksAnalyzer::analyze( $post_id, $content_override ),
				],
			]
		);
	}

	/**
	 * Write an AI-refined Title & Meta dimension back into the channel.
	 *
	 * Mirrors the Pro Keyword/Performance recompute: replaces the title_meta
	 * criterion row, recomputes the weighted channel score/grade over countable
	 * criteria, and merges the AI notes into the channel suggestions.
	 *
	 * @param array $channel  The SEO channel object.
	 * @param array $analysis The AI-refined Title & Meta dimension.
	 * @return array
	 */
	private static function apply_ai_title_meta( $channel, $analysis ) {
		if ( ! is_array( $channel ) || empty( $channel['criteria'] ) ) {
			return $channel;
		}

		$details     = [];
		$suggestions = [];
		$issues      = isset( $analysis['issues'] ) ? $analysis['issues'] : [];
		foreach ( $issues as $issue ) {
			$message   = isset( $issue['message'] ) ? $issue['message'] : '';
			$details[] = $message;
			$points    = isset( $issue['points'] ) ? (int) $issue['points'] : 0;

			$suggestion = [
				'sev'    => isset( $issue['severity'] ) && 'critical' === $issue['severity'] ? 'high' : 'med',
				'title'  => $message,
				'body'   => SeoSuggestions::body( 'title_meta' ),
				'impact' => SeoSuggestions::impact( $points, isset( $analysis['score'] ) ? (int) $analysis['score'] : 0 ),
				'effort' => isset( $issue['effort'] ) ? ucfirst( $issue['effort'] ) : 'Low',
			];
			if ( isset( $issue['apply'] ) ) {
				$suggestion['apply'] = $issue['apply'];
			}
			$suggestions[] = $suggestion;
		}

		$score = max( 0, min( 100, (int) $analysis['score'] ) );
		foreach ( $channel['criteria'] as $i => $criterion ) {
			if ( ( isset( $criterion['key'] ) ? $criterion['key'] : '' ) !== 'title_meta' ) {
				continue;
			}
			$channel['criteria'][ $i ]['value']     = $score;
			$channel['criteria'][ $i ]['status']    = Grade::criterion_status( $score, isset( $analysis['checks'] ) ? $analysis['checks'] : [] );
			$channel['criteria'][ $i ]['issues']    = count( $details );
			$channel['criteria'][ $i ]['details']   = $details;
			$channel['criteria'][ $i ]['checks']    = isset( $analysis['checks'] ) ? $analysis['checks'] : [];
			$channel['criteria'][ $i ]['scored_by'] = 'ai';
			break;
		}

		$sum = 0;
		$wt  = 0;
		foreach ( $channel['criteria'] as $criterion ) {
			if ( ! empty( $criterion['locked'] ) || ! empty( $criterion['pending'] ) ) {
				continue;
			}
			$weight = isset( $criterion['weight'] ) ? (int) $criterion['weight'] : 0;
			$sum   += (int) $criterion['value'] * $weight;
			$wt    += $weight;
		}
		if ( $wt > 0 ) {
			$channel['score'] = (int) round( $sum / $wt );
			$channel['grade'] = Grade::from_score( $channel['score'] );
		}

		if ( ! empty( $suggestions ) ) {
			$merged                 = array_merge( isset( $channel['suggestions'] ) ? $channel['suggestions'] : [], $suggestions );
			$channel['suggestions'] = SeoSuggestions::prioritize( $merged, SeoSuggestions::CAP );
		}

		return $channel;
	}
}
