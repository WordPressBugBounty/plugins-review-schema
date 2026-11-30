<?php
/**
 * MCP Setup: the saved connections of a user, one per app (D25).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use WP_Application_Passwords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remembers which apps a user connected on MCP Setup, without any secret:
 * per app the server key, server URL and login at generate time, the
 * application password's UUID and name, and when it was created (GMT), plus
 * "previous": the earlier passwords of that app (UUID, name, created; newest
 * first, at most PREVIOUS_MAX). The password, a hash of it or an
 * Authorization token are never stored; the prompt and config are rebuilt
 * with McpClientConfig each time. "Last used" comes from WordPress's own
 * application password record. Only the user's own entries are read, and a
 * UUID counts only when its record belongs to the user and was created by
 * MCP Setup (owned_password()). MCP Setup never revokes a password (D25.2):
 * Regenerate keeps the old one working; the user revokes it in the profile.
 */
class McpConnections {

	/** User meta: array keyed by app. */
	const META = '_rtrs_mcp_connections';

	/** Names of the application passwords MCP Setup creates start with this. */
	const NAME_PREFIX = 'SchemaEngine AI – ';

	/** Earlier passwords kept per app (oldest dropped from the list only, never revoked). */
	const PREVIOUS_MAX = 10;

	/**
	 * The user's saved connections, checked (unknown apps and malformed
	 * entries dropped).
	 *
	 * @param int $user_id User ID.
	 * @return array<string,array>
	 */
	public static function all( $user_id ) {
		$raw = get_user_meta( (int) $user_id, self::META, true );
		$out = [];
		foreach ( McpClientConfig::apps() as $app => $label ) {
			$entry = is_array( $raw ) && isset( $raw[ $app ] ) ? self::clean( $app, $raw[ $app ] ) : null;
			if ( $entry ) {
				$out[ $app ] = $entry;
			}
		}

		return $out;
	}

	/**
	 * One app's saved connection with its live state from WordPress's
	 * application password record, or null. A connection whose password is
	 * gone is removed and returned once as state "disconnected" (its earlier
	 * passwords that still exist are kept for the next Generate).
	 * "previous": the earlier passwords that still exist, each with name,
	 * created and last_used (missing ones are dropped from the list).
	 *
	 * @param int    $user_id User ID.
	 * @param string $app     App key.
	 * @return array|null Entry + state ("connected" | "disconnected") + last_used (int|null) + previous.
	 */
	public static function status( $user_id, $app ) {
		$entry = self::all( $user_id )[ $app ] ?? null;
		if ( ! $entry ) {
			return null;
		}
		$previous = self::live_previous( $user_id, $entry['previous'] );
		$record   = self::owned_password( $user_id, $entry['uuid'] );
		if ( ! $record ) {
			self::write( $user_id, $app, $previous ? [ 'previous' => self::strip( $previous ) ] : null );
			return array_merge(
				$entry,
				[
					'state'     => 'disconnected',
					'last_used' => null,
					'previous'  => $previous,
				]
			);
		}
		if ( count( $previous ) !== count( $entry['previous'] ) ) {
			self::write( $user_id, $app, array_merge( $entry, [ 'previous' => self::strip( $previous ) ] ) );
		}

		return array_merge(
			$entry,
			[
				'state'     => 'connected',
				'last_used' => ! empty( $record['last_used'] ) ? (int) $record['last_used'] : null,
				'previous'  => $previous,
			]
		);
	}

	/**
	 * The earlier passwords that still exist (owned_password()), with
	 * last_used from WordPress's record.
	 *
	 * @param int   $user_id  User ID.
	 * @param array $previous Checked "previous" list.
	 * @return array[] { uuid, name, created, last_used (int|null) }
	 */
	private static function live_previous( $user_id, array $previous ) {
		$out = [];
		foreach ( $previous as $item ) {
			$record = self::owned_password( $user_id, $item['uuid'] );
			if ( $record ) {
				$out[] = $item + [ 'last_used' => ! empty( $record['last_used'] ) ? (int) $record['last_used'] : null ];
			}
		}

		return $out;
	}

