<?php
/**
 * Change log of the site schema settings (task 17.6e).
 *
 * Every save of the site schema groups (Site Info, social profiles,
 * corporate contacts, Pro's sub organization) is logged with its real
 * changes, from the settings page (source "settings") and from Pro's
 * update-site-schema MCP tool (source "mcp"). The log keeps the last 10
 * entries in its own option (not autoloaded). Pro's tool saves through
 * store() so it fires the settings page's hooks and is logged the same way.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\Abilities\GetSiteSchemaAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SiteSchemaChangeLog
 */
class SiteSchemaChangeLog {

	/**
	 * Option holding the log (not autoloaded).
	 */
	const OPTION = 'rtrs_site_schema_changes';

	/**
	 * Entries kept.
	 */
	const MAX = 10;

	/**
	 * Entries get-site-schema returns.
	 */
	const RECENT = 10;

	/**
	 * Sources.
	 */
	const SOURCES = [ 'mcp', 'settings' ];

	/**
	 * Field keys that would hold a secret. None of the logged groups has one;
	 * a matching key is never logged (checked by the tests).
	 */
	const SECRET_PATTERN = '/secret|password|passwd|api_?key|licen[cs]e|token|private/i';

	/**
	 * Logged option groups (the writable site schema groups).
	 *
	 * @return string[]
	 */
	public static function groups() {
		return array_keys( SiteSchemaSettings::REPORTED );
	}

	/**
	 * Real changes between two stored values of a group, by path as
	 * get-site-schema returns them: `key`, `key[i]` (a row added or removed)
	 * and `key[i].sub` (a field of a row kept). Only defined fields; empty,
	 * missing and equal-as-text values are the same.
	 *
	 * @param string $option Option name.
	 * @param mixed  $before Stored value before.
	 * @param mixed  $after  Stored value after.
	 * @return array[] { path, label, before, after }
	 */
	public static function diff( $option, $before, $after ) {
		if ( ! in_array( $option, self::groups(), true ) ) {
			return [];
		}
		$before = is_array( $before ) ? $before : [];
		$after  = is_array( $after ) ? $after : [];
		$out    = [];
		foreach ( GetSiteSchemaAbility::option_fields( $option ) as $key => $def ) {
			if ( ! is_array( $def ) || 1 === preg_match( self::SECRET_PATTERN, (string) $key ) ) {
				continue;
			}
			$label = SiteSchemaSettings::label( $def, $key );
			$type  = (string) ( $def['type'] ?? '' );
			$old   = $before[ $key ] ?? null;
			$new   = $after[ $key ] ?? null;
			if ( in_array( $type, [ 'group', 'opening_hours' ], true ) && ( is_array( $old ) || is_array( $new ) ) ) {
				$out = array_merge( $out, self::rows( $option, $key, $label, $def, $old, $new ) );
				continue;
			}
			if ( ! self::same( $old, $new ) ) {
				$out[] = self::change( "$option.$key", $label, $old, $new );
			}
		}

		return $out;
	}

