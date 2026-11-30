<?php
/**
 * SEO analysis module bootstrap.
 *
 * Lightweight entry point for the SEO channel. Registers cache invalidation
 * used by the (Pro) Page Performance criterion. Analysis itself is delivered
 * through the existing Schema report AJAX response and the editor `aiseData`
 * localization, both of which call SeoAnalyzer::analyze().
 *
 * @package Rtrs\Modules\Seo
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo;

use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Seo\Analysis\ThemeH1Detector;
use Rtrs\Modules\Seo\Frontend\MetaDescriptionIntegrations;
use Rtrs\Modules\Seo\Frontend\MetaDescriptionOutput;
use Rtrs\Modules\Seo\Frontend\ProtectedSeoSchema;
use Rtrs\Modules\Seo\Rest\SeoRestController;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SeoInit
 */
class SeoInit {

	use SingletonTrait;

	/**
	 * Register hooks.
	 */
	private function __construct() {
		// The switches' defaults depend on the SEO plugins and the theme
		// (Genesis), so register switch-dependent hooks once both are loaded.
		add_action( 'after_setup_theme', [ __CLASS__, 'register_switched' ], 0 );

		// Register the SEO report REST route (rtrs-ai/v1/seo/{post_id}). Always
		// registered and served with Analysis off too (it only hides editor scores).
		SeoRestController::getInstance();

		// Shared runner for the report's standard (non-AI) fix actions.
		Admin\ReportActionsAsset::init();

		// SEO Report settings: sanitize the sitemap URL, and drop the cached
		// sitemap parse whenever those settings are saved.
		add_filter( 'rtrs_settings_api_sanitized_fields_rtrs_seo_report_settings', [ Helpers\SitemapIndex::class, 'sanitize_settings' ] );
		add_filter( 'rtrs_settings_api_sanitized_fields_rtrs_seo_report_settings', [ Helpers\SeoMeta::class, 'sanitize_settings' ] );
		add_action( 'rtrs_admin_settings_saved', [ Helpers\SitemapIndex::class, 'on_settings_saved' ] );
	}

	/**
	 * Register the hooks of the SEO Metadata Management and Analysis modules that are ON.
	 *
	 * @return void
	 */
	public static function register_switched() {
		// Theme-H1 cache flushes (feeds the heading-hierarchy analysis), with
		// Analysis off too: the MCP tools keep analysing. The background probe
		// is queued only while the editor shows scores (clear_cache()).
		add_action( 'save_post', [ __CLASS__, 'clear_cache' ] );

		// The theme-H1 probe verdict is theme-dependent — re-probe when the
		// theme, its templates, or Customizer output can change the rendered H1.
		add_action( 'switched_theme', [ ThemeH1Detector::class, 'flush_all' ] );
		add_action( 'customize_save_after', [ ThemeH1Detector::class, 'flush_all' ] );

		// Background source check queued after a save (see clear_cache) — kept
		// off the save request so Publish never waits on the HTTP probe.
		add_action( 'rtrs_seo_theme_h1_probe', [ ThemeH1Detector::class, 'prime' ] );

		// Meta description field in the editors: editable only while SEO Metadata Management
		// is ON and SchemaEngine AI owns the description; otherwise it names the owner.
		Admin\SeoDescriptionField::init();

		// SEO plugins' own JSON-LD on password-protected posts: no content
		// fields (any module state: it protects the post, not a feature).
		add_action( 'wp', [ ProtectedSeoSchema::class, 'register' ] );
		// REST: `wp` never fires there; AIOSEO's aioseo_head_json builds the same graph.
		add_action( 'rest_api_init', [ ProtectedSeoSchema::class, 'register' ] );

		// SEO Metadata Management: meta description output and sync. Not registered while off.
		if ( ModuleSwitch::features_enabled() ) {
			// <meta name="description"> from _rtrs_seo_desc when no SEO plugin is active;
			// with an integrated SEO plugin, the description goes into its own tag.
			add_action( 'wp_head', [ MetaDescriptionOutput::class, 'render' ], 1 );
			add_action( 'wp', [ MetaDescriptionIntegrations::class, 'register' ] );
			// REST: AIOSEO's aioseo_head_json returns the same descriptions (it
			// points the main query at the post first); `wp` never fires there.
			add_action( 'rest_api_init', [ MetaDescriptionIntegrations::class, 'register' ] );

			// Copy integrated SEO plugins' descriptions/keywords into SchemaEngine AI.
			Helpers\SeoMetaMigration::init();
		}
	}

	/**
	 * Clear cached analysis for a post on save.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function clear_cache( $post_id ) {
		delete_transient( 'rtrs_seo_perf_' . (int) $post_id );

		// Skip revision / autosave passes — they neither change the published
		// front-end nor warrant a probe.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// Block-theme template / template-part edits (Site Editor) save as these
		// post types and can change the H1 markup for many pages at once, so
		// every verdict is stale.
		$post_type = get_post_type( $post_id );
		if ( 'wp_template' === $post_type || 'wp_template_part' === $post_type ) {
			ThemeH1Detector::flush_all();
			return;
		}

		// Re-probe the theme-H1 verdict: the just-saved edit may have added or
		// removed the only H1 the rendered page shows. Flush now so any
		// immediate read is fresh, then queue a background source check so the
		// next report load doesn't wait on the HTTP probe — only while the
		// editor shows scores. With scores hidden the verdict is probed on
		// demand (report, MCP, REST), so those sites run no background request.
		ThemeH1Detector::flush( $post_id );
		if ( ! ModuleSwitch::analysis_enabled() ) {
			return;
		}

		$args = [ (int) $post_id ];
		if ( ! wp_next_scheduled( 'rtrs_seo_theme_h1_probe', $args ) ) {
			wp_schedule_single_event( time() + 5, 'rtrs_seo_theme_h1_probe', $args );
		}
	}
}
