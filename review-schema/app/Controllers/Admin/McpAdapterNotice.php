<?php
/**
 * MCP Adapter promotional notice.
 *
 * Detects the official WordPress MCP Adapter plugin and builds the plain-text
 * notice data rendered by the React component McpAdapterNotice.tsx, only on
 * MCP Setup above "AI app access" (D24.1; not dismissible, Learn More → MCP
 * Docs). Shown while the adapter is not ready: not installed, inactive, or
 * older than McpServer::MIN_ADAPTER_VERSION. The button is core's nonce'd
 * install / activate / update link, only for a user with that capability.
 * MCP Docs shows a line in its "Not connected yet?" box instead (docs_text()).
 *
 * @package Rtrs\Controllers\Admin
 */

namespace Rtrs\Controllers\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class McpAdapterNotice
 */
class McpAdapterNotice {

	/**
	 * WordPress.org slug of the official MCP Adapter.
	 */
	const PLUGIN_SLUG = 'mcp-adapter';

	/**
	 * Main plugin file of the official MCP Adapter, relative to the plugins dir.
	 */
	const PLUGIN_FILE = 'mcp-adapter/mcp-adapter.php';

	/**
	 * User meta of the old per-user dismissal (before D24.1), deleted once by cleanup_legacy().
	 */
	const LEGACY_DISMISS_META = 'rtrs_mcp_notice_dismissed';

	/**
	 * Option set once the old dismissal meta is deleted.
	 */
	const LEGACY_CLEANED = 'rtrs_mcp_notice_meta_cleaned';

	/**
	 * Slug of the MCP Docs admin page.
	 */
	const DOCS_PAGE = 'rtrs-mcp-docs';

	/**
	 * Adapter state constants.
	 */
	const STATE_NOT_INSTALLED = 'not_installed';
	const STATE_INACTIVE      = 'inactive';
	const STATE_ACTIVE        = 'active';
	const STATE_OUTDATED      = 'outdated';

	/**
	 * Current adapter state, read from the WordPress plugin APIs. Active but
	 * older (by its Version header) than McpServer::MIN_ADAPTER_VERSION is
	 * STATE_OUTDATED.
	 *
	 * @return string One of the STATE_* constants.
	 */
	public static function get_state() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_plugins();
		if ( ! is_plugin_active( self::PLUGIN_FILE ) ) {
			return isset( $plugins[ self::PLUGIN_FILE ] ) ? self::STATE_INACTIVE : self::STATE_NOT_INSTALLED;
		}

		$version = (string) ( $plugins[ self::PLUGIN_FILE ]['Version'] ?? '' );

