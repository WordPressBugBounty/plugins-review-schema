<?php
/**
 * MCP Setup "AI app access": the Turn on / Turn off MCP access button (D26.1).
 *
 * Endpoints (POST: _wpnonce, enabled = 1 | 0):
 * - wp_ajax_rtrs_mcp_access: saves at once, answers JSON (the card's new state);
 * - admin-post.php?action=rtrs_mcp_access: the same without JavaScript, back to MCP Setup.
 *
 * @package Rtrs\Controllers\Admin
 */

namespace Rtrs\Controllers\Admin;

use Rtrs\Abilities\McpAccess;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Saves the AI app access setting for an administrator
 * (McpAccess::CAPABILITY) with this form's own nonce. No ability can reach
 * this: logged-in wp-admin requests only.
 */
class McpAccessSave {

	/** The AJAX / admin-post action and nonce action. */
	const ACTION = 'rtrs_mcp_access';

	/** Query flag on the no-JS return URL: saved | unchanged. */
	const RESULT = 'rtrs_mcp_access';

	/**
	 * Register the handlers (logged-in users only).
	 */
	public function __construct() {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'ajax' ] );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'form' ] );
	}

	/**
	 * Instant save (JavaScript): the new state and the card's texts.
	 *
	 * @return void
	 */
	public function ajax() {
		nocache_headers();
		$error = $this->refusal();
		if ( $error ) {
			wp_send_json_error( [ 'message' => $error[1] ], $error[0] );
		}
		McpAccess::save( $this->requested() );
		$on = McpAccess::enabled();

		wp_send_json_success(
			McpAccess::texts( $on ) + [
				'enabled' => $on,
				'saved'   => $on ? __( 'Saved: AI apps can use SchemaEngine AI.', 'review-schema' ) : __( 'Saved: AI apps can’t see SchemaEngine AI’s tools.', 'review-schema' ),
				'last'    => McpAccess::last_change_text(),
			]
		);
	}

	/**
	 * The same without JavaScript: save, then back to MCP Setup with a notice.
	 *
	 * @return void
	 */
	public function form() {
		$error = $this->refusal();
		if ( $error ) {
			wp_die( esc_html( $error[1] ), '', [ 'response' => (int) $error[0] ] );
		}
		$changed = McpAccess::save( $this->requested() );

		wp_safe_redirect( add_query_arg( self::RESULT, $changed ? 'saved' : 'unchanged', admin_url( 'admin.php?page=' . AdminSettings::MCP_SETUP_SLUG ) ) . '#rtrs-mcp-access' );
		exit;
	}

	/**
	 * Why the request is refused: [ HTTP status, message ], or null.
	 * POST only, this action's nonce, McpAccess::CAPABILITY.
	 *
	 * @return array|null
	 */
	private function refusal() {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			return [ 405, __( 'Send this request with POST.', 'review-schema' ) ];
		}
		if ( ! check_ajax_referer( self::ACTION, '_wpnonce', false ) ) {
			return [ 403, __( 'Your session has expired. Reload the page and try again.', 'review-schema' ) ];
		}
		if ( ! current_user_can( McpAccess::CAPABILITY ) ) {
			return [ 403, __( 'Only administrators can change AI app access.', 'review-schema' ) ];
		}

		return null;
	}

	/**
	 * The requested state: on only for enabled=1.
	 *
	 * @return bool
	 */
	private function requested() {
		return isset( $_POST['enabled'] ) && '1' === wp_unslash( $_POST['enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in refusal(); compared with '1' only.
	}
}
