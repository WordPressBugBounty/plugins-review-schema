<?php
/**
 * One FAQPage per page, and only a visible one (task 4b.2).
 *
 * The last pass on both schema graphs (rtrs_schema_graph_data and
 * rtrs_ai_schema_before_render, after every other filter): the FAQ producers
 * (FAQ block, Elementor, Divi, the saved FAQ, the Schema tab) mark their
 * FAQPage node with its source (FaqSources::MARKER); this pass keeps the
 * node of the best visible source (FaqSources::allowed()) and drops every
 * other FAQPage — unmarked ones (AI / client schema), nested ones, list-typed
 * ones (["FAQPage"]) and the FAQPage part of a multi-typed node (the other
 * type is kept, its Question mainEntity dropped). References to a dropped
 * FAQPage point at the kept one, or are removed. Like DuplicateEntityFilter
 * for business entities, in one place.
 *
 * strip() and contains() are used by the save paths too (RestApi, Pro
 * update-saved-schema): FAQs are saved with save-faq, not inside the schema.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqPageFilter
 */
class FaqPageFilter {

	use SingletonTrait;

	/** After every other graph filter. */
	const PRIORITY = PHP_INT_MAX;

	/** Most levels walked inside a node. */
	const MAX_DEPTH = 64;

	/**
	 * The source whose FAQPage was kept, per post, from the last resolve()
	 * in this request ('' when none printed). Read by FaqSources::printed_info().
	 *
	 * @var array<int, string>
	 */
	private static $winners = [];