	/**
	 * Changes of a list of rows: a row added or removed as a whole, a kept
	 * row field by field.
	 *
	 * @param string $option Option name.
	 * @param string $key    Field key.
	 * @param string $label  Field label.
	 * @param array  $def    Field definition.
	 * @param mixed  $old    Rows before.
	 * @param mixed  $new    Rows after.
	 * @return array[]
	 */
	private static function rows( $option, $key, $label, array $def, $old, $new ) {
		$old  = is_array( $old ) ? array_values( $old ) : [];
		$new  = is_array( $new ) ? array_values( $new ) : [];
		$subs = 'group' === ( $def['type'] ?? '' ) ? (array) ( $def['fields'] ?? [] ) : [
			'day'    => [ 'title' => __( 'Day', 'review-schema' ) ],
			'opens'  => [ 'title' => __( 'Opens', 'review-schema' ) ],
			'closes' => [ 'title' => __( 'Closes', 'review-schema' ) ],
		];
		$out  = [];
		$max  = max( count( $old ), count( $new ) );
		for ( $i = 0; $i < $max; $i++ ) {
			$a = $old[ $i ] ?? null;
			$b = $new[ $i ] ?? null;
			if ( ! is_array( $a ) || ! is_array( $b ) ) {
				if ( ! self::same( $a, $b ) ) {
					$out[] = self::change( "$option.{$key}[$i]", $label . ' ' . ( $i + 1 ), $a, $b );
				}
				continue;
			}
			foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $sub ) {
				$sub_def = isset( $subs[ $sub ] ) && is_array( $subs[ $sub ] ) ? $subs[ $sub ] : null;
				if ( null === $sub_def || 1 === preg_match( self::SECRET_PATTERN, (string) $sub ) ) {
					continue;
				}
				if ( ! self::same( $a[ $sub ] ?? null, $b[ $sub ] ?? null ) ) {
					$out[] = self::change( "$option.{$key}[$i].$sub", $label . ' ' . ( $i + 1 ) . ' › ' . SiteSchemaSettings::label( $sub_def, $sub ), $a[ $sub ] ?? null, $b[ $sub ] ?? null );
				}
			}
		}

