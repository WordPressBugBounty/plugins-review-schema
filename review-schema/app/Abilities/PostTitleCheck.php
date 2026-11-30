<?php
/**
 * `post_title` and `post_url` inputs of the SchemaEngine AI abilities.
 *
 * MCP clients show a tool's input on the approval card, so passing the post's
 * current title and URL lets the user see WHICH post will change ("Post id
 * 5408" alone does not). The write tools and the read tools that work on one
 * post require both (D13, task 19.1; read tools used to accept them
 * optionally). A passed title must match the post's current title
 * (case-insensitive, whitespace collapsed, HTML entities decoded) and a passed
 * URL its permalink (scheme, www., trailing slash, case and percent-encoding
 * ignored; a post that is not public also matches its future permalink); a
 * mismatch refuses the call and names the actual value.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PostTitleCheck
 */
class PostTitleCheck {

	/**
	 * Error code of a mismatched title.
	 */
	const ERROR_CODE = 'rtrs_post_title_mismatch';

	/**
	 * Error code of a mismatched URL.
	 */
	const URL_ERROR_CODE = 'rtrs_post_url_mismatch';

	/**
	 * Error code of a missing title or URL on a write tool.
	 */
	const MISSING_ERROR_CODE = 'rtrs_post_identity_required';

	/**
	 * Inputs the write tools require (merge into their `required` list).
	 */
	const REQUIRED = [ 'post_title', 'post_url' ];

	/**
	 * Longest URL accepted.
	 */
	const MAX_URL_LENGTH = 2000;

	/**
	 * Longest title accepted.
	 */
	const MAX_LENGTH = 300;

	/**
	 * Input schema of post_title (required by the write tools and the one-post read tools).
	 *
	 * @param string $what Whose title: '' for the post itself, or e.g. "the review's post".
	 * @return array
	 */
	public static function schema( $what = '' ) {
		return [
			'type'        => 'string',
			'maxLength'   => self::MAX_LENGTH,
			'description' => '' !== $what
				/* translators: %s: whose title, e.g. "the review's post". */
				? sprintf( __( 'Always pass the current title of %s (post_title from get-schema-report, get-seo-details or get-saved-schema, or title from find-post) so the user sees which post this is on the approval card. If it does not match the current title, nothing is changed.', 'review-schema' ), $what )
				: __( 'Always pass the post\'s current title (post_title from get-schema-report, get-seo-details or get-saved-schema, or title from find-post) so the user sees which post will change on the approval card. If it does not match the current title, nothing is changed.', 'review-schema' ),
		];
	}

	/**
	 * The first sentence of the read tools that work on one post (D13, 19.2).
	 *
	 * @return string
	 */
	public static function read_note() {
		return __( 'Requires post_id, post_title and post_url (from find-post or the last report).', 'review-schema' );
	}

	/**
	 * Input schema of post_title on a read tool (nothing changes: the call is refused).
	 *
	 * @return array
	 */
	public static function read_schema() {
		return [
			'type'        => 'string',
			'maxLength'   => self::MAX_LENGTH,
			'description' => __( 'The post\'s current title (post_title from find-post or the last report) so the approval card shows which post this is about. If it doesn\'t match the post, the call is refused.', 'review-schema' ),
		];
	}

	/**
	 * Input schema of post_url on a read tool.
	 *
	 * @return array
	 */
	public static function read_url_schema() {
		return [
			'type'        => 'string',
			'maxLength'   => self::MAX_URL_LENGTH,
			'description' => __( 'The post\'s URL (post_url from find-post or the last report; for a post that is not published yet its ?p= link) so the approval card shows which post this is about. If it doesn\'t match the post, the call is refused.', 'review-schema' ),
		];
	}

	/**
	 * The refusal for a read tool called without post_title or post_url.
	 *
	 * @param int $post_id Post ID (0: not known yet).
	 * @return \WP_Error
	 */
	public static function read_missing_error( $post_id = 0 ) {
		$post_id = (int) $post_id;
		$known   = $post_id > 0 && get_post( $post_id );
		$message = $known
			/* translators: 1: the post's current title, 2: its URL. */
			? sprintf( __( 'post_title and post_url are required, so the approval card shows which post this is about. This post is "%1$s" (%2$s). Call again with post_title and post_url (from find-post).', 'review-schema' ), self::current( $post_id ), self::current_url( $post_id ) )
			: __( 'post_title and post_url are required, so the approval card shows which post this is about. Call again with post_title and post_url (from find-post).', 'review-schema' );

		return new \WP_Error( self::MISSING_ERROR_CODE, $message, [ 'status' => 400 ] );
	}

