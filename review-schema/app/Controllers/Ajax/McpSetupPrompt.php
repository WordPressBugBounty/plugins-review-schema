<?php
/**
 * MCP Setup "Generate prompt": a setup prompt with a new application password (D23, D24).
 *
 * Endpoint: wp_ajax_rtrs_mcp_setup_prompt (POST: nonce, app, consent, replace).
 *
 * @package Rtrs\Controllers\Ajax
 */

namespace Rtrs\Controllers\Ajax;

use Rtrs\Abilities\McpAccess;
use Rtrs\Abilities\McpClientConfig;
use Rtrs\Abilities\McpConnections;
use WP_Application_Passwords;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates an application password for the CURRENT user (never another
 * user) and returns the setup prompt for one app, once. The plain password
 * exists only in this one response: it is never stored (no option,
 * transient or meta), logged or put in an error message. Needs the request
 * nonce, edit_posts (what the tools need), the consent flag, application
 * passwords available for this user and site, the MCP Adapter and
 * WordPress the tools need (requirements(), also the MCP Setup checklist),
 * and at most 5 per user per hour; refused while MCP Setup's AI app access
 * is off (D26). The connection is remembered without the
 * password (McpConnections, D25): Generate on an app that is already
 * connected needs replace=1 (Regenerate). Regenerate never revokes (D25.2):
 * the old password keeps working and is listed as an older password until
 * the user revokes it in the profile. There is no Disconnect (D25.1): MCP
 * Setup shows a password revoked in the profile as disconnected.
 */
class McpSetupPrompt {

	/** AJAX action and nonce action. */
	const ACTION = 'rtrs_mcp_setup_prompt';

	/** Capability: the same as using the tools. */
	const CAPABILITY = 'edit_posts';

	/** At most this many prompts per user per WINDOW seconds. */
	const LIMIT = 5;

	/** Rate-limit window in seconds. */
	const WINDOW = HOUR_IN_SECONDS;

	/** User meta (one row per prompt): "<timestamp>-<random>", creation times only, never the password. */
	const META = '_rtrs_mcp_setup_prompts';

	/** User meta: a short lock so two Generate / Regenerate requests of one user never run at the same time. */
	const LOCK = '_rtrs_mcp_setup_lock';