	/**
	 * Save an app's connection (after a password was created).
	 *
	 * @param int    $user_id  User ID.
	 * @param string $app      App key.
	 * @param string $username Login.
	 * @param string $uuid     Application password UUID.
	 * @param string $name     Application password name.
	 * @return void
	 */
	public static function save( $user_id, $app, $username, $uuid, $name ) {
		$old = self::all( $user_id )[ $app ] ?? null;
		// The password this replaces goes first in "previous" (never revoked, D25.2).
		$previous = $old ? array_merge( [ self::strip( [ $old ] )[0] ], $old['previous'] ) : self::orphan_previous( $user_id, $app );
		$previous = array_values( array_filter( $previous, static fn( $item ) => $item['uuid'] !== $uuid ) );
		self::write(
			$user_id,
			$app,
			[
				'app'        => $app,
				'server_key' => McpClientConfig::server_key(),
				'server_url' => McpClientConfig::server_url(),
				'username'   => $username,
				'uuid'       => $uuid,
				'name'       => $name,
				'created'    => time(),
				'previous'   => $previous,
			]
		);
	}

	/**
	 * The "previous" list kept after a Disconnected connection (no current password), or [].
	 *
	 * @param int    $user_id User ID.
	 * @param string $app     App key.
	 * @return array[]
	 */
	private static function orphan_previous( $user_id, $app ) {
		$raw = get_user_meta( (int) $user_id, self::META, true );

		return is_array( $raw ) && isset( $raw[ $app ]['previous'] ) ? self::clean_previous( $raw[ $app ]['previous'] ) : [];
	}

	/**
	 * Store one app's entry (checked), or remove it (null); other apps unchanged.
	 *
	 * @param int        $user_id User ID.
	 * @param string     $app     App key.
	 * @param array|null $entry   Entry, [ 'previous' => … ] only, or null.
	 * @return void
	 */
	private static function write( $user_id, $app, $entry ) {
		$raw = get_user_meta( (int) $user_id, self::META, true );
		$all = [];
		foreach ( McpClientConfig::apps() as $key => $label ) {
			$kept = is_array( $raw ) && isset( $raw[ $key ] ) ? ( self::clean( $key, $raw[ $key ] ) ?? self::clean_orphan( $raw[ $key ] ) ) : null;
			if ( $kept ) {
				$all[ $key ] = $kept;
			}
		}
		$entry = null === $entry ? null : ( self::clean( $app, $entry ) ?? self::clean_orphan( $entry ) );
		if ( $entry ) {
			$all[ $app ] = $entry;
		} else {
			unset( $all[ $app ] );
		}
		if ( $all ) {
			update_user_meta( (int) $user_id, self::META, $all );
		} else {
			delete_user_meta( (int) $user_id, self::META );
		}
	}

	/**
	 * UUID, name and created only (what "previous" stores).
	 *
	 * @param array[] $items Entries or previous items.
	 * @return array[]
	 */
	private static function strip( array $items ) {
		return array_map(
			static fn( $item ) => [
				'uuid'    => $item['uuid'],
				'name'    => $item['name'],
				'created' => $item['created'],
			],
			$items
		);
	}

	/**
	 * Forget an app's connection.
	 *
	 * @param int    $user_id User ID.
	 * @param string $app     App key.
	 * @return void
	 */
	public static function remove( $user_id, $app ) {
		self::write( $user_id, $app, null );
	}

	/**
	 * The user's application password record for a UUID, only when it
	 * exists for that user and was created by MCP Setup (its name), else null.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    UUID.
	 * @return array|null
	 */
	public static function owned_password( $user_id, $uuid ) {
		if ( ! is_string( $uuid ) || ! wp_is_uuid( $uuid, 4 ) ) {
			return null;
		}
		$record = WP_Application_Passwords::get_user_application_password( (int) $user_id, $uuid );

		return is_array( $record ) && isset( $record['name'] ) && 0 === strpos( (string) $record['name'], self::NAME_PREFIX ) ? $record : null;
	}

