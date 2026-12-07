<?php
/**
 * Review Fns
 */
namespace Rtrs\Modules\Review\Helpers;

use Rtrs\Helpers\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ReviewFns
 *
 * Provides a set of static methods for handling review-related functionalities.
 *
 * @package SchemaEngine AI
 */
class ReviewFns {

	/**
	 * Default limit for review-form pros and cons (each list).
	 */
	const FREE_PROS_CONS_LIMIT = 3;

	/**
	 * Submission state: the review was published immediately.
	 *
	 * @var string
	 */
	const SUBMITTED_APPROVED = 'approved';

	/**
	 * Submission state: the review was held for moderation.
	 *
	 * @var string
	 */
	const SUBMITTED_PENDING = 'pending';

	/**
	 * Query arg carrying the submission state across the post-submit redirect.
	 *
	 * @var string
	 */
	const SUBMITTED_ARG = 'rtrs_submitted';

	/**
	 * Legacy/fallback cookie carrying the submission state.
	 *
	 * @var string
	 */
	const SUBMITTED_COOKIE = 'rtrs_comment_wait_approval';

	/**
	 * Attribute carrying the lightbox trust marker on review media links.
	 *
	 * @var string
	 */
	const LIGHTBOX_ATTR = 'data-rtrs-lb';

	/**
	 * Request parameter the review AJAX layer uses to carry the marker back.
	 *
	 * @var string
	 */
	const LIGHTBOX_PARAM = 'rtrs_lb';

	/**
	 * Per-request trust marker for plugin-rendered review media links.
	 *
	 * The review lightbox must only ever act on markup this plugin printed.
	 * A CSS class cannot carry that trust: post content goes through KSES,
	 * which keeps `class` and every `data-*` attribute, so a contributor can
	 * copy the plugin's media markup verbatim into their own post.
	 *
	 * The marker closes that gap. It is random per request, so the value baked
	 * into stored post content is never the value the current page hands to the
	 * script. Only markup rendered by this request's templates matches, and the
	 * script ignores everything else.
	 *
	 * It is not a credential: nothing server-side is authorised with it, so the
	 * review AJAX layer may carry the page's own marker back (format-checked)
	 * to keep reviews that arrive after page load working the same way.
	 *
	 * @since 4.0.1
	 *
	 * @return string 32-character alphanumeric marker, or '' if one could not be
	 *                produced in that shape (the lightbox then stays disarmed).
	 */
	public static function lightboxToken() {
		static $token = null;

		if ( null !== $token ) {
			return $token;
		}

		// Reviews re-rendered by our AJAX handlers belong to a page that is
		// already running, so they have to carry that page's marker. Only on
		// AJAX: were an ordinary page view to accept the parameter, a link could
		// pin a page's marker to one stored in post content. $_POST / $_GET
		// explicitly, never $_REQUEST — that merges $_COOKIE on hosts whose
		// request_order includes it, which would let a sibling subdomain decide
		// the marker.
		$raw = null;
		if ( wp_doing_ajax() ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Opaque client-side marker, not a capability: format-checked below, never trusted server-side.
			if ( isset( $_POST[ self::LIGHTBOX_PARAM ] ) ) {
				$raw = $_POST[ self::LIGHTBOX_PARAM ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by sanitizeLightboxToken() below.
			} elseif ( isset( $_GET[ self::LIGHTBOX_PARAM ] ) ) {
				$raw = $_GET[ self::LIGHTBOX_PARAM ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by sanitizeLightboxToken() below.
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}
		if ( null !== $raw ) {
			$requested = self::sanitizeLightboxToken( wp_unslash( $raw ) );
			if ( '' !== $requested ) {
				$token = $requested;

				return $token;
			}
		}

		// wp_rand() draws, not wp_generate_password(): that one runs the public
		// `random_password` filter, so another plugin could decide the shape of
		// a value this plugin prints into an attribute. wp_rand() is WordPress's
		// CSPRNG-backed generator and is not filterable, which is what a marker
		// that must be unguessable from post content needs.
		//
		// 16 bits per draw, not 32: an upper bound of 0xffffffff is above
		// PHP_INT_MAX on a 32-bit build, where core's `(int) $max` cast wraps it
		// to -1 and every draw collapses to 0 or 1. 0xffff is in range on every
		// build, so the marker keeps its 128 bits everywhere.
		//
		// Both paths end at sanitizeLightboxToken(), so a marker that ever fails
		// the format check becomes an empty one and the lightbox simply does not
		// arm — never a marker of someone else's choosing.
		$draws = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$draws .= sprintf( '%04x', wp_rand( 0, 0xffff ) );
		}
		$token = self::sanitizeLightboxToken( $draws );

		return $token;
	}

	/**
	 * A lightbox marker in its only accepted shape, or an empty string.
	 *
	 * @since 4.0.1
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitizeLightboxToken( $value ) {
		// `\z`, not `$`: `$` also matches before a trailing newline, which would
		// let a 33-byte value through and break the one shape this contract
		// promises.
		if ( ! is_string( $value ) || ! preg_match( '/^[A-Za-z0-9]{32}\z/', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * The lightbox trust marker as a ready-to-print HTML attribute.
	 *
	 * @since 4.0.1
	 *
	 * @return string Escaped ` data-rtrs-lb="…"` attribute, or '' when there is
	 *                no valid marker (the lightbox then stays disarmed).
	 */
	public static function lightboxAttr() {
		$token = self::sanitizeLightboxToken( self::lightboxToken() );
		if ( '' === $token ) {
			return '';
		}

		return ' ' . self::LIGHTBOX_ATTR . '="' . esc_attr( $token ) . '"';
	}

	/**
	 * Whether a post may have its reviews rendered to the public.
	 *
	 * The single visibility boundary for review display. It is applied wherever a
	 * post ID arrives from outside the current loop — the AJAX sort/filter/
	 * pagination handlers, and the `post_id` shortcode/widget attribute that lets
	 * a host page display another post's reviews.
	 *
	 * Draft, pending, private, trashed and auto-draft posts, and posts of a
	 * non-public post type, are all rejected: reviews are public content, but
	 * only for a post the visitor could have reached on its own.
	 *
	 * Callers must NOT apply this to an implicit `get_the_ID()`. A post being
	 * rendered in its own loop has already passed WordPress's own access control
	 * (an author previewing an unpublished post is legitimately viewing it);
	 * gating that would break preview. Validate explicit IDs only.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID to check.
	 * @return bool True when the post is publicly viewable.
	 */
	public static function isPublicReviewTarget( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return false;
		}

		// A password-protected post is "publicly viewable" to core's helper —
		// is_post_publicly_viewable() only weighs post type and post status, not
		// post_password — but its comments are gated behind the password, and a
		// review IS a comment. Without this, pointing a display shortcode at a
		// protected post would publish its reviews to visitors who never entered
		// the password. post_password_required() honours the visitor's unlock
		// cookie, so someone who has entered it still sees the reviews.
		if ( post_password_required( $post_id ) ) {
			return false;
		}

		// Core helper (WP 5.7+) — true only when both the post type and the post
		// status are publicly viewable.
		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return is_post_publicly_viewable( $post_id );
		}

		return 'publish' === get_post_status( $post_id );
	}

	/**
	 * Resolve the source post ID for a review display shortcode/widget.
	 *
	 * Implements the cross-page display contract in one place:
	 *
	 * - no explicit `post_id` → the current post, unvalidated (existing behaviour,
	 *   byte-for-byte);
	 * - explicit `post_id`    → that post, but only when it is publicly viewable;
	 *   otherwise 0, which callers must treat as "render nothing".
	 *
	 * @since 1.0.0
	 *
	 * @param array  $atts Raw shortcode attributes, before shortcode_atts().
	 * @param string $key  Attribute name holding the source post ID.
	 * @return int Post ID to read reviews from, or 0 when an explicit target was
	 *             supplied but is not publicly viewable.
	 */
	public static function resolveSourcePostId( $atts, $key = 'post_id' ) {
		$atts = is_array( $atts ) ? $atts : [];

		// Not supplied (or supplied empty) → current post, exactly as before.
		if ( ! isset( $atts[ $key ] ) || '' === $atts[ $key ] ) {
			return (int) get_the_ID();
		}

		$post_id = absint( $atts[ $key ] );

		return self::isPublicReviewTarget( $post_id ) ? $post_id : 0;
	}

	/**
	 * Whether a resolved source post differs from the post being rendered.
	 *
	 * Used to decide whether cross-page plumbing (explicit post id handed to
	 * templates, data attribute for the AJAX layer) is needed at all, so the
	 * same-page path keeps its existing markup.
	 *
	 * @since 1.0.0
	 *
	 * @param int $source_post_id Resolved source post ID.
	 * @return bool
	 */
	public static function isCrossPageSource( $source_post_id ) {
		$source_post_id = absint( $source_post_id );

		return $source_post_id && $source_post_id !== (int) get_the_ID();
	}

	/**
	 * Highest review rating (stars).
	 */
	const RATING_MAX = 5;

	/**
	 * A submitted rating as an int 1–5, or null when there is no valid rating.
	 *
	 * Above 5 becomes 5; zero, negative, empty and non-numeric values are not a
	 * rating (null). Decimals are rounded to whole stars (the forms offer 1–5).
	 *
	 * @since 3.1.4
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	public static function normalize_rating( $value ) {
		if ( is_array( $value ) || is_object( $value ) || is_bool( $value ) || ! is_numeric( $value ) ) {
			return null;
		}
		$number = (float) $value;
		if ( ! is_finite( $number ) || $number <= 0 ) {
			return null;
		}

		return (int) max( 1, min( self::RATING_MAX, round( $number ) ) );
	}

	/**
	 * A stored rating made safe to read, or null when it is not a rating.
	 *
	 * Valid stored values (1–5, including one-decimal criteria averages) are
	 * returned exactly as stored so existing output does not change; above 5
	 * reads as 5, between 0 and 1 as 1, and zero / negative / non-numeric as
	 * no rating.
	 *
	 * @since 3.1.4
	 *
	 * @param mixed $value Stored value.
	 * @return mixed|null
	 */
	public static function normalize_stored_rating( $value ) {
		if ( is_array( $value ) || is_object( $value ) || is_bool( $value ) || ! is_numeric( $value ) ) {
			return null;
		}
		$number = (float) $value;
		if ( ! is_finite( $number ) || $number <= 0 ) {
			return null;
		}
		if ( $number > self::RATING_MAX ) {
			return is_string( $value ) ? (string) self::RATING_MAX : self::RATING_MAX;
		}
		if ( $number < 1 ) {
			return is_string( $value ) ? '1' : 1;
		}

		return $value;
	}

