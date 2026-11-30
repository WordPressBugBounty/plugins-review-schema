<?php
/**
 * Pro add-on minimum-version notice.
 *
 * Free and Pro are released together. When the installed (active) Pro add-on is
 * older than the version this free release expects, some Pro features and the
 * Pro MCP tools are unavailable until Pro is updated. This shows a short update
 * notice naming the installed and required versions. Settings and saved data
 * are kept. Nothing is shown when Pro is not installed/active or is already
 * compatible.
 *
 * Versions are compared with version_compare(), which orders prerelease tags
 * below their final release (2.1.2 < 3.0.0-rc-1 < 3.0.0-rc-2 < 3.0.0).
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
	 * Minimum Pro version paired with this free release. Hosted review video
	 * uploads are served by Pro from this version on (the free plugin no
	 * longer ships a video upload endpoint). 3.0.0 (not an rc): the Pro build
	 * released and tested with Free 4.0.0; the 3.0.0 rc test builds see the
	 * update notice.
	 */
	const MIN_PRO_VERSION = '3.0.0';

	/**
	 * Minimum Pro version providing Sub Organization schema and the
	 * edited-schema save route.
	 */
	const MIN_PRO_VERSION_SCHEMA_TOOLS = '2.1.2';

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
		add_action( 'wp_loaded', [ $this, 'detach_outdated_pro_schema_merge' ] );
	}

	/**
	 * Unhook an outdated Pro's Product/SoftwareApplication schema merge.
	 *
	 * Pro older than MIN_PRO_VERSION merges the two nodes through
	 * SchemaFns::find_schema_index_by_type(), which moved to Pro and is now an
	 * empty deprecated stub in Free. Its null result makes that callback call
	 * array_merge() with null — a TypeError on every page that outputs schema.
	 * The callback is removed so the graph is output without the merge until
	 * Pro is updated. Runs on wp_loaded, after Pro registers it on init.
	 *
	 * @return void
	 */
	public function detach_outdated_pro_schema_merge() {
		global $wp_filter;

		if ( ! self::is_pro_outdated() || empty( $wp_filter['rtrs_schema_graph_data']->callbacks[99] ) ) {
			return;
		}

		foreach ( $wp_filter['rtrs_schema_graph_data']->callbacks[99] as $callback ) {
			$function = $callback['function'];
			if ( is_array( $function ) && 'maybe_merge_product_software_schema' === $function[1] && $function[0] instanceof \Rtrsp\Modules\Schema\FrontEnd\FrontendHook ) {
				remove_filter( 'rtrs_schema_graph_data', $function, 99 );
			}
		}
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
			esc_html( self::get_message_text( $pro_version ) ),
			esc_attr( self::ROW_ID )
		);
	}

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

	/**
	 * Whether an installed Pro add-on is older than a required version.
	 *
	 * @param string|null $pro_version Installed Pro version (defaults to RTRSP_VERSION).
	 * @param string      $min_version Required version (defaults to MIN_PRO_VERSION).
	 * @return bool
	 */
	public static function is_pro_outdated( $pro_version = null, $min_version = self::MIN_PRO_VERSION ) {
		if ( null === $pro_version ) {
			$pro_version = defined( 'RTRSP_VERSION' ) ? RTRSP_VERSION : '';
		}

		if ( ! is_string( $pro_version ) || '' === $pro_version ) {
			return false; // Pro not installed: nothing to warn about.
		}

		return version_compare( $pro_version, (string) $min_version, '<' );
	}

	/**
	 * Pro features unavailable with the given installed Pro version.
	 *
	 * Lists only what the version checks confirm is missing.
	 *
	 * @param string $pro_version Installed Pro version.
	 * @return string[]
	 */
	public static function get_unavailable_features( $pro_version ) {
		$features = [];

		if ( self::is_pro_outdated( $pro_version ) ) {
			$features[] = __( 'hosted video uploads in reviews', 'review-schema' );
		}

		if ( self::is_pro_outdated( $pro_version, self::MIN_PRO_VERSION_SCHEMA_TOOLS ) ) {
			$features[] = __( 'Sub Organization schema output', 'review-schema' );
			$features[] = __( 'saving edited schema', 'review-schema' );
		}

		return $features;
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
			'message'   => self::get_message_text( defined( 'RTRSP_VERSION' ) ? (string) RTRSP_VERSION : '' ),
			'linkUrl'   => esc_url_raw( admin_url( 'plugins.php#' . self::ROW_ID ) ),
			'linkLabel' => __( 'Go to Plugins', 'review-schema' ),
		];
	}

	/**
	 * Unescaped notice body text naming the installed and required Pro versions
	 * and the free plugin version, followed by the update instructions.
	 *
	 * @param string|null $pro_version Installed Pro version (defaults to RTRSP_VERSION).
	 * @return string
	 */
	public static function get_message_text( $pro_version = null ) {
		if ( null === $pro_version ) {
			$pro_version = defined( 'RTRSP_VERSION' ) ? (string) RTRSP_VERSION : '';
		}

		$text = sprintf(
			/* translators: 1: installed Pro version, 2: required Pro version, 3: free plugin version */
			__( 'Pro %1$s is outdated. Update to Pro %2$s or later to restore full compatibility with SchemaEngine AI %3$s. Some Pro features and MCP tools are currently unavailable. Your settings and saved data are safe.', 'review-schema' ),
			$pro_version,
			self::MIN_PRO_VERSION,
			RTRS_VERSION
		);

		return $text . ' ' . __( 'Update from the Plugins page or download Pro from your RadiusTheme account.', 'review-schema' );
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
			esc_html( self::get_message_text( defined( 'RTRSP_VERSION' ) ? (string) RTRSP_VERSION : '' ) ),
			esc_url( admin_url( 'plugins.php#' . self::ROW_ID ) ),
			esc_html__( 'Go to Plugins', 'review-schema' )
		);
	}
}
