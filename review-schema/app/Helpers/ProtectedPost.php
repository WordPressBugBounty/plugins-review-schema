<?php
/**
 * Password-protected posts: what their public schema may contain.
 *
 * @package Rtrs\Helpers
 */

namespace Rtrs\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A post with a password is "protected" for every visitor, also one who has
 * entered the password: a page cache would otherwise store the unlocked
 * output and serve it to everyone. So the check is the stored password, not
 * post_password_required().
 *
 * Applied at render time only. Stored schema, FAQ, reviews and the meta
 * description are never changed; removing the password restores the normal
 * output.
 */
class ProtectedPost {

	/**
	 * Print only the safe basics (through the filter).
	 */
	const MODE_BASIC = 'basic';

	/**
	 * Print no schema for the post (default; Developer 2026-11-11).
	 */
	const MODE_NONE = 'none';

	/**
	 * Print the normal output (behaviour before this gate existed).
	 */
	const MODE_FULL = 'full';

	/**
	 * Properties kept on a node in basic mode.
	 */
	const ALLOWED_KEYS = [ '@context', '@type', '@id', 'name', 'headline', 'url', 'mainEntityOfPage', 'datePublished', 'dateModified', 'author', 'publisher', 'image', 'logo' ];

	/**
	 * Properties kept on a nested reference (author, publisher, image, page).
	 */
	const REFERENCE_KEYS = [ '@type', '@id', 'name', 'url', 'logo', 'contentUrl', 'width', 'height' ];

	/**
	 * Node types dropped in basic mode: they exist only to carry content.
	 */
	const DROPPED_TYPES = [ 'FAQPage', 'QAPage', 'Question', 'Answer', 'HowTo', 'HowToStep', 'HowToSection', 'Review', 'AggregateRating' ];

	/**
	 * Content properties removed from another plugin's graph (strip_content()).
	 */
	const CONTENT_KEYS = [ 'description', 'articleBody', 'text', 'abstract', 'keywords', 'reviewBody', 'review', 'reviews', 'aggregateRating', 'step', 'acceptedAnswer', 'suggestedAnswer', 'recipeInstructions', 'recipeIngredient', 'transcript', 'qualifications', 'responsibilities', 'educationRequirements', 'experienceRequirements' ];

	/**
	 * Node types strip_content() leaves whole: built from site settings and
	 * titles / URLs, not from the post. Person and Organization nodes are
	 * stripped too: a plugin may build them from the post.
	 */
	const SITE_TYPES = [ 'WebSite', 'BreadcrumbList' ];

	/**
	 * Properties kept on a breadcrumb item (titles and URLs only).
	 */
	const BREADCRUMB_ITEM_KEYS = [ '@type', 'position', 'name', 'item' ];

	/**
	 * Whether the post has a password.
	 *
	 * @param int|\WP_Post|null $post Post or ID.
	 * @return bool
	 */
	public static function is_protected( $post ) {
		$post = get_post( $post );

		return $post instanceof \WP_Post && ! empty( $post->post_password );
	}

	/**
	 * Output mode for a post: full for unprotected posts, else the filtered
	 * mode (none by default). The single decision for every public schema
	 * output of a password-protected post (Functions::is_schema_protected()
	 * reads it).
	 *
	 * @param int|\WP_Post|null $post Post or ID.
	 * @return string One of the MODE_* constants.
	 */
	public static function mode( $post ) {
		$post = get_post( $post );
		if ( ! self::is_protected( $post ) ) {
			return self::MODE_FULL;
		}

		return self::filtered_mode( $post );
	}

	/**
	 * The filtered output mode of a post the caller already knows has a
	 * password (none by default; unknown values → none).
	 *
	 * @param \WP_Post|object $post Post object with a password.
	 * @return string One of the MODE_* constants.
	 */
	public static function filtered_mode( $post ) {
		/**
		 * Filters how a password-protected post's schema prints.
		 *
		 * @param string   $mode 'none' (no schema from SchemaEngine AI, default), 'basic' (safe basics) or 'full' (normal output).
		 * @param \WP_Post $post The protected post.
		 */
		$mode = apply_filters( 'rtrs_protected_post_schema_mode', self::MODE_NONE, $post );

		return in_array( $mode, [ self::MODE_BASIC, self::MODE_NONE, self::MODE_FULL ], true ) ? $mode : self::MODE_NONE;
	}

	/**
	 * What a password-protected post prints, for the editor panels and the MCP
	 * post tools ('' when the post has no password).
	 *
	 * @param int|\WP_Post|null $post Post or ID.
	 * @return string
	 */
	public static function notice( $post ) {
		if ( ! self::is_protected( $post ) ) {
			return '';
		}
		$mode = self::mode( $post );
		if ( self::MODE_BASIC === $mode ) {
			return __( 'Password-protected: only basic schema (no content) is printed while the post has a password. Saved schema is kept.', 'review-schema' );
		}
		if ( self::MODE_FULL === $mode ) {
			return __( 'Password-protected: the full schema is printed (the rtrs_protected_post_schema_mode filter is set to full).', 'review-schema' );
		}

		return __( 'Password-protected: no schema is printed while the post has a password. Saved schema is kept and prints again when the password is removed.', 'review-schema' );
	}

