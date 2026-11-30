<?php
/**
 * MCP Setup "AI app access": MCP on / off (D26, D26.1).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One site setting in an autoloaded option, changed only by administrators
 * on MCP Setup (never by an ability): whether AI apps may use SchemaEngine
 * AI's tools (default on). Off: no SchemaEngine AI ability is registered —
 * Free's and Pro's registration stop, a sweep at the end of
 * wp_abilities_api_init removes any schemaengine/ ability registered anyway
 * (an older Pro), and every permission check refuses (TransportPermission).
 * Hosts override with the RTRS_MCP_DISABLED constant (true = off) and the
 * rtrs_mcp_enabled filter. Every change is logged (who, when, before, after).
 */
class McpAccess {

	/** Option (autoloaded): [ enabled => bool ]. */
	const OPTION = 'rtrs_mcp_access';

	/** Change log option (not autoloaded): the last LOG_MAX changes. */
	const LOG_OPTION = 'rtrs_mcp_access_log';

	/** Log entries kept. */
	const LOG_MAX = 10;

	/** Constant that turns MCP off whatever the option says. */
	const CONSTANT = 'RTRS_MCP_DISABLED';

	/** Capability that changes the setting. */
	const CAPABILITY = 'manage_options';

	/**
	 * The saved setting (on for a missing option or key).
	 *
	 * @return array{enabled:bool}
	 */
	public static function stored() {
		$raw = get_option( self::OPTION, [] );

		return [ 'enabled' => is_array( $raw ) && array_key_exists( 'enabled', $raw ) ? (bool) $raw['enabled'] : true ];
	}

	/**
	 * D26.1 upgrade: the read-only mode is gone, so any key other than
	 * "enabled" (the old "allow_changes") is removed from the stored option.
	 * Runs on init; writes only when there is such a key.
	 *
	 * @return void
	 */
	public static function upgrade() {
		$raw = get_option( self::OPTION, null );
		if ( is_array( $raw ) && [ 'enabled' ] !== array_keys( $raw ) && [] !== $raw ) {
			update_option( self::OPTION, self::stored(), true );
		}
	}

	/**
	 * Whether RTRS_MCP_DISABLED turns MCP off.
	 *
	 * @return bool
	 */
	public static function forced_off() {
		return defined( self::CONSTANT ) && (bool) constant( self::CONSTANT );
	}

	/**
	 * Whether AI apps may use SchemaEngine AI's tools: the one check Free and Pro call.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::effective( self::stored()['enabled'] );
	}

	/**
	 * What the site's configuration makes of a saved value: off with
	 * RTRS_MCP_DISABLED, else the rtrs_mcp_enabled filter's answer.
	 *
	 * @param bool $saved Saved value.
	 * @return bool
	 */
	private static function effective( $saved ) {
		if ( self::forced_off() ) {
			return false;
		}

		/**
		 * Filter whether AI apps may use SchemaEngine AI's tools (MCP).
		 * Return a bool; anything else counts as off.
		 *
		 * @param bool $enabled The MCP Setup setting.
		 */
		return true === apply_filters( 'rtrs_mcp_enabled', (bool) $saved );
	}

