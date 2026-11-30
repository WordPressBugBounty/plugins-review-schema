<?php
/**
 * The schema a post really prints, taken from the front-end output path.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\AI\AiSchemaOutput;
use Rtrs\AI\SchemaRenderer;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ProtectedPost;
use Rtrs\Modules\Schema\Hooks\SchemaFrontend;
use Rtrs\Modules\Schema\Models\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs SchemaEngine AI's two front-end JSON-LD callbacks
 * (SchemaRenderer::render_schema for live AI schema,
 * SchemaFrontend::google_rich_snippet for manual / automatic schema) for a
 * simulated singular request of the post, in their wp_head order, and decodes
 * every ld+json block. So the result has passed every gate the page applies:
 * render-time filters, safe author helpers, the password-protected mode.
 *
 * Used by the MCP tools (get-saved-schema printed_schema / rendered jsonld)
 * and by the shared schema evaluation (SchemaEvaluation), so every surface
 * judges what the page prints.
 */
class PrintedSchema {

	/**
	 * Printed source: saved AI schema.
	 */
	const SOURCE_AI = 'ai';

	/**
	 * Printed source: manual schema (Override on with data).
	 */
	const SOURCE_MANUAL = 'manual';

	/**
	 * Printed source: the post type's automatic schema.
	 */
	const SOURCE_AUTOMATIC = 'automatic';

	/**
	 * Printed source: no content schema.
	 */
	const SOURCE_NONE = 'none';

	/**
	 * Printed source: saved AI schema exists but "Render AI-generated Schema"
	 * is off, and nothing else prints a content node.
	 */
	const SOURCE_AI_RENDER_OFF = 'ai_render_off';

	/**
	 * Printed source: password-protected post whose schema mode prints no
	 * content schema (none / basic; ProtectedPost::mode()).
	 */
	const SOURCE_PROTECTED = 'protected';

	/**
	 * Every printed source (output schema enums).
	 */
	const SOURCES = [ self::SOURCE_AI, self::SOURCE_MANUAL, self::SOURCE_AUTOMATIC, self::SOURCE_NONE, self::SOURCE_AI_RENDER_OFF, self::SOURCE_PROTECTED ];

	/**
	 * Globals the simulated request changes (restored afterwards).
	 */
	const GLOBALS = [ 'wp_query', 'wp_the_query', 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'product' ];

	/**
	 * Rendered blocks per post ID for this request (see blocks()).
	 *
	 * @var array<int,array>
	 */
	private static $cache = [];

	/**
	 * Whether the cache-flush hooks are registered.
	 *
	 * @var bool
	 */
	private static $hooked = false;

	/**
	 * Whether a simulated render is running (its output is not the page's).
	 *
	 * @var bool
	 */
	private static $rendering = false;

	/**
	 * Whether PrintedSchema is rendering a post right now (WooStructuredData
	 * records only the page's real output).
	 *
	 * @return bool
	 */
	public static function is_rendering() {
		return self::$rendering;
	}

	/**
	 * Decoded JSON-LD blocks the page prints for the post (SchemaEngine AI's
	 * own). Rendered at most once per post per request: the editor load, the
	 * report and the MCP tools reuse it. A change to the post, its meta, an
	 * option, a user or terms in the same request clears it; code that changes
	 * output filters mid-request calls flush_all().
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function blocks( \WP_Post $post ) {
		if ( ! self::$hooked ) {
			self::$hooked = true;
			foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
				add_action( $hook, [ __CLASS__, 'flush_meta' ], 10, 2 );
			}
			add_action( 'clean_post_cache', [ __CLASS__, 'flush' ] );
			// Settings and author data feed the output too: forget everything.
			foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
				add_action( $hook, [ __CLASS__, 'flush_option' ] );
			}
			foreach ( [ 'profile_update', 'added_user_meta', 'updated_user_meta', 'deleted_user_meta', 'set_object_terms' ] as $hook ) {
				add_action( $hook, [ __CLASS__, 'flush_all' ] );
			}
		}
		if ( ! isset( self::$cache[ $post->ID ] ) ) {
			self::$cache[ $post->ID ] = self::render( $post );
		}

		return self::$cache[ $post->ID ];
	}

	/**
	 * Forget a post's rendered blocks (post saved or cleaned).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function flush( $post_id ) {
		unset( self::$cache[ (int) $post_id ] );
	}

	/**
	 * Forget every rendered post (settings or author data changed).
	 *
	 * @return void
	 */
	public static function flush_all() {
		self::$cache = [];
	}

