<?php
namespace Rtrs\Modules\Review\Shortcodes;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Review\Helpers\ReviewFns;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ReviewAvgRating
 */
class ReviewAvgRating {
	/**
	 * @param array $atts
	 * @return void
	 */
	public static function star_output( $atts ) {
		$sc_meta   = shortcode_atts(
			[
				'post_id'            => get_the_ID(),
				'hide_for_no_rating' => 'show', // hide, show
			],
			$atts
		);
		// An explicitly supplied post_id must be publicly viewable. Without this
		// the rating of a draft, private or trashed post was readable by any
		// visitor who could guess an ID. Omitting the attribute keeps the
		// original unvalidated current-post behaviour, so post previews still
		// show their own rating.
		$post_id   = ReviewFns::resolveSourcePostId( $atts );
		if ( ! $post_id ) {
			return;
		}
		$no_rating = $sc_meta['hide_for_no_rating'] ?? 'show';
		// Get the average ratings for the specified post.

		$avg_rating = ReviewFns::getAvgRatings( $post_id, true );
		if ( 'hide' === strtolower( $no_rating ) ) {
			return;
		}
		echo '<div class="shortcode-rtrs-rating-icon rtrs-rating-icon-global">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ReviewFns::review_stars() returns plugin-controlled HTML (<i> star icons) with no user input.
		echo ReviewFns::review_stars( $avg_rating );
		echo '</div>';
	}

	/**
	 * @param array $atts
	 * @return void
	 */
	public static function avg_rating_count( $atts ) {
		$sc_meta   = shortcode_atts(
			[
				'post_id'            => get_the_ID(),
				'hide_for_no_rating' => 'show', // hide, show.
			],
			$atts
		);
		// See star_output() — an explicit target must be publicly viewable.
		$post_id   = ReviewFns::resolveSourcePostId( $atts );
		if ( ! $post_id ) {
			return;
		}
		$no_rating = $sc_meta['hide_for_no_rating'] ?? 'show';
		// Get the average ratings for the specified post.
		$avg_rating = ReviewFns::getAvgRatings( $post_id, true );
		if ( 'hide' === strtolower( $no_rating ) ) {
			return;
		}
		echo '<div class="shortcode-rtrs-rating-count">';
		echo esc_html( $avg_rating );
		echo '</div>';
	}
}