	/**
	 * Input validation of the read tools (wp_ability_validate_input): a call
	 * that is refused because post_title or post_url is missing gets the read
	 * tools' message ("Call again with …") instead of the generic one. Only for
	 * read-only SchemaEngine AI tools that require both (the write tools keep
	 * their wording). The title and URL are named only for a caller who may
	 * edit the post (the same as the tool's own permission check).
	 *
	 * @param true|\WP_Error $is_valid Validation result.
	 * @param mixed          $input    Ability input.
	 * @param string         $name     Ability name.
	 * @return true|\WP_Error
	 */
	public static function explain_missing_read_input( $is_valid, $input, $name = '' ) {
		if ( ! is_wp_error( $is_valid ) || ! is_string( $name ) || 0 !== strpos( $name, AbilitiesInit::CATEGORY . '/' ) || ! function_exists( 'wp_get_ability' ) ) {
			return $is_valid;
		}
		$input = is_array( $input ) ? $input : [];
		if ( isset( $input['post_title'], $input['post_url'] ) ) {
			return $is_valid;
		}
		$ability = wp_get_ability( $name );
		$schema  = $ability ? $ability->get_input_schema() : [];
		$meta    = $ability ? $ability->get_meta() : [];
		if ( empty( $meta['annotations']['readonly'] ) || array_diff( self::REQUIRED, (array) ( $schema['required'] ?? [] ) ) ) {
			return $is_valid;
		}
		$post_id = isset( $input['post_id'] ) && is_numeric( $input['post_id'] ) ? (int) $input['post_id'] : 0;

		return self::read_missing_error( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ? $post_id : 0 );
	}

	/**
	 * Input schema of post_url.
	 *
	 * @param string $what Whose URL: '' for the post itself, or e.g. "the review's post".
	 * @return array
	 */
	public static function url_schema( $what = '' ) {
		return [
			'type'        => 'string',
			'maxLength'   => self::MAX_URL_LENGTH,
			'description' => '' !== $what
				/* translators: %s: whose URL, e.g. "the review's post". */
				? sprintf( __( 'Always pass the URL of %s (post_url from find-post, or post.url from list-reviews / get-review) so the user sees which post this is on the approval card. If it does not match the post, nothing is changed.', 'review-schema' ), $what )
				: __( 'Always pass the post\'s URL (post_url from find-post, get-schema-report, get-seo-details or get-saved-schema; for a post that is not published yet its ?p= link) so the user sees which post will change on the approval card. If it does not match the post, nothing is changed.', 'review-schema' ),
		];
	}