	/**
	 * Forget every rendered post when a setting changes (transients and other
	 * caches excluded: they never change the output).
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public static function flush_option( $option ) {
		if ( 0 !== strpos( (string) $option, '_transient_' ) && 0 !== strpos( (string) $option, '_site_transient_' ) ) {
			self::flush_all();
		}
	}

	/**
	 * Forget a post's rendered blocks when its meta changes.
	 *
	 * @param int|int[] $meta_ids  Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @return void
	 */
	public static function flush_meta( $meta_ids, $object_id ) {
		unset( $meta_ids );
		self::flush( $object_id );
	}

	/**
	 * Render the post's JSON-LD through the front-end output callbacks.
	 *
	 * @param \WP_Post $post Post.
	 * @return array Decoded blocks.
	 */
	private static function render( \WP_Post $post ) {
		global $wp_filter;

		$saved = [];
		foreach ( self::GLOBALS as $name ) {
			$saved[ $name ] = array_key_exists( $name, $GLOBALS ) ? [ true, $GLOBALS[ $name ] ] : [ false, null ];
		}

		$html  = '';
		$level = ob_get_level();
		$was   = self::$rendering;
		try {
			self::$rendering = true;
			$query = new \WP_Query(
				[
					'p'                => $post->ID,
					'post_type'        => $post->post_type,
					'post_status'      => $post->post_status,
					// A simulated render of one known post: other plugins' query filters must not swap it.
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
				]
			);
			$GLOBALS['wp_query']     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulated singular request, restored below.
			$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulated singular request, restored below.
			if ( $query->have_posts() ) {
				$GLOBALS['post'] = $query->posts[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulated singular request, restored below.
				setup_postdata( $GLOBALS['post'] );
			}

			$callbacks = isset( $wp_filter['wp_head'] ) ? $wp_filter['wp_head']->callbacks : [];
			ksort( $callbacks );
			ob_start();
			foreach ( $callbacks as $priority_callbacks ) {
				foreach ( $priority_callbacks as $cb ) {
					$fn = $cb['function'];
					if ( is_array( $fn ) && 2 === count( $fn ) && ( ( $fn[0] instanceof SchemaRenderer && 'render_schema' === $fn[1] ) || ( $fn[0] instanceof SchemaFrontend && 'google_rich_snippet' === $fn[1] ) ) ) {
						call_user_func( $fn );
					}
				}
			}
			$html = (string) ob_get_clean();
		} finally {
			self::$rendering = $was;
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			foreach ( $saved as $name => $state ) {
				if ( $state[0] ) {
					$GLOBALS[ $name ] = $state[1]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring the caller's value of a core global saved above.
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}

		$blocks = [];
		if ( preg_match_all( '#<script type="application/ld\+json">(.*?)</script>#s', $html, $m ) ) {
			foreach ( $m[1] as $json ) {
				$decoded = json_decode( $json, true );
				if ( is_array( $decoded ) ) {
					$blocks[] = $decoded;
				}
			}
		}

		return $blocks;
	}

	/**
	 * Every printed node, site-wide ones included (the full printed graph).
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function graph( \WP_Post $post ) {
		$nodes = [];
		foreach ( self::blocks( $post ) as $block ) {
			foreach ( isset( $block['@graph'] ) && is_array( $block['@graph'] ) ? $block['@graph'] : [ $block ] as $node ) {
				if ( is_array( $node ) ) {
					$nodes[] = $node;
				}
			}
		}

		return $nodes;
	}

	/**
	 * The post's own printed nodes: the full graph without the site-wide
	 * nodes (the site entity, WebSite and sub organizations).
	 *
	 * @param array $graph Full printed graph.
	 * @return array
	 */
	public static function post_nodes( array $graph ) {
		return array_values(
			array_filter(
				$graph,
				static function ( $node ) {
					return ! ( isset( $node['@id'] ) && is_string( $node['@id'] ) && self::is_site_id( $node['@id'] ) );
				}
			)
		);
	}

	/**
	 * Which schema prints for the post: ai | manual | automatic | none
	 * (saved AI schema takes priority over Override; AiSchemaOutput::state()),
	 * protected (a password keeps the content schema off: ProtectedPost
	 * mode none / basic), or ai_render_off (saved AI schema kept while
	 * "Render AI-generated Schema" is off, and nothing else prints).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function source( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && ProtectedPost::is_protected( $post ) && ProtectedPost::MODE_FULL !== ProtectedPost::mode( $post ) ) {
			return self::SOURCE_PROTECTED;
		}
		$state = AiSchemaOutput::state( $post_id );
		if ( AiSchemaOutput::STATE_AI === $state ) {
			return self::SOURCE_AI;
		}
		if ( AiSchemaOutput::STATE_MANUAL === $state ) {
			return AiSchemaOutput::override_on( $post_id ) ? self::SOURCE_MANUAL : self::SOURCE_AUTOMATIC;
		}
		if ( Functions::schema_enabled() && ! AiSchemaOutput::render_enabled() && AiSchemaOutput::has_ai_schema( $post_id ) ) {
			return self::SOURCE_AI_RENDER_OFF;
		}

		return self::SOURCE_NONE;
	}

	/**
	 * Plain reason for a source that prints no content schema, else null.
	 *
	 * @param string $source  printed source (source()).
	 * @param int    $post_id Post ID.
	 * @param bool   $empty   Whether nothing at all prints for the post.
	 * @return string|null
	 */
	public static function reason( $source, $post_id, $empty ) {
		if ( self::SOURCE_PROTECTED === $source ) {
			return ProtectedPost::notice( get_post( (int) $post_id ) );
		}
		if ( self::SOURCE_AI_RENDER_OFF === $source ) {
			return __( 'Saved AI schema isn’t printed because “Render AI-generated Schema” is off in AI Settings. It is kept; turn the setting on to print it.', 'review-schema' );
		}
		if ( self::SOURCE_NONE === $source ) {
			return $empty
				? __( 'No schema prints for this post.', 'review-schema' )
				: __( 'No content schema prints; only the page and breadcrumb basics.', 'review-schema' );
		}

		return null;
	}

	/**
	 * @id values of the site-wide nodes (normalized): the site entity and
	 * WebSite. Sub organizations (Pro) use "{site entity @id}-suborg-{n}"
	 * (see is_site_id()).
	 *
	 * @return string[]
	 */
	public static function site_ids() {
		return [
			self::normalize_id( Schema::site_entity_id() ),
			self::normalize_id( home_url( '#website' ) ),
		];
	}

	/**
	 * Whether an @id is a site-wide node: the site entity, WebSite or a sub
	 * organization of the site entity.
	 *
	 * @param string $id Node @id.
	 * @return bool
	 */
	public static function is_site_id( $id ) {
		$id = self::normalize_id( $id );

		$suborg = self::normalize_id( Schema::site_entity_id() ) . '-suborg-';

		return in_array( $id, self::site_ids(), true ) || ( 0 === strpos( $id, $suborg ) && ctype_digit( substr( $id, strlen( $suborg ) ) ) );
	}

	/**
	 * The site-wide nodes of a printed graph (site entity, WebSite, sub
	 * organizations), as the page prints them.
	 *
	 * @param array $graph Full printed graph.
	 * @return array
	 */
	public static function site_nodes( array $graph ) {
		return array_values(
			array_filter(
				$graph,
				static function ( $node ) {
					return is_array( $node ) && isset( $node['@id'] ) && is_string( $node['@id'] ) && self::is_site_id( $node['@id'] );
				}
			)
		);
	}

	/**
	 * An @id without a slash before its fragment, for comparison.
	 *
	 * @param string $id Node @id.
	 * @return string
	 */
	private static function normalize_id( $id ) {
		return str_replace( '/#', '#', strtolower( (string) $id ) );
	}
}
