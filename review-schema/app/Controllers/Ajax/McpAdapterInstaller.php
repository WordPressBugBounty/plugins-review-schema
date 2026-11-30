<?php
/**
 * MCP Adapter installer AJAX handlers.
 *
 * Installs/activates the official WordPress MCP Adapter from the MCP Adapter
 * notice on MCP Setup (D24.1). The plugin identity is fixed server-side; no
 * slug, path or URL is accepted from the request.
 *
 * Endpoints:
 *  - wp_ajax_rtrs_mcp_adapter_install
 *  - wp_ajax_rtrs_mcp_adapter_activate
 *
 * @package Rtrs\Controllers\Ajax
 */

namespace Rtrs\Controllers\Ajax;

use Rtrs\Controllers\Admin\McpAdapterNotice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class McpAdapterInstaller
 */
class McpAdapterInstaller {

	/**
	 * Register the AJAX endpoints.
	 */
	public function __construct() {
		add_action( 'wp_ajax_rtrs_mcp_adapter_install', [ $this, 'install' ] );
		add_action( 'wp_ajax_rtrs_mcp_adapter_activate', [ $this, 'activate' ] );
	}

	/**
	 * Install the adapter from WordPress.org, then activate it if permitted.
	 *
	 * @return void
	 */
	public function install() {
		$this->authorize( 'install_plugins', __( 'You do not have permission to install plugins.', 'review-schema' ) );

		$state = McpAdapterNotice::get_state();
		if ( McpAdapterNotice::STATE_NOT_INSTALLED !== $state ) {
			// Never reinstall or overwrite an existing copy.
			$this->send_state( $state, __( 'MCP Adapter is already installed.', 'review-schema' ) );
		}

		$installed = $this->install_from_wp_org();
		if ( is_wp_error( $installed ) ) {
			$this->send_error( McpAdapterNotice::STATE_NOT_INSTALLED, $installed, 500 );
		}

		if ( ! current_user_can( 'activate_plugin', McpAdapterNotice::PLUGIN_FILE ) ) {
			$this->send_state( McpAdapterNotice::STATE_INACTIVE, __( 'MCP Adapter is installed. Ask a site administrator to activate it.', 'review-schema' ) );
		}

		$activated = $this->activate_adapter();
		if ( is_wp_error( $activated ) ) {
			$this->send_error( McpAdapterNotice::get_state(), $activated, 500 );
		}

		// An adapter older than the minimum version reports "outdated", so the notice offers Update.
		$this->send_state( McpAdapterNotice::get_state(), __( 'MCP Adapter installed and activated.', 'review-schema' ) );
	}

	/**
	 * Activate an already-installed adapter.
	 *
	 * @return void
	 */
	public function activate() {
		$this->authorize( 'activate_plugin', __( 'You do not have permission to activate plugins.', 'review-schema' ), McpAdapterNotice::PLUGIN_FILE );

		$state = McpAdapterNotice::get_state();
		if ( in_array( $state, [ McpAdapterNotice::STATE_ACTIVE, McpAdapterNotice::STATE_OUTDATED ], true ) ) {
			$this->send_state( $state, __( 'MCP Adapter is already active.', 'review-schema' ) );
		}
		if ( McpAdapterNotice::STATE_NOT_INSTALLED === $state ) {
			$this->send_error(
				$state,
				new \WP_Error( 'not_installed', __( 'MCP Adapter is not installed.', 'review-schema' ) ),
				404
			);
		}

		$activated = $this->activate_adapter();
		if ( is_wp_error( $activated ) ) {
			$this->send_error( McpAdapterNotice::get_state(), $activated, 500 );
		}

		$this->send_state( McpAdapterNotice::get_state(), __( 'MCP Adapter activated.', 'review-schema' ) );
	}