	/**
	 * The FAQ source kept for a post in this request (FaqSources::BLOCK,
	 * ELEMENTOR, DIVI, META or "schema_tab:{row}"), '' when no FAQPage was
	 * kept, null when the post's schema was not resolved in this request.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	public static function winner( $post_id ) {
		return self::$winners[ (int) $post_id ] ?? null;
	}

	/**
	 * Hooks.
	 */
	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
		// First: no incoming node (stored AI / client schema) carries a source
		// marker — only the producers that run later set it.
		add_filter( 'rtrs_schema_graph_data', [ $this, 'unmark_graph' ], PHP_INT_MIN );
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'unmark_graph' ], PHP_INT_MIN );
		add_filter( 'rtrs_schema_graph_data', [ $this, 'resolve_graph' ], self::PRIORITY, 2 );
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'resolve_graph' ], self::PRIORITY, 2 );
	}

	/**
	 * Remove source markers from the nodes a graph starts with.
	 *
	 * @param mixed $graph Graph nodes.
	 * @return mixed
	 */
	public function unmark_graph( $graph ) {
		if ( ! is_array( $graph ) ) {
			return $graph;
		}
		foreach ( $graph as $i => $node ) {
			if ( is_array( $node ) ) {
				unset( $graph[ $i ][ FaqSources::MARKER ] );
			}
		}

		return $graph;
	}

	/**
	 * The message for FAQPage sent inside schema.
	 *
	 * @return string
	 */
	public static function message() {
		return __( 'FAQs are saved with schemaengine-save-faq, not inside the schema.', 'review-schema' );
	}

	/**
	 * Keep the winning FAQPage, drop the rest.
	 *
	 * @param mixed $graph   Graph nodes.
	 * @param int   $post_id Post ID.
	 * @return mixed
	 */
	public function resolve_graph( $graph, $post_id = 0 ) {
		if ( ! is_array( $graph ) ) {
			return $graph;
		}

		return self::resolve( $graph, (int) $post_id );
	}

	/**
	 * The graph with at most one FAQPage: the marked node of the first source
	 * in FaqSources::allowed().
	 *
	 * @param array $graph   Graph nodes.
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	public static function resolve( array $graph, $post_id ) {
		$allowed    = $post_id ? FaqSources::allowed( $post_id ) : [];
		$candidates = [];
		$dropped    = [];
		$out        = [];
		foreach ( $graph as $node ) {
			if ( ! is_array( $node ) ) {
				$out[] = $node;
				continue;
			}
			$types = self::types( $node );
			if ( self::has_faq( $types ) && 1 === count( $types ) ) {
				$source = isset( $node[ FaqSources::MARKER ] ) && is_string( $node[ FaqSources::MARKER ] ) ? $node[ FaqSources::MARKER ] : '';
				unset( $node[ FaqSources::MARKER ] );
				if ( '' !== $source && in_array( $source, $allowed, true ) ) {
					$candidates[] = [ count( $out ), $source ];
					$out[]        = self::strip_nested( $node, 0, $dropped, true );
				} else {
					self::note_id( $node, $dropped );
				}
				continue;
			}
			unset( $node[ FaqSources::MARKER ] );
			$out[] = self::strip_nested( $node, 0, $dropped );
		}

		// The winner: the first allowed source that produced a node.
		$keep        = null;
		$keep_source = '';
		foreach ( $allowed as $source ) {
			foreach ( $candidates as $c ) {
				if ( $c[1] === $source ) {
					$keep        = $c[0];
					$keep_source = $source;
					break 2;
				}
			}
		}
		if ( $post_id ) {
			self::$winners[ (int) $post_id ] = $keep_source;
		}
		foreach ( $candidates as $c ) {
			if ( $c[0] !== $keep ) {
				self::note_id( $out[ $c[0] ], $dropped );
				$out[ $c[0] ] = null;
			}
		}
		$keep_id = null !== $keep && isset( $out[ $keep ]['@id'] ) && is_string( $out[ $keep ]['@id'] ) ? $out[ $keep ]['@id'] : '';
		unset( $dropped[ $keep_id ] );
		$out = array_values( array_filter( $out, static fn( $n ) => null !== $n ) );

		return $dropped ? self::repoint( $out, $dropped, $keep_id ) : $out;
	}

	/**
	 * Every FAQPage removed from a schema list (top-level, nested, list-typed;
	 * the FAQPage part of a multi-typed node). For the save paths.
	 *
	 * @param array $nodes   Schema nodes.
	 * @param int   $removed FAQPage parts removed (by reference).
	 * @return array
	 */
	public static function strip( array $nodes, &$removed = 0 ) {
		$dropped = [];
		$out     = [];
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				$out[] = $node;
				continue;
			}
			$types = self::types( $node );
			if ( self::has_faq( $types ) && 1 === count( $types ) ) {
				self::note_id( $node, $dropped );
				++$removed;
				continue;
			}
			$out[] = self::strip_nested( $node, 0, $dropped, false, $removed );
		}

		return $dropped ? self::repoint( $out, $dropped, '' ) : $out;
	}

	/**
	 * Whether a value has a FAQPage anywhere (any @type form).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Depth.
	 * @return bool
	 */
	public static function contains( $value, $depth = 0 ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( $depth > self::MAX_DEPTH ) {
			return true; // Too deep to check: treated as FAQPage (fail closed).
		}
		if ( self::has_faq( self::types( $value ) ) ) {
			return true;
		}
		foreach ( $value as $v ) {
			if ( is_array( $v ) && self::contains( $v, $depth + 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a type names FAQPage: any case, also the full address
	 * (http(s)://schema.org/FAQPage) or the schema: prefix, spaces trimmed.
	 *
	 * @param mixed $type Type.
	 * @return bool
	 */
	public static function is_faq_type( $type ) {
		if ( ! is_string( $type ) ) {
			return false;
		}
		$type = strtolower( trim( wp_strip_all_tags( $type ) ) );
		$type = (string) preg_replace( '#^(?:https?://(?:www\.)?schema\.org/|schema:)#', '', $type );

		return 'faqpage' === $type;
	}

	/**
	 * Whether a type list has FAQPage.
	 *
	 * @param string[] $types Types.
	 * @return bool
	 */
	private static function has_faq( array $types ) {
		foreach ( $types as $type ) {
			if ( self::is_faq_type( $type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The string types of a node.
	 *
	 * @param array $node Node.
	 * @return string[]
	 */
	private static function types( array $node ) {
		if ( ! isset( $node['@type'] ) ) {
			return [];
		}

		return array_values( array_filter( (array) $node['@type'], 'is_string' ) );
	}

	/**
	 * A node without FAQPage inside it: nested FAQPage nodes removed, the
	 * FAQPage part of a multi-typed node dropped (and its Question
	 * mainEntity). The kept winner's own mainEntity stays.
	 *
	 * @param array $node     Node.
	 * @param int   $depth    Depth.
	 * @param array $dropped  Dropped @ids (by reference).
	 * @param bool  $is_faq   The node is the kept FAQPage itself.
	 * @param int   $removed  Removed count (by reference).
	 * @return array
	 */
	private static function strip_nested( array $node, $depth, array &$dropped, $is_faq = false, &$removed = 0 ) {
		if ( $depth > self::MAX_DEPTH ) {
			++$removed;
			return []; // Too deep to check: dropped (fail closed).
		}
		unset( $node[ FaqSources::MARKER ] ); // Never printed, at any depth.
		$types = self::types( $node );
		if ( ! $is_faq && self::has_faq( $types ) && count( $types ) > 1 ) {
			$rest          = array_values( array_filter( $types, static fn( $t ) => ! self::is_faq_type( $t ) ) );
			$node['@type'] = 1 === count( $rest ) ? $rest[0] : $rest;
			if ( isset( $node['mainEntity'] ) && self::is_questions( $node['mainEntity'] ) ) {
				unset( $node['mainEntity'] );
			}
			++$removed;
		}
		foreach ( $node as $key => $value ) {
			if ( ! is_array( $value ) || ( $is_faq && 'mainEntity' === $key ) ) {
				continue;
			}
			if ( isset( $value['@type'] ) ) {
				$vt = self::types( $value );
				if ( self::has_faq( $vt ) && 1 === count( $vt ) ) {
					self::note_id( $value, $dropped );
					unset( $node[ $key ] );
					++$removed;
					continue;
				}
				$node[ $key ] = self::strip_nested( $value, $depth + 1, $dropped, false, $removed );
				if ( [] === $node[ $key ] ) {
					unset( $node[ $key ] );
				}
				continue;
			}
			$list = [];
			$was  = wp_is_numeric_array( $value );
			foreach ( $value as $k => $item ) {
				if ( is_array( $item ) && isset( $item['@type'] ) ) {
					$it = self::types( $item );
					if ( self::has_faq( $it ) && 1 === count( $it ) ) {
						self::note_id( $item, $dropped );
						++$removed;
						continue;
					}
				}
				$list[ $k ] = is_array( $item ) ? self::strip_nested( $item, $depth + 1, $dropped, false, $removed ) : $item;
				if ( [] === $list[ $k ] && [] !== $item ) {
					unset( $list[ $k ] );
				}
			}
			if ( [] === $list && [] !== $value ) {
				unset( $node[ $key ] );
				continue;
			}
			$node[ $key ] = $was ? array_values( $list ) : $list;
		}

		return $node;
	}

	/**
	 * Whether a mainEntity value is FAQ questions.
	 *
	 * @param mixed $value mainEntity.
	 * @return bool
	 */
	private static function is_questions( $value ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		$items = isset( $value['@type'] ) ? [ $value ] : $value;
		foreach ( $items as $item ) {
			if ( is_array( $item ) && in_array( 'Question', self::types( $item ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remember a dropped node's @id.
	 *
	 * @param array $node    Node.
	 * @param array $dropped Dropped @ids (by reference).
	 * @return void
	 */
	private static function note_id( $node, array &$dropped ) {
		if ( is_array( $node ) && isset( $node['@id'] ) && is_string( $node['@id'] ) && '' !== $node['@id'] ) {
			$dropped[ $node['@id'] ] = true;
		}
	}

	/**
	 * References ({"@id": …}) to dropped FAQPage nodes point at the kept one,
	 * or are removed when none is kept; a list of references keeps each once.
	 *
	 * @param array  $value   Graph or part of it.
	 * @param array  $dropped Dropped @ids.
	 * @param string $keep_id The kept FAQPage @id ('' = none).
	 * @param int    $depth   Depth.
	 * @return array
	 */
	private static function repoint( array $value, array $dropped, $keep_id, $depth = 0 ) {
		if ( $depth > self::MAX_DEPTH ) {
			return $value;
		}
		$list = wp_is_numeric_array( $value );
		$seen = [];
		foreach ( $value as $key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( 1 === count( $item ) && isset( $item['@id'] ) && is_string( $item['@id'] ) && isset( $dropped[ $item['@id'] ] ) ) {
				if ( '' === $keep_id || ( $list && isset( $seen[ $keep_id ] ) ) ) {
					unset( $value[ $key ] );
					continue;
				}
				$value[ $key ] = [ '@id' => $keep_id ];
				$item          = $value[ $key ];
			} else {
				$value[ $key ] = self::repoint( $item, $dropped, $keep_id, $depth + 1 );
				if ( [] === $value[ $key ] && [] !== $item ) {
					unset( $value[ $key ] );
					continue;
				}
			}
			if ( $list && 1 === count( $item ) && isset( $item['@id'] ) && is_string( $item['@id'] ) ) {
				if ( isset( $seen[ $item['@id'] ] ) ) {
					unset( $value[ $key ] );
					continue;
				}
				$seen[ $item['@id'] ] = true;
			}
		}
		if ( $list ) {
			$value = array_values( $value );
		}

		return $value;
	}
}
