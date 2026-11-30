<?php
/**
 * Standard (non-AI) actions for analysis checks and suggestions.
 *
 * Adds an `id` to every check / suggestion and an `action` ({ label, target })
 * to every failing one, so the editor can take the author straight to the
 * field or content block to fix. Additive only: existing keys (label, status,
 * apply, …) are never changed, and nothing here calls AI or touches scores.
 *
 * Targets resolved by the editors (src/js/report-actions.js):
 *   meta_description  SchemaEngine AI Meta Description field.
 *   post_title        Post title.
 *   block             Content block matching `text` or following `heading`.
 *   content           Post content (first block / editor body).
 *
 * @package Rtrs\Modules\Seo\Analysis
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Analysis;

use Rtrs\Modules\Seo\Admin\SeoDescriptionField;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CheckActions
 */
class CheckActions {

	/**
	 * Criteria whose failures are not fixed in the post content.
	 */
	const NON_CONTENT_CRITERIA = [ 'title_meta', 'page_performance' ];

	/**
	 * Decorate a channel's checks and suggestions with ids and standard actions.
	 *
	 * @param array $channel Channel object (seo|aeo|geo).
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	public static function decorate( $channel, $post_id ) {
		if ( ! is_array( $channel ) || empty( $channel['criteria'] ) || ! is_array( $channel['criteria'] ) ) {
			return $channel;
		}

		$prefix  = isset( $channel['key'] ) ? sanitize_key( $channel['key'] ) : 'channel';
		$targets = self::available_targets( (int) $post_id );

		foreach ( $channel['criteria'] as $ci => $criterion ) {
			if ( ! empty( $criterion['locked'] ) || empty( $criterion['checks'] ) || ! is_array( $criterion['checks'] ) ) {
				continue;
			}
			$ckey = isset( $criterion['key'] ) ? sanitize_key( $criterion['key'] ) : (string) $ci;

			foreach ( $criterion['checks'] as $i => $check ) {
				$channel['criteria'][ $ci ]['checks'][ $i ] = self::decorate_row( $check, $prefix . '.' . $ckey . '.' . $i, $ckey, $targets );
			}
		}

		if ( ! empty( $channel['suggestions'] ) && is_array( $channel['suggestions'] ) ) {
			foreach ( $channel['suggestions'] as $i => $suggestion ) {
				$channel['suggestions'][ $i ] = self::decorate_row( $suggestion, $prefix . '.suggestion.' . $i, '', $targets );
			}
		}

		return $channel;
	}

	/**
	 * Add an id and (for failing rows) a resolvable standard action.
	 *
	 * @param array  $row      Check or suggestion row.
	 * @param string $id       Fallback id.
	 * @param string $ckey     Criterion key ('' for suggestions).
	 * @param array  $targets  Field targets usable on this post.
	 * @return array
	 */
	private static function decorate_row( $row, $id, $ckey, array $targets ) {
		if ( ! is_array( $row ) ) {
			return $row;
		}
		if ( empty( $row['id'] ) ) {
			$row['id'] = $id;
		}

		if ( isset( $row['status'] ) && 'pass' === $row['status'] ) {
			unset( $row['action'] );
			return $row;
		}

		if ( empty( $row['action'] ) ) {
			$action = self::from_apply( isset( $row['apply'] ) && is_array( $row['apply'] ) ? $row['apply'] : [] );
			if ( null === $action && '' !== $ckey && ! in_array( $ckey, self::NON_CONTENT_CRITERIA, true ) ) {
				$action = self::make( __( 'Edit content', 'review-schema' ), 'content' );
			}
			if ( null !== $action ) {
				$row['action'] = $action;
			}
		}

		// Field targets the post cannot offer (e.g. another plugin owns the description).
		if ( isset( $row['action']['target'] ) && isset( $targets[ $row['action']['target'] ] ) && ! $targets[ $row['action']['target'] ] ) {
			unset( $row['action'] );
		}

		return $row;
	}

	/**
	 * Map an "AI apply" hint to the equivalent standard action.
	 *
	 * @param array $apply Apply hint.
	 * @return array|null
	 */
	private static function from_apply( array $apply ) {
		$target = isset( $apply['target'] ) ? (string) $apply['target'] : '';
		if ( '' === $target ) {
			return null;
		}

		if ( 'meta' === $target ) {
			return self::make( __( 'Edit meta description', 'review-schema' ), 'meta_description' );
		}
		if ( 'title' === $target ) {
			return self::make( __( 'Edit title', 'review-schema' ), 'post_title' );
		}
		if ( ! empty( $apply['text'] ) && is_string( $apply['text'] ) ) {
			return self::make( __( 'Go to paragraph', 'review-schema' ), 'block', [ 'text' => $apply['text'] ] );
		}
		if ( ! empty( $apply['heading'] ) && is_string( $apply['heading'] ) ) {
			return self::make( __( 'Go to section', 'review-schema' ), 'block', [ 'heading' => $apply['heading'] ] );
		}
		if ( 'focus_keyword' === $target ) {
			return null; // Lives in the SEO plugin's own panel.
		}

		return self::make( __( 'Edit content', 'review-schema' ), 'content' );
	}

	/**
	 * Which field targets exist for this post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,bool>
	 */
	private static function available_targets( $post_id ) {
		$title = $post_id > 0 ? SeoMeta::resolve_title( $post_id ) : [ 'source' => '' ];

		return [
			'meta_description' => $post_id > 0 && SeoDescriptionField::editable( $post_id ),
			// The SEO title follows the post title when no SEO plugin / own title
			// overrides it, or when it is the SEO plugin's post-type template.
			'post_title'       => ( isset( $title['source'] ) && 'post_title' === $title['source'] ) || ! empty( $title['template'] ),
		];
	}

	/**
	 * Build an action.
	 *
	 * @param string $label  Button label.
	 * @param string $target Target key.
	 * @param array  $extra  Extra locator keys (text|heading).
	 * @return array
	 */
	private static function make( $label, $target, array $extra = [] ) {
		return array_merge(
			[
				'label'  => $label,
				'target' => $target,
			],
			$extra
		);
	}
}
