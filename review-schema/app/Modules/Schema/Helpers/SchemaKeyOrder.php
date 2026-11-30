<?php
/**
 * Key order of printed schema nodes (D15).
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * In every schema node the plugin prints or returns, "@id" comes directly
 * after "@type" (Developer 2026-11-17, D15): "@context" first (top level),
 * then "@type", "@id", then every other key in its current order. Applied to
 * nested nodes too (Person, Offer, ImageObject, Question, Answer…). Lists keep
 * their order; a plain value list (strings, numbers) is never touched.
 * Output only: stored schema is never rewritten for this.
 */
class SchemaKeyOrder {

	/**
	 * Keys that lead a node, in this order.
	 */
	const LEAD = [ '@context', '@type', '@id' ];

	/**
	 * Reorder every node in a decoded JSON-LD value, recursively.
	 *
	 * @param mixed $value Decoded JSON-LD (a node, a graph, a list of nodes).
	 * @return mixed
	 */
	public static function apply( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::apply( $item );
			}
		}
		if ( self::is_list( $value ) ) {
			return $value;
		}
		$lead = [];
		foreach ( self::LEAD as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				$lead[ $key ] = $value[ $key ];
			}
		}

		return [] === $lead ? $value : $lead + $value;
	}

	/**
	 * Whether an array is a list (0..n-1 keys).
	 *
	 * @param array $value Array.
	 * @return bool
	 */
	private static function is_list( array $value ) {
		$i = 0;
		foreach ( $value as $key => $unused ) {
			if ( $key !== $i ) {
				return false;
			}
			++$i;
		}

		return true;
	}
}