	/**
	 * Remove every schemaengine/ ability while MCP is off. Runs last on
	 * wp_abilities_api_init, so an ability registered without the check
	 * (an older Pro) is gone before any route lists it.
	 *
	 * @return void
	 */
	public static function sweep() {
		if ( self::enabled() || ! function_exists( 'wp_get_abilities' ) || ! function_exists( 'wp_unregister_ability' ) ) {
			return;
		}
		foreach ( wp_get_abilities() as $ability ) {
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) ) {
				continue;
			}
			$name = (string) $ability->get_name();
			if ( 0 === strpos( $name, AbilitiesInit::CATEGORY . '/' ) || ( method_exists( $ability, 'get_category' ) && AbilitiesInit::CATEGORY === $ability->get_category() ) ) {
				wp_unregister_ability( $name );
			}
		}
	}

	/**
	 * Who decides: 'off' / 'on' when the site's configuration (the constant,
	 * or a filter that gives the same answer whatever is saved) fixes the
	 * state, so the button would change nothing; '' when the setting applies.
	 *
	 * @return string
	 */
	public static function override() {
		$on  = self::effective( true );
		$off = self::effective( false );
		if ( $on === $off ) {
			return $on ? 'on' : 'off';
		}

		// The saved value still changes the state (even through a filter that turns it around): the button applies.
		return '';
	}

	/**
	 * The AI app access card's texts for a state (MCP Setup and the save response).
	 *
	 * @param bool $on MCP on.
	 * @return array{state:string,text:string,button:string,busy:string,confirm:string}
	 */
	public static function texts( $on ) {
		return $on
			? [
				'state'   => __( 'MCP access is on.', 'review-schema' ),
				'text'    => __( 'AI apps you connect can use SchemaEngine AI’s tools on this site.', 'review-schema' ),
				'button'  => __( 'Turn off MCP access', 'review-schema' ),
				'busy'    => __( 'Turning off…', 'review-schema' ),
				'confirm' => __( 'AI apps connected to this site will stop seeing SchemaEngine AI’s tools. Turn off MCP access?', 'review-schema' ),
			]
			: [
				'state'   => __( 'MCP access is off.', 'review-schema' ),
				'text'    => self::off_text(),
				'button'  => __( 'Turn on MCP access', 'review-schema' ),
				'busy'    => __( 'Turning on…', 'review-schema' ),
				'confirm' => '',
			];
	}

	/**
	 * Why MCP is off, for MCP Setup (the card and the disabled Generate prompt).
	 *
	 * @return string
	 */
	public static function off_text() {
		return __( 'AI apps can’t see or use SchemaEngine AI’s tools. Your saved setups stay; turn it on again to use them.', 'review-schema' );
	}

	/**
	 * The card's line when the site's configuration decides.
	 *
	 * @param string $override override(): 'off' or 'on'.
	 * @return string
	 */
	public static function config_text( $override ) {
		return 'on' === $override
			? __( 'MCP access is turned on by your site’s configuration.', 'review-schema' )
			: __( 'MCP access is turned off by your site’s configuration.', 'review-schema' );
	}

	/**
	 * "Last changed by … on …." from the log, or ''.
	 *
	 * @return string
	 */
	public static function last_change_text() {
		$last = self::last_change();
		if ( ! $last || empty( $last['time'] ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: user name, 2: date and time. */
			__( 'Last changed by %1$s on %2$s.', 'review-schema' ),
			'' !== (string) ( $last['user_name'] ?? '' ) ? (string) $last['user_name'] : __( 'an unknown user', 'review-schema' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $last['time'] ) )
		);
	}

	/**
	 * Save the setting (the caller checks the nonce and CAPABILITY) and log
	 * the change. While the site's configuration decides, nothing changes.
	 *
	 * @param bool $enabled Let AI apps use SchemaEngine AI.
	 * @return bool Whether anything changed.
	 */
	public static function save( $enabled ) {
		$before = self::stored();
		$after  = [ 'enabled' => '' === self::override() ? (bool) $enabled : $before['enabled'] ];
		if ( $after === $before && [ 'enabled' ] === array_keys( (array) get_option( self::OPTION, [] ) ) ) {
			return false;
		}
		update_option( self::OPTION, $after, true );
		if ( $after !== $before ) {
			self::record( $before, $after );
		}

		return $after !== $before;
	}

	/**
	 * All log entries, oldest first.
	 *
	 * @return array[]
	 */
	public static function entries() {
		$log = get_option( self::LOG_OPTION, [] );

		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : [];
	}

	/**
	 * The newest log entry, or null.
	 *
	 * @return array|null
	 */
	public static function last_change() {
		$log = self::entries();

		return $log ? end( $log ) : null;
	}

	/**
	 * Add a log entry: who, when (GMT), before, after.
	 *
	 * @param array $before Setting before.
	 * @param array $after  Setting after.
	 * @return void
	 */
	private static function record( array $before, array $after ) {
		$user  = wp_get_current_user();
		$log   = self::entries();
		$log[] = [
			'user_id'   => (int) $user->ID,
			'user_name' => $user->ID ? wp_strip_all_tags( (string) $user->display_name ) : '',
			'time'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'before'    => $before,
			'after'     => $after,
		];
		if ( false === get_option( self::LOG_OPTION, false ) ) {
			add_option( self::LOG_OPTION, array_slice( $log, -self::LOG_MAX ), '', false );
		} else {
			update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_MAX ), false );
		}
	}
}
