<?php
/**
 * SEO plugins' own JSON-LD on password-protected posts: no content fields.
 *
 * @package Rtrs\Modules\Seo\Frontend
 */

namespace Rtrs\Modules\Seo\Frontend;

use Rtrs\Helpers\ProtectedPost;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * On a password-protected post (for every visitor, also one who entered the
 * password — page caches), the schema graph an SEO plugin prints keeps its
 * structure but loses every content field: description, articleBody, text,
 * keywords, FAQ / HowTo / review content (see ProtectedPost::strip_content()).
 * Hooked through each plugin's own final graph filter (verified in the
 * plugin source):
 *
 * - Yoast SEO  `wpseo_schema_graph` (Schema_Generator::generate())
 * - Rank Math  `rank_math/schema/validated_data` (JsonLD::json_ld(), right before output)
 * - AIOSEO     `aioseo_schema_output` (Schema\Helpers, the @graph), also for
 *              its REST field `aioseo_head_json`: registered on `rest_api_init`
 *              too, and AIOSEO points the main query at the post first
 *              (RestApi\Controllers\Post::setWpQuery()), which filter_graph()
 *              reads
 *
 * SEOPress (free) prints only the front-page Organization from its settings,
 * no post content, so it needs no filter. Posts without a password, and the
 * `rtrs_protected_post_schema_mode` 'full' mode, are left unchanged.
 */
class ProtectedSeoSchema {

	/**
	 * Final graph filters (late, after the plugins' own callbacks).
	 *
	 * @var array<string,int>
	 */
	const FILTERS = [
		'wpseo_schema_graph'              => 999,
		'rank_math/schema/validated_data' => 999,
		'aioseo_schema_output'            => 999,
	];

	/**
	 * Hook the filters on the front end and for REST. Runs on `wp` and
	 * `rest_api_init`.
	 *
	 * @return void
	 */
	public static function register() {
		if ( is_admin() ) {
			return;
		}
		foreach ( self::FILTERS as $filter => $priority ) {
			add_filter( $filter, [ __CLASS__, 'filter_graph' ], $priority );
		}
	}

	/**
	 * The plugin's graph without content fields on a protected post.
	 *
	 * @param mixed $graph Graph nodes (a list, or Rank Math's keyed array).
	 * @return mixed
	 */
	public static function filter_graph( $graph ) {
		if ( ! is_array( $graph ) || ! is_singular() ) {
			return $graph;
		}
		// A post, not a term or user queried with the same ID.
		$post    = get_queried_object();
		$post_id = $post instanceof \WP_Post ? (int) $post->ID : 0;
		if ( ! $post_id || ProtectedPost::MODE_FULL === ProtectedPost::mode( $post_id ) ) {
			return $graph;
		}

		return ProtectedPost::strip_content( $graph );
	}
}
