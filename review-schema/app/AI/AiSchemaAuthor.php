<?php
/**
 * AI Schema Author - privacy-safe authors in AI schema, from WordPress data.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

use Rtrs\Modules\Schema\Helpers\SchemaFns;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AiSchemaAuthor
 *
 * Saved AI schema (_aise_schema_data) carries whatever author the AI wrote
 * when it was generated. This guard runs at render time, on the
 * rtrs_ai_schema_before_render graph that the page JSON-LD, the report, the
 * editor preview / View and MCP all use, and at generation
 * (SchemaFns::sanitize_author_nodes() with a post ID). The stored schema is
 * never rewritten.
 *
 * Main author (the `author` of the post's own content nodes whose author is
 * the post author — articles, HowTo, Recipe; see AUTHOR_TYPES — and the
 * post's main Review, below):
 *  - name: the real post author, SchemaFns::get_author_schema_name(); the
 *    AI's name never wins. No safe name → the author is dropped.
 *  - url: the AI's url only when it equals SchemaFns::get_author_schema_url();
 *    otherwise that safe URL, or none — so a Website added to the profile
 *    after generation appears without regenerating.
 *  - A list of authors becomes the single post author (the AI only ever saw
 *    the post author; other names are invented). An Organization author is
 *    left unchanged.
 *
 * Review authors (`review` nodes under any node, site-level ones too): matched to this post's approved
 * reviews by review text, then by name, and named with
 * SchemaFns::get_review_author_person() (safe name; url only for a
 * registered, non-anonymous reviewer with an eligible profile or archive
 * URL); no match → "Anonymous". The URL or @id the AI wrote is never kept.
 *
 * A `Review` node elsewhere (top level, or nested under another property),
 * in this order:
 *  1. it matches an approved review of the post (as above) → that
 *     reviewer's safe name, or "Anonymous";
 *  2. it is the post's main content node — the first top-level Review when
 *     the saved primary type is Review, or the WebPage's single mainEntity —
 *     → the post author (main author rules);
 *  3. otherwise → "Anonymous" (a customer review is never the site author's).
 * The name the AI wrote is never kept. Reviews nested under a review
 * (e.g. `review[].itemReviewed`) get the same rules (never the main Review).
 *
 * `creator` of the post's own top-level content node (AUTHOR_TYPES, or the
 * main Review) follows the main-author rules; a `creator` elsewhere (a
 * product's maker, a cited work) is left unchanged.
 *
 * Co-authors (Co-Authors Plus, PublishPress Authors) are not supported: only
 * the post_author is used.
 */
class AiSchemaAuthor {