	/**
	 * Stored multi-criteria ratings made safe to read.
	 *
	 * Each criterion goes through normalize_rating(); invalid ones are removed
	 * while the remaining keys (criterion positions) are kept.
	 *
	 * @since 3.1.4
	 *
	 * @param mixed $value Stored rt_rating_criteria value.
	 * @return mixed
	 */
	public static function normalize_stored_criteria( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $rating ) {
			$clean = self::normalize_stored_rating( $rating );
			if ( null === $clean ) {
				unset( $value[ $key ] );
			} else {
				$value[ $key ] = $clean;
			}
		}

		return $value;
	}

	/**
	 * Read filter for review rating meta (`get_comment_metadata`).
	 *
	 * The single read point for `rating` and `rt_rating_criteria` on review
	 * comments, so every reader — averages, counts, templates, schema builders,
	 * AI extractors, shop bridges and the Pro plugin — sees 1–5 only, including
	 * values stored before ratings were limited.
	 *
	 * @since 3.1.4
	 *
	 * @param mixed  $value     Short-circuit value (null to read normally).
	 * @param int    $object_id Comment ID.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Whether a single value was requested.
	 * @return mixed
	 */
	public static function filter_rating_meta( $value, $object_id, $meta_key, $single ) {
		static $reading = false;
		if ( null !== $value || $reading || ! in_array( $meta_key, [ 'rating', 'rt_rating_criteria' ], true ) ) {
			return $value;
		}
		// Guard first: get_comment() and the type filter may run other plugins'
		// code that reads this meta again.
		$reading = true;
		$comment = get_comment( $object_id );
		/**
		 * Comment types whose `rating` meta is a 1–5 review rating.
		 *
		 * @param string[] $types Comment types.
		 */
		$types = (array) apply_filters( 'rtrs_rating_comment_types', [ 'review', 'academy_courses' ] );
		if ( ! $comment instanceof \WP_Comment || ! in_array( $comment->comment_type, $types, true ) ) {
			$reading = false;
			return $value;
		}

		$raw     = get_metadata_raw( 'comment', $object_id, $meta_key, false );
		$reading = false;
		if ( ! is_array( $raw ) || [] === $raw ) {
			return null;
		}

		$clean = [];
		foreach ( $raw as $stored ) {
			if ( 'rt_rating_criteria' === $meta_key ) {
				$clean[] = self::normalize_stored_criteria( $stored );
				continue;
			}
			$rating  = self::normalize_stored_rating( $stored );
			$clean[] = null === $rating ? '' : $rating;
		}

		return $single ? [ $clean[0] ] : $clean;
	}

	/**
	 * Whether a review on this post must have a rating.
	 *
	 * The review form always shows the rating for a new top-level review (it is
	 * pre-selected), so a rating is required by default. Sites that want
	 * reviews without stars can switch it off per post with this filter; the
	 * review is then saved without a rating.
	 *
	 * @since 3.1.4
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function isRatingRequired( $post_id ) {
		/**
		 * Whether a review on this post must carry a rating 1–5.
		 *
		 * @param bool $required Default true.
		 * @param int  $post_id  Post ID.
		 */
		return (bool) apply_filters( 'rtrs_review_rating_required', true, (int) $post_id );
	}

	/**
	 * Ratings submitted with a review request, normalized.
	 *
	 * @since 3.1.4
	 *
	 * @param array $request Request data (e.g. $_POST).
	 * @param int   $post_id Post the review belongs to.
	 * @return array{submitted:bool, valid:bool, single:int|null, criteria:int[]}
	 *         submitted: any rating field present; valid: every submitted value is 1–5.
	 */
	public static function readSubmittedRatings( array $request, $post_id ) {
		$result = [
			'submitted' => false,
			'valid'     => true,
			'single'    => null,
			'criteria'  => [],
		];
		if ( isset( $request['rt_rating'] ) ) {
			$result['submitted'] = true;
			$result['single']    = self::normalize_rating( wp_unslash( $request['rt_rating'] ) );
			$result['valid']     = null !== $result['single'];
			return $result;
		}

		$p_meta         = Functions::getMetaByPostType( get_post_type( (int) $post_id ) );
		$multi_criteria = isset( $p_meta['multi_criteria'][0] ) ? unserialize( (string) $p_meta['multi_criteria'][0], [ 'allowed_classes' => false ] ) : null;
		if ( ! is_array( $multi_criteria ) ) {
			return $result;
		}
		foreach ( $multi_criteria as $label ) {
			$slug = 'rt_rating_' . md5( (string) $label );
			if ( ! isset( $request[ $slug ] ) || '' === $request[ $slug ] ) {
				continue;
			}
			$result['submitted'] = true;
			$rating              = self::normalize_rating( wp_unslash( $request[ $slug ] ) );
			if ( null === $rating ) {
				$result['valid'] = false;
				continue;
			}
			$result['criteria'][] = $rating;
		}

		return $result;
	}

	/**
	 * Calculate and return the average rating for a post.
	 *
	 * @param int  $id                Post ID.
	 * @param bool $is_frontend_view Optimized Query By the meta key, Whether the value is requested for frontend (uses stored meta if available).
	 *
	 * @return float|false Average rating or false if no rating exists.
	 *
	 * @since 1.0
	 */
	public static function getAvgRatings( $id, $is_frontend_view = false ) {
		if ( $is_frontend_view ) {
			$avg_rating = self::normalize_stored_rating( get_post_meta( $id, 'rtrs_avg_rating', true ) );
			if ( ! empty( $avg_rating ) ) {
				return $avg_rating;
			}
		}
		$comments = get_approved_comments( $id );

		if ( $comments ) {
			$i     = 0;
			$total = 0;
			foreach ( $comments as $comment ) {
				$rate = get_comment_meta( $comment->comment_ID, 'rating', true );
				if ( isset( $rate ) && '' !== $rate ) {
					$i++;
					$total += $rate;
				}
			}

			if ( 0 === $i ) {
				return false;
			} else {
				return round( $total / $i, 1 );
			}
		} else {
			return false;
		}
	}

	/**
	 * Deprecated: the implementation has moved to SchemaEngine AI Pro.
	 *
	 * Retained only so SchemaEngine AI Pro versions older than 3.0.0-rc-1,
	 * which still call it, do not fatal. Does nothing and returns nothing.
	 *
	 * @deprecated 4.0.0 Use ReviewFnsPro::getAvgRatingByStar() in SchemaEngine AI Pro.
	 *
	 * @param mixed $id Unused.
	 * @return void
	 */
	public static function getAvgRatingByStar( $id ) {
		_deprecated_function( __METHOD__, '4.0.0', 'ReviewFnsPro::getAvgRatingByStar() in SchemaEngine AI Pro' );

		// Intentionally empty for backward compatibility with older extension.
	}

	/**
	 *  Get Total Rating
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function getTotalRatings( $id ) {
		$args     = [
			'type'       => 'review',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Necessary to count reviews; result is small per-post.
			'meta_query' => [
				[
					'key'     => 'rating',
					'compare' => 'EXISTS',
				],
			],
		];
		$comments = get_approved_comments( $id, $args );

		if ( $comments ) {
			// Count valid ratings only: a stored 0 or non-numeric value is no rating.
			$count = 0;
			foreach ( $comments as $comment ) {
				if ( '' !== (string) get_comment_meta( $comment->comment_ID, 'rating', true ) ) {
					$count++;
				}
			}
			return $count ? $count : null;
		}
	}
	/**
	 *  Get Total Rating
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function getTotalGDPRForbiddenReview( $id ) {
		$args     = [
			'type'       => 'review',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Necessary to count GDPR-forbidden reviews; result is small per-post.
			'meta_query' => [
				[
					'key'     => 'rtrs_review_gdpr_consent',
					'value'   => 'hide',
					'compare' => '=',
				],
			],
		];
		$comments = get_approved_comments( $id, $args );

		if ( $comments ) {
			return count( $comments );
		}
	}

	/**
	 *  Get Best Rating
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function getBestRating( $id ) {
		$args     = [
			'order'    => 'DSC',
			'number'   => 1,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Necessary to sort reviews by rating value.
			'meta_key' => 'rating',
			'orderby'  => 'meta_value_num',
		];
		$comments = get_approved_comments( $id, $args );
		$rating   = null;
		if ( $comments ) {
			foreach ( $comments as $comment ) {
				$rating = get_comment_meta( $comment->comment_ID, 'rating', true );
			}
		}
		return $rating;
	}

	/**
	 *  Get Worst Rating
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function getWorstRating( $id ) {
		$args     = [
			'order'    => 'ASC',
			'number'   => 1,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Necessary to sort reviews by rating value.
			'meta_key' => 'rating',
			'orderby'  => 'meta_value_num',
		];
		$comments = get_approved_comments( $id, $args );
		$rating   = null;
		if ( $comments ) {
			foreach ( $comments as $comment ) {
				$rating = get_comment_meta( $comment->comment_ID, 'rating', true );
			}
		}
		return $rating;
	}

	/**
	 *  Average ratings
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function getCriteriaAvgRatings( $p_id ) {
		// get criteria rating
		$criteria_total_sum = $criteria_avg = $criteria_name_avg = [];

		$comments = get_approved_comments( $p_id );
		if ( $comments ) {
			$i = 0;
			// get total of each criteria by comments
			foreach ( $comments as $comment_key => $comment ) {
				$rating = get_comment_meta( $comment->comment_ID, 'rt_rating_criteria', true );
				if ( isset( $rating ) && '' !== $rating ) {
					if ( is_array( $rating ) && count( $rating ) ) {
						$i++;
					}
				}

				// calculate criteria
				if ( $rating ) {
					foreach ( $rating as $rate_key => $rate ) {
						if ( isset( $criteria_total_sum[ $rate_key ] ) ) {
							$criteria_total_sum[ $rate_key ] += $rate;
						} else {
							$criteria_total_sum[ $rate_key ] = $rate;
						}
					}
				}
			}

			// get avg of criteria
			foreach ( $criteria_total_sum as $c_key => $value ) {
				$criteria_avg[] = round( $value / $i, 1 );
			}

			// adjust avg rating with criteria name
			//
			// The labels must come from the post type the RATINGS belong to.
			// Called without an argument, getCriteriaByPostType() falls back to
			// get_post_type() — the post being rendered — so a cross-page summary
			// would caption the source post's criteria values with the host
			// page's criteria labels, and any index the host defines but the
			// source has no data for would be shown as a fabricated 5/5. Passing
			// $p_id's type is a no-op for same-page rendering, where the two are
			// the same thing.
			if ( $multi_criteria = Functions::getCriteriaByPostType( get_post_type( $p_id ) ) ) {
				foreach ( $multi_criteria as $criteria_key => $value ) :
					$criteria_name_avg[ $criteria_key ]['title'] = $value;
					if ( isset( $criteria_avg[ $criteria_key ] ) ) {
						$criteria_name_avg[ $criteria_key ]['avg'] = $criteria_avg[ $criteria_key ];
					} else {
						$criteria_name_avg[ $criteria_key ]['avg'] = 5;
					}
				endforeach;
			}

			return $criteria_name_avg;

		} else {
			return [];
		}
	}

	/**
	 * Deprecated: the implementation has moved to SchemaEngine AI Pro.
	 *
	 * Retained only so SchemaEngine AI Pro versions older than 3.0.0-rc-1,
	 * which still call it, do not fatal. Does nothing and returns nothing.
	 *
	 * @deprecated 4.0.0 Use ReviewFnsPro::getNativeCommentRatings() in SchemaEngine AI Pro.
	 *
	 * @param mixed $post_id Unused.
	 * @return void
	 */
	public static function getNativeCommentRatings( $post_id ) {
		_deprecated_function( __METHOD__, '4.0.0', 'ReviewFnsPro::getNativeCommentRatings() in SchemaEngine AI Pro' );

		// Intentionally empty for backward compatibility with older extension.
	}

	/**
	 * How many pros (and, separately, cons) may be entered on a review form.
	 *
	 * Review forms default to 3, changed through `rtrs_pros_cons_limit`. Other
	 * lists (affiliate, admin) have no default limit. 0 means no limit.
	 *
	 * @since 3.1.4
	 *
	 * @param int        $post_id Post the list belongs to (0 when not post-specific).
	 * @param string     $context review, affiliate or admin.
	 * @param array|null $p_meta  Review config already resolved by the caller, if any.
	 * @return int
	 */
	public static function getProsConsLimit( $post_id = 0, $context = 'review', $p_meta = null ) {
		$default = 'review' === $context ? self::FREE_PROS_CONS_LIMIT : 0;

		return max( 0, (int) apply_filters( 'rtrs_pros_cons_limit', $default, absint( $post_id ), (string) $context, $p_meta ) );
	}

	/**
	 * Cap a submitted list at a limit, never below what is already stored.
	 *
	 * Lists saved earlier with a higher limit stay editable at their length;
	 * only growing past the limit is refused. 0 means no limit.
	 *
	 * @since 3.1.4
	 *
	 * @param array $items Submitted items.
	 * @param int   $limit Limit (0 = none).
	 * @param int   $keep  Number of items already stored.
	 * @return array
	 */
	public static function clampList( $items, $limit, $keep = 0 ) {
		$items = is_array( $items ) ? array_values( $items ) : [];
		$limit = (int) $limit;
		if ( $limit <= 0 ) {
			return $items;
		}

		return array_slice( $items, 0, max( $limit, (int) $keep ) );
	}

	/**
	 *  Get total recommedation
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function getTotalRecommendation( $id ) {
		$comments = get_approved_comments( $id );

		if ( $comments ) {
			$i = 0;
			foreach ( $comments as $comment ) {
				$rate = get_comment_meta( $comment->comment_ID, 'rt_recommended', true );
				if ( isset( $rate ) && 1 == $rate ) {
					$i++;
				}
			}
			return $i;

		} else {
			return 0;
		}
	}

	/**
	 *  Comment list
	 *
	 * @package SchemaEngine AI
	 * @since 1.0
	 */
	public static function comment_list( $comment, $args, $depth ) {
		extract( $args, EXTR_SKIP );
		if ( 'div' == $args['style'] ) {
			$tag       = 'div';
			$add_below = 'comment';
		} else {
			$tag       = 'li';
			$add_below = 'div-comment';
		}
		$comment_id   = get_comment_ID();
		$gdpr_consent = get_comment_meta( $comment_id, 'rtrs_review_gdpr_consent', true );
		if ( 'hide' === $gdpr_consent ) {
			return;
		}
		?>

		<<?php echo esc_attr( $tag ); ?> <?php comment_class( empty( $args['has_children'] ) ? ' rtrs-main-review' : 'parent rtrs-main-review' ); ?> id="div-comment-<?php comment_ID(); ?>">
		<?php
		global $rtrs_post_id;

		$get_post_type = ( $rtrs_post_id ) ? get_post_type( $rtrs_post_id ) : get_post_type();
		$p_meta        = Functions::getMetaByPostType( $get_post_type );

		$layout = isset( $p_meta['review_layout'] ) ? $p_meta['review_layout'][0] : 'one';
		if ( in_array( $layout, [ 'three', 'four' ] ) && ! function_exists( 'rtrsp' ) ) {
			$layout = 'one';
		}
		// $comment_details = get_comment( $comment_id );
		$review_edit = rtrs()->get_options( 'rtrs_review_settings', [ 'review_edit', 'yes' ] );
		$classes     = implode( ' ', apply_filters( 'rtrs_each_review_classes', [ 'rtrs-each-review' ], $p_meta, $comment ) );

		Functions::get_template_part(
			'review/layout-' . $layout,
			[
				'comment'         => $comment,
				'add_below'       => $add_below,
				'depth'           => $depth,
				'args'            => $args,
				'p_meta'          => $p_meta,
				// 'comment_details' => $comment,
				'comment_classes' => $classes,
				'review_edit'     => $review_edit,
			]
		);
		?>
		<?php
	}
	/**
	 * Undocumented function
	 *
	 * @return void
	 */
	public static function has_reply_permition() {
		$reply_permition = rtrs()->get_options( 'rtrs_review_settings', [ 'comment_reply_permition', [ 'administrator', 'shop_manager' ] ] );
		return is_array( $reply_permition ) && count( array_intersect( $reply_permition, Functions::get_current_user_roles() ) ) ? true : false;
	}

	/**
	 * Read a single Media settings value.
	 *
	 * The Media subtab now persists to `rtrs_review_media_settings` (see
	 * MigrationV3); older installs may still hold values under the legacy
	 * `rtrs_media_settings` option. Prefer the canonical option and fall back
	 * to the legacy one so both new and un-migrated sites resolve correctly.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key     Field key.
	 * @param mixed  $default Default when the key is absent/empty in both options.
	 * @return mixed
	 */
	public static function getMediaOption( $key, $default = '' ) {
		$current = get_option( 'rtrs_review_media_settings', [] );
		if ( is_array( $current ) && isset( $current[ $key ] ) && '' !== $current[ $key ] && [] !== $current[ $key ] ) {
			return $current[ $key ];
		}

		$legacy = get_option( 'rtrs_media_settings', [] );
		if ( is_array( $legacy ) && isset( $legacy[ $key ] ) && '' !== $legacy[ $key ] && [] !== $legacy[ $key ] ) {
			return $legacy[ $key ];
		}

		return $default;
	}

	/**
	 * Sanitize a submitted pros or cons list and apply the item limit.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $raw   Raw request value (already unslashed or not — it is unslashed here).
	 * @param int   $limit Maximum items to keep (0 = no limit, as getProsConsLimit()).
	 * @return string[] Non-empty sanitized items, at most $limit.
	 */
	public static function sanitizeProsCons( $raw, $limit ) {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$items = [];
		foreach ( wp_unslash( $raw ) as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = sanitize_text_field( (string) $item );
			if ( '' !== $item ) {
				$items[] = $item;
			}
		}

		$limit = absint( $limit );

		return $limit > 0 ? array_slice( $items, 0, $limit ) : $items;
	}

	/**
	 * Read the Review → Misc settings group.
	 *
	 * The Misc subtab persists to `rtrs_review_misc_settings` (AdminSettings
	 * derives sub-tab option names as `rtrs_{tab}_{subtab}_settings`), while
	 * older installs hold the same values under the legacy `rtrs_misc_settings`
	 * option. MigrationV3 copies legacy → canonical, but that copy sits behind
	 * the `rtrs_migrations_3_completed` flag, so sites that completed the
	 * migration before the copy was added never received it and still only have
	 * the legacy option.
	 *
	 * Resolution is per-option, not per-key: once the canonical option exists it
	 * is authoritative for every field. That matters because these fields are
	 * documented as "Leave Empty For default Text" — a per-key fallback (as used
	 * by {@see self::getMediaOption()}, whose numeric/list values have no
	 * meaningful empty state) would resurrect a stale legacy label whenever an
	 * admin deliberately cleared a field to restore the default.
	 *
	 * @since 1.0.0
	 *
	 * @return array Misc settings, or an empty array when neither option is set.
	 */
	public static function getMiscSettings() {
		$current = get_option( 'rtrs_review_misc_settings', [] );
		if ( is_array( $current ) && ! empty( $current ) ) {
			return $current;
		}

		$legacy = get_option( 'rtrs_misc_settings', [] );

		return is_array( $legacy ) ? $legacy : [];
	}

	/**
	 * Whether non-logged-in (guest) visitors are allowed to upload review media.
	 *
	 * Controlled by the "Allow Guest Uploads" media setting. Disabled by default
	 * so the safe behaviour (login required) is preserved on existing sites.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function isGuestUploadEnabled() {
		return 'yes' === self::getMediaOption( 'allow_guest_upload', 'no' );
	}

	/**
	 * Whether the current visitor may upload review media (image/video).
	 *
	 * Logged-in users can always upload; guests only when the setting is on.
	 * Shared by the free image field and the Pro video field so both gate on
	 * the same rule.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function canUploadMedia() {
		return is_user_logged_in() || self::isGuestUploadEnabled();
	}

	/**
	 * Request keys each "Review edit field" option controls.
	 */
	const REVIEW_EDIT_FIELD_KEYS = [
		'rating'         => [ 'rt_rating' ],
		'desc'           => [ 'comment' ],
		'title'          => [ 'rt_title' ],
		'pros_cons'      => [ 'rt_pros', 'rt_cons' ],
		'image'          => [ 'rt_image_source', 'rt_external_image', 'rt_attachment.imgs' ],
		'video'          => [ 'rt_video_source', 'rt_external_video', 'rt_attachment.videos' ],
		'anonymous'      => [ 'rt_anonymous' ],
		'recommendation' => [ 'rt_recommended' ],
	];

	/**
	 * Whether visitors may edit their reviews on the front end.
	 *
	 * @since 3.1.4
	 *
	 * @return bool
	 */
	public static function isReviewEditEnabled() {
		return 'yes' === rtrs()->get_options( 'rtrs_review_settings', [ 'review_edit', 'yes' ] );
	}

	/**
	 * Fields the front-end edit form offers (Review → "Review edit field").
	 *
	 * @since 3.1.4
	 *
	 * @return string[]
	 */
	public static function getReviewEditFields() {
		$fields = rtrs()->get_options( 'rtrs_review_settings', [ 'review_edit_field', [ 'rating', 'desc' ] ] );
		return array_values( array_filter( array_map( 'strval', (array) $fields ) ) );
	}

	/**
	 * Remove every edit-request value the edit form does not offer.
	 *
	 * Runs on the request array before any save code (including the Pro
	 * `rtrs_review_edit_pro_meta_save` hook) reads it, so a field that is
	 * switched off cannot be changed by adding it to the request. Ratings are
	 * also dropped for replies, which have no rating field.
	 *
	 * @since 3.1.4
	 *
	 * @param array    $request    Request data (e.g. $_POST).
	 * @param string[] $allowed    Allowed field options.
	 * @param bool     $is_reply   Whether the edited comment is a reply.
	 * @return array Filtered request.
	 */
	public static function filterReviewEditRequest( array $request, array $allowed, $is_reply = false ) {
		if ( $is_reply ) {
			$allowed = array_diff( $allowed, [ 'rating' ] );
		}
		foreach ( self::REVIEW_EDIT_FIELD_KEYS as $field => $keys ) {
			if ( in_array( $field, $allowed, true ) ) {
				continue;
			}
			foreach ( $keys as $key ) {
				if ( false !== strpos( $key, '.' ) ) {
					list( $parent, $child ) = explode( '.', $key, 2 );
					if ( isset( $request[ $parent ] ) && is_array( $request[ $parent ] ) ) {
						unset( $request[ $parent ][ $child ] );
					}
					continue;
				}
				unset( $request[ $key ] );
			}
			if ( 'rating' === $field ) {
				// Multi-criteria ratings: rt_rating_<md5 of the criterion label>.
				foreach ( array_keys( $request ) as $key ) {
					if ( preg_match( '/^rt_rating_[0-9a-f]{32}$/', (string) $key ) ) {
						unset( $request[ $key ] );
					}
				}
			}
		}

		return $request;
	}

	/**
	 * Whether WordPress would hold this comment for moderation if it were new.
	 *
	 * Mirrors wp_allow_comment(): moderators are trusted; otherwise the
	 * disallowed list, "comment must be manually approved", "author must have a
	 * previously approved comment", moderation words and the link limit apply.
	 *
	 * @since 3.1.4
	 *
	 * @param \WP_Comment $comment    Comment as saved after the edit.
	 * @param string      $extra_text Other visible review text (title, pros/cons).
	 * @return bool
	 */
	public static function wouldHoldForModeration( $comment, $extra_text = '' ) {
		if ( ! $comment instanceof \WP_Comment ) {
			return true;
		}
		if ( $comment->user_id && user_can( (int) $comment->user_id, 'moderate_comments' ) ) {
			return false;
		}
		$args = [
			(string) $comment->comment_author,
			(string) $comment->comment_author_email,
			(string) $comment->comment_author_url,
			trim( (string) $comment->comment_content . "\n" . (string) $extra_text ),
			(string) $comment->comment_author_IP,
			(string) $comment->comment_agent,
		];
		if ( wp_check_comment_disallowed_list( ...$args ) ) {
			return true;
		}
		$args[] = (string) $comment->comment_type;

		return ! check_comment( ...$args );
	}

	/**
	 * External image / video URLs an edit added or changed.
	 *
	 * Attachment IDs are Media Library items and are not moderated here; only
	 * external URLs (http/https strings) count. Used to put changed links
	 * through the same moderation check as the edited text.
	 *
	 * @since 3.1.4
	 *
	 * @param mixed $before Stored rt_attachment before the edit.
	 * @param mixed $after  Stored rt_attachment after the edit.
	 * @return string[]
	 */
	public static function getChangedExternalMediaUrls( $before, $after ) {
		return array_values( array_diff( self::externalMediaUrls( $after ), self::externalMediaUrls( $before ) ) );
	}

	/**
	 * External (http/https) image and video URLs in an rt_attachment value.
	 *
	 * @param mixed $data rt_attachment meta value.
	 * @return string[]
	 */
	private static function externalMediaUrls( $data ) {
		$found = [];
		foreach ( [ 'imgs', 'videos' ] as $kind ) {
			$items = is_array( $data ) && isset( $data[ $kind ] ) ? (array) $data[ $kind ] : [];
			foreach ( $items as $item ) {
				if ( is_string( $item ) && preg_match( '#^https?://#i', $item ) ) {
					$found[] = $item;
				}
			}
		}

		return $found;
	}

	/**
	 * Review text shown besides the comment body: title and pros/cons.
	 *
	 * Checked together with the body when an edited review is re-moderated, so
	 * moderation words or links cannot be moved into these fields.
	 *
	 * @since 3.1.4
	 *
	 * @param int $comment_id Comment ID.
	 * @return string
	 */
	public static function getReviewEditableText( $comment_id ) {
		$parts     = [ (string) get_comment_meta( $comment_id, 'rt_title', true ) ];
		$pros_cons = get_comment_meta( $comment_id, 'rt_pros_cons', true );
		foreach ( [ 'pros', 'cons' ] as $key ) {
			if ( isset( $pros_cons[ $key ] ) && is_array( $pros_cons[ $key ] ) ) {
				$parts = array_merge( $parts, array_map( 'strval', array_filter( $pros_cons[ $key ], 'is_scalar' ) ) );
			}
		}

		return implode( "\n", array_filter( $parts ) );
	}

	/**
	 * File extensions review uploads may ever use, per media kind.
	 *
	 * The settings can only narrow this list; nothing outside it (documents,
	 * archives, SVG, HTML) is accepted whatever a filter or option says.
	 */
	const REVIEW_UPLOAD_EXTENSIONS = [
		'image' => [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ],
		'video' => [ 'mp4', 'm4v', 'mov', 'wmv', 'avi', 'mpg', 'ogv', '3gp', '3g2' ],
	];

	/**
	 * Allowed review upload types as an extension => real MIME map.
	 *
	 * The media settings store pseudo types such as "video/mov"; only their
	 * extension part is used and the MIME type comes from WordPress's own map
	 * (wp_get_mime_types()), so "mov" becomes "video/quicktime".
	 *
	 * @since 3.1.4
	 *
	 * @param string $kind 'image' or 'video'.
	 * @return array<string,string> Extension => MIME type, e.g. [ 'png' => 'image/png' ].
	 */
	public static function getReviewUploadMimes( $kind ) {
		$kind      = 'video' === $kind ? 'video' : 'image';
		$advertised = self::REVIEW_UPLOAD_EXTENSIONS[ $kind ];
		$setting    = 'video' === $kind
			? self::getMediaOption( 'video_type', [ 'video/mp4', 'video/mov', 'video/avi' ] )
			: self::getMediaOption( 'img_type', [ 'image/jpg', 'image/jpeg', 'image/png' ] );

		$wp_mimes = wp_get_mime_types();
		$mimes    = [];
		foreach ( (array) $setting as $value ) {
			$ext = strtolower( (string) substr( strrchr( '/' . $value, '/' ), 1 ) );
			if ( ! in_array( $ext, $advertised, true ) ) {
				continue;
			}
			foreach ( $wp_mimes as $exts => $mime ) {
				if ( in_array( $ext, explode( '|', $exts ), true ) && 0 === strpos( $mime, $kind . '/' ) ) {
					$mimes[ $ext ] = $mime;
					break;
				}
			}
		}

		return $mimes;
	}

	/**
	 * Check an uploaded review file before it is stored.
	 *
	 * The browser-sent type is ignored. The extension must be in the allowed map,
	 * the content must match it (wp_check_filetype_and_ext()), and images must be
	 * readable as images (wp_getimagesize()). Messages are plain text.
	 *
	 * @since 3.1.4
	 *
	 * @param array  $file  One $_FILES entry.
	 * @param string $kind  'image' or 'video'.
	 * @param array  $mimes Allowed map from getReviewUploadMimes().
	 * @param int    $max_bytes Maximum size in bytes.
	 * @return true|\WP_Error
	 */
	public static function validateReviewUpload( $file, $kind, array $mimes, $max_bytes ) {
		$supported = implode( ', ', array_keys( $mimes ) );
		/* translators: %s: comma separated list of allowed file extensions */
		$type_error = new \WP_Error( 'rtrs_upload_type', sprintf( __( 'This file type is not allowed. Supported file types: %s', 'review-schema' ), $supported ) );

		if ( ! is_array( $file ) || empty( $file['name'] ) || empty( $file['tmp_name'] ) || ! is_string( $file['name'] ) || ! is_string( $file['tmp_name'] ) ) {
			return new \WP_Error( 'rtrs_upload_missing', __( 'No file was uploaded.', 'review-schema' ) );
		}
		if ( ! empty( $file['error'] ) ) {
			return new \WP_Error( 'rtrs_upload_failed', __( 'The file could not be uploaded. Please try again.', 'review-schema' ) );
		}
		if ( empty( $mimes ) ) {
			return $type_error;
		}

		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 || $size > $max_bytes ) {
			return new \WP_Error(
				'rtrs_upload_size',
				sprintf(
					/* translators: %s: maximum allowed upload file size */
					__( 'File is too large. Max. upload file size is %s', 'review-schema' ),
					Functions::format_bytes( $max_bytes )
				)
			);
		}

		$checked = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $mimes );
		$ext     = isset( $checked['ext'] ) ? strtolower( (string) $checked['ext'] ) : '';
		$type    = isset( $checked['type'] ) ? (string) $checked['type'] : '';
		// A content-corrected name (e.g. a GIF named .png) is still refused: the
		// stored file must be exactly what was advertised.
		if ( '' === $ext || '' === $type || ! empty( $checked['proper_filename'] ) || ! isset( $mimes[ $ext ] ) || $mimes[ $ext ] !== $type ) {
			return $type_error;
		}

		if ( 'image' === $kind ) {
			$info = wp_getimagesize( $file['tmp_name'] );
			if ( empty( $info ) || empty( $info['mime'] ) || ! in_array( $info['mime'], $mimes, true ) ) {
				return new \WP_Error( 'rtrs_upload_image', __( 'The file is not a valid image.', 'review-schema' ) );
			}
		}

		return true;
	}

	/**
	 * Whether review media of a given type may be attached on a given post.
	 *
	 * SECURITY: the review save path previously accepted `rt_attachment` IDs
	 * unconditionally, so a submitter could attach media even on post types
	 * where the image/video field is switched off and even when the visitor is
	 * not permitted to upload at all. That turned a disabled feature into an
	 * alternate route for referencing arbitrary Media Library objects.
	 *
	 * Only governs attachment IDs. External image/video URLs are unaffected —
	 * they are never attachment references and can never be deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id Post the review belongs to.
	 * @param string $type    Media type: `image` or `video`.
	 * @return bool
	 */
	public static function canAttachReviewMedia( $post_id, $type = 'image' ) {
		if ( ! self::canUploadMedia() ) {
			return false;
		}

		$post_type = get_post_type( absint( $post_id ) );
		if ( ! $post_type ) {
			return false;
		}

		$p_meta = Functions::getMetaByPostType( $post_type );
		$key    = 'video' === $type ? 'video_review' : 'image_review';

		return isset( $p_meta[ $key ][0] ) && '1' === (string) $p_meta[ $key ][0];
	}

	/**
	 * Cookie name holding the current guest's upload-ownership token.
	 *
	 * @since 1.0.0
	 */
	const GUEST_UPLOAD_COOKIE = 'rtrs_guest_upload_token';

	/**
	 * Attachment meta key holding the owning guest's upload token.
	 *
	 * @since 1.0.0
	 */
	const GUEST_OWNER_META = '_rtrs_guest_owner';

	/**
	 * Get (or issue) the opaque token identifying the current guest uploader.
	 *
	 * Guest review uploads are created with post_parent 0 and are never
	 * re-parented, so "unattached" can never stand in for "yours". Each guest
	 * gets one random token in a cookie; every attachment they upload is stamped
	 * with it, and deletion requires the two to match. This binds a guest
	 * deletion to the guest who actually uploaded the file without introducing
	 * accounts or sessions.
	 *
	 * The token is an ownership marker for pending uploads only — it is not an
	 * authentication credential and grants nothing beyond deleting one's own
	 * not-yet-attached review media.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $issue Issue and set a new token when none is present.
	 * @return string Token, or empty string when none exists and none was issued.
	 */
	public static function getGuestUploadToken( $issue = false ) {
		if ( ! empty( $_COOKIE[ self::GUEST_UPLOAD_COOKIE ] ) ) {
			// sanitize_key() lowercases, so tokens are issued lowercase below —
			// otherwise the cookie read-back could never match the stored token.
			$existing = sanitize_key( wp_unslash( $_COOKIE[ self::GUEST_UPLOAD_COOKIE ] ) );
			$length   = strlen( $existing );
			if ( $length >= 20 && $length <= 64 ) {
				return $existing;
			}
		}

		if ( ! $issue ) {
			return '';
		}

		$token = strtolower( wp_generate_password( 32, false, false ) );

		if ( ! headers_sent() ) {
			setcookie(
				self::GUEST_UPLOAD_COOKIE,
				$token,
				time() + DAY_IN_SECONDS,
				COOKIEPATH ? COOKIEPATH : '/',
				COOKIE_DOMAIN,
				is_ssl(),
				true
			);
		}

		// Make it readable within this same request.
		$_COOKIE[ self::GUEST_UPLOAD_COOKIE ] = $token;

		return $token;
	}

	/**
	 * Whether the current visitor owns a given guest review upload.
	 *
	 * Compares the caller's cookie token against the token stamped on the
	 * attachment at upload time. Both must be present and identical.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment to test.
	 * @return bool
	 */
	public static function ownsGuestUpload( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return false;
		}

		$owner = (string) get_post_meta( $attachment_id, self::GUEST_OWNER_META, true );
		$token = self::getGuestUploadToken();

		if ( '' === $owner || '' === $token ) {
			return false;
		}

		return hash_equals( $owner, $token );
	}

	/**
	 * Attachment meta key binding a review upload to the exact review it belongs to.
	 *
	 * SECURITY: this binding — and only this binding — makes an attachment
	 * eligible for destructive deletion by the plugin. `attach_type` alone marks
	 * an object as plugin-created but says nothing about WHICH review owns it,
	 * and `post_parent` is permanently 0 for every review upload, so neither can
	 * stand in for ownership.
	 *
	 * @since 1.0.0
	 */
	const REVIEW_BINDING_META = '_rtrs_review_comment_id';

	/**
	 * Whether an ID refers to an attachment this plugin created for a review.
	 *
	 * Checks object identity (it really is an attachment) and plugin provenance
	 * (`attach_type = review`, stamped by the upload handlers). This is an
	 * origin test only — it deliberately says nothing about who owns the object.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment to test.
	 * @return bool
	 */
	public static function isReviewUpload( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return false;
		}

		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}

		return 'review' === get_post_meta( $attachment_id, 'attach_type', true );
	}

	/**
	 * The review a given attachment is bound to, or 0 when it is unbound.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment to test.
	 * @return int Comment ID, or 0.
	 */
	public static function getReviewAttachmentBinding( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id ) {
			return 0;
		}

		return absint( get_post_meta( $attachment_id, self::REVIEW_BINDING_META, true ) );
	}

	/**
	 * Whether the current caller uploaded a given review attachment.
	 *
	 * Ownership is proven by the upload flow, never by knowing an ID:
	 *
	 *  - guests        the ownership token stamped at upload time must match the
	 *                  token in the caller's cookie ({@see self::ownsGuestUpload()});
	 *  - logged-in     the attachment's `post_author` must be the current user —
	 *                  `wp_insert_attachment()` records the uploader there.
	 *
	 * A broad `current_user_can( 'edit_post', $attachment_id )` is deliberately
	 * NOT accepted: it is true for every Media Library object an editor can
	 * touch, which would let an unrelated library item — a featured image, the
	 * site logo — become a plugin-owned, plugin-deletable review attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment to test.
	 * @return bool
	 */
	public static function ownsReviewUpload( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		if ( ! self::isReviewUpload( $attachment_id ) ) {
			return false;
		}

		// Review uploads are inserted with post_parent 0 and are never
		// re-parented. A parented object is attached to something else — a post's
		// featured image, media embedded in content — and must never be adopted.
		// This is an ADDITIONAL guard, never the ownership test on its own:
		// parent 0 is true of most of the Media Library.
		if ( 0 !== (int) wp_get_post_parent_id( $attachment_id ) ) {
			return false;
		}

		// A guest-uploaded object stays guest-owned even if the visitor has since
		// logged in — the cookie token is the only evidence that exists for it.
		if ( self::ownsGuestUpload( $attachment_id ) ) {
			return true;
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		$author = absint( get_post_field( 'post_author', $attachment_id ) );

		return $author > 0 && $author === get_current_user_id();
	}

	/**
	 * Whether the plugin may permanently delete a given attachment.
	 *
	 * Deliberately far stricter than the test for merely *referencing* an
	 * attachment. All of the following must hold:
	 *
	 *  1. the ID is an integer-like value (never an external URL string);
	 *  2. the object really is an attachment;
	 *  3. the plugin created it for a review (`attach_type = review`);
	 *  4. it is bound to the exact review being deleted.
	 *
	 * Everything failing any step survives: unrelated Media Library items,
	 * featured images, the site logo, admin-picked media, legacy uploads that
	 * predate the binding, and attachments owned by a different review.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $attachment_id Candidate value taken from review metadata.
	 * @param int   $comment_id    Review currently being deleted.
	 * @return bool
	 */
	public static function canPluginDeleteAttachment( $attachment_id, $comment_id ) {
		$comment_id = absint( $comment_id );
		if ( ! $comment_id ) {
			return false;
		}

		// External sources are stored as URL strings in the same array. Anything
		// that is not a plain integer value is never a deletion candidate.
		if ( ! is_int( $attachment_id ) && ! ( is_string( $attachment_id ) && ctype_digit( $attachment_id ) ) ) {
			return false;
		}

		$attachment_id = absint( $attachment_id );
		if ( ! self::isReviewUpload( $attachment_id ) ) {
			return false;
		}

		// Never destroy something another object depends on. Review uploads stay
		// at post_parent 0 for their whole life, so a parented object here has
		// been adopted elsewhere (featured image, embedded media) and is out of
		// bounds regardless of what the review metadata claims.
		if ( 0 !== (int) wp_get_post_parent_id( $attachment_id ) ) {
			return false;
		}

		return self::getReviewAttachmentBinding( $attachment_id ) === $comment_id;
	}

	/**
	 * Read the attachment IDs already stored on a review.
	 *
	 * Used to build the "preserve" set when a review is edited: values the review
	 * already references stay referenceable for backwards compatibility, even
	 * when they could not be newly accepted today. Preservation grants NO
	 * deletion ownership — see {@see self::canPluginDeleteAttachment()}.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $stored Existing `rt_attachment` meta value.
	 * @param string $key    Sub-key to read (`imgs` or `videos`).
	 * @return array Raw stored values, untouched.
	 */
	public static function getStoredAttachmentValues( $stored, $key ) {
		if ( ! is_array( $stored ) || ! isset( $stored[ $key ] ) || ! is_array( $stored[ $key ] ) ) {
			return [];
		}

		return array_values( $stored[ $key ] );
	}

	/**
	 * Normalise raw submitted attachment values into a clean list of integers.
	 *
	 * Shape only — this makes NO authorization decision and must never be used
	 * as one. Its job is to stop raw, untyped request data from travelling any
	 * further than it has to: the payload crosses the `rtrs_review_attachment_data`
	 * filter into extension code (Pro), so what leaves this file is a plain
	 * `int[]` rather than whatever the client sent.
	 *
	 * Tolerates every malformed shape without erroring — scalars, null, objects
	 * and nested arrays all normalise to an empty list or are skipped.
	 * Authorization happens afterwards in
	 * {@see self::sanitizeReviewAttachmentIds()}.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $raw Raw submitted value.
	 * @return int[] Positive integers, de-duplicated, order preserved.
	 */
	public static function normalizeSubmittedAttachmentIds( $raw ) {
		if ( ! is_array( $raw ) ) {
			return [];
		}

		$out = [];
		foreach ( $raw as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$id = absint( $value );
			if ( $id && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}

		return $out;
	}

	/**
	 * Read a scalar request key safely.
	 *
	 * `sanitize_key()` calls `strtolower()`, which raises a TypeError on an
	 * array. Its own `is_scalar()` guard only arrived in a WordPress newer than
	 * this plugin's declared minimum, so submitting `rt_image_source[]=self`
	 * would otherwise be an unauthenticated fatal. Guard it here rather than
	 * relying on the host's WordPress version.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw request value.
	 * @return string Sanitised key, or an empty string when not scalar.
	 */
	public static function sanitizeRequestKey( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		return sanitize_key( wp_unslash( $value ) );
	}

	/**
	 * Validate submitted review attachment IDs.
	 *
	 * The single entry point shared by review creation, review editing and the
	 * Pro video field, so one rule governs every write into `rt_attachment`.
	 *
	 * Returns two lists because referencing and owning are separate decisions:
	 *
	 *  - `ids`      what may be stored on the review;
	 *  - `bindable` the subset the caller genuinely uploaded, which may be bound
	 *               to the review and therefore become plugin-deletable.
	 *
	 * An ID is accepted when EITHER it passes a fresh ownership check (and is not
	 * already claimed by a different review), OR it is already referenced by this
	 * review. The second branch is backwards compatibility only: legacy uploads
	 * that predate the provenance metadata and existing Media Library items an
	 * administrator picked keep working, but land in `ids` and never in
	 * `bindable`, so the plugin will never delete them.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $raw  Raw submitted value. Any type — scalars, null and
	 *                    malformed structures are handled without error.
	 * @param array $args {
	 *     Optional context.
	 *
	 *     @type int   $comment_id Review being written to. 0 when unknown.
	 *     @type array $preserve   Values the review already references.
	 *     @type bool  $allowed    Whether this media type may be attached at all.
	 *                             False makes the method return nothing, so a
	 *                             disabled upload feature cannot be used as an
	 *                             alternate way in. Default true.
	 * }
	 * @return array {
	 *     @type int[] $ids      Attachment IDs safe to store.
	 *     @type int[] $bindable Subset that may be bound to the review.
	 * }
	 */
	public static function sanitizeReviewAttachmentIds( $raw, array $args = [] ) {
		$empty = [
			'ids'      => [],
			'bindable' => [],
		];

		$args = wp_parse_args(
			$args,
			[
				'comment_id' => 0,
				'preserve'   => [],
				'allowed'    => true,
			]
		);

		if ( ! $args['allowed'] ) {
			return $empty;
		}

		// Never hand a scalar, null or object to an array function. Submitting
		// `rt_attachment[imgs]=1` used to reach array_map() and fatal the
		// request — reachable by any anonymous visitor.
		if ( ! is_array( $raw ) ) {
			return $empty;
		}

		$comment_id = absint( $args['comment_id'] );

		// Values already on the review, normalised for comparison.
		$preserve = [];
		foreach ( (array) $args['preserve'] as $existing ) {
			if ( is_int( $existing ) || ( is_string( $existing ) && ctype_digit( $existing ) ) ) {
				$preserve[] = absint( $existing );
			}
		}

		$ids      = [];
		$bindable = [];

		foreach ( $raw as $value ) {
			// Nested arrays / objects are malformed input, not IDs.
			if ( is_array( $value ) || is_object( $value ) ) {
				continue;
			}

			$attachment_id = absint( $value );
			if ( ! $attachment_id || in_array( $attachment_id, $ids, true ) ) {
				continue;
			}

			$bound_to = self::getReviewAttachmentBinding( $attachment_id );

			if ( $bound_to && $bound_to === $comment_id ) {
				// Already owned by this very review — nothing to re-decide.
				$ids[] = $attachment_id;
				continue;
			}

			if ( $bound_to ) {
				// Claimed by a different review (or by an unknown one, when the
				// target review is not yet known). Never re-bindable; keepable
				// only if this review already referenced it.
				if ( in_array( $attachment_id, $preserve, true ) ) {
					$ids[] = $attachment_id;
				}
				continue;
			}

			if ( self::ownsReviewUpload( $attachment_id ) ) {
				$ids[]      = $attachment_id;
				$bindable[] = $attachment_id;
				continue;
			}

			// Backwards compatibility: keep what the review already shows, but
			// grant it no ownership. Legacy uploads that predate the provenance
			// metadata and Media Library items an administrator picked land
			// here — referenceable, never deletable.
			if ( in_array( $attachment_id, $preserve, true ) ) {
				$ids[] = $attachment_id;
			}
		}

		return [
			'ids'      => $ids,
			'bindable' => $bindable,
		];
	}

	/**
	 * Authoritative validation of a complete `rt_attachment` payload.
	 *
	 * Runs AFTER `rtrs_review_attachment_data`, so every ID that reaches review
	 * metadata is validated by the free plugin no matter which extension put it
	 * there. Pro validates its own video IDs as well; this pass means a stale or
	 * missing extension can never widen the boundary.
	 *
	 * External sources hold URL strings rather than IDs and are passed through
	 * untouched — they are sanitised at the point they are accepted and can never
	 * reach attachment deletion.
	 *
	 * @since 1.0.0
	 *
	 * @param array $attachments Attachment payload about to be stored.
	 * @param array $args {
	 *     Context.
	 *
	 *     @type int   $comment_id    Review being written to.
	 *     @type mixed $preserve      Existing `rt_attachment` meta, for edits.
	 *     @type bool  $image_allowed Whether image attachments may be stored.
	 *     @type bool  $video_allowed Whether video attachments may be stored.
	 * }
	 * @return array {
	 *     @type array $attachments Validated payload.
	 *     @type int[] $bindable    IDs that may be bound to the review.
	 * }
	 */
	public static function secureReviewAttachmentData( $attachments, array $args = [] ) {
		if ( ! is_array( $attachments ) ) {
			return [
				'attachments' => [],
				'bindable'    => [],
			];
		}

		$args = wp_parse_args(
			$args,
			[
				'comment_id'    => 0,
				'preserve'      => [],
				'image_allowed' => true,
				'video_allowed' => true,
			]
		);

		$bindable = [];

		$media = [
			'imgs'   => [ 'source' => 'image_source', 'allowed' => (bool) $args['image_allowed'] ],
			'videos' => [ 'source' => 'video_source', 'allowed' => (bool) $args['video_allowed'] ],
		];

		foreach ( $media as $key => $spec ) {
			if ( ! isset( $attachments[ $key ] ) ) {
				continue;
			}

			// External entries are URLs, not attachment IDs. Leave them alone.
			if ( isset( $attachments[ $spec['source'] ] ) && 'external' === $attachments[ $spec['source'] ] ) {
				continue;
			}

			$result = self::sanitizeReviewAttachmentIds(
				$attachments[ $key ],
				[
					'comment_id' => $args['comment_id'],
					'preserve'   => self::getStoredAttachmentValues( $args['preserve'], $key ),
					'allowed'    => $spec['allowed'],
				]
			);

			if ( $result['ids'] ) {
				$attachments[ $key ] = $result['ids'];
				$bindable            = array_merge( $bindable, $result['bindable'] );
			} else {
				// Nothing survived validation — store nothing, matching the
				// "only persist what is real" behaviour of the original code.
				unset( $attachments[ $key ], $attachments[ $spec['source'] ] );
			}
		}

		return [
			'attachments' => $attachments,
			'bindable'    => array_values( array_unique( $bindable ) ),
		];
	}

	/**
	 * Carry over stored media the edit request did not submit.
	 *
	 * A front-end edit rewrites the whole `rt_attachment` meta. Media whose
	 * fields were not part of the request (the field is not editable, or the
	 * add-on that renders it is inactive) must survive, so the stored entry is
	 * kept as-is. It was validated when first saved and gains no new binding.
	 *
	 * @since 3.1.4
	 *
	 * @param array $attachments Validated payload about to be stored.
	 * @param mixed $stored      Existing `rt_attachment` meta.
	 * @param array $request     Filtered edit request (e.g. $_POST).
	 * @return array
	 */
	public static function keepUnsubmittedAttachments( $attachments, $stored, array $request ) {
		$attachments = is_array( $attachments ) ? $attachments : [];
		if ( ! is_array( $stored ) ) {
			return $attachments;
		}

		$media = [
			'imgs'   => [ 'field' => 'image', 'source' => 'image_source' ],
			'videos' => [ 'field' => 'video', 'source' => 'video_source' ],
		];

		foreach ( $media as $key => $spec ) {
			if ( ! isset( $stored[ $key ] ) || isset( $attachments[ $key ] ) ) {
				continue;
			}
			foreach ( self::REVIEW_EDIT_FIELD_KEYS[ $spec['field'] ] as $request_key ) {
				list( $parent, $child ) = array_pad( explode( '.', $request_key, 2 ), 2, null );
				if ( null === $child ? isset( $request[ $parent ] ) : isset( $request[ $parent ][ $child ] ) ) {
					continue 2;
				}
			}
			$attachments[ $key ] = $stored[ $key ];
			if ( isset( $stored[ $spec['source'] ] ) ) {
				$attachments[ $spec['source'] ] = $stored[ $spec['source'] ];
			}
		}

		return $attachments;
	}

	/**
	 * Bind validated review uploads to the review that owns them.
	 *
	 * Must be called only with IDs returned in the `bindable` list of
	 * {@see self::sanitizeReviewAttachmentIds()} — binding is what authorises
	 * later deletion, so it may never be applied to unvalidated input.
	 *
	 * An attachment already bound to a different review is skipped rather than
	 * silently re-bound, so one review can never steal another's media.
	 *
	 * @since 1.0.0
	 *
	 * @param array $attachment_ids Validated attachment IDs.
	 * @param int   $comment_id     Review to bind them to.
	 * @return void
	 */
	public static function bindReviewAttachments( $attachment_ids, $comment_id ) {
		$comment_id = absint( $comment_id );
		if ( ! $comment_id || ! is_array( $attachment_ids ) ) {
			return;
		}

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			if ( ! $attachment_id || ! self::isReviewUpload( $attachment_id ) ) {
				continue;
			}

			// Re-prove ownership here rather than trusting the caller to have
			// passed a validated list. Binding is the ONLY grant of deletion
			// authority, so the grant must be self-validating: a future caller
			// handing this method an unvalidated list must not be able to make
			// an attachment it does not own plugin-deletable.
			if ( ! self::ownsReviewUpload( $attachment_id ) ) {
				continue;
			}

			$bound_to = self::getReviewAttachmentBinding( $attachment_id );
			if ( $bound_to && $bound_to !== $comment_id ) {
				continue;
			}

			if ( $bound_to !== $comment_id ) {
				update_post_meta( $attachment_id, self::REVIEW_BINDING_META, $comment_id );
			}
		}
	}

	/**
	 * Whether the current user may submit more than one review per post.
	 *
	 * Mirrors the historic comparison exactly: the Review → "Multiple review"
	 * checkbox stores an empty string when unchecked, which `get_options()`
	 * resolves to the `'no'` default, so an unconfigured site keeps the
	 * one-review-per-user behaviour it has always had.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when multiple reviews are allowed.
	 */
	public static function isMultipleReviewAllowed() {
		return 'no' !== rtrs()->get_options( 'rtrs_review_settings', [ 'multiple_review', 'no' ] );
	}

	/**
	 * Whether a user has already left a rated review on a post.
	 *
	 * This is the persistent state behind the "already submitted" notice: it is
	 * derived from the comments table on every request, so it survives page
	 * caches, cookie expiry and a new browser session.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID. Defaults to the post being rendered.
	 * @param int $user_id User ID. Defaults to the current user.
	 * @return bool True when a rated review by that user exists on that post.
	 */
	public static function hasUserReviewed( $post_id = 0, $user_id = 0 ) {
		$post_id = $post_id ? absint( $post_id ) : (int) get_the_ID();
		$user_id = $user_id ? absint( $user_id ) : (int) get_current_user_id();

		if ( ! $post_id || ! $user_id ) {
			return false;
		}

		$existing = get_comments(
			[
				'user_id'    => $user_id,
				'post_id'    => $post_id,
				'count'      => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Necessary to detect whether the current user has already left a rating on this post.
				'meta_query' => [
					[
						'key'     => 'rating',
						'value'   => [ 1, 5 ],
						'compare' => 'BETWEEN',
					],
				],
			]
		);

		return (int) $existing > 0;
	}

	/**
	 * Whether the review form must be replaced by the "already submitted" notice.
	 *
	 * Guests are never locked out here — the historic check only ever applied to
	 * logged-in users, and widening it is a separate concern from this UX fix.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID. Defaults to the post being rendered.
	 * @return bool True when the form should not be rendered.
	 */
	public static function isReviewFormLocked( $post_id = 0 ) {
		if ( ! is_user_logged_in() || self::isMultipleReviewAllowed() ) {
			return false;
		}

		return self::hasUserReviewed( $post_id );
	}

	/**
	 * Map a freshly submitted comment to the submission state to advertise.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Comment $comment Comment just created by the submission.
	 * @return string Either self::SUBMITTED_APPROVED or self::SUBMITTED_PENDING.
	 */
	public static function submissionStateForComment( $comment ) {
		return ( $comment instanceof \WP_Comment && '1' === (string) $comment->comment_approved )
			? self::SUBMITTED_APPROVED
			: self::SUBMITTED_PENDING;
	}

	/**
	 * Resolve the one-shot post-submission state for this request.
	 *
	 * The redirect query arg is authoritative because it survives a full-page
	 * cache; the cookie is kept only as a fallback for installs whose redirect
	 * is rewritten by something else, and for the legacy `1` flag written by
	 * earlier releases.
	 *
	 * @since 1.0.0
	 *
	 * @return string self::SUBMITTED_APPROVED, self::SUBMITTED_PENDING, or ''.
	 */
	public static function getSubmissionState() {
		$allowed = [ self::SUBMITTED_APPROVED, self::SUBMITTED_PENDING ];

		// sanitizeRequestKey(), not sanitize_key(): this runs on `init` for every
		// request, and `?rtrs_submitted[]=x` (or an array-shaped cookie) would
		// otherwise reach strtolower() with an array. Current WordPress guards
		// that inside sanitize_key() itself, so on a supported host this is
		// defence-in-depth rather than a live fix — it costs nothing and keeps
		// the behaviour correct on hosts running below the declared minimum.
		// Reuses the existing helper so every request-key read shares one rule.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display state; no action is taken and the value is allow-listed below.
		if ( ! empty( $_GET[ self::SUBMITTED_ARG ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$state = is_scalar( $_GET[ self::SUBMITTED_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::SUBMITTED_ARG ] ) ) : '';
			if ( in_array( $state, $allowed, true ) ) {
				return $state;
			}
		}

		if ( ! empty( $_COOKIE[ self::SUBMITTED_COOKIE ] ) ) {
			$state = is_scalar( $_COOKIE[ self::SUBMITTED_COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::SUBMITTED_COOKIE ] ) ) : '';
			if ( in_array( $state, $allowed, true ) ) {
				return $state;
			}
			// Flag written by releases that recorded no state at all.
			if ( '1' === $state ) {
				return self::SUBMITTED_PENDING;
			}
		}

		return '';
	}

	/**
	 * Review notice copy, overridable from Review → Misc.
	 *
	 * Routed through the existing `rtrs_review_form_string_list` filter so every
	 * review-form string keeps a single extension point. Values are returned
	 * unescaped and escaped once at the point of output.
	 *
	 * @since 1.0.0
	 *
	 * @return array Keyed notice strings.
	 */
	public static function getReviewNoticeStrings() {
		$defaults = [
			'review_submitted_notice' => __( 'Thank you! Your review has been published.', 'review-schema' ),
			'review_pending_notice'   => __( 'Your review has been submitted and is awaiting approval. Thank you for your feedback!', 'review-schema' ),
			'already_reviewed_notice' => __( 'You have already submitted a review for this item.', 'review-schema' ),
		];

		$strings = (array) apply_filters( 'rtrs_review_form_string_list', $defaults );
		$strings = wp_parse_args( array_intersect_key( $strings, $defaults ), $defaults );

		// Settings are persisted without type coercion and the filter is public,
		// so either source can hand back a non-string. Cast before the values
		// reach esc_html(), which fatals on an array under PHP 8.
		foreach ( $strings as $key => $value ) {
			$strings[ $key ] = is_scalar( $value ) ? (string) $value : $defaults[ $key ];
		}

		return $strings;
	}

	/**
	 * Print one review notice block.
	 *
	 * Deliberately SVG-free: the Elementor Review Form widget passes the whole
	 * shortcode output through `wp_kses()` with an allow-list that contains no
	 * `svg`, so an icon drawn with SVG silently disappears on that surface only.
	 * A text glyph renders identically on all three surfaces and needs no change
	 * to the security-reviewed allow-list.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     @type string $id      Element id, also used by the scroll helper.
	 *     @type string $title   Bold heading. Escaped here.
	 *     @type string $message Body copy. Escaped here.
	 *     @type string $glyph   Plain-text icon character. Escaped here, so pass
	 *                          a literal such as '✓' — not an HTML entity.
	 *     @type array  $palette bg, border, accent, heading, body colours.
	 *     @type bool   $scroll  Whether to scroll the notice into view.
	 * }
	 * @return void
	 */
	private static function renderNotice( $args ) {
		$palette = $args['palette'];
		$style   = sprintf(
			'margin: 20px 0; padding: 16px 20px; background: %1$s; border: 1px solid %2$s; border-left: 4px solid %3$s; border-radius: 8px; display: flex; align-items: flex-start; gap: 12px;',
			$palette['bg'],
			$palette['border'],
			$palette['accent']
		);
		$badge   = sprintf(
			'flex-shrink: 0; width: 24px; height: 24px; background: %1$s; border-radius: 50%%; display: flex; align-items: center; justify-content: center; margin-top: 1px; color: #fff; font-size: 14px; font-weight: 700; line-height: 1;',
			$palette['accent']
		);
		?>
		<div id="<?php echo esc_attr( $args['id'] ); ?>" class="rtrs-review-notice" style="<?php echo esc_attr( $style ); ?>">
			<span style="<?php echo esc_attr( $badge ); ?>" aria-hidden="true"><?php echo esc_html( $args['glyph'] ); ?></span>
			<div>
				<strong style="display: block; color: <?php echo esc_attr( $palette['heading'] ); ?>; font-size: 15px; margin-bottom: 2px;"><?php echo esc_html( $args['title'] ); ?></strong>
				<span style="color: <?php echo esc_attr( $palette['body'] ); ?>; font-size: 14px;"><?php echo esc_html( $args['message'] ); ?></span>
			</div>
		</div>
		<?php
		if ( empty( $args['scroll'] ) ) {
			return;
		}
		?>
		<?php // This script must contain no bare &, < or >: the Elementor Review Form widget pipes the whole output through wp_kses(), which entity-encodes them even inside <script> — "&&" would arrive as "&amp;&amp;" and throw a SyntaxError, silently killing the URL clean-up below. Hence the nested ifs rather than &&. ?>
		<script>
			(function(){
				var el = document.getElementById(<?php echo wp_json_encode( $args['id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>);
				if (el) { el.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
				// Drop the one-shot state from the URL so a reload does not repeat the notice.
				if (window.history) {
					if (window.history.replaceState) {
						try {
							var url = new URL(window.location.href);
							url.searchParams.delete(<?php echo wp_json_encode( self::SUBMITTED_ARG, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>);
							window.history.replaceState({}, document.title, url.pathname + (url.search ? url.search : '') + url.hash);
						} catch (e) {}
					}
				}
			})();
		</script>
		<?php
	}

	/**
	 * Print the post-submission confirmation, at most once per request.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function renderSubmissionNotice() {
		static $rendered = false;
		if ( $rendered ) {
			return;
		}

		$state = self::getSubmissionState();
		if ( ! $state ) {
			return;
		}

		$rendered = true;
		$strings  = self::getReviewNoticeStrings();

		if ( self::SUBMITTED_APPROVED === $state ) {
			$title   = __( 'Review Submitted Successfully!', 'review-schema' );
			$message = $strings['review_submitted_notice'];
		} else {
			$title   = __( 'Review Submitted', 'review-schema' );
			$message = $strings['review_pending_notice'];
		}

		/**
		 * Filters the post-submission notice body.
		 *
		 * Retained for backward compatibility: before the approved and pending
		 * states were told apart there was a single message, and this filter was
		 * the only way to change it. It still receives whichever body is about to
		 * be printed, and now also the resolved state.
		 *
		 * @since 1.0.0
		 *
		 * @param string $message Notice body.
		 * @param string $state   self::SUBMITTED_APPROVED or self::SUBMITTED_PENDING.
		 */
		$filtered = apply_filters( 'rtrs_review_form_submited_notice', $message, $state );

		// Same guard as getReviewNoticeStrings(): a third party returning a
		// non-scalar must not reach esc_html(), which fatals on an array.
		$message = is_scalar( $filtered ) ? (string) $filtered : $message;

		self::renderNotice(
			[
				'id'      => 'rtrs-review-success',
				'title'   => $title,
				'message' => $message,
				'glyph'   => '✓',
				'scroll'  => true,
				'palette' => [
					'bg'      => '#f0fdf4',
					'border'  => '#bbf7d0',
					'accent'  => '#22c55e',
					'heading' => '#166534',
					'body'    => '#15803d',
				],
			]
		);
	}

	/**
	 * Print the persistent "you already reviewed this" notice, at most once.
	 *
	 * Rendered in place of the form, not before it: the form is not output at
	 * all in this state, so there is nothing for `comment_form_before` to
	 * precede.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function renderAlreadyReviewedNotice() {
		static $rendered = false;
		if ( $rendered ) {
			return;
		}
		$rendered = true;

		$strings = self::getReviewNoticeStrings();

		self::renderNotice(
			[
				'id'      => 'rtrs-review-already-submitted',
				'title'   => __( 'Review Already Submitted', 'review-schema' ),
				'message' => $strings['already_reviewed_notice'],
				'glyph'   => 'i',
				'scroll'  => false,
				'palette' => [
					'bg'      => '#eff6ff',
					'border'  => '#bfdbfe',
					'accent'  => '#3b82f6',
					'heading' => '#1e40af',
					'body'    => '#1d4ed8',
				],
			]
		);
	}

	/**
	 * Render the whole review-form area.
	 *
	 * Single owner of form visibility for every surface — the native comments
	 * template, the `[rtrs-review-form]` shortcode, and the Elementor Review
	 * Form widget (which renders through the shortcode). It decides, in order:
	 *
	 *   1. `review-form-hide` post-type option → render nothing at all, unless
	 *      the caller is the `[rtrs-review-form]` shortcode. That option only
	 *      hides the native form; the shortcode is the documented way to place
	 *      the form elsewhere while it is enabled.
	 *   2. Form locked (multiple reviews off + user already reviewed) → render a
	 *      notice instead of the form. A submission that just happened gets its
	 *      confirmation; every later visit gets the persistent notice.
	 *   3. Otherwise → the review form, preceded by the submission notice which
	 *      `comment_form_before` prints from inside `comment_form()`.
	 *
	 * @since 1.0.0
	 *
	 * @param array $p_meta           Post-type review configuration from Functions::getMetaByPostType().
	 * @param bool  $ignore_form_hide Whether to skip the `review-form-hide` rule. Only the
	 *                                `[rtrs-review-form]` shortcode passes true (and so the
	 *                                Elementor Review Form widget, which renders through it).
	 * @return void
	 */
	public static function render_review_form_area( $p_meta = [], $ignore_form_hide = false ) {
		if ( ! $ignore_form_hide && ! empty( $p_meta['review-form-hide'][0] ) ) {
			return;
		}

		if ( self::isReviewFormLocked() ) {
			if ( self::getSubmissionState() ) {
				self::renderSubmissionNotice();
			} else {
				self::renderAlreadyReviewedNotice();
			}

			// Users who may answer reviews keep the form in the DOM, hidden by
			// `.rtrs-multiple-comment .rtrs-review-form` exactly as before this
			// change: comment-reply.js relocates that single `#respond`
			// container underneath the review being answered, and
			// `.rtrs-review-list .rtrs-review-form` makes it visible there.
			// Removing it for them would leave a dead Reply link. For everyone
			// else the form is not emitted at all, so there is no usable review
			// form and no blank area — just the notice.
			if ( self::has_reply_permition() ) {
				echo '<div class="rtrs-multiple-comment">';
				self::render_comment_form();
				echo '</div>';
			}

			return;
		}

		self::render_comment_form();
	}

	/**
	 * Print the review form plus the novalidate fix-up that ships with it.
	 *
	 * The fix-up removes the `novalidate` attribute WordPress adds to the
	 * comment form so the browser enforces the required review fields.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private static function render_comment_form() {
		self::the_comment_form();
		?>
		<script>
			jQuery( document ).ready(function($) {
				$('#comment_form').removeAttr('novalidate');
			});
		</script>
		<?php
	}

	/**
	 * Undocumented function
	 *
	 * @return void
	 */
	public static function the_comment_form() {
		if ( is_singular( 'product' ) ) {
			if ( self::has_reply_permition() || 'no' === get_option( 'woocommerce_review_rating_verification_required' ) || wc_customer_bought_product( '', get_current_user_id(), get_the_ID() ) ) {
				comment_form();
			} else {
				?>
				<p class="woocommerce-verification-required">
					<?php esc_html_e( 'Only logged in customers who have purchased this product may leave a review.', 'review-schema' ); ?>
				</p>
				<?php
			}
		} else {
			comment_form();
		}
		wp_enqueue_script( 'comment-reply' );
	}
	public static function touch_time( $edit, $for_post, $tab_index, $multi, $comment_date ) {
		global $wp_locale;
		$post = get_post();

		if ( $for_post ) {
			$edit = ! ( in_array( $post->post_status, [ 'draft', 'pending' ], true ) && ( ! $post->post_date_gmt || '0000-00-00 00:00:00' === $post->post_date_gmt ) );
		}

		$tab_index_attribute = '';
		if ( (int) $tab_index > 0 ) {
			$tab_index_attribute = " tabindex=\"$tab_index\"";
		}

		$post_date = ( $for_post ) ? $post->post_date : $comment_date;
		$jj        = ( $edit ) ? mysql2date( 'd', $post_date, false ) : current_time( 'd' );
		$mm        = ( $edit ) ? mysql2date( 'm', $post_date, false ) : current_time( 'm' );
		$aa        = ( $edit ) ? mysql2date( 'Y', $post_date, false ) : current_time( 'Y' );
		$hh        = ( $edit ) ? mysql2date( 'H', $post_date, false ) : current_time( 'H' );
		$mn        = ( $edit ) ? mysql2date( 'i', $post_date, false ) : current_time( 'i' );
		$ss        = ( $edit ) ? mysql2date( 's', $post_date, false ) : current_time( 's' );

		$cur_jj = current_time( 'd' );
		$cur_mm = current_time( 'm' );
		$cur_aa = current_time( 'Y' );
		$cur_hh = current_time( 'H' );
		$cur_mn = current_time( 'i' );
		// sanitize text
		$month = '<label><span class="screen-reader-text">' . esc_html__( 'Month', 'review-schema' ) . '</span><select class="form-required" ' . ( $multi ? '' : 'id="mm" ' ) . 'name="mm"' . $tab_index_attribute . ">\n";
		for ( $i = 1; $i < 13; $i = $i + 1 ) {
			$monthnum  = zeroise( $i, 2 );
			$monthtext = $wp_locale->get_month_abbrev( $wp_locale->get_month( $i ) );
			$month    .= "\t\t\t" . '<option value="' . esc_attr( $monthnum ) . '" data-text="' . esc_attr( $monthtext ) . '" ' . selected( $monthnum, $mm, false ) . '>';
			/* translators: 1: Month number (01, 02, etc.), 2: Month abbreviation. */
			$month .= sprintf( '%1$s-%2$s', $monthnum, $monthtext ) . "</option>\n";
		}
		$month .= '</select></label>';

		$day    = '<label><span class="screen-reader-text">' . esc_html__( 'Day', 'review-schema' ) . '</span><input type="text" ' . ( $multi ? '' : 'id="jj" ' ) . 'name="jj" value="' . esc_attr( $jj ) . '" size="2" maxlength="2"' . $tab_index_attribute . ' autocomplete="off" class="form-required" /></label>';
		$year   = '<label><span class="screen-reader-text">' . esc_html__( 'Year', 'review-schema' ) . '</span><input type="text" ' . ( $multi ? '' : 'id="aa" ' ) . 'name="aa" value="' . esc_attr( $aa ) . '" size="4" maxlength="4"' . $tab_index_attribute . ' autocomplete="off" class="form-required" /></label>';
		$hour   = '<label><span class="screen-reader-text">' . esc_html__( 'Hour', 'review-schema' ) . '</span><input type="text" ' . ( $multi ? '' : 'id="hh" ' ) . 'name="hh" value="' . esc_attr( $hh ) . '" size="2" maxlength="2"' . $tab_index_attribute . ' autocomplete="off" class="form-required" /></label>';
		$minute = '<label><span class="screen-reader-text">' . esc_html__( 'Minute', 'review-schema' ) . '</span><input type="text" ' . ( $multi ? '' : 'id="mn" ' ) . 'name="mn" value="' . esc_attr( $mn ) . '" size="2" maxlength="2"' . $tab_index_attribute . ' autocomplete="off" class="form-required" /></label>';

		echo '<div class="timestamp-wrap">';
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $month/$day/$year/$hour/$minute are built above with esc_html__/esc_attr on dynamic parts; tags are plugin-controlled.
		printf( '%1$s %2$s, %3$s at %4$s:%5$s', $month, $day, $year, $hour, $minute );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '</div><input type="hidden" id="ss" name="ss" value="' . esc_attr( $ss ) . '" />';

		if ( $multi ) {
			return;
		}

		echo "\n\n";

		$map = [
			'mm' => [ $mm, $cur_mm ],
			'jj' => [ $jj, $cur_jj ],
			'aa' => [ $aa, $cur_aa ],
			'hh' => [ $hh, $cur_hh ],
			'mn' => [ $mn, $cur_mn ],
		];

		foreach ( $map as $timeunit => $value ) {
			list($unit, $curr) = $value;

			echo '<input type="hidden" id="hidden_' . esc_attr( $timeunit ) . '" name="hidden_' . esc_attr( $timeunit ) . '" value="' . esc_attr( $unit ) . '" />' . "\n";
			$cur_timeunit = 'cur_' . $timeunit;
			echo '<input type="hidden" id="' . esc_attr( $cur_timeunit ) . '" name="' . esc_attr( $cur_timeunit ) . '" value="' . esc_attr( $curr ) . '" />' . "\n";
		}
		?>
		<p>
			<a href="#edit_timestamp" class="save-timestamp hide-if-no-js button"><?php esc_html_e( 'OK', 'review-schema' ); ?></a>
			<a href="#edit_timestamp" class="cancel-timestamp hide-if-no-js button-cancel"><?php esc_html_e( 'Cancel', 'review-schema' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Review time display with time formate
	 *
	 * @return string
	 */
	public static function comment_review_time( $comment ) {
		$p_meta              = Functions::getMetaByPostType( get_post_type() );
		$human_readable_time = isset( $p_meta['human-time-diff'] ) && $p_meta['human-time-diff'][0] == '1' ? false : true;

		if ( $human_readable_time ) {
			$time = human_time_diff( strtotime( $comment->comment_date ), current_time( 'timestamp' ) ) . ' ' . esc_html__( 'ago', 'review-schema' );
		} else {
			$time = gmdate( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $comment->comment_date ) );
		}
		return $time;
	}

	/**
	 * Deprecated: the implementation has moved to SchemaEngine AI Pro.
	 *
	 * Retained only so SchemaEngine AI Pro versions older than 3.0.0-rc-1,
	 * which still call it, do not fatal. Does nothing and returns nothing.
	 *
	 * @deprecated 4.0.0 Use ReviewFnsPro::review_entity_stars() in SchemaEngine AI Pro.
	 *
	 * @param mixed $rating Unused.
	 * @return void
	 */
	public static function review_entity_stars( $rating ) {
		_deprecated_function( __METHOD__, '4.0.0', 'ReviewFnsPro::review_entity_stars() in SchemaEngine AI Pro' );

		// Intentionally empty for backward compatibility with older extension.
	}

	/**
	 *  SchemaEngine AI Star Icon.
	 *
	 * @package SchemaEngine AI
	 *
	 * @since 1.0
	 */
	public static function review_stars( $rating, $dash_icon = false ) {
		ob_start();
		for ( $x = 0; $x < 5; $x++ ) {
			if ( $rating && floor( $rating ) - $x >= 1 ) {
				if ( $dash_icon ) {
					echo '<i class="dashicons dashicons-star-filled"></i>';
				} else {
					echo '<i class="rtrs-star"></i>';
				}
			} elseif ( $rating && $rating - $x > 0 ) {
				if ( $dash_icon ) {
					echo '<i class="dashicons dashicons-star-half"></i>';
				} else {
					echo '<i class="rtrs-star-half-alt"></i>';
				}
			} else {
				if ( $dash_icon ) {
					echo '<i class="dashicons dashicons-star-empty"></i>';
				} else {
					echo '<i class="rtrs-star-empty"></i>';
				}
			}
		}

		return ob_get_clean();
	}

	/**
	 * Review list pagination types.
	 *
	 * Free offers WordPress page links ("number"); the Pro plugin adds its AJAX
	 * modes through the `rtrs_pagination_type` filter.
	 *
	 * @return array Type key => label.
	 */
	public static function pagination_types() {
		return apply_filters( 'rtrs_pagination_type', [ 'number' => esc_html__( 'Number', 'review-schema' ) ] );
	}

	/**
	 * Saved pagination type of a review config, or "number" when that type is
	 * not available (e.g. a Pro mode saved earlier while Pro is now inactive).
	 *
	 * @param array $p_meta Review config post meta.
	 *
	 * @return string
	 */
	public static function pagination_type( $p_meta ) {
		$type = isset( $p_meta['pagination_type'][0] ) ? (string) $p_meta['pagination_type'][0] : 'number';

		$types = self::pagination_types();

		return is_array( $types ) && array_key_exists( $type, $types ) ? $type : 'number';
	}
}