	/**
	 * The graph to print for a post: unchanged, basics only, or empty.
	 *
	 * @param array             $nodes Schema node list (@graph).
	 * @param int|\WP_Post|null $post  Post or ID.
	 * @return array
	 */
	public static function filter_graph( $nodes, $post ) {
		if ( ! is_array( $nodes ) ) {
			return [];
		}

		$mode = self::mode( $post );
		if ( self::MODE_FULL === $mode ) {
			return $nodes;
		}
		if ( self::MODE_NONE === $mode ) {
			return [];
		}

		$out = [];
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || self::has_type( $node, self::DROPPED_TYPES ) ) {
				continue;
			}
			$node = self::has_type( $node, [ 'BreadcrumbList' ] ) ? self::breadcrumb( $node ) : self::basic_node( $node );
			if ( array_diff( array_keys( $node ), [ '@context', '@type', '@id' ] ) ) {
				$out[] = $node; // Nodes left with no property beyond their identity are dropped.
			}
		}

		return $out;
	}

	/**
	 * Another plugin's graph (a list, or an array keyed by node name) with its
	 * structure kept and every content field removed: CONTENT_KEYS at any
	 * depth, FAQ / Q&A / HowTo / review nodes, and those types on multi-typed
	 * nodes (e.g. WebPage + FAQPage) with their mainEntity. Site-level nodes
	 * (SITE_TYPES) are left whole. Keys of a keyed graph are kept.
	 *
	 * @param array $nodes Graph nodes.
	 * @return array
	 */
	public static function strip_content( array $nodes ) {
		// Objects from other plugins' callbacks become arrays, so their content
		// is stripped too (and no object reaches a string comparison).
		$plain = json_decode( (string) wp_json_encode( $nodes ), true );
		$nodes = is_array( $plain ) ? $plain : $nodes;
		$list  = wp_is_numeric_array( $nodes );
		$out  = [];
		foreach ( $nodes as $key => $node ) {
			if ( ! is_array( $node ) ) {
				$out[ $key ] = $node;
				continue;
			}
			$types = self::types( $node );
			$kept  = array_values( array_diff( $types, self::DROPPED_TYPES ) );
			if ( $types && ! $kept ) {
				continue; // Only content types (FAQPage, Question, Review, …).
			}
			if ( count( $kept ) !== count( $types ) ) {
				$node['@type'] = 1 === count( $kept ) ? $kept[0] : $kept;
				unset( $node['mainEntity'] );
			}
			$out[ $key ] = self::has_type( $node, self::SITE_TYPES ) ? $node : self::strip_value( $node );
		}

		return $list ? array_values( $out ) : $out;
	}

	/**
	 * A value with content properties and content-typed children removed.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function strip_value( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$list = wp_is_numeric_array( $value );
		foreach ( $value as $key => $child ) {
			if ( ! $list && in_array( $key, self::CONTENT_KEYS, true ) ) {
				unset( $value[ $key ] );
				continue;
			}
			if ( is_array( $child ) && self::types( $child ) && ! array_diff( self::types( $child ), self::DROPPED_TYPES ) ) {
				unset( $value[ $key ] );
				continue;
			}
			$value[ $key ] = self::strip_value( $child );
		}

		return $list ? array_values( $value ) : $value;
	}

	/**
	 * A node reduced to the allowed properties.
	 *
	 * @param array $node Schema node.
	 * @return array
	 */
	private static function basic_node( array $node ) {
		$out = [];
		foreach ( self::ALLOWED_KEYS as $key ) {
			if ( ! array_key_exists( $key, $node ) ) {
				continue;
			}
			$out[ $key ] = in_array( $key, [ 'author', 'publisher', 'image', 'logo', 'mainEntityOfPage' ], true ) ? self::reference( $node[ $key ] ) : self::scalar( $node[ $key ] );
		}

		return array_filter(
			$out,
			static function ( $value ) {
				return null !== $value && [] !== $value;
			}
		);
	}

	/**
	 * A breadcrumb list with each item reduced to position, name and URL.
	 *
	 * @param array $node BreadcrumbList node.
	 * @return array
	 */
	private static function breadcrumb( array $node ) {
		$out = array_intersect_key( $node, array_flip( [ '@context', '@type', '@id' ] ) );
		foreach ( (array) ( $node['itemListElement'] ?? [] ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$row = [];
			foreach ( self::BREADCRUMB_ITEM_KEYS as $key ) {
				if ( array_key_exists( $key, $item ) ) {
					$row[ $key ] = 'item' === $key ? self::reference( $item[ $key ] ) : self::scalar( $item[ $key ] );
				}
			}
			$out['itemListElement'][] = $row;
		}

		return $out;
	}

	/**
	 * A nested reference (or a list of them) reduced to identity fields.
	 *
	 * @param mixed $value Reference value.
	 * @return mixed
	 */
	private static function reference( $value ) {
		if ( ! is_array( $value ) ) {
			return self::scalar( $value );
		}
		if ( wp_is_numeric_array( $value ) ) {
			return array_values( array_filter( array_map( [ __CLASS__, 'reference' ], $value ) ) );
		}

		$out = [];
		foreach ( self::REFERENCE_KEYS as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				$out[ $key ] = 'logo' === $key ? self::reference( $value[ $key ] ) : self::scalar( $value[ $key ] );
			}
		}

		return array_filter(
			$out,
			static function ( $item ) {
				return null !== $item && [] !== $item;
			}
		);
	}

	/**
	 * A scalar or a list of scalars (e.g. @type arrays); anything else is dropped.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function scalar( $value ) {
		if ( is_scalar( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) && wp_is_numeric_array( $value ) ) {
			return array_values( array_filter( $value, 'is_scalar' ) );
		}

		return null;
	}

	/**
	 * Whether a node has one of the given types.
	 *
	 * @param array $node  Schema node.
	 * @param array $types Type names.
	 * @return bool
	 */
	private static function has_type( array $node, array $types ) {
		return (bool) array_intersect( self::types( $node ), $types );
	}

	/**
	 * A node's @type values (strings only).
	 *
	 * @param array $node Schema node.
	 * @return string[]
	 */
	private static function types( array $node ) {
		return array_values( array_filter( (array) ( $node['@type'] ?? [] ), 'is_string' ) );
	}
}
