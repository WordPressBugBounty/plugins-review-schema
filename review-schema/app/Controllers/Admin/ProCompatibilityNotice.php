<?php
/**
 * Pro add-on minimum-version notice.
 *
 * Free and Pro are released together. When the installed (active) Pro add-on is
 * older than the version this free release expects, the Pro features whose
 * implementation moved to Pro in this release are paused until Pro is updated
 * (see get_paused_features()). Settings and saved data are kept. Nothing is
 * shown when Pro is not installed/active or is already compatible.
 *
 * @package Rtrs\Controllers\Admin
 */

namespace Rtrs\Controllers\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ProCompatibilityNotice
 */
class ProCompatibilityNotice {

	/**
	 * Minimum Pro version paired with this free release.
	 */
	const MIN_PRO_VERSION = '2.1.3';

	/**
	 * HTML id of the notice row under Pro on the Plugins screen (link anchor).
	 */
	const ROW_ID = 'rtrs-pro-compat';

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'admin_notices', [ $this, 'render' ] );
		add_action( 'after_plugin_row', [ $this, 'render_plugin_row' ], 20 );
	}

	/**
	 * Print the update notice under the Pro row on the Plugins screen.
	 *
	 * Free loads before Pro, so the Pro basename is resolved here rather than
	 * in the constructor.
	 *
	 * @param string $plugin_file Plugin basename of the current row.
	 * @return void
	 */
	public function render_plugin_row( $plugin_file ) {
		if ( ! defined( 'RTRSP_PLUGIN_FILE' ) || plugin_basename( RTRSP_PLUGIN_FILE ) !== $plugin_file ) {
			return;
		}

		$pro_version = defined( 'RTRSP_VERSION' ) ? (string) RTRSP_VERSION : '';
		if ( is_network_admin() || ! self::is_pro_outdated( $pro_version ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		global $wp_list_table;
		$colspan = ( $wp_list_table && method_exists( $wp_list_table, 'get_column_count' ) ) ? (int) $wp_list_table->get_column_count() : 3;

		printf(
			'<tr id="%4$s" class="plugin-update-tr active rtrs-pro-compat-row" style="scroll-margin-top:60px"><td colspan="%1$d" class="plugin-update colspanchange"><div class="update-message notice inline notice-error notice-alt"><p><strong>%2$s</strong> %3$s</p></div></td></tr>',
			absint( $colspan ),
			esc_html__( 'SchemaEngine AI Pro needs an update.', 'review-schema' ),
			esc_html(
				sprintf(
					/* translators: 1: required Pro version, 2: free plugin version */
					__( 'SchemaEngine AI %2$s requires Pro %1$s or later. Until Pro is updated, some Pro features are paused, including AI schema for Product, Course and SoftwareApplication, per-page LocalBusiness, product pricing, AJAX review pagination and video reviews. Your settings and saved data are kept.', 'review-schema' ),
					self::MIN_PRO_VERSION,
					RTRS_VERSION
				)
			),
			esc_attr( self::ROW_ID )
		);
	}

	/**
	 * Whether an installed Pro add-on is older than the required version.
	 *
	 * @param string|null $pro_version Installed Pro version (defaults to RTRSP_VERSION).
	 * @return bool
	 */
	/**
	 * Pro-labelled review/affiliate settings that do nothing with an outdated
	 * Pro (their implementation moved to Pro 2.1.3). They stay locked placeholders
	 * so they don't look functional; the stored values are kept.
	 */
	const OUTDATED_LOCKED_FIELDS = [
		'video_review',
		'purchased_badge',
		'email',
		'author',
		'highlight_review',
		'like',
		'dislike',
		'social_share',
		'circle_fill_color',
		'circle_empty_color',
		'circle_border_width',
	];

	/**
	 * Whether a Pro-labelled field stays locked (Pro absent, or outdated for it).
	 *
	 * @param string $name Field name.
	 * @param string $type Field type (auto-fill buttons need the current Pro script).
	 * @return bool
	 */
	public static function is_pro_field_locked( $name, $type = '' ) {
		if ( ! function_exists( 'rtrsp' ) ) {
			return true;
		}
		if ( ! self::is_pro_outdated() ) {
			return false;
		}

		return 'auto-fill' === $type || in_array( (string) $name, self::OUTDATED_LOCKED_FIELDS, true );
	}

	public static function is_pro_outdated( $pro_version = null ) {
		if ( null === $pro_version ) {
			$pro_version = defined( 'RTRSP_VERSION' ) ? RTRSP_VERSION : '';
		}

		if ( ! is_string( $pro_version ) || '' === $pro_version ) {
			return false; // Pro not installed: nothing to warn about.
		}

		return version_compare( $pro_version, self::MIN_PRO_VERSION, '<' );
	}

	/**
	 * Print the notice for users who can update plugins.
	 *
	 * @return void
	 */
	public function render() {
		$pro_version = defined( 'RTRSP_VERSION' ) ? (string) RTRSP_VERSION : '';
		if ( ! self::is_pro_outdated( $pro_version ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			self::get_message_html() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in get_message_html().
		);
	}

	/**
	 * Plain-text notice parts for the settings app header, or empty when not needed.
	 *
	 * Passed through wp_localize_script() as a nested array and rendered by React
	 * as text nodes, so no HTML is sent to the client.
	 *
	 * @return array{title?: string, message?: string, linkUrl?: string, linkLabel?: string}
	 */
	public static function get_settings_notice() {
		if ( ! self::is_pro_outdated() || ! current_user_can( 'update_plugins' ) ) {
			return [];
		}

		return [
			'title'     => __( 'SchemaEngine AI Pro needs an update.', 'review-schema' ),
			'message'   => self::get_message_text(),
			'linkUrl'   => esc_url_raw( admin_url( 'plugins.php#' . self::ROW_ID ) ),
			'linkLabel' => __( 'Go to Plugins', 'review-schema' ),
		];
	}

	/**
	 * Unescaped notice body text naming the installed and required versions.
	 *
	 * @return string
	 */
	private static function get_message_text() {
		$text = sprintf(
			/* translators: 1: installed Pro version, 2: required Pro version, 3: free plugin version, 4: list of paused features */
			__( 'Version %1$s is installed, but SchemaEngine AI %3$s requires Pro %2$s or later. Until Pro is updated, these Pro features are paused: %4$s. Your settings and saved data are kept.', 'review-schema' ),
			defined( 'RTRSP_VERSION' ) ? (string) RTRSP_VERSION : '',
			self::MIN_PRO_VERSION,
			RTRS_VERSION,
			wp_sprintf_l( '%l', self::get_paused_features() )
		);

		// The licence screen is now part of Pro, so an outdated Pro has none.
		return $text . ' ' . sprintf(
			/* translators: %1$s: required Pro version */
			__( 'The licence screen is now part of SchemaEngine AI Pro %1$s. An activated licence keeps receiving updates; otherwise download Pro %1$s from your RadiusTheme account.', 'review-schema' ),
			self::MIN_PRO_VERSION
		);
	}

	/**
	 * Pro features an outdated Pro cannot provide with this free release.
	 *
	 * Each entry matches a runtime guard or a move in this release (Pro 2.1.2 is
	 * the previous paired version).
	 *
	 * @return string[]
	 */
	public static function get_paused_features() {
		return [
			__( 'AI schema for Product, Course and SoftwareApplication (including WooCommerce, Easy Digital Downloads, Tutor LMS and LearnPress data)', 'review-schema' ),
			__( 'AI auto-detection of the schema type', 'review-schema' ),
			__( 'Pro schema validation', 'review-schema' ),
			__( 'per-page LocalBusiness schema', 'review-schema' ),
			__( 'dynamic product pricing, shipping and return details', 'review-schema' ),
			__( 'editing the E-Commerce and Archive Page settings (saved values are still used)', 'review-schema' ),
			__( 'additional Site Info contact points and services', 'review-schema' ),
			__( 'Pro schema types in the WP SEO Structured Data Schema import', 'review-schema' ),
			__( 'AJAX review pagination (Number Ajax, Load More, Auto Scroll)', 'review-schema' ),
			__( 'video reviews', 'review-schema' ),
			__( 'the verified-buyer badge', 'review-schema' ),
			__( 'review highlight, helpful votes and sharing', 'review-schema' ),
			__( 'review layout three and four styling', 'review-schema' ),
			__( 'custom pros and cons limits on review forms', 'review-schema' ),
			__( 'hiding the review name and email fields', 'review-schema' ),
			__( 'the recommendation summary', 'review-schema' ),
			__( 'affiliate rating circle colours', 'review-schema' ),
			__( 'schema auto-fill', 'review-schema' ),
			__( 'saved "Review with AI" results', 'review-schema' ),
			__( 'auto-generation progress', 'review-schema' ),
		];
	}

	/**
	 * Escaped notice message linking to the Pro row on the Plugins screen.
	 *
	 * @return string
	 */
	private static function get_message_html() {
		return sprintf(
			'<strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a>',
			esc_html__( 'SchemaEngine AI Pro needs an update.', 'review-schema' ),
			esc_html( self::get_message_text() ),
			esc_url( admin_url( 'plugins.php#' . self::ROW_ID ) ),
			esc_html__( 'Go to Plugins', 'review-schema' )
		);
	}
}
