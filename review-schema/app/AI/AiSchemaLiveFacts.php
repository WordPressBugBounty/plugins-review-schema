<?php
/**
 * AI Schema Live Facts - the post's own dates and URL, live at render time.
 *
 * Saved AI schema (_aise_schema_data) keeps datePublished, dateModified, url
 * and mainEntityOfPage from generation time: dateModified goes stale on every
 * edit, datePublished is wrong for a draft generated before publishing, and
 * url / mainEntityOfPage are wrong after a slug change (or a draft's ?p=ID).
 * These are post-owned facts, so the live value always wins.
 *
 * Runs on rtrs_ai_schema_before_render (the graph the page JSON-LD, the
 * report and its validation, the editor preview / View and MCP all use),
 * after AiSchemaImage (5) and AiSchemaAuthor (6). The stored schema is
 * never rewritten.
 *
 * Nodes: only the post's own top-level content nodes — LIVE_TYPES and the
 * post's main Review (AiSchemaAuthor::main_review_index()). Site-level
 * nodes, offers, sameAs and nested values are never touched.
 *
 *  - datePublished: the post's publish time (scheduled post: its scheduled
 *    time); removed while the post is a draft / pending (no publish time yet).
 *  - dateModified: added when missing (DATE_TYPES only) as the post's
 *    modified time. Existing dateModified values are already kept live by
 *    Rtrs\Modules\Schema\Hooks\DateModifiedSync (priority 103, any node),
 *    and both honour its rtrs_ai_sync_date_modified filter.
 *    Dates use the renderer WebPage node's format (ISO 8601, 'c').
 *  - url: the current permalink, when the saved url is this site's.
 *  - mainEntityOfPage: the current WebPage (@id "{permalink}#webpage", as
 *    the renderer builds it), when the saved value points to this site.
 * A date is added when missing only where Google recommends it
 * (DATE_TYPES); url / mainEntityOfPage are only updated, never added.
 * @id values are identifiers and are left unchanged.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Class AiSchemaLiveFacts
 */
class AiSchemaLiveFacts {

	/**
	 * Content types that represent the post itself.
	 */
	const LIVE_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle', 'Report', 'SocialMediaPosting', 'LiveBlogPosting', 'HowTo', 'Recipe' ];

	/**
	 * Types for which Google recommends datePublished / dateModified (added
	 * when missing). The main Review gets datePublished only.
	 */
	const DATE_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'ScholarlyArticle', 'Report', 'SocialMediaPosting', 'LiveBlogPosting' ];

	/**
	 * Post statuses with a publish time.
	 */
	const PUBLISHED = [ 'publish', 'private', 'future' ];

	/**
	 * Register the render-time filter (after AiSchemaImage and AiSchemaAuthor).
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'rtrs_ai_schema_before_render', [ __CLASS__, 'apply' ], 7, 2 );
	}

	/**
	 * Apply the live dates and URL to the post's own content nodes.
	 *
	 * @param mixed $graph   Flat list of graph nodes.
	 * @param int   $post_id Post ID.
	 * @return mixed
	 */
	public static function apply( $graph, $post_id ) {
		$post = get_post( (int) $post_id );
		if ( ! is_array( $graph ) || ! $post instanceof \WP_Post ) {
			return $graph;
		}

		$permalink = (string) get_permalink( $post );
		$facts     = [
			'published' => in_array( $post->post_status, self::PUBLISHED, true ) ? (string) get_the_date( 'c', $post ) : '',
			'modified'  => apply_filters( 'rtrs_ai_sync_date_modified', true, $post->ID ) ? (string) get_the_modified_date( 'c', $post ) : '',
			'url'       => $permalink,
			'webpage'   => trailingslashit( rtrim( $permalink, '/' ) ) . '#webpage',
		];
		$main = AiSchemaAuthor::main_review_index( $graph, $post->ID );

		foreach ( $graph as $i => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$is_main = null !== $main && $i === $main;
			if ( $is_main || self::has_type( $node, self::LIVE_TYPES ) ) {
				$graph[ $i ] = self::live_node( $node, $facts, $is_main && ! self::has_type( $node, self::LIVE_TYPES ) );
			}
		}

		return $graph;
	}

	/**
	 * One content node with the live facts.
	 *
	 * @param array $node   Content node.
	 * @param array $facts  Live facts.
	 * @param bool  $review Whether the node is the main Review (datePublished only).
	 * @return array
	 */
	private static function live_node( array $node, array $facts, $review ) {
		$add_dates = ! $review && self::has_type( $node, self::DATE_TYPES );

		if ( '' === $facts['published'] ) {
			unset( $node['datePublished'] );
		} elseif ( isset( $node['datePublished'] ) || $add_dates || $review || self::has_type( $node, [ 'Recipe' ] ) ) {
			$node['datePublished'] = $facts['published'];
		}

		if ( '' !== $facts['modified'] && $add_dates && ! isset( $node['dateModified'] ) ) {
			$node['dateModified'] = $facts['modified'];
		}

		if ( isset( $node['url'] ) && is_string( $node['url'] ) && self::is_own_url( $node['url'] ) && '' !== $facts['url'] ) {
			$node['url'] = $facts['url'];
		}

		if ( isset( $node['mainEntityOfPage'] ) && '' !== $facts['url'] ) {
			$mep = $node['mainEntityOfPage'];
			if ( is_string( $mep ) && self::is_own_url( $mep ) ) {
				$node['mainEntityOfPage'] = $facts['url'];
			} elseif ( is_array( $mep ) && ( isset( $mep['@id'] ) || isset( $mep['url'] ) ) ) {
				$own = ( ! isset( $mep['@id'] ) || ( is_string( $mep['@id'] ) && self::is_own_url( $mep['@id'] ) ) )
					&& ( ! isset( $mep['url'] ) || ( is_string( $mep['url'] ) && self::is_own_url( $mep['url'] ) ) );
				if ( $own ) {
					if ( isset( $mep['@id'] ) ) {
						$mep['@id'] = $facts['webpage'];
					}
					if ( isset( $mep['url'] ) ) {
						$mep['url'] = $facts['url'];
					}
					$node['mainEntityOfPage'] = $mep;
				}
			}
		}

		return $node;
	}

	/**
	 * Whether a URL points to this site (same host as home_url(), or relative).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_own_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return false;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( null === $host || false === $host ) {
			return 0 === strpos( $url, '/' ) || 0 === strpos( $url, '?' ) || 0 === strpos( $url, '#' );
		}

		return strtolower( (string) $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Whether a node has any of the given types (string @type values only).
	 *
	 * @param array    $node  Node.
	 * @param string[] $types Types.
	 * @return bool
	 */
	private static function has_type( array $node, array $types ) {
		return isset( $node['@type'] ) && (bool) array_intersect( array_filter( (array) $node['@type'], 'is_string' ), $types );
	}
}