	/**
	 * Reject the request unless the user has the capability and a valid nonce.
	 *
	 * @param string $capability Required capability.
	 * @param string $message    Error message for a missing capability.
	 * @param mixed  ...$args    Optional capability arguments (e.g. plugin file for meta caps).
	 *
	 * @return void
	 */
	protected function authorize( $capability, $message, ...$args ) {
		if ( ! current_user_can( $capability, ...$args ) ) {
			wp_send_json_error( [ 'message' => $message ], 403 );
		}

		$nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, rtrs()->getNonceId() ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid security token. Please reload the page.', 'review-schema' ) ], 400 );
		}
	}

	/**
	 * Activate the adapter on the current site, following core activation rules.
	 *
	 * @return true|\WP_Error
	 */
	protected function activate_adapter() {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( is_multisite() && is_network_only_plugin( McpAdapterNotice::PLUGIN_FILE ) ) {
			return new \WP_Error( 'network_only', __( 'MCP Adapter can only be activated network-wide. Activate it from Network Admin → Plugins.', 'review-schema' ) );
		}

		$result = activate_plugin( McpAdapterNotice::PLUGIN_FILE );
		// Core still activates a plugin that only printed unexpected output.
		if ( is_wp_error( $result ) && 'unexpected_output' === $result->get_error_code() && is_plugin_active( McpAdapterNotice::PLUGIN_FILE ) ) {
			return true;
		}
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), wp_strip_all_tags( $result->get_error_message() ) );
		}

		return true;
	}

	/**
	 * Download and install the adapter from WordPress.org.
	 *
	 * @return true|\WP_Error
	 */
	protected function install_from_wp_org() {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$manual = __( 'Install it manually from Plugins → Add New Plugin.', 'review-schema' );

		$api = plugins_api(
			'plugin_information',
			[
				'slug'   => McpAdapterNotice::PLUGIN_SLUG,
				'fields' => [ 'sections' => false ],
			]
		);
		if ( is_wp_error( $api ) || empty( $api->download_link ) ) {
			/* translators: %s: manual installation hint */
			return new \WP_Error( 'api_failed', sprintf( __( 'Could not reach WordPress.org to download the MCP Adapter. %s', 'review-schema' ), $manual ) );
		}

		if ( ! empty( $api->requires ) && ! is_wp_version_compatible( $api->requires ) ) {
			/* translators: %s: required WordPress version */
			return new \WP_Error( 'incompatible_wp', sprintf( __( 'MCP Adapter requires WordPress %s or later.', 'review-schema' ), $api->requires ) );
		}
		if ( ! empty( $api->requires_php ) && ! is_php_version_compatible( $api->requires_php ) ) {
			/* translators: %s: required PHP version */
			return new \WP_Error( 'incompatible_php', sprintf( __( 'MCP Adapter requires PHP %s or later.', 'review-schema' ), $api->requires_php ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );

		// Same order as core's wp_ajax_install_plugin(): a null result only means a
		// filesystem connection failure once download/unpack errors are ruled out.
		if ( is_wp_error( $result ) || is_wp_error( $skin->result ) || $skin->get_errors()->has_errors() ) {
			/* translators: %s: manual installation hint */
			return new \WP_Error( 'install_failed', sprintf( __( 'MCP Adapter could not be installed. %s', 'review-schema' ), $manual ) );
		}
		if ( ! $result ) {
			/* translators: %s: manual installation hint */
			return new \WP_Error( 'fs_unavailable', sprintf( __( 'WordPress could not write to the plugins folder (filesystem credentials may be required). %s', 'review-schema' ), $manual ) );
		}

		wp_clean_plugins_cache();
		if ( McpAdapterNotice::PLUGIN_FILE !== $upgrader->plugin_info() ) {
			return new \WP_Error( 'unexpected_package', __( 'The downloaded package did not contain the expected MCP Adapter plugin file.', 'review-schema' ) );
		}

		return true;
	}

	/**
	 * Send a success response carrying the adapter state.
	 *
	 * @param string $state   Adapter state.
	 * @param string $message User-facing message.
	 *
	 * @return void
	 */
	protected function send_state( $state, $message ) {
		wp_send_json_success(
			[
				'state'   => $state,
				'message' => $message,
			]
		);
	}

	/**
	 * Send an error response carrying the adapter state, so the UI can retry.
	 *
	 * @param string    $state  Adapter state after the failure.
	 * @param \WP_Error $error  Error to report.
	 * @param int       $status HTTP status code.
	 *
	 * @return void
	 */
	protected function send_error( $state, $error, $status ) {
		wp_send_json_error(
			[
				'state'   => $state,
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			],
			$status
		);
	}
}