	/**
	 * Register the endpoint (logged-in users only).
	 */
	public function __construct() {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'generate' ] );
	}

	/**
	 * Create the application password and send the prompt.
	 *
	 * @return void
	 */
	public function generate() {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		}

		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			self::fail( 'method', __( 'Send this request with POST.', 'review-schema' ), 405 );
		}
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			self::fail( 'nonce', __( 'Your session has expired. Reload the page and try again.', 'review-schema' ), 403 );
		}
		$user = wp_get_current_user();
		// Also core's own check for creating an application password for this user (as its REST route does).
		if ( ! $user->exists() || ! current_user_can( self::CAPABILITY ) || ! current_user_can( 'create_app_password', $user->ID ) ) {
			self::fail( 'capability', __( 'Your account can’t use the SchemaEngine AI tools, so no prompt was created.', 'review-schema' ), 403 );
		}
		$app = isset( $_POST['app'] ) ? sanitize_key( wp_unslash( $_POST['app'] ) ) : '';
		if ( ! isset( McpClientConfig::apps()[ $app ] ) ) {
			self::fail( 'app', __( 'Choose an app first.', 'review-schema' ), 400 );
		}
		if ( ! isset( $_POST['consent'] ) || '1' !== wp_unslash( $_POST['consent'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with '1' only.
			self::fail( 'consent', __( 'Tick the box to confirm that an application password will be created.', 'review-schema' ), 400 );
		}
		// D23.1: the setup signs in with "Basic " + base64(login:password); a login with ":" or control characters can't.
		if ( null === McpClientConfig::auth_header( $user->user_login, 'x' ) ) {
			self::fail( 'login', __( 'Your login name can’t be used in an Authorization header (it contains a colon or a control character). Use the manual configuration with another account.', 'review-schema' ), 400 );
		}
		// D26: no password while AI app access is off (Generate / Regenerate are disabled on MCP Setup too).
		if ( ! McpAccess::enabled() ) {
			self::fail( 'mcp_off', McpAccess::off_text(), 403 );
		}
		$unavailable = self::unavailable( $user );
		if ( $unavailable ) {
			self::fail( $unavailable['code'], $unavailable['message'], 403 );
		}
		// The connection can't work without the MCP Adapter and WordPress 6.9: no password for nothing.
		foreach ( self::requirements( $user ) as $item ) {
			if ( ! $item['ok'] ) {
				self::fail( 'requirements', $item['message'], 403 );
			}
		}
		$replace = isset( $_POST['replace'] ) && '1' === wp_unslash( $_POST['replace'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with '1' only.
		// Lock first, then read the saved connection: every decision below comes from this read (D25).
		$lock     = self::lock( $user->ID );
		$existing = McpConnections::status( $user->ID, $app );
		$existing = $existing && 'connected' === $existing['state'] ? $existing : null;
		// An app with a saved setup (a prompt was generated) is regenerated only when asked (never a silent second password).
		if ( $existing && ! $replace ) {
			self::unlock( $user->ID, $lock );
			/* translators: %s: AI app name. */
			self::fail( 'connected', sprintf( __( 'A prompt was already generated for %s. Regenerate the prompt to replace its application password.', 'review-schema' ), McpClientConfig::apps()[ $app ] ), 409 );
		}

		// Reserve the slot before creating (one meta row per prompt, counted after the write), so parallel requests can't pass the limit.
		$slot = time() . '-' . wp_generate_password( 8, false );
		add_user_meta( $user->ID, self::META, $slot );
		wp_cache_delete( $user->ID, 'user_meta' ); // Count the rows in the database, not a cached copy.
		if ( count( self::recent( $user->ID ) ) > self::LIMIT ) {
			delete_user_meta( $user->ID, self::META, $slot );
			self::unlock( $user->ID, $lock );
			self::fail( 'rate_limit', __( 'You have created 5 setup prompts in the last hour. Try again later, or use the manual configuration.', 'review-schema' ), 429 );
		}

		$created = WP_Application_Passwords::create_new_application_password( $user->ID, [ 'name' => self::password_name( $app, $user->ID ) ] );
		if ( is_wp_error( $created ) || ! is_array( $created ) || ! isset( $created[0], $created[1]['name'], $created[1]['uuid'] ) ) {
			delete_user_meta( $user->ID, self::META, $slot );
			self::unlock( $user->ID, $lock );
			self::fail( 'create', __( 'WordPress could not create the application password. Try again, or use the manual configuration.', 'review-schema' ), 500 );
		}
		// Save the new connection; the old password goes to "previous" and keeps working (D25.2: never revoked here).
		McpConnections::save( $user->ID, $app, $user->user_login, (string) $created[1]['uuid'], (string) $created[1]['name'] );
		$status = McpConnections::status( $user->ID, $app );
		self::unlock( $user->ID, $lock );
		[ $older, $older_lines ] = McpConnections::older_note( $app, $status ? $status['previous'] : [] );

		wp_send_json_success(
			[
				'prompt'      => McpClientConfig::prompt( $app, $user->user_login, (string) $created[0] ),
				// The saved setup (placeholder): what the page shows once the full prompt is gone.
				'saved'       => McpClientConfig::prompt( $app, $user->user_login ),
				'name'        => (string) $created[1]['name'],
				'replaced'    => (bool) $existing,
				// "Older passwords for {App}: n. They still work. …" with name · last used per password ('' / [] when none).
				'older'       => $older,
				'older_lines' => $older_lines,
			]
		);
	}

	/**
	 * Take the user's lock, or refuse. Each request adds its own token row
	 * ("<timestamp>:<random>") and holds the lock only when, read back from
	 * the database, its row is the only live one (two requests at the same
	 * moment see each other's row and back off; never both proceed). Rows
	 * older than a minute are stale and removed.
	 *
	 * @param int $user_id User ID.
	 * @return string The token (for unlock()).
	 */
	private static function lock( $user_id ) {
		$token = time() . ':' . wp_generate_password( 12, false );
		add_user_meta( $user_id, self::LOCK, $token );
		wp_cache_delete( $user_id, 'user_meta' );
		$live = [];
		foreach ( (array) get_user_meta( $user_id, self::LOCK ) as $row ) {
			if ( ! is_string( $row ) || (int) $row < time() - MINUTE_IN_SECONDS ) {
				delete_user_meta( $user_id, self::LOCK, $row );
				continue;
			}
			$live[] = $row;
		}
		// Held only when ours is the only live token; otherwise back off (the user tries again).
		if ( [ $token ] === $live ) {
			return $token;
		}
		delete_user_meta( $user_id, self::LOCK, $token );
		self::fail( 'busy', __( 'Another request for your connections is still running. Try again in a moment.', 'review-schema' ), 409 );

		return '';
	}

	/**
	 * Release the user's lock: only this request's own token.
	 *
	 * @param int    $user_id User ID.
	 * @param string $token   Token from lock().
	 * @return void
	 */
	private static function unlock( $user_id, $token ) {
		delete_user_meta( $user_id, self::LOCK, $token );
	}

	/**
	 * Why application passwords can't be created for this user, as
	 * WordPress decides it, or null. On an HTTP site outside a local
	 * environment WordPress turns them off (unless a plugin turns them on
	 * with the wp_is_application_passwords_available filter).
	 *
	 * @param WP_User $user User.
	 * @return array{code:string,message:string,https:bool}|null
	 */
	public static function unavailable( WP_User $user ) {
		if ( ! wp_is_application_passwords_available() && ! wp_is_application_passwords_supported() ) {
			return [
				'code'    => 'https',
				'message' => __( 'Application passwords need HTTPS, which this site doesn’t use, so WordPress turns them off and no setup prompt can be created. Use an HTTPS address for the site. If this is a development site, set its environment type to “local”.', 'review-schema' ),
				'https'   => true,
			];
		}
		if ( ! wp_is_application_passwords_available() ) {
			return [
				'code'    => 'unavailable',
				'message' => __( 'Application passwords are turned off on this site, so no setup prompt can be created.', 'review-schema' ),
				'https'   => false,
			];
		}
		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return [
				'code'    => 'unavailable_user',
				'message' => __( 'Application passwords are turned off for your account, so no setup prompt can be created.', 'review-schema' ),
				'https'   => false,
			];
		}

		return null;
	}

	/**
	 * The MCP Setup checklist (D24): what the connection needs, each with
	 * whether it is met, a plain message and a fix link (fix_url may be '').
	 * Order: MCP Adapter, WordPress, application passwords, the account.
	 *
	 * @param WP_User $user User.
	 * @return array<int,array{key:string,ok:bool,label:string,message:string,fix_url:string,fix_label:string}>
	 */
	public static function requirements( WP_User $user ) {
		$items = [];

		$state = \Rtrs\Controllers\Admin\McpAdapterNotice::get_state();
		$ok    = \Rtrs\Abilities\McpServer::is_adapter_compatible();
		/* translators: %s: minimum MCP Adapter version, e.g. 0.7.1. */
		$label = sprintf( __( 'The MCP Adapter plugin is installed and active (version %s or later)', 'review-schema' ), \Rtrs\Abilities\McpServer::MIN_ADAPTER_VERSION );
		if ( \Rtrs\Controllers\Admin\McpAdapterNotice::STATE_NOT_INSTALLED === $state ) {
			$fix = [ __( 'The MCP Adapter plugin is not installed.', 'review-schema' ), current_user_can( 'install_plugins' ) ? admin_url( 'plugin-install.php?s=mcp-adapter&tab=search&type=term' ) : '', __( 'Install the MCP Adapter', 'review-schema' ) ];
		} elseif ( \Rtrs\Controllers\Admin\McpAdapterNotice::STATE_INACTIVE === $state ) {
			$fix = [ __( 'The MCP Adapter plugin is installed but not active.', 'review-schema' ), current_user_can( 'activate_plugins' ) ? admin_url( 'plugins.php?plugin_status=inactive' ) : '', __( 'Activate it on the Plugins page', 'review-schema' ) ];
		} else {
			/* translators: %s: minimum MCP Adapter version, e.g. 0.7.1. */
			$fix = [ sprintf( __( 'The MCP Adapter plugin is older than %s.', 'review-schema' ), \Rtrs\Abilities\McpServer::MIN_ADAPTER_VERSION ), current_user_can( 'update_plugins' ) ? admin_url( 'plugins.php' ) : '', __( 'Update it on the Plugins page', 'review-schema' ) ];
		}
		$items[] = self::item( 'adapter', $ok, $label, $fix );

		$ok      = version_compare( (string) get_bloginfo( 'version' ), '6.9', '>=' ) && function_exists( 'wp_register_ability' );
		$items[] = self::item( 'wordpress', $ok, __( 'WordPress 6.9 or later', 'review-schema' ), [ __( 'This site runs an older WordPress: the AI tools need WordPress 6.9 or later.', 'review-schema' ), current_user_can( 'update_core' ) ? admin_url( 'update-core.php' ) : '', __( 'Update WordPress', 'review-schema' ) ] );

		$why     = self::unavailable( $user );
		$items[] = self::item(
			'app_passwords',
			null === $why,
			__( 'Application passwords are available (HTTPS, or a local or development site)', 'review-schema' ),
			[
				$why ? $why['message'] : '',
				$why && $why['https'] ? __( 'https://developer.wordpress.org/apis/wp-config-php/#wp-environment-type', 'review-schema' ) : admin_url( 'profile.php#application-passwords-section' ),
				$why && $why['https'] ? __( 'How to set the environment type', 'review-schema' ) : __( 'Open your profile', 'review-schema' ),
			]
		);

		$ok      = user_can( $user, self::CAPABILITY ) && user_can( $user, 'create_app_password', $user->ID );
		$items[] = self::item( 'capability', $ok, __( 'Your account can use the AI tools (it can edit posts)', 'review-schema' ), [ __( 'Your account can’t edit posts, so the AI tools would refuse it. Ask a site administrator.', 'review-schema' ), '', '' ] );

		return $items;
	}

	/**
	 * One checklist item.
	 *
	 * @param string $key   Key.
	 * @param bool   $ok    Met.
	 * @param string $label What is needed.
	 * @param array  $fix   [ message when missing, fix URL or '', fix link text ].
	 * @return array
	 */
	private static function item( $key, $ok, $label, array $fix ) {
		return [
			'key'       => $key,
			'ok'        => (bool) $ok,
			'label'     => $label,
			'message'   => $ok ? '' : (string) $fix[0],
			'fix_url'   => $ok ? '' : (string) $fix[1],
			'fix_label' => $ok ? '' : (string) $fix[2],
		];
	}

	/**
	 * The application password's name (D25.2): "SchemaEngine AI – {App} –
	 * {Y-m-d H:i}" in the site's time zone, e.g. "SchemaEngine AI – Codex –
	 * 2026-11-22 15:04"; " (2)", " (3)"… when the user already has that name.
	 *
	 * @param string $app     App key.
	 * @param int    $user_id User ID (0: no duplicate check).
	 * @return string
	 */
	public static function password_name( $app, $user_id = 0 ) {
		$base  = McpConnections::NAME_PREFIX . ( McpClientConfig::apps()[ $app ] ?? 'Other' ) . ' – ' . wp_date( 'Y-m-d H:i' );
		$taken = $user_id ? array_column( (array) WP_Application_Passwords::get_user_application_passwords( (int) $user_id ), 'name' ) : [];
		$name  = $base;
		for ( $n = 2; in_array( $name, $taken, true ); ++$n ) {
			$name = $base . ' (' . $n . ')';
		}

		return $name;
	}

	/**
	 * The prompts within the window; older rows are deleted.
	 *
	 * @param int $user_id User ID.
	 * @return string[]
	 */
	private static function recent( $user_id ) {
		$since  = time() - self::WINDOW;
		$recent = [];
		foreach ( (array) get_user_meta( $user_id, self::META ) as $row ) {
			if ( is_string( $row ) && (int) $row > $since ) {
				$recent[] = $row;
			} else {
				delete_user_meta( $user_id, self::META, $row );
			}
		}

		return $recent;
	}

	/**
	 * Send an error: a code and a message, never the password.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return void
	 */
	private static function fail( $code, $message, $status ) {
		wp_send_json_error(
			[
				'code'    => $code,
				'message' => $message,
			],
			$status
		);
	}
}