		return $out;
	}

	/**
	 * One change.
	 *
	 * @param string $path   Path.
	 * @param string $label  Label.
	 * @param mixed  $before Before.
	 * @param mixed  $after  After.
	 * @return array
	 */
	private static function change( $path, $label, $before, $after ) {
		return [
			'path'   => $path,
			'label'  => $label,
			'before' => self::blank( $before ) ? null : $before,
			'after'  => self::blank( $after ) ? null : $after,
		];
	}

	/**
	 * Whether two stored values are the same (empty = missing, scalars as
	 * text, rows without their empty fields).
	 *
	 * @param mixed $a Value.
	 * @param mixed $b Value.
	 * @return bool
	 */
	public static function same( $a, $b ) {
		return self::normalize( $a ) === self::normalize( $b );
	}

	/**
	 * A value for comparing.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function normalize( $value ) {
		if ( self::blank( $value ) ) {
			return null;
		}
		if ( is_array( $value ) ) {
			$out = [];
			foreach ( $value as $k => $v ) {
				if ( ! self::blank( $v ) ) {
					$out[ $k ] = self::normalize( $v );
				}
			}
			if ( array_values( $value ) !== $value ) {
				ksort( $out );
			} else {
				$out = array_values( $out );
			}
			return $out;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}

		return is_scalar( $value ) ? (string) $value : $value;
	}

	/**
	 * Empty value (null, '', false, or an array of empty values).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function blank( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! self::blank( $item ) ) {
					return false;
				}
			}
			return true;
		}

		return null === $value || '' === $value || false === $value;
	}

	/**
	 * Save site schema groups as the settings page does (the
	 * `rtrs_admin_settings_before_ddd_{option}` hook, update_option() with its
	 * WordPress option hooks, `rtrs_admin_settings_saved`) and log the real
	 * changes. The settings object passed to the hooks is null. Values must
	 * already be cleaned by the settings page's sanitizers; administrators
	 * only (nothing is saved otherwise).
	 *
	 * @param array  $values    Option => sanitized value (logged groups only).
	 * @param array  $submitted Option => value before the sanitizer.
	 * @param string $source    "mcp" or "settings".
	 * @param string $undo_of   Id of the change this save undoes, or ''.
	 * @return array{id: string, changes: array[]} id '' when nothing changed.
	 */
	public static function store( array $values, array $submitted, $source, $undo_of = '' ) {
		$changes = [];
		if ( ! current_user_can( 'manage_options' ) ) {
			$values = [];
		}
		foreach ( $values as $option => $value ) {
			if ( ! in_array( $option, self::groups(), true ) ) {
				continue;
			}
			$old = get_option( $option, [] );
			do_action( 'rtrs_admin_settings_before_ddd_' . $option, $value, $submitted[ $option ] ?? $value, null );
			update_option( $option, $value );
			do_action( 'rtrs_admin_settings_saved', str_replace( 'rtrs_', '', $option ), null );
			$changes = array_merge( $changes, self::diff( $option, $old, get_option( $option, [] ) ) );
		}

		return [
			'id'      => self::record( $source, $changes, $undo_of ),
			'changes' => $changes,
		];
	}

	/**
	 * Add a log entry (nothing when there are no changes).
	 *
	 * @param string  $source  "mcp" or "settings".
	 * @param array[] $changes Changes from diff().
	 * @param string  $undo_of Id of the undone change, or ''.
	 * @return string Entry id, or ''.
	 */
	public static function record( $source, array $changes, $undo_of = '' ) {
		$changes = array_values(
			array_filter(
				$changes,
				static function ( $c ) {
					return is_array( $c ) && isset( $c['path'] ) && 1 !== preg_match( self::SECRET_PATTERN, (string) $c['path'] );
				}
			)
		);
		if ( ! $changes || ! in_array( $source, self::SOURCES, true ) ) {
			return '';
		}
		$user  = wp_get_current_user();
		$entry = [
			'id'        => 'c_' . bin2hex( random_bytes( 6 ) ),
			'user_id'   => (int) $user->ID,
			'user_name' => $user->ID ? (string) $user->display_name : '',
			'time'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'source'    => $source,
			'changes'   => $changes,
		];
		if ( '' !== (string) $undo_of ) {
			$entry['undo_of'] = (string) $undo_of;
		}
		$log   = self::entries();
		$log[] = $entry;
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, array_slice( $log, -self::MAX ), '', false );
		} else {
			update_option( self::OPTION, array_slice( $log, -self::MAX ), false );
		}

		return $entry['id'];
	}

	/**
	 * All entries, oldest first.
	 *
	 * @return array[]
	 */
	public static function entries() {
		$log = get_option( self::OPTION, [] );

		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : [];
	}

	/**
	 * Latest entries, newest first.
	 *
	 * @param int $count Entries.
	 * @return array[]
	 */
	public static function recent( $count = self::RECENT ) {
		return array_slice( array_reverse( self::entries() ), 0, max( 0, (int) $count ) );
	}

	/**
	 * An entry by id, or null (unknown or no longer kept).
	 *
	 * @param string $id Entry id.
	 * @return array|null
	 */
	public static function find( $id ) {
		foreach ( self::entries() as $entry ) {
			if ( is_string( $id ) && isset( $entry['id'] ) && hash_equals( (string) $entry['id'], $id ) ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * The newest entry after $id that changed $path (or its row, or a field
	 * of it), or null. Trimming drops only the oldest entries, so every entry
	 * after a kept one is kept too.
	 *
	 * @param string $id   Entry id.
	 * @param string $path Path.
	 * @return array|null
	 */
	public static function changed_after( $id, $path ) {
		$found = null;
		$after = false;
		foreach ( self::entries() as $entry ) {
			if ( $after ) {
				foreach ( (array) ( $entry['changes'] ?? [] ) as $c ) {
					if ( is_array( $c ) && self::related( (string) ( $c['path'] ?? '' ), (string) $path ) ) {
						$found = $entry;
					}
				}
			}
			if ( ( $entry['id'] ?? '' ) === $id ) {
				$after = true;
			}
		}

		return $found;
	}

	/**
	 * Whether two paths are the same field, or one is a row of the other's
	 * list or a field of the other's row.
	 *
	 * @param string $a Path.
	 * @param string $b Path.
	 * @return bool
	 */
	private static function related( $a, $b ) {
		if ( '' === $a || '' === $b ) {
			return false;
		}
		foreach ( [ [ $a, $b ], [ $b, $a ] ] as [ $short, $long ] ) {
			if ( $short === $long || 0 === strpos( $long, $short . '[' ) || 0 === strpos( $long, $short . '.' ) ) {
				return true;
			}
		}

		return false;
	}
}
