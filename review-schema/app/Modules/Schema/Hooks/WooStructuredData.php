<?php
/**
 * WooCommerce structured data: no second copy of a node SchemaEngine AI prints.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\Modules\Schema\Helpers\PrintedSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes WooCommerce's own JSON-LD for the node types SchemaEngine AI already
 * printed on the page (Developer 2026-11-17, task 20.1).
 *
 * Our JSON-LD prints in wp_head (SchemaFrontend for manual / automatic schema,
 * SchemaRenderer for saved AI schema); both record the top-level node types
 * they print here. WooCommerce prints its structured data later, in wp_footer,
 * for the types `woocommerce_structured_data_type_for_page` returns, so the
 * types we printed are taken out of that list:
 *
 * - Product → WooCommerce's product and review data (ours carries the offers,
 *   aggregateRating and reviews, with the privacy-safe reviewer names);
 * - BreadcrumbList → its breadcrumb list;
 * - WebSite → its website node (shop page used as the front page).
 *
 * Nothing we did not print is removed: when our Product does not print (product
 * schema off, a password-protected product, the Schema module off),
 * WooCommerce's output stays as it is. "Disable WooCommerce default schema"
 * (SeoHooks) keeps removing all of it whatever we print.
 */
class WooStructuredData {

	/**
	 * Our node type => the WooCommerce data types it replaces.
	 */
	const REPLACES = [
		'Product'        => [ 'product', 'review' ],
		'BreadcrumbList' => [ 'breadcrumblist' ],
		'WebSite'        => [ 'website' ],
	];

	/**
	 * Node types printed by SchemaEngine AI in this request's wp_head.
	 *
	 * @var array<string, true>
	 */
	private static $printed = [];

	/**
	 * Register the WooCommerce filter.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_structured_data_type_for_page', [ __CLASS__, 'drop_printed_types' ], 20 );
	}

	/**
	 * Record the node types in a printed JSON-LD graph (one decoded block).
	 *
	 * Only the page's real output counts: calls outside wp_head and the
	 * simulated renders of PrintedSchema are ignored.
	 *
	 * @param mixed $block Decoded JSON-LD block.
	 * @return void
	 */
	public static function record_graph( $block ) {
		if ( ! doing_action( 'wp_head' ) || PrintedSchema::is_rendering() || ! is_array( $block ) ) {
			return;
		}

		$nodes = isset( $block['@graph'] ) && is_array( $block['@graph'] ) ? $block['@graph'] : ( isset( $block[0] ) ? $block : [ $block ] );
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || ! isset( $node['@type'] ) ) {
				continue;
			}
			foreach ( (array) $node['@type'] as $type ) {
				if ( is_string( $type ) && '' !== $type ) {
					self::$printed[ $type ] = true;
				}
			}
		}
	}

	/**
	 * Record the node types in printed HTML (one or more ld+json script tags).
	 *
	 * @param string $html Printed HTML.
	 * @return void
	 */
	public static function record_html( $html ) {
		if ( ! doing_action( 'wp_head' ) || ! is_string( $html ) || ! preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#s', $html, $m ) ) {
			return;
		}
		foreach ( $m[1] as $json ) {
			self::record_graph( json_decode( $json, true ) );
		}
	}

	/**
	 * Take the types we printed out of WooCommerce's list for this page.
	 *
	 * @param mixed $types WooCommerce data types for the page.
	 * @return mixed
	 */
	public static function drop_printed_types( $types ) {
		if ( ! is_array( $types ) || ! self::$printed ) {
			return $types;
		}
		$drop = [];
		foreach ( self::REPLACES as $ours => $theirs ) {
			if ( isset( self::$printed[ $ours ] ) ) {
				$drop = array_merge( $drop, $theirs );
			}
		}

		return array_values( array_diff( $types, $drop ) );
	}

	/**
	 * Node types recorded in this request (tests).
	 *
	 * @return string[]
	 */
	public static function printed_types() {
		return array_keys( self::$printed );
	}

	/**
	 * Forget the recorded types (tests; a new simulated request).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$printed = [];
	}
}