	/**
	 * The one-time card for a connection whose password was revoked
	 * elsewhere ("Disconnected: …"; when an earlier password still exists,
	 * that it may still work); '' for a working connection (D25.1: MCP Setup
	 * shows no "Connected" card).
	 *
	 * @param array $status status().
	 * @return string
	 */
	public static function status_text( array $status ) {
		if ( 'disconnected' !== $status['state'] ) {
			return '';
		}
		$label = McpClientConfig::apps()[ $status['app'] ] ?? '';
		/* translators: %s: AI app name. */
		$text = sprintf( __( 'Disconnected: %s. The application password was removed, so this connection no longer works. Generate a new prompt to connect again.', 'review-schema' ), $label );
		if ( ! empty( $status['previous'] ) ) {
			/* translators: %s: AI app name. */
			$text .= ' ' . sprintf( __( 'An older password for %s may still work; see your profile.', 'review-schema' ), $label );
		}

		return $text;
	}

	/**
	 * The "Older passwords" note (D25.2) for the earlier passwords that
	 * still exist: the sentence and one line per password (name, last used).
	 * Plain text; [ '', [] ] when there are none.
	 *
	 * @param string  $app      App key.
	 * @param array[] $previous status()['previous'].
	 * @return array{0:string,1:string[]}
	 */
	public static function older_note( $app, array $previous ) {
		if ( ! $previous ) {
			return [ '', [] ];
		}
		$text = sprintf(
			/* translators: 1: AI app name, 2: how many older passwords. */
			__( 'Older passwords for %1$s: %2$d. They still work. Revoke the ones you don’t use in your profile.', 'review-schema' ),
			McpClientConfig::apps()[ $app ] ?? '',
			count( $previous )
		);
		$lines = [];
		foreach ( $previous as $item ) {
			$lines[] = $item['name'] . ' · ' . ( $item['last_used']
				/* translators: %s: time since the password was last used, e.g. "3 hours". */
				? sprintf( __( 'last used %s ago', 'review-schema' ), human_time_diff( (int) $item['last_used'] ) )
				: __( 'never used', 'review-schema' ) );
		}

		return [ $text, $lines ];
	}

	/**
	 * A checked entry, or null.
	 *
	 * @param string $app   App key.
	 * @param mixed  $entry Raw entry.
	 * @return array|null
	 */
	private static function clean( $app, $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['uuid'], $entry['name'], $entry['created'] ) || ! is_string( $entry['uuid'] ) || ! wp_is_uuid( $entry['uuid'], 4 ) ) {
			return null;
		}

		return [
			'app'        => $app,
			'server_key' => sanitize_key( (string) ( $entry['server_key'] ?? '' ) ),
			'server_url' => esc_url_raw( (string) ( $entry['server_url'] ?? '' ) ),
			'username'   => sanitize_user( (string) ( $entry['username'] ?? '' ) ),
			'uuid'       => $entry['uuid'],
			'name'       => sanitize_text_field( (string) $entry['name'] ),
			'created'    => absint( $entry['created'] ),
			'previous'   => self::clean_previous( $entry['previous'] ?? [] ),
		];
	}

	/**
	 * A kept "previous" list without a current password (after Disconnected), or null.
	 *
	 * @param mixed $entry Raw entry.
	 * @return array|null
	 */
	private static function clean_orphan( $entry ) {
		$previous = is_array( $entry ) ? self::clean_previous( $entry['previous'] ?? [] ) : [];

		return $previous ? [ 'previous' => $previous ] : null;
	}

	/**
	 * A checked "previous" list: v4 UUIDs, name, created; no duplicates; newest first, at most PREVIOUS_MAX.
	 *
	 * @param mixed $list Raw list.
	 * @return array[]
	 */
	private static function clean_previous( $list ) {
		$out  = [];
		$seen = [];
		foreach ( is_array( $list ) ? $list : [] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['uuid'], $item['name'] ) || ! is_string( $item['uuid'] ) || ! wp_is_uuid( $item['uuid'], 4 ) || isset( $seen[ $item['uuid'] ] ) ) {
				continue;
			}
			$seen[ $item['uuid'] ] = true;
			$out[]                 = [
				'uuid'    => $item['uuid'],
				'name'    => sanitize_text_field( (string) $item['name'] ),
				'created' => absint( $item['created'] ?? 0 ),
			];
		}

		return array_slice( $out, 0, self::PREVIOUS_MAX );
	}
}