	/**
	 * Content types whose `author` is the WordPress post author. Others (Book,
	 * Movie, Product, SoftwareApplication, Course, Event…) name the work's own
	 * creator, which is not the post author, and are left unchanged.
	 */
	const AUTHOR_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'Report', 'ScholarlyArticle', 'SocialMediaPosting', 'LiveBlogPosting', 'HowTo', 'Recipe' ];

	/**
	 * Article-family types that always get the post author when the saved
	 * schema has none (D14, Developer 2026-11-17; exact schema.org names).
	 */
	const FILL_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle' ];

	/**
	 * Review types (schema.org Review and its subtypes): their author is a
	 * reviewer unless the node is the post's main Review.
	 */
	const REVIEW_TYPES = [ 'Review', 'CriticReview', 'UserReview', 'EmployerReview', 'ClaimReview', 'MediaReview', 'Recommendation' ];

	/**
	 * Author types left unchanged (an organization, not a person).
	 */
	const ORG_TYPES = [ 'Organization', 'Corporation', 'NewsMediaOrganization', 'LocalBusiness', 'EducationalOrganization', 'GovernmentOrganization', 'NGO' ];

	/**
	 * Person properties kept on a guarded author (everything else the AI wrote
	 * — email, sameAs, identifier, image, its own @id — is dropped).
	 */
	const PERSON_KEEP = [ 'jobTitle', 'description' ];

	/**
	 * Most posts kept in the review cache (long-running WP-CLI / MCP runs).
	 */
	const CACHE_POSTS = 20;

	/**
	 * Approved reviews per post, normalized: [ [ comment, body, name ], … ].
	 *
	 * @var array<int, array>
	 */
	private static $reviews = [];

	/**
	 * Register the render-time filter (after AiSchemaImage at 5).
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'rtrs_ai_schema_before_render', [ __CLASS__, 'apply' ], 6, 2 );
	}

	/**
	 * Apply the main-author and review-author guards to a flat list of nodes,
	 * including content nodes nested under other nodes.
	 *
	 * @param mixed $graph   Flat list of graph nodes.
	 * @param int   $post_id Post ID.
	 * @return mixed
	 */
	public static function apply( $graph, $post_id ) {
		$post_id = (int) $post_id;
		if ( ! is_array( $graph ) || $post_id <= 0 || ! get_post( $post_id ) ) {
			return $graph;
		}

		$context = [
			'post_id'       => $post_id,
			'author_id'     => (int) get_post_field( 'post_author', $post_id ),
			'site_id'       => self::site_entity_id(),
			'graph'         => $graph,
			'drop'          => [],
			'drop_reviewer' => [],
		];

		$main_index = self::main_review_index( $graph, $post_id );
		foreach ( $graph as $i => $node ) {
			// D14: a top-level article without an author gets the post author
			// (filled in by walk() below with the privacy-safe author, or dropped).
			if ( is_array( $node ) && ! array_key_exists( 'author', $node ) && self::has_type( $node, self::FILL_TYPES ) ) {
				$node['author'] = [ '@type' => 'Person' ];
			}
			$node = self::walk( $node, $context, $i === $main_index, true );
			// Never an empty author Person (D14): no safe author, no author.
			if ( is_array( $node ) && isset( $node['author'] ) && [ '@type' => 'Person' ] === $node['author'] ) {
				unset( $node['author'] );
			}
			$graph[ $i ] = $node;
		}

		// Top-level Person nodes a guarded author referenced are replaced by
		// the embedded safe author: drop them (never the site's own Person).
		foreach ( $graph as $i => $node ) {
			if ( is_array( $node ) && isset( $node['@id'] ) && is_string( $node['@id'] ) && ( isset( $context['drop'][ $node['@id'] ] ) || isset( $context['drop_reviewer'][ $node['@id'] ] ) ) ) {
				unset( $graph[ $i ] );
			}
		}

		// Other references to a dropped Person (publisher, editor…) point to
		// the guarded author's opaque @id, or are removed without a safe author.
		if ( $context['drop'] ) {
			$safe  = $context['author_id'] > 0 && '' !== SchemaFns::get_author_schema_name( $context['author_id'] );
			$graph = self::replace_refs( $graph, $context['drop'], $safe ? SchemaFns::get_author_schema_id( $context['author_id'] ) : '' );
		}
		// A dropped reviewer Person is never re-pointed at the post author.
		$reviewers = array_diff_key( $context['drop_reviewer'], $context['drop'] );
		if ( $reviewers ) {
			$graph = self::replace_refs( $graph, $reviewers, '' );
		}

		return array_values( $graph );
	}

	/**
	 * Index of the post's main Review in a flat graph, or null. Chosen once,
	 * by position, whether or not it has an author: the top-level Review that
	 * is the WebPage's single mainEntity, else (saved primary type Review)
	 * the first top-level Review. Shared with AiSchemaLiveFacts.
	 *
	 * @param array $graph   Flat list of graph nodes.
	 * @param int   $post_id Post ID.
	 * @return int|string|null
	 */
	public static function main_review_index( array $graph, $post_id ) {
		$main_id   = self::single_main_entity( $graph );
		$is_review = 'Review' === (string) get_post_meta( (int) $post_id, AIInit::TYPE_META_KEY, true );
		foreach ( $graph as $i => $node ) {
			if ( ! is_array( $node ) || ! self::has_type( $node, self::REVIEW_TYPES ) ) {
				continue;
			}
			if ( '' !== $main_id ? ( isset( $node['@id'] ) && $node['@id'] === $main_id ) : $is_review ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Replace every { "@id": dropped } reference with the opaque author @id
	 * (or remove it when $new is '').
	 *
	 * @param array                $value Graph value.
	 * @param array<string, bool>  $drop  Dropped @ids.
	 * @param string               $new   Replacement @id, or '' to remove.
	 * @return array
	 */
	private static function replace_refs( array $value, array $drop, $new ) {
		$list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		foreach ( $value as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( 1 === count( $item ) && isset( $item['@id'] ) && is_string( $item['@id'] ) && isset( $drop[ $item['@id'] ] ) ) {
				if ( '' === $new ) {
					unset( $value[ $key ] );
				} else {
					$value[ $key ] = [ '@id' => $new ];
				}
				continue;
			}
			$value[ $key ] = self::replace_refs( $item, $drop, $new );
		}

		// A list stays a JSON array after a reference is removed.
		return $list ? array_values( $value ) : $value;
	}

	/**
	 * Guard one value: lists element by element, nodes by type, then their
	 * nested values.
	 *
	 * @param mixed $value   Graph value.
	 * @param array $context Guard context (by reference: collects dropped @ids).
	 * @param bool  $main    Whether the value is the post's main Review node.
	 * @param bool  $top     Whether the value is a top-level graph node.
	 * @return mixed
	 */
	private static function walk( $value, array &$context, $main = false, $top = false ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $key => $item ) {
			if ( 'author' === $key || 'review' === $key || 'creator' === $key || ! is_array( $item ) ) {
				continue;
			}
			$value[ $key ] = self::walk( $item, $context );
		}

		// `creator` of the post's own content node is the post author. A
		// creator elsewhere (a product's maker, a cited work) is left unchanged.
		if ( $top && array_key_exists( 'creator', $value ) && ( $main || self::has_type( $value, self::AUTHOR_TYPES ) ) ) {
			$creator = self::main_author( $value['creator'], $context );
			if ( null === $creator ) {
				unset( $value['creator'] );
			} else {
				$value['creator'] = $creator;
			}
		} elseif ( isset( $value['creator'] ) && is_array( $value['creator'] ) ) {
			$value['creator'] = self::walk( $value['creator'], $context );
		}

		if ( array_key_exists( 'author', $value ) && self::has_type( $value, self::REVIEW_TYPES ) ) {
			$author = self::review_node_author( $value, $context, $main );
			if ( null === $author ) {
				unset( $value['author'] );
			} else {
				$value['author'] = $author;
			}
		} elseif ( array_key_exists( 'author', $value ) && self::has_type( $value, self::AUTHOR_TYPES ) ) {
			$author = self::main_author( $value['author'], $context );
			if ( null === $author ) {
				unset( $value['author'] );
			} else {
				$value['author'] = $author;
			}
		}

		// Review authors under any node (a site-level LocalBusiness too).
		if ( isset( $value['review'] ) && is_array( $value['review'] ) ) {
			$value['review'] = self::review_authors( $value['review'], $context );
		}

		return $value;
	}

	/**
	 * Author of a Review node outside a `review` property: the matching
	 * approved review's author; else the post author when it is the post's
	 * main Review; else "Anonymous". Null drops the author.
	 *
	 * @param array $review  Review node.
	 * @param array $context Guard context (by reference: collects dropped @ids).
	 * @param bool  $main    Whether the node is the post's main Review.
	 * @return array|null
	 */
	private static function review_node_author( array $review, array &$context, $main ) {
		$comment = self::matching_review( $review, $context['post_id'] );
		if ( $comment ) {
			self::drop_person_ref( $review['author'], $context );
			return SchemaFns::get_review_author_person( $comment );
		}

		if ( $main ) {
			return self::main_author( $review['author'], $context );
		}

		self::drop_person_ref( $review['author'], $context );

		return [ '@type' => 'Person', 'name' => __( 'Anonymous', 'review-schema' ) ];
	}

	/**
	 * A reviewer given as an @id reference to a top-level Person node (not the
	 * site's own entity): drop that node, so the name the AI wrote is not kept.
	 *
	 * @param mixed $author  Review author value.
	 * @param array $context Guard context (by reference: collects dropped reviewer @ids).
	 * @return void
	 */
	private static function drop_person_ref( $author, array &$context ) {
		if ( ! is_array( $author ) || ! isset( $author['@id'] ) || ! is_string( $author['@id'] ) || $author['@id'] === $context['site_id'] ) {
			return;
		}
		foreach ( $context['graph'] as $node ) {
			if ( is_array( $node ) && isset( $node['@id'] ) && $node['@id'] === $author['@id'] && self::has_type( $node, [ 'Person' ] ) ) {
				$context['drop_reviewer'][ $author['@id'] ] = true;
				return;
			}
		}
	}

	/**
	 * The WebPage's mainEntity @id when it names exactly one node, else ''.
	 *
	 * @param array $graph Flat graph.
	 * @return string
	 */
	private static function single_main_entity( array $graph ) {
		foreach ( $graph as $node ) {
			if ( ! is_array( $node ) || ! isset( $node['mainEntity'] ) || ! is_array( $node['mainEntity'] ) || ! self::has_type( $node, [ 'WebPage', 'ItemPage', 'AboutPage', 'ContactPage', 'ProfilePage', 'CollectionPage', 'MedicalWebPage', 'CheckoutPage', 'SearchResultsPage' ] ) ) {
				continue;
			}
			$main = $node['mainEntity'];
			if ( isset( $main[0] ) && 1 === count( $main ) ) {
				$main = $main[0];
			}

			return is_array( $main ) && isset( $main['@id'] ) && is_string( $main['@id'] ) ? $main['@id'] : '';
		}

		return '';
	}

	/**
	 * The guarded main author value, or null to drop it.
	 *
	 * @param mixed $author  Author value (Person, name, list, or @id reference).
	 * @param array $context Guard context.
	 * @return mixed
	 */
	private static function main_author( $author, array &$context ) {
		// A list: keep an organization list as is, else the single post author.
		if ( is_array( $author ) && array_keys( $author ) === range( 0, count( $author ) - 1 ) ) {
			$people = array_filter( $author, static fn( $a ) => ! ( is_array( $a ) && self::has_type( $a, self::ORG_TYPES ) && ! self::has_type( $a, [ 'Person' ] ) ) );
			if ( [] === $people ) {
				return $author;
			}
			return self::main_author( reset( $people ), $context );
		}

		// An organization author (a Person that also claims an org type is a Person).
		if ( is_array( $author ) && self::has_type( $author, self::ORG_TYPES ) && ! self::has_type( $author, [ 'Person' ] ) ) {
			return $author;
		}

		// An @id reference only: resolve it. The site's own entity (a site of
		// type Person, or the organization) and other non-Person entities are
		// kept; a Person reference becomes the embedded safe author.
		if ( is_array( $author ) && isset( $author['@id'] ) && is_string( $author['@id'] ) && 1 === count( $author ) ) {
			if ( '' !== $context['site_id'] && $author['@id'] === $context['site_id'] ) {
				return $author;
			}
			$target = null;
			foreach ( $context['graph'] as $node ) {
				if ( is_array( $node ) && isset( $node['@id'] ) && $node['@id'] === $author['@id'] ) {
					$target = $node;
					break;
				}
			}
			if ( is_array( $target ) && ! self::has_type( $target, [ 'Person' ] ) ) {
				return $author;
			}
			if ( is_array( $target ) ) {
				$context['drop'][ $author['@id'] ] = true;
			}
			return self::guard_person( is_array( $target ) ? $target : [], $context['author_id'] );
		}

		return self::guard_person( is_array( $author ) ? $author : [], $context['author_id'] );
	}

	/**
	 * The post author as a Person from WordPress data, or null: opaque @id,
	 * safe name, the AI's url only when it equals the safe URL (else the safe
	 * URL or none), and only PERSON_KEEP properties of the AI's node.
	 *
	 * @param array $person    AI Person node.
	 * @param int   $author_id Post author user ID.
	 * @return array|null
	 */
	private static function guard_person( array $person, $author_id ) {
		$name = $author_id > 0 ? SchemaFns::get_author_schema_name( $author_id ) : '';
		if ( '' === $name ) {
			return null;
		}

		$safe_url = SchemaFns::get_author_schema_url( $author_id );
		$ai_url   = isset( $person['url'] ) && is_string( $person['url'] ) ? $person['url'] : '';
		$url      = '' !== $safe_url && untrailingslashit( $ai_url ) === untrailingslashit( $safe_url ) ? $ai_url : $safe_url;

		$out = [
			'@type' => 'Person',
			'@id'   => SchemaFns::get_author_schema_id( $author_id ),
			'name'  => $name,
		];
		if ( '' !== $url ) {
			$out['url'] = $url;
		}
		foreach ( self::PERSON_KEEP as $key ) {
			if ( isset( $person[ $key ] ) && is_string( $person[ $key ] ) && '' !== trim( $person[ $key ] ) ) {
				$out[ $key ] = wp_strip_all_tags( $person[ $key ] );
			}
		}
		$same_as = SchemaFns::get_author_same_as( $author_id );
		if ( $same_as ) {
			$out['sameAs'] = $same_as;
		}

		return $out;
	}

	/**
	 * Review nodes with privacy-safe author names.
	 *
	 * @param array $reviews Review node or list of review nodes.
	 * @param array $context Guard context (by reference: collects dropped @ids).
	 * @return array
	 */
	private static function review_authors( array $reviews, array &$context ) {
		$single  = array_keys( $reviews ) !== range( 0, count( $reviews ) - 1 );
		$reviews = $single ? [ $reviews ] : $reviews;

		foreach ( $reviews as $i => $review ) {
			if ( ! is_array( $review ) ) {
				continue;
			}
			// Nested values (an itemReviewed that is itself a Review, its own
			// `review` list) get the same guard.
			foreach ( $review as $key => $item ) {
				if ( 'author' !== $key && is_array( $item ) ) {
					$reviews[ $i ][ $key ] = self::walk( $item, $context );
				}
			}
			if ( ! array_key_exists( 'author', $review ) ) {
				continue;
			}
			self::drop_person_ref( $review['author'], $context );
			$reviews[ $i ]['author'] = self::review_author_person( $review, $context['post_id'] );
		}

		return $single ? $reviews[0] : $reviews;
	}

	/**
	 * Author Person for one AI review node: the matching approved review of
	 * this post (by text, then by name) — its safe name and eligible url
	 * (SchemaFns::get_review_author_person()) — else "Anonymous" with no url.
	 *
	 * @param array $review  Review node.
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	private static function review_author_person( array $review, $post_id ) {
		$comment = self::matching_review( $review, $post_id );

		return $comment ? SchemaFns::get_review_author_person( $comment ) : [
			'@type' => 'Person',
			'name'  => __( 'Anonymous', 'review-schema' ),
		];
	}

	/**
	 * The approved review of this post an AI review node quotes (by text,
	 * then by name), or null.
	 *
	 * @param array $review  Review node.
	 * @param int   $post_id Post ID.
	 * @return \WP_Comment|null
	 */
	private static function matching_review( array $review, $post_id ) {
		$body = isset( $review['reviewBody'] ) && is_string( $review['reviewBody'] ) ? self::norm( $review['reviewBody'] ) : '';
		$name = '';
		if ( isset( $review['author'] ) ) {
			$name = is_string( $review['author'] ) ? $review['author'] : ( is_array( $review['author'] ) && isset( $review['author']['name'] ) && is_string( $review['author']['name'] ) ? $review['author']['name'] : '' );
		}
		$name = self::norm( $name );

		$by_name = null;
		foreach ( self::post_reviews( $post_id ) as $row ) {
			if ( '' !== $body && $row[1] === $body ) {
				return $row[0];
			}
			if ( null === $by_name && '' !== $name && $row[2] === $name ) {
				$by_name = $row[0];
			}
		}

		return $by_name;
	}

	/**
	 * Approved review comments of a post, normalized once (request cache,
	 * bounded to CACHE_POSTS posts).
	 *
	 * @param int $post_id Post ID.
	 * @return array[] [ comment, normalized body, normalized author name ].
	 */
	private static function post_reviews( $post_id ) {
		if ( ! isset( self::$reviews[ $post_id ] ) ) {
			if ( count( self::$reviews ) >= self::CACHE_POSTS ) {
				self::$reviews = [];
			}
			$rows     = [];
			$comments = get_comments(
				[
					'post_id' => $post_id,
					'type'    => 'review',
					'status'  => 'approve',
					'number'  => 200,
				]
			);
			foreach ( is_array( $comments ) ? $comments : [] as $comment ) {
				$rows[] = [ $comment, self::norm( $comment->comment_content ), self::norm( $comment->comment_author ) ];
			}
			self::$reviews[ $post_id ] = $rows;
		}

		return self::$reviews[ $post_id ];
	}

	/**
	 * The site's own entity @id (Organization / Person), or ''.
	 *
	 * @return string
	 */
	private static function site_entity_id() {
		$data = AIInit::getEntityData();

		return isset( $data['entity_id'] ) && is_string( $data['entity_id'] ) ? $data['entity_id'] : '';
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

	/**
	 * Comparable plain text: tags stripped, whitespace collapsed, lower case.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function norm( $text ) {
		return strtolower( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) ) );
	}
}
