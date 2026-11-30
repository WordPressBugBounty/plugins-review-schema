<?php
/**
 * Date Modified Sync.
 *
 * AI-generated schema is stored once and rendered many times, so any
 * `dateModified` the AI (or an editor) wrote goes stale as soon as the post
 * is updated. This replaces every existing scalar `dateModified` in the AI
 * graph, at any depth and on any type, with the post's live modification
 * date — the same source the WebPage node uses. It never adds the property
 * and never touches stored meta: the change exists only in the rendered graph.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DateModifiedSync
 *
 * Keeps existing `dateModified` values in the AI schema graph in sync with
 * the post's modification date at render time.
 */
class DateModifiedSync {

	use SingletonTrait;

	/**
	 * Filter priority on the AI graph filter.
	 *
	 * Runs after every node-producing callback (FAQ, media, Pro injectors and
	 * normalizers), DuplicateEntityFilter at 101 and NullValueStripper at 102,
	 * so injected nodes are covered and keys stripped as null stay absent.
	 */
	const PRIORITY = 103;

	/**
	 * Property synchronized with the post modification date.
	 */
	const PROPERTY = 'dateModified';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'filter_graph' ], self::PRIORITY, 2 );
	}

	/**
	 * Filter callback — replace existing `dateModified` values in the graph.
	 *
	 * @param array $schema_graph_list The AI schema graph list.
	 * @param int   $post_id           Post being rendered.
	 *
	 * @return array Graph with synchronized dates, or the input unchanged.
	 */
	public function filter_graph( $schema_graph_list, $post_id = 0 ) {
		$post_id = absint( $post_id );

		if ( ! is_array( $schema_graph_list ) || ! $post_id ) {
			return $schema_graph_list;
		}

		/**
		 * Whether to sync existing AI schema `dateModified` values with the post modification date.
		 *
		 * @param bool $enabled Default true.
		 * @param int  $post_id Post being rendered.
		 */
		if ( ! apply_filters( 'rtrs_ai_sync_date_modified', true, $post_id ) ) {
			return $schema_graph_list;
		}

		$date = self::get_modified_date( $post_id );

		if ( null === $date ) {
			return $schema_graph_list;
		}

		return self::replace_dates( $schema_graph_list, $date );
	}

	/**
	 * Get the post modification date in the WebPage node's format.
	 *
	 * Uses get_the_modified_date( 'c' ) — the source SchemaRenderer uses for
	 * the WebPage node — and accepts it only if it is a complete ISO 8601
	 * date-time ('c' === DATE_ATOM), so a missing post or zero date yields null.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string|null ISO 8601 date, or null when unavailable or invalid.
	 */
	private static function get_modified_date( $post_id ) {
		$date = get_the_modified_date( 'c', $post_id );

		if ( ! is_string( $date ) || '' === $date ) {
			return null;
		}

		$parsed = \DateTimeImmutable::createFromFormat( DATE_ATOM, $date );

		if ( ! $parsed || $parsed->format( DATE_ATOM ) !== $date ) {
			return null;
		}

		return $date;
	}

	/**
	 * Recursively replace scalar `dateModified` values in place.
	 *
	 * Existing keys are reassigned, never added or removed, so key order and
	 * list indexes are preserved. Non-scalar `dateModified` values are left
	 * as they are.
	 *
	 * @param array  $value Array to walk.
	 * @param string $date  Replacement date.
	 *
	 * @return array
	 */
	private static function replace_dates( array $value, $date ) {
		foreach ( $value as $key => $item ) {
			if ( self::PROPERTY === $key && is_scalar( $item ) ) {
				$value[ $key ] = $date;
			} elseif ( is_array( $item ) ) {
				$value[ $key ] = self::replace_dates( $item, $date );
			}
		}

		return $value;
	}
}
