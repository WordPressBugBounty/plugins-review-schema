<?php
/**
 * Dynamic AggregateRating Injector.
 *
 * Injects aggregateRating into AI-generated and traditional schemas at
 * render time using live review data, so ratings stay current even when
 * the schema was originally generated or saved without reviews.
 *
 * Supports:
 * - Review Schema plugin's own review system
 * - WooCommerce native product reviews
 *
 * @package Rtrs\Modules\Schema\Hooks
 * @since   1.3.0
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\AI\SchemaExtractor;
use Rtrs\Helpers\Functions;
use Rtrs\Modules\Review\Helpers\ReviewFns;
use Rtrs\Modules\Schema\Models\Schema;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AggregateRatingInjector {

	use SingletonTrait;

	/**
	 * Priority on the traditional graph filter.
	 *
	 * Schema::schema_filtered() assembles that graph at priority 10, so this
	 * must run after it — at 8 the filter only ever saw the breadcrumb and
	 * injected nothing. 30 is past every node-producing and linking callback
	 * (FAQ 12-22, archive 14, media 25) and before the Pro Product/
	 * SoftwareApplication merge at 99, which expects both nodes to be rated
	 * so it can drop the SoftwareApplication copy.
	 */
	const GRAPH_PRIORITY = 30;

	/**
	 * Priority on the AI graph filter.
	 *
	 * The AI graph is fully assembled before the filter fires, so running
	 * first is correct and leaves ratings settled for later callbacks.
	 */
	const AI_GRAPH_PRIORITY = 8;

	/**
	 * Initialize hooks.
	 */
	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'refresh_ai_rating' ], self::AI_GRAPH_PRIORITY, 2 );
		add_filter( 'rtrs_schema_graph_data', [ $this, 'inject_aggregate_rating' ], self::GRAPH_PRIORITY, 2 );
	}

	/**
	 * Inject aggregateRating into content schemas that support it.
	 *
	 * Only injects when the schema does not already have a valid
	 * aggregateRating and the post has review ratings.
	 *
	 * @param array $schemas Schema graph list.
	 * @param int   $post_id Current post ID.
	 * @return array Modified schema graph list.
	 */
	public function inject_aggregate_rating( $schemas, $post_id ) {
		if ( empty( $schemas ) || ! is_array( $schemas ) || ! $post_id ) {
			return $schemas;
		}

		// Password-protected: the reviews are hidden behind the password form, so is their rating.
		if ( Functions::is_schema_protected( $post_id ) ) {
			return $schemas;
		}

		// Collect rating data once per request.
		static $rating_cache = [];

		if ( ! isset( $rating_cache[ $post_id ] ) ) {
			$rating_cache[ $post_id ] = $this->get_rating_data( $post_id );
		}

		if ( ! $rating_cache[ $post_id ] ) {
			return $schemas;
		}

		$supported_types = SchemaExtractor::AGGREGATE_RATING_TYPES;
		$site_ids        = self::site_node_ids();

		foreach ( $schemas as &$schema ) {
			if ( ! is_array( $schema ) || ! self::supports_rating( $schema, $supported_types ) || self::is_site_node( $schema, $site_ids ) ) {
				continue;
			}

			// Skip if already has a valid aggregateRating.
			if ( ! empty( $schema['aggregateRating'] )
				&& is_array( $schema['aggregateRating'] )
				&& ! empty( $schema['aggregateRating']['ratingValue'] )
				&& (float) $schema['aggregateRating']['ratingValue'] > 0
			) {
				continue;
			}

			$schema['aggregateRating'] = $rating_cache[ $post_id ];
		}
		unset( $schema );

		return $schemas;
	}

	/**
	 * Make ratings in the AI graph reflect current review data.
	 *
	 * Everything in the AI graph comes from `_aise_schema_data` (AI generated,
	 * or edited and saved through the schema editor / MCP), where any
	 * aggregateRating is a snapshot taken when it was saved. At render time it
	 * is replaced by the live rating, or removed — with the node's stored
	 * `review` items — when the post has no live rating source (e.g. reviews
	 * turned off). Nodes of types that cannot carry a rating lose a stored
	 * aggregateRating. Global nodes built from settings carry no rating.
	 *
	 * @param array $schemas AI schema graph list.
	 * @param int   $post_id Current post ID.
	 * @return array Modified schema graph list.
	 */
	public function refresh_ai_rating( $schemas, $post_id ) {
		if ( empty( $schemas ) || ! is_array( $schemas ) || ! $post_id ) {
			return $schemas;
		}

		static $live_cache = [];

		if ( ! isset( $live_cache[ $post_id ] ) ) {
			$live_cache[ $post_id ] = $this->get_ai_rating_data( $post_id );
		}

		$live            = $live_cache[ $post_id ];
		$supported_types = SchemaExtractor::AGGREGATE_RATING_TYPES;
		$site_ids        = self::site_node_ids();

		foreach ( $schemas as &$schema ) {
			// A page's rating never goes on a site-level node.
			if ( ! is_array( $schema ) || self::is_site_node( $schema, $site_ids ) ) {
				continue;
			}

			if ( ! self::supports_rating( $schema, $supported_types ) ) {
				unset( $schema['aggregateRating'] );
				continue;
			}

			if ( $live ) {
				$schema['aggregateRating'] = $live;
			} else {
				unset( $schema['aggregateRating'], $schema['review'] );
			}
		}
		unset( $schema );

		return $schemas;
	}

	/**
	 * Live rating for the AI graph: the same sources AI generation reads.
	 *
	 * WooCommerce and the plugin's own reviews (get_rating_data()), then the
	 * native ratings of Classified Listing and Tutor LMS for their post types
	 * when the plugin's reviews are not enabled for that type.
	 *
	 * @param int $post_id Post ID.
	 * @return array|false AggregateRating schema data or false.
	 */
	private function get_ai_rating_data( $post_id ) {
		$rating = $this->get_rating_data( $post_id );
		if ( $rating ) {
			return $rating;
		}

		$post_type = get_post_type( $post_id );
		if ( Functions::isEnableReviewByPostType( $post_type ) ) {
			return false;
		}

		if ( 'rtcl_listing' === $post_type ) {
			$avg           = (float) get_post_meta( $post_id, '_rtcl_average_rating', true );
			$review_count  = (int) get_post_meta( $post_id, '_rtcl_review_count', true );
			$rating_counts = get_post_meta( $post_id, '_rtcl_rating_count', true );
			$rating_count  = is_array( $rating_counts ) ? (int) array_sum( $rating_counts ) : $review_count;

			return is_finite( $avg ) && $avg > 0 && $review_count > 0 ? self::rating_node( $avg, $rating_count, $review_count ) : false;
		}

		if ( 'courses' === $post_type && function_exists( 'tutor_utils' ) ) {
			$data = tutor_utils()->get_course_rating( $post_id );
			$avg  = is_object( $data ) && isset( $data->rating_avg ) ? (float) $data->rating_avg : 0;
			$cnt  = is_object( $data ) && isset( $data->rating_count ) ? (int) $data->rating_count : 0;

			return is_finite( $avg ) && $avg > 0 && $cnt > 0 ? self::rating_node( $avg, $cnt, $cnt ) : false;
		}

		return false;
	}

	/**
	 * An AggregateRating node.
	 *
	 * @param float $avg          Average rating.
	 * @param int   $rating_count Rating count.
	 * @param int   $review_count Review count.
	 * @return array
	 */
	private static function rating_node( $avg, $rating_count, $review_count ) {
		return [
			'@type'       => 'AggregateRating',
			'ratingValue' => round( (float) $avg, 1 ),
			'bestRating'  => 5,
			'worstRating' => 1,
			'ratingCount' => (int) $rating_count,
			'reviewCount' => (int) $review_count,
		];
	}

	/**
	 * @id values of the site-level nodes: the site entity (Organization /
	 * LocalBusiness / Person, Schema::get_site_schema_id()), the legacy
	 * #organization / #person ids and the WebSite node. Lower case, without a
	 * trailing slash.
	 *
	 * @return string[]
	 */
	private static function site_node_ids() {
		$ids = [ Schema::site_entity_id() ];
		foreach ( [ 'organization', 'person', 'website' ] as $hash ) {
			$ids[] = home_url( '#' . $hash );
		}

		return array_unique( array_map( static fn( $id ) => untrailingslashit( strtolower( (string) $id ) ), $ids ) );
	}

	/**
	 * Whether a node is site-level: one of the site node ids, or a
	 * sub-organization of the site entity (Pro: `{site id}-suborg-{n}`).
	 *
	 * The page's own entity (product, listing, course…) is never one of these,
	 * also on the front page, whose own nodes use other fragments.
	 *
	 * @param array    $schema   Schema node.
	 * @param string[] $site_ids site_node_ids().
	 * @return bool
	 */
	private static function is_site_node( $schema, $site_ids ) {
		if ( empty( $schema['@id'] ) || ! is_string( $schema['@id'] ) ) {
			return false;
		}

		$id = untrailingslashit( strtolower( $schema['@id'] ) );
		foreach ( $site_ids as $site_id ) {
			if ( $id === $site_id || 0 === strpos( $id, $site_id . '-suborg-' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a node's @type is rating-eligible.
	 *
	 * @type may be a string or a list — Functions::getSchemaType() returns
	 * [ 'Restaurant', 'LocalBusiness' ] for subtypes — so every declared type
	 * is checked against the supported list. The list itself is unchanged.
	 *
	 * @param array $schema          Schema node.
	 * @param array $supported_types Rating-eligible schema types.
	 *
	 * @return bool
	 */
	private static function supports_rating( $schema, $supported_types ) {
		$types = $schema['@type'] ?? '';
		$types = is_array( $types ) ? $types : [ $types ];

		foreach ( $types as $type ) {
			if ( is_string( $type ) && in_array( $type, $supported_types, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get aggregateRating data from available sources.
	 *
	 * Priority:
	 * 1. WooCommerce native product reviews
	 * 2. Review Schema plugin's own review system
	 *
	 * @param int $post_id Post ID.
	 * @return array|false AggregateRating schema data or false.
	 */
	private function get_rating_data( $post_id ) {
		// 1. WooCommerce product reviews.
		$wc_rating = $this->get_woocommerce_rating( $post_id );
		if ( $wc_rating ) {
			return $wc_rating;
		}

		// 2. Review Schema plugin reviews.
		if ( Functions::isEnableReviewByPostType( get_post_type( $post_id ) ) ) {
			$avg   = ReviewFns::getAvgRatings( $post_id, true );
			$total = ReviewFns::getTotalRatings( $post_id );

			if ( $avg && $total ) {
				return [
					'@type'       => 'AggregateRating',
					'ratingValue' => round( (float) $avg, 1 ),
					'bestRating'  => 5,
					'worstRating' => 1,
					'ratingCount' => (int) $total,
					'reviewCount' => (int) $total,
				];
			}
		}

		return false;
	}

	/**
	 * Get rating data from WooCommerce product meta.
	 *
	 * @param int $post_id Post ID.
	 * @return array|false AggregateRating schema data or false.
	 */
	private function get_woocommerce_rating( $post_id ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		if ( 'product' !== get_post_type( $post_id ) ) {
			return false;
		}

		// WooCommerce's reviews follow its "Enable star rating on reviews".
		if ( function_exists( 'wc_review_ratings_enabled' ) && ! wc_review_ratings_enabled() ) {
			return false;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return false;
		}

		$avg   = (float) $product->get_average_rating();
		$count = (int) $product->get_review_count();

		if ( $avg <= 0 || $count <= 0 ) {
			return false;
		}

		$rating_counts = $product->get_rating_counts();
		$rating_count  = array_sum( $rating_counts );

		return [
			'@type'       => 'AggregateRating',
			'ratingValue' => round( $avg, 1 ),
			'bestRating'  => 5,
			'worstRating' => 1,
			'ratingCount' => $rating_count ?: $count,
			'reviewCount' => $count,
		];
	}
}
