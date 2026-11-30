<?php
/**
 * Shortest float form in JSON output (SEC-FLOAT-1).
 *
 * @package Rtrs\Helpers
 */

namespace Rtrs\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PHP encodes floats with the serialize_precision setting. With a legacy
 * value (17, 100, …) the double nearest 4.7 prints as 4.7000000000000002 or
 * 4.70000000000000017763568394002504646778106689453125; rounding does not
 * help, round() still returns that double. -1 (PHP's default) prints the
 * shortest form that reads back as the same double: 4.7. No value changes.
 */
class JsonPrecision {

	/**
	 * Shortest round-trip float form.
	 */
	const SHORTEST = '-1';

	/**
	 * Ability name prefix of every SchemaEngine AI ability.
	 */
	const ABILITY_PREFIX = 'schemaengine/';

	/**
	 * Encode with wp_json_encode() in the shortest float form; the setting is
	 * put back afterwards.
	 *
	 * @param mixed $data  Data to encode.
	 * @param int   $flags json_encode() flags.
	 * @param int   $depth Maximum depth.
	 *
	 * @return string|false
	 */
	public static function encode( $data, $flags = 0, $depth = 512 ) {
		$previous = self::use_shortest();
		try {
			return wp_json_encode( $data, $flags, $depth );
		} finally {
			if ( null !== $previous ) {
				ini_set( 'serialize_precision', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- Puts back the value read above.
			}
		}
	}

	/**
	 * `wp_before_execute_ability`: a SchemaEngine AI ability's result is
	 * encoded later by the MCP Adapter and the REST server (or the STDIO
	 * bridge), outside this plugin, so the shortest form is used for the rest
	 * of that request. Other abilities are left alone.
	 *
	 * @param string $name Ability name.
	 *
	 * @return void
	 */
	public static function before_ability( $name ) {
		if ( is_string( $name ) && 0 === strpos( $name, self::ABILITY_PREFIX ) ) {
			self::use_shortest();
		}
	}

	/**
	 * Switch serialize_precision to -1.
	 *
	 * @return string|null The previous value when it was changed, else null
	 *                     (already -1, or ini_set unavailable).
	 */
	private static function use_shortest() {
		$current = ini_get( 'serialize_precision' );
		if ( false === $current || self::SHORTEST === (string) $current || ! function_exists( 'ini_set' ) ) {
			return null;
		}

		return false === ini_set( 'serialize_precision', self::SHORTEST ) ? null : (string) $current; // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- Output formatting only; -1 is PHP's default.
	}
}
