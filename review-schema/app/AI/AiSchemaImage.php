<?php
/**
 * AI Schema Image - saved AI schema uses the post's current featured image.
 *
 * Saved AI schema (_aise_schema_data) is a copy made at generation time, so a
 * featured image added or changed later never reached it. This class applies
 * the current featured image at render time, on the rtrs_ai_schema_before_render
 * graph that the page JSON-LD, the report and its validation, the editor
 * preview / View and MCP all use. The stored schema is never rewritten.
 *
 * Rules, for the post's own content nodes of types that accept `image` (never
 * site-level nodes such as Organization, WebSite or WebPage, nor FAQPage):
 *  1. no image → the current featured image;
 *  2. the image came from the featured image at save time (provenance marker)
 *     and the featured image changed → the current one; removed → dropped;
 *  3. any other image (chosen by the AI or edited by the user) → kept.
 *
 * Provenance lives in a per-post marker (MARKER_META_KEY) recorded whenever AI
 * schema is saved: the featured image's attachment ID and URL then, and the
 * nodes whose image equalled it. Schemas saved before the marker existed get
 * missing images filled (rule 1) and keep any existing image.
 *
 * Image format: the generator's own (SchemaExtractor::fill_article): an
 * ImageObject with url, width and height of the full-size attachment.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Class AiSchemaImage
 */
class AiSchemaImage {

	/**
	 * Post meta holding the featured-image provenance marker.
	 *
	 * Shape: [ 'thumbnail_id' => int, 'url' => string, 'nodes' => string[] node keys ].
	 */
	const MARKER_META_KEY = '_aise_image_sync';

	/**
	 * Content types whose image follows the featured image.
	 */
	const IMAGE_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'Product', 'Recipe', 'Event', 'HowTo', 'Course' ];

	/**
	 * Register the render-time filter (runs before other callbacks, so they see
	 * the final image).
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'rtrs_ai_schema_before_render', [ __CLASS__, 'apply' ], 5, 2 );
	}

	/**
	 * Apply the current featured image to the graph's content nodes.
	 *
	 * @param mixed $graph   Flat list of graph nodes.
	 * @param int   $post_id Post ID.
	 * @return mixed
	 */
	public static function apply( $graph, $post_id ) {
		$post_id = (int) $post_id;
		if ( ! is_array( $graph ) || $post_id <= 0 ) {
			return $graph;
		}

		$current = self::featured_image( $post_id );
		$marker  = self::marker( $post_id );

		foreach ( $graph as $i => $node ) {
			if ( ! self::is_image_node( $node ) ) {
				continue;
			}

			if ( empty( $node['image'] ) ) {
				// Rule 1: no image → the current featured image.
				if ( null !== $current ) {
					$graph[ $i ]['image'] = $current;
				}
				continue;
			}

			// Rule 2: an image taken from the featured image at save time.
			if ( null !== $marker
				&& in_array( self::node_key( $node, $i ), $marker['nodes'], true )
				&& '' !== $marker['url']
				&& self::image_url( $node['image'] ) === $marker['url']
				&& ( null === $current || $current['url'] !== $marker['url'] )
			) {
				if ( null !== $current ) {
					$graph[ $i ]['image'] = $current;
				} else {
					unset( $graph[ $i ]['image'] );
				}
			}
			// Rule 3: anything else is kept.
		}

		return $graph;
	}

	/**
	 * Record which saved nodes carry the current featured image. Called on every
	 * AI schema save (generated or edited); replaces the previous marker.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $schemas Saved content schemas.
	 * @return void
	 */
	public static function record( $post_id, $schemas ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		$current = self::featured_image( $post_id );
		$nodes   = [];
		if ( null !== $current && is_array( $schemas ) ) {
			foreach ( array_values( $schemas ) as $i => $node ) {
				if ( self::is_image_node( $node ) && ! empty( $node['image'] ) && self::image_url( $node['image'] ) === $current['url'] ) {
					$nodes[] = self::node_key( $node, $i );
				}
			}
		}

		// Always written, so a save without a featured image still counts as
		// "known" (a later image is then filled by rule 1, never misread).
		update_post_meta(
			$post_id,
			self::MARKER_META_KEY,
			[
				'thumbnail_id' => null !== $current ? (int) get_post_thumbnail_id( $post_id ) : 0,
				'url'          => null !== $current ? $current['url'] : '',
				'nodes'        => $nodes,
			]
		);
	}

	/**
	 * Drop the marker (AI schema deleted).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function forget( $post_id ) {
		delete_post_meta( (int) $post_id, self::MARKER_META_KEY );
	}

	/**
	 * The post's current featured image as an ImageObject, or null.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function featured_image( $post_id ) {
		$thumbnail_id = (int) get_post_thumbnail_id( (int) $post_id );
		if ( $thumbnail_id <= 0 ) {
			return null;
		}

		$src = wp_get_attachment_image_src( $thumbnail_id, 'full' );
		if ( ! $src || empty( $src[0] ) ) {
			return null;
		}

		return array_filter(
			[
				'@type'  => 'ImageObject',
				'url'    => esc_url_raw( (string) $src[0] ),
				'width'  => isset( $src[1] ) ? (int) $src[1] : null,
				'height' => isset( $src[2] ) ? (int) $src[2] : null,
			]
		);
	}

	/**
	 * Whether a node is a content node whose image follows the featured image.
	 *
	 * @param mixed $node Graph node.
	 * @return bool
	 */
	private static function is_image_node( $node ) {
		return is_array( $node ) && isset( $node['@type'] ) && (bool) array_intersect( self::types( $node ), self::IMAGE_TYPES );
	}

	/**
	 * Stable key of a node: its @id, else type and position.
	 *
	 * @param array $node  Graph node.
	 * @param int   $index Position in the list.
	 * @return string
	 */
	private static function node_key( array $node, $index ) {
		if ( ! empty( $node['@id'] ) && is_string( $node['@id'] ) ) {
			return $node['@id'];
		}

		return implode( ',', self::types( $node ) ) . '#' . (int) $index;
	}

	/**
	 * A node's types (string values of @type only).
	 *
	 * @param array $node Graph node.
	 * @return string[]
	 */
	private static function types( array $node ) {
		return isset( $node['@type'] ) ? array_values( array_filter( (array) $node['@type'], 'is_string' ) ) : [];
	}

	/**
	 * URL of an image value (URL string, ImageObject, or a list of either; the
	 * first one counts).
	 *
	 * @param mixed $image Image value.
	 * @return string
	 */
	private static function image_url( $image ) {
		if ( is_array( $image ) && isset( $image[0] ) ) {
			$image = $image[0];
		}
		if ( is_string( $image ) ) {
			return $image;
		}

		return is_array( $image ) && isset( $image['url'] ) && is_string( $image['url'] ) ? $image['url'] : '';
	}

	/**
	 * The stored marker, or null when the schema was saved before markers existed.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	private static function marker( $post_id ) {
		$marker = get_post_meta( $post_id, self::MARKER_META_KEY, true );
		if ( ! is_array( $marker ) ) {
			return null;
		}

		return [
			'url'   => isset( $marker['url'] ) && is_string( $marker['url'] ) ? $marker['url'] : '',
			'nodes' => isset( $marker['nodes'] ) && is_array( $marker['nodes'] ) ? array_values( array_filter( $marker['nodes'], 'is_string' ) ) : [],
		];
	}
}