		return version_compare( $version, \Rtrs\Abilities\McpServer::MIN_ADAPTER_VERSION, '>=' ) ? self::STATE_ACTIVE : self::STATE_OUTDATED;
	}

	/**
	 * Notice data for the MCP Setup page (D24.1), or empty while the adapter
	 * is ready or for a user who can't open MCP Setup. Passed through wp_localize_script() and rendered by React as
	 * text nodes.
	 *
	 * @return array
	 */
	public static function get_setup_notice() {
		// Same capability as the page; the links also need their own.
		if ( ! current_user_can( AdminSettings::MCP_PAGE_CAP ) ) {
			return [];
		}
		$state = self::get_state();
		if ( self::STATE_ACTIVE === $state ) {
			return [];
		}

		return [
			'state'        => $state,
			'actions'      => self::action_urls(),
			'learnMoreUrl' => esc_url_raw( admin_url( 'admin.php?page=' . self::DOCS_PAGE . '#rtrs-mcp-overview' ) ),
			'i18n'         => [
				'title'        => __( 'Connect SchemaEngine AI to your AI assistant', 'review-schema' ),
				'intro'        => __( 'SchemaEngine AI works with AI assistants like Claude through MCP: they can check and fix your schema, SEO, AEO and GEO, and you approve every change.', 'review-schema' ),
				'steps'        => [
					self::STATE_NOT_INSTALLED => __( 'Install the official WordPress MCP Adapter, then connect your app on MCP Setup.', 'review-schema' ),
					self::STATE_INACTIVE      => __( 'Activate the MCP Adapter plugin, then connect your app on MCP Setup.', 'review-schema' ),
					/* translators: %s: minimum MCP Adapter version, e.g. 0.7.1. */
					self::STATE_OUTDATED      => sprintf( __( 'Update the MCP Adapter to %s or later, then connect your app on MCP Setup.', 'review-schema' ), \Rtrs\Abilities\McpServer::MIN_ADAPTER_VERSION ),
				],
				'install'      => __( 'Install MCP Adapter', 'review-schema' ),
				'activate'     => __( 'Activate MCP Adapter', 'review-schema' ),
				'update'       => __( 'Update MCP Adapter', 'review-schema' ),
				'installing'   => __( 'Installing…', 'review-schema' ),
				'activating'   => __( 'Activating…', 'review-schema' ),
				'learnMore'    => __( 'Learn More', 'review-schema' ),
				'noPermission' => [
					self::STATE_NOT_INSTALLED => __( 'Ask a site administrator to install the MCP Adapter.', 'review-schema' ),
					self::STATE_INACTIVE      => __( 'Ask a site administrator to activate the MCP Adapter.', 'review-schema' ),
					self::STATE_OUTDATED      => __( 'Ask a site administrator to update the MCP Adapter.', 'review-schema' ),
				],
				'error'        => __( 'Something went wrong. Please try again.', 'review-schema' ),
			],
		];
	}

	/**
	 * The MCP Docs "Not connected yet?" line while the adapter is not ready,
	 * or '' when it is ready (the box keeps its usual text).
	 *
	 * @return string
	 */
	public static function docs_text() {
		switch ( self::get_state() ) {
			case self::STATE_NOT_INSTALLED:
				return __( 'The MCP Adapter plugin isn’t installed yet. Open MCP Setup to install it and connect your app.', 'review-schema' );
			case self::STATE_INACTIVE:
				return __( 'The MCP Adapter plugin isn’t active yet. Open MCP Setup to activate it and connect your app.', 'review-schema' );
			case self::STATE_OUTDATED:
				/* translators: %s: minimum MCP Adapter version, e.g. 0.7.1. */
				return sprintf( __( 'The MCP Adapter plugin needs an update to %s. Open MCP Setup to update it and connect your app.', 'review-schema' ), \Rtrs\Abilities\McpServer::MIN_ADAPTER_VERSION );
		}

		return '';
	}

	/**
	 * Delete the old per-user dismissal meta once (the notice can't be dismissed since D24.1).
	 *
	 * @return void
	 */
	public static function cleanup_legacy() {
		if ( get_option( self::LEGACY_CLEANED ) ) {
			return;
		}
		delete_metadata( 'user', 0, self::LEGACY_DISMISS_META, '', true );
		// Autoloaded: read on every admin request, so no extra query once it is set.
		update_option( self::LEGACY_CLEANED, 1, true );
	}

	/**
	 * Core's nonce'd install / activate / update links for the adapter, per
	 * state; '' where the current user lacks the capability (install_plugins,
	 * activate_plugin for the adapter file, update_plugins).
	 *
	 * @return array<string,string>
	 */
	public static function action_urls() {
		$file = self::PLUGIN_FILE;

		return [
			self::STATE_NOT_INSTALLED => current_user_can( 'install_plugins' ) ? self::nonce_url( 'update.php?action=install-plugin&plugin=' . self::PLUGIN_SLUG, 'install-plugin_' . self::PLUGIN_SLUG ) : '',
			self::STATE_INACTIVE      => current_user_can( 'activate_plugin', $file ) ? self::nonce_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $file ), 'activate-plugin_' . $file ) : '',
			self::STATE_OUTDATED      => current_user_can( 'update_plugins' ) ? self::nonce_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ), 'upgrade-plugin_' . $file ) : '',
		];
	}

	/**
	 * An admin URL with core's nonce for the action, unescaped for JSON (React
	 * renders it as an href attribute).
	 *
	 * @param string $path   Path relative to the (network) admin.
	 * @param string $action Nonce action core checks.
	 * @return string
	 */
	private static function nonce_url( $path, $action ) {
		return esc_url_raw( add_query_arg( '_wpnonce', wp_create_nonce( $action ), self_admin_url( $path ) ) );
	}
}