	/**
	 * Refuse when a passed title or URL does not name the post, or (write
	 * tools, $required) when either is missing.
	 *
	 * @param mixed $input    Ability input.
	 * @param int   $post_id  Post ID.
	 * @param bool  $required Whether post_title and post_url are required.
	 * @param bool  $read     A read tool (D13, 19.2): its own message for a missing title or URL.
	 * @return \WP_Error|null Null when everything passed matches.
	 */
	public static function verify( $input, $post_id, $required = false, $read = false ) {
		$input = is_array( $input ) ? $input : [];
		if ( $required && $read && ( ! isset( $input['post_title'] ) || ! isset( $input['post_url'] ) ) ) {
			return self::read_missing_error( $post_id );
		}
		if ( $required && ( ! isset( $input['post_title'] ) || ! isset( $input['post_url'] ) ) ) {
			return new \WP_Error(
				self::MISSING_ERROR_CODE,
				sprintf(
					/* translators: 1: the post's current title, 2: its URL. */
					__( 'Nothing was changed: pass post_title and post_url so the user sees which post this is. This post is "%1$s" (%2$s). Check that this is the post the user means.', 'review-schema' ),
					self::current( $post_id ),
					self::current_url( $post_id )
				),
				[
					'status'       => 400,
					'actual_title' => self::current( $post_id ),
					'actual_url'   => self::current_url( $post_id ),
				]
			);
		}
		if ( isset( $input['post_url'] ) && ! self::url_matches( $input['post_url'], $post_id ) ) {
			$actual = self::current_url( $post_id );

			return new \WP_Error(
				self::URL_ERROR_CODE,
				sprintf(
					/* translators: %s: the post's current URL. */
					__( 'Nothing was changed: post_url does not match this post. Its URL is %s. Check that this is the post the user means.', 'review-schema' ),
					$actual
				),
				[
					'status'     => 409,
					'actual_url' => $actual,
				]
			);
		}
		if ( ! isset( $input['post_title'] ) ) {
			return null;
		}

		$actual = self::current( $post_id );
		if ( self::title_matches( $input['post_title'], $actual ) ) {
			return null;
		}

		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: the post's current title. */
				__( 'Nothing was changed: post_title does not match this post. Its current title is "%s". Check that this is the post the user means.', 'review-schema' ),
				$actual
			),
			[
				'status'       => 409,
				'actual_title' => $actual,
			]
		);
	}

	/**
	 * The post's current title as plain text.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function current( $post_id ) {
		$title = get_post_field( 'post_title', (int) $post_id, 'raw' );

		return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( is_string( $title ) ? $title : '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	}

	/**
	 * The post's URL (get_permalink(): the ?p= link for a post that is not
	 * public yet).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function current_url( $post_id ) {
		$url = get_permalink( (int) $post_id );

		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * Whether a passed URL names the post: its permalink, or for a post that
	 * is not public yet also its future permalink.
	 *
	 * @param mixed $url     Passed URL.
	 * @param int   $post_id Post ID.
	 * @return bool
	 */
	public static function url_matches( $url, $post_id ) {
		$given = self::normalize_url( $url );
		if ( '' === $given ) {
			return false;
		}
		$known = [ self::current_url( $post_id ) ];
		$post  = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'publish' !== $post->post_status ) {
			if ( ! function_exists( 'get_sample_permalink' ) ) {
				require_once ABSPATH . 'wp-admin/includes/post.php';
			}
			$sample = get_sample_permalink( $post );
			if ( is_array( $sample ) && isset( $sample[0], $sample[1] ) && is_string( $sample[0] ) ) {
				$known[] = str_replace( [ '%postname%', '%pagename%' ], (string) $sample[1], $sample[0] );
			}
		}
		foreach ( $known as $candidate ) {
			if ( '' !== $candidate && self::normalize_url( $candidate ) === $given ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Comparable URL: no scheme, www., fragment or trailing slash; decoded and
	 * lower-cased; the query string kept (?p=123).
	 *
	 * @param mixed $url URL.
	 * @return string
	 */
	public static function normalize_url( $url ) {
		if ( ! is_string( $url ) || strlen( $url ) > self::MAX_URL_LENGTH ) {
			return '';
		}
		// The fragment goes before any decoding; a "#" that only appears after
		// decoding (%23, &#35;) could hide text in the URL shown on the card.
		$url = rawurldecode( html_entity_decode( preg_replace( '/#.*$/s', '', trim( $url ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( false !== strpos( $url, '#' ) ) {
			return '';
		}
		$url = preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url );
		$url = preg_replace( '/^www\./i', '', $url );
		$parts = explode( '?', $url, 2 );
		$url   = rtrim( $parts[0], '/' ) . ( isset( $parts[1] ) && '' !== $parts[1] ? '?' . $parts[1] : '' );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $url, 'UTF-8' ) : strtolower( $url );
	}

	/**
	 * Whether a passed title names the post: the same normalised title, or —
	 * for a title longer than MAX_LENGTH, which no client can send in full —
	 * its first MAX_LENGTH characters after normalising (21, item 12).
	 *
	 * @param mixed  $title  Passed title.
	 * @param string $actual The post's current title.
	 * @return bool
	 */
	public static function title_matches( $title, $actual ) {
		$given = self::normalize( $title );
		$full  = self::normalize( $actual );
		if ( $given === $full ) {
			return true;
		}
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $full, 'UTF-8' ) : strlen( $full );
		if ( $len <= self::MAX_LENGTH || '' === $given ) {
			return false;
		}
		$head = function_exists( 'mb_substr' ) ? mb_substr( $full, 0, self::MAX_LENGTH, 'UTF-8' ) : substr( $full, 0, self::MAX_LENGTH );

		return rtrim( $head ) === $given;
	}

	/**
	 * Comparable form: entities decoded, tags stripped, whitespace collapsed,
	 * typographic quotes and dashes folded, lower-cased.
	 *
	 * @param mixed $title Title.
	 * @return string
	 */
	public static function normalize( $title ) {
		$title = is_scalar( $title ) ? (string) $title : '';
		$title = wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		// wptexturize() output (curly quotes, en/em dashes) matches plain input.
		$title = strtr(
			$title,
			[
				"\u{2018}" => "'",
				"\u{2019}" => "'",
				"\u{201C}" => '"',
				"\u{201D}" => '"',
				"\u{2013}" => '-',
				"\u{2014}" => '-',
				"\u{00A0}" => ' ',
			]
		);
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
	}
}
