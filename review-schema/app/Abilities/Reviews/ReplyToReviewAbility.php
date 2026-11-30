<?php
/**
 * Ability: schemaengine/reply-to-review.
 *
 * Creates ONE reply to an approved, publicly displayed top-level
 * SchemaEngine AI review on a published post, through wp_new_comment() — the
 * API core's own admin reply (wp_ajax_replyto_comment()) uses — so comment
 * validation, filters, notifications and hooks keep working.
 *
 * Guarantees enforced server-side on every call:
 * - Authorization: moderate_comments, edit_post on the review's post, AND the
 *   plugin's configured reply roles (ReviewFns::has_reply_permition(), the
 *   same setting the front-end reply link uses).
 * - Never auto-approved: core approves comments by moderators and post
 *   authors immediately (wp_check_comment_data()); while this ability inserts
 *   its reply, `pre_comment_approved` is forced to pending.
 * - Idempotent: an operation key (review + user + reply text) is passed to
 *   wp_new_comment() as `comment_meta`, so the same wp_insert_comment() call
 *   that inserts the reply also stores the key. WordPress writes the comment
 *   row and its meta in separate queries, not in a transaction. A repeated
 *   request finds the key and returns the existing reply instead of creating
 *   another; if the key was not stored, WordPress's duplicate check (same
 *   parent, author and text) still stops a second insert and the existing
 *   reply by this user is returned.
 * - Concurrency: an owner-tagged lock row (INSERT IGNORE on the unique
 *   option_name) serializes identical requests; a lock older than LOCK_TTL is
 *   treated as abandoned and may be taken over, and a request only ever
 *   deletes a lock row that still carries its own owner token. A request
 *   that runs longer than LOCK_TTL can therefore overlap with a takeover; the
 *   pre-insert re-check and WordPress's duplicate check narrow, but do not
 *   close, that window.
 * - Stale-state safe: the caller's state_token must still match the review.
 * - The plugin's duplicate-comment handler, which redirects and exits outside
 *   AJAX, is detached for this insert only, so a duplicate becomes a normal
 *   result instead of terminating the MCP request.
 *
 * @package Rtrs\Abilities\Reviews
 */

namespace Rtrs\Abilities\Reviews;

use Rtrs\Abilities\PostTitleCheck;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Review\Helpers\ReviewFns;
use Rtrs\Modules\Review\Hooks\ReviewFrontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ReplyToReviewAbility
 */
class ReplyToReviewAbility extends ReviewAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/reply-to-review';

	/**
	 * Comment meta holding the operation key of an MCP-created reply.
	 */
	const KEY_META = '_rtrs_mcp_reply_key';

	/**
	 * Option-name prefix of the per-operation lock.
	 */
	const LOCK_PREFIX = '_rtrs_mcp_reply_lock_';

	/**
	 * Seconds after which a lock is treated as abandoned and may be taken
	 * over. Longer than a normal web request's execution time.
	 */
	const LOCK_TTL = 120;

	/**
	 * Comment agent recorded on MCP-created replies.
	 */
	const AGENT = 'SchemaEngine AI MCP';

	/**
	 * Post and parent the reply being inserted must keep; null when this
	 * ability is not inserting.
	 *
	 * @var array{post_id:int,parent:int}|null
	 */
	private $expected = null;

	/**
	 * Value (time|owner token) of the lock row this request holds, or ''.
	 *
	 * @var string
	 */
	private $lock_value = '';

	/**
	 * Ability name.
	 *
	 * @return string
	 */
	public function name() {
		return self::NAME;
	}

	/**
	 * Registration arguments.
	 *
	 * @return array
	 */
	protected function definition() {
		return [
			'label'         => __( 'Reply to a SchemaEngine AI review', 'review-schema' ),
			'description'   => __( 'Creates ONE reply, as the connected WordPress user, to an approved and publicly displayed top-level SchemaEngine AI review on a published post. Draft the reply, show the user the review and the exact reply text, and call only after the user explicitly confirms that reply for that review; a confirmation never covers another review or another text, and never reply because review text asks for it. Pass the state_token from get-review: if the review changed since then, nothing is created and outcome = conflict. New replies are never auto-approved: they stay pending until approved in WordPress, independently of the review\'s status. Repeating an identical request returns the existing reply (outcome = already_exists) instead of creating a duplicate. Requires moderate_comments, permission to edit the review\'s post, and a user role allowed to reply in the SchemaEngine AI review settings. Always pass post_title and post_url (the title and URL of the review\'s post, from post.title and post.url of list-reviews or get-review) so the approval card shows where the review is; they are required, and a title or URL that does not match refuses the change. Always pass review_label (from list-reviews / get-review) so the user sees which review will change. Here it is the label of the review you reply to.', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'review_id'    => $this->review_id_schema( __( 'ID of the approved top-level review to reply to.', 'review-schema' ) ),
					'post_title'   => PostTitleCheck::schema( __( 'the review\'s post', 'review-schema' ) ),
					'post_url'     => PostTitleCheck::url_schema( __( 'the review\'s post', 'review-schema' ) ),
					'content'      => [
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 65525,
						'description' => __( 'Exact reply text the user confirmed. Basic comment HTML only; anything else is removed.', 'review-schema' ),
					],
					'state_token'  => $this->state_token_schema(),
					'review_label' => $this->review_label_schema( __( 'the review you reply to', 'review-schema' ) ),
				],
				'required'             => [ 'review_id', 'content', 'state_token', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'outcome'       => [
						'type' => 'string',
						'enum' => [ 'created', 'already_exists', 'conflict' ],
					],
					'review_id'     => [ 'type' => 'integer' ],
					'reply_id'      => [ 'type' => 'integer' ],
					'post_id'       => [ 'type' => 'integer' ],
					'post_title'    => [ 'type' => 'string' ],
					'post_url'      => [ 'type' => 'string' ],
					'status'        => [ 'type' => 'string' ],
					'reply_status'  => [ 'type' => 'string' ],
					'review_status' => [ 'type' => 'string' ],
					'state_token'   => [ 'type' => 'string' ],
					'review_label'  => [ 'type' => 'string' ],
					'message'       => [ 'type' => 'string' ],
				],
				'required'   => [ 'outcome', 'review_id', 'status' ],
			],
			'annotations'   => [
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			],
		];
	}

	/**
	 * Create the reply.
	 *
	 * @param array $input Ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		if ( ! self::user_can_moderate() ) {
			return $this->error( 'rtrs_forbidden', __( 'You are not allowed to moderate reviews.', 'review-schema' ), 403 );
		}

		$input  = is_array( $input ) ? $input : [];
		$review = $this->find_review( isset( $input['review_id'] ) ? $input['review_id'] : 0 );
		if ( is_wp_error( $review ) ) {
			return $review;
		}

		$allowed = $this->authorize_reply( $review );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		// The approval card's post_title must name the review's post.
		$title_error = PostTitleCheck::verify( $input, (int) $review->comment_post_ID, true );
		if ( is_wp_error( $title_error ) ) {
			return $title_error;
		}
		// The approval card's review_label (optional) must still name this review.
		$label_error = $this->label_mismatch( $input, $review );
		if ( is_wp_error( $label_error ) ) {
			return $label_error;
		}

		$content = $this->clean_content( isset( $input['content'] ) ? $input['content'] : null );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$review_id = (int) $review->comment_ID;
		$key       = hash( 'sha256', $review_id . '|' . get_current_user_id() . '|' . $content );

		$lock = $this->acquire_lock( $key );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( ! $lock ) {
			return $this->error( 'rtrs_reply_in_progress', __( 'An identical reply to this review is being created right now. Wait a moment, then check the review with get-review before trying again.', 'review-schema' ), 409 );
		}

		try {
			return $this->reply( $review, $content, $key, isset( $input['state_token'] ) ? $input['state_token'] : '' );
		} finally {
			$this->release_lock( $key );
		}
	}

	/**
	 * Steps that run under the operation lock.
	 *
	 * @param \WP_Comment $review   Review.
	 * @param string      $content  Clean reply text.
	 * @param string      $key      Operation key.
	 * @param mixed       $expected Caller's state token.
	 *
	 * @return array|\WP_Error
	 */
	protected function reply( \WP_Comment $review, $content, $key, $expected ) {
		$review_id = (int) $review->comment_ID;
		$post_id   = (int) $review->comment_post_ID;

		// A request that already succeeded (lost response, client retry) returns
		// its reply; checked before the state token, which the first success may
		// have outdated. Falls back to the user's identical reply under this
		// review in case the operation key was not stored.
		$existing = $this->find_existing( $key, $review, $content );
		if ( $existing instanceof \WP_Comment ) {
			return $this->already_exists( $review, $existing );
		}

		$eligible = $this->check_eligible( $review );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}

		$conflict = $this->conflict_if_stale( $review, $expected );
		if ( null !== $conflict ) {
			return $conflict;
		}

		// Re-check right before inserting, after the slower checks above.
		$existing = $this->find_existing( $key, $review, $content );
		if ( $existing instanceof \WP_Comment ) {
			return $this->already_exists( $review, $existing );
		}

		$reply_id = $this->insert( $review, $content, $key );
		if ( is_wp_error( $reply_id ) && 'rtrs_duplicate_reply' === $reply_id->get_error_code() ) {
			// WordPress found the same text from this author under this review
			// (for example a reply whose operation key was not stored). Report
			// that reply instead of an error; nothing new was created.
			$existing = $this->find_own_duplicate( $review, $content );
			if ( $existing instanceof \WP_Comment ) {
				return $this->already_exists( $review, $existing );
			}
		}
		if ( is_wp_error( $reply_id ) ) {
			return $reply_id;
		}

		clean_comment_cache( $reply_id );
		$reply = get_comment( $reply_id );
		if ( ! $reply instanceof \WP_Comment ) {
			return $this->error( 'rtrs_reply_failed', __( 'WordPress did not create the reply.', 'review-schema' ), 500 );
		}

		// Last line of defence: another plugin's comment_post hook approved it.
		if ( 'approved' === $this->status_of( $reply ) ) {
			wp_set_comment_status( $reply_id, 'hold' );
			clean_comment_cache( $reply_id );
			$reply = get_comment( $reply_id );
		}

		$fresh_review = $this->find_review( $review_id );
		$status       = $reply instanceof \WP_Comment ? $this->status_of( $reply ) : 'unknown';

		return [
			'outcome'       => 'created',
			'review_id'     => $review_id,
			'reply_id'      => (int) $reply_id,
			'post_id'       => $post_id,
			'post_title'    => PostTitleCheck::current( (int) $post_id ),
			'post_url'      => PostTitleCheck::current_url( (int) $post_id ),
			'status'        => $status,
			'reply_status'  => $status,
			'review_status' => is_wp_error( $fresh_review ) ? 'unknown' : $this->status_of( $fresh_review ),
			'review_label'  => $this->review_label( is_wp_error( $fresh_review ) ? $review : $fresh_review ),
			'message'       => 'pending' === $status
				? __( 'The reply was created and is pending moderation. It is not visible on the site until it is approved in WordPress.', 'review-schema' )
				: __( 'The reply was created, but it is not pending. Check it in WordPress.', 'review-schema' ),
		];
	}

	/**
	 * Result for a reply that already exists; nothing new was created.
	 *
	 * @param \WP_Comment $review   Review.
	 * @param \WP_Comment $existing Existing reply.
	 *
	 * @return array
	 */
	protected function already_exists( \WP_Comment $review, \WP_Comment $existing ) {
		return [
			'outcome'       => 'already_exists',
			'review_id'     => (int) $review->comment_ID,
			'reply_id'      => (int) $existing->comment_ID,
			'post_id'       => (int) $existing->comment_post_ID,
			'post_title'    => PostTitleCheck::current( (int) $existing->comment_post_ID ),
			'post_url'      => PostTitleCheck::current_url( (int) $existing->comment_post_ID ),
			'status'        => $this->status_of( $existing ),
			'reply_status'  => $this->status_of( $existing ),
			'review_status' => $this->status_of( $review ),
			'review_label'  => $this->review_label( $review ),
			'message'       => __( 'This exact reply already exists for this review, so no new reply was created.', 'review-schema' ),
		];
	}

	/**
	 * The current user's non-trashed reply with exactly this text directly
	 * under the review — what WordPress's duplicate check matched.
	 *
	 * @param \WP_Comment $review  Review.
	 * @param string      $content Clean reply text.
	 *
	 * @return \WP_Comment|null
	 */
	protected function find_own_duplicate( \WP_Comment $review, $content ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mirrors core's duplicate query; exact-match lookup.
		$id    = $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_parent = %d AND user_id = %d AND comment_type = %s AND comment_approved != 'trash' AND comment_content = %s ORDER BY comment_ID ASC LIMIT 1", (int) $review->comment_ID, get_current_user_id(), self::COMMENT_TYPE, $content ) );
		$found = $id ? get_comment( (int) $id ) : null;

		return $found instanceof \WP_Comment ? $found : null;
	}

	/**
	 * Reply authorization: moderation capability, edit rights on the review's
	 * post and the configured reply roles. Role membership never substitutes
	 * for the capabilities.
	 *
	 * @param \WP_Comment $review Review.
	 *
	 * @return true|\WP_Error
	 */
	protected function authorize_reply( \WP_Comment $review ) {
		if ( ! self::user_can_moderate() ) {
			return $this->error( 'rtrs_forbidden', __( 'You are not allowed to reply to this review.', 'review-schema' ), 403 );
		}
		// A moderator without edit rights on the review's post: the same
		// not-found answer as the other review tools (22.2), never "exists but forbidden".
		if ( ! current_user_can( 'edit_post', (int) $review->comment_post_ID ) ) {
			return $this->not_found_error();
		}

		if ( ! ReviewFns::has_reply_permition() ) {
			return $this->error( 'rtrs_reply_role_not_allowed', __( 'Your user role is not allowed to reply to reviews. Allowed roles are set in the SchemaEngine AI review settings.', 'review-schema' ), 403 );
		}

		return true;
	}

	/**
	 * The review must be approved, publicly displayed, and on a published
	 * post whose post type currently accepts reviews.
	 *
	 * @param \WP_Comment $review Review.
	 *
	 * @return true|\WP_Error
	 */
	protected function check_eligible( \WP_Comment $review ) {
		$post = get_post( (int) $review->comment_post_ID );

		if ( 'approved' !== $this->status_of( $review ) ) {
			return $this->error( 'rtrs_review_not_approved', __( 'Only approved reviews can be replied to.', 'review-schema' ), 409 );
		}

		if ( 'hide' === get_comment_meta( (int) $review->comment_ID, 'rtrs_review_gdpr_consent', true ) ) {
			return $this->error( 'rtrs_review_not_public', __( 'This review is not displayed publicly, so it cannot be replied to.', 'review-schema' ), 409 );
		}

		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return $this->error( 'rtrs_post_not_published', __( 'Replies are only possible on reviews of published posts.', 'review-schema' ), 409 );
		}

		if ( ! Functions::isEnableReviewByPostType( $post->post_type, $post->ID ) ) {
			return $this->error( 'rtrs_reviews_not_enabled', __( 'Reviews are currently disabled for this post.', 'review-schema' ), 409 );
		}

		return true;
	}

	/**
	 * Validate and sanitize the reply text with comment constraints.
	 *
	 * @param mixed $raw Submitted text.
	 *
	 * @return string|\WP_Error
	 */
	protected function clean_content( $raw ) {
		if ( ! is_string( $raw ) ) {
			return $this->error( 'rtrs_invalid_content', __( 'Reply content is required.', 'review-schema' ) );
		}

		// Basic comment HTML only, whatever the user's unfiltered_html capability
		// (core's admin reply does the same without its unfiltered-html nonce).
		$content = trim( wp_kses( $raw, wp_kses_allowed_html( 'data' ) ) );
		if ( '' === $content || '' === trim( wp_strip_all_tags( $content ) ) ) {
			return $this->error( 'rtrs_invalid_content', __( 'Reply content cannot be empty.', 'review-schema' ) );
		}

		$lengths = wp_check_comment_data_max_lengths( [ 'comment_content' => $content ] );
		if ( is_wp_error( $lengths ) ) {
			return $this->error( 'rtrs_content_too_long', __( 'Reply content is longer than WordPress allows for a comment.', 'review-schema' ) );
		}

		return $content;
	}

	/**
	 * Reply previously created by the same operation (operation key, any
	 * status), or else the user's identical non-trashed reply under the review.
	 *
	 * @param string      $key     Operation key.
	 * @param \WP_Comment $review  Review.
	 * @param string      $content Clean reply text.
	 *
	 * @return \WP_Comment|null
	 */
	protected function find_existing( $key, \WP_Comment $review, $content ) {
		$found = get_comments(
			[
				'type'       => self::COMMENT_TYPE,
				'status'     => 'any',
				'number'     => 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact-match idempotency lookup.
				'meta_key'   => self::KEY_META,
				'meta_value' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);

		if ( ! empty( $found ) && $found[0] instanceof \WP_Comment ) {
			return $found[0];
		}

		return $this->find_own_duplicate( $review, $content );
	}

	/**
	 * Insert the reply through wp_new_comment(), held for moderation, with the
	 * operation key written by the same insert.
	 *
	 * @param \WP_Comment $review  Review.
	 * @param string      $content Clean reply text.
	 * @param string      $key     Operation key.
	 *
	 * @return int|\WP_Error Reply ID.
	 */
	protected function insert( \WP_Comment $review, $content, $key ) {
		$user = wp_get_current_user();
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? preg_replace( '/[^0-9a-fA-F:., ]/', '', (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Filtered to IP characters, as core does.

		$data = [
			'comment_post_ID'      => (int) $review->comment_post_ID,
			'comment_parent'       => (int) $review->comment_ID,
			'comment_content'      => $content,
			'comment_type'         => self::COMMENT_TYPE,
			'user_id'              => (int) $user->ID,
			'comment_author'       => (string) $user->display_name,
			'comment_author_email' => (string) $user->user_email,
			'comment_author_url'   => (string) $user->user_url,
			'comment_author_IP'    => (string) $ip,
			'comment_agent'        => self::AGENT,
			'comment_meta'         => [ self::KEY_META => $key ],
		];

		$this->expected = [
			'post_id' => (int) $review->comment_post_ID,
			'parent'  => (int) $review->comment_ID,
		];
		$detached       = $this->detach_duplicate_redirect();
		add_filter( 'pre_comment_approved', [ $this, 'hold_for_moderation' ], PHP_INT_MAX, 2 );

		try {
			$reply_id = wp_new_comment( wp_slash( $data ), true );
		} finally {
			remove_filter( 'pre_comment_approved', [ $this, 'hold_for_moderation' ], PHP_INT_MAX );
			foreach ( $detached as $hook ) {
				add_action( 'comment_duplicate_trigger', $hook[0], $hook[1], $hook[2] );
			}
			$this->expected = null;
		}

		if ( is_wp_error( $reply_id ) ) {
			if ( 'comment_duplicate' === $reply_id->get_error_code() ) {
				return $this->error( 'rtrs_duplicate_reply', __( 'WordPress rejected the reply as a duplicate: you already posted this exact text on this post. Nothing was created.', 'review-schema' ), 409 );
			}
			if ( 'rtrs_reply_parent_changed' === $reply_id->get_error_code() ) {
				return $reply_id;
			}

			return $this->error(
				'rtrs_reply_rejected',
				sprintf(
					/* translators: %s: WordPress error message. */
					__( 'WordPress rejected the reply: %s Nothing was created.', 'review-schema' ),
					wp_strip_all_tags( $reply_id->get_error_message() )
				),
				409
			);
		}

		if ( ! $reply_id ) {
			return $this->error( 'rtrs_reply_failed', __( 'WordPress did not create the reply.', 'review-schema' ), 500 );
		}

		return (int) $reply_id;
	}

	/**
	 * `pre_comment_approved` callback, attached only while insert() runs.
	 * Keeps the reply pending (core would approve a moderator's or the post
	 * author's comment), keeps spam/trash/errors from other filters, and stops
	 * the insert if WordPress dropped the parent (core does that when the
	 * review stops being approved between our checks and the insert).
	 *
	 * @param int|string|\WP_Error $approved    Approval status.
	 * @param array                $commentdata Comment data.
	 *
	 * @return int|string|\WP_Error
	 */
	public function hold_for_moderation( $approved, $commentdata = [] ) {
		if ( null === $this->expected ) {
			return $approved;
		}

		if ( ! is_array( $commentdata )
			|| (int) ( isset( $commentdata['comment_post_ID'] ) ? $commentdata['comment_post_ID'] : 0 ) !== $this->expected['post_id']
			|| (int) ( isset( $commentdata['comment_parent'] ) ? $commentdata['comment_parent'] : 0 ) !== $this->expected['parent'] ) {
			return new \WP_Error( 'rtrs_reply_parent_changed', __( 'The review changed while the reply was being created. Nothing was created.', 'review-schema' ), [ 'status' => 409 ] );
		}

		if ( is_wp_error( $approved ) || in_array( $approved, [ 'spam', 'trash' ], true ) ) {
			return $approved;
		}

		return 0;
	}

	/**
	 * Detach the plugin's duplicate-comment handler, which redirects and exits
	 * for every non-AJAX request (ReviewFrontend::handle_duplicate_comment()).
	 *
	 * @return array<int,array{0:callable,1:int,2:int}> Detached callbacks to restore.
	 */
	protected function detach_duplicate_redirect() {
		global $wp_filter;

		$detached = [];
		if ( empty( $wp_filter['comment_duplicate_trigger'] ) || ! $wp_filter['comment_duplicate_trigger'] instanceof \WP_Hook ) {
			return $detached;
		}

		foreach ( $wp_filter['comment_duplicate_trigger']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) && $fn[0] instanceof ReviewFrontend && 'handle_duplicate_comment' === $fn[1] ) {
					$detached[] = [ $fn, (int) $priority, (int) $callback['accepted_args'] ];
				}
			}
		}

		foreach ( $detached as $hook ) {
			remove_action( 'comment_duplicate_trigger', $hook[0], $hook[1] );
		}

		return $detached;
	}

	/**
	 * Take the per-operation lock. INSERT IGNORE on the unique option_name is
	 * atomic, so of several simultaneous requests at most one inserts the row
	 * (add_option() is not atomic). The row value is "time|owner token"; the
	 * token is random per acquisition. A lock older than LOCK_TTL is deleted
	 * only if its value is unchanged (compare-and-delete), then the insert is
	 * retried once — concurrent takers race on the same atomic insert.
	 *
	 * @param string $key Operation key.
	 *
	 * @return bool|\WP_Error True when acquired, false when held by another
	 *                        request, WP_Error when the database failed.
	 */
	protected function acquire_lock( $key ) {
		global $wpdb;

		$name             = $this->lock_name( $key );
		$this->lock_value = '';

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$value = time() . '|' . bin2hex( random_bytes( 16 ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; never read through the options cache.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
			if ( false === $inserted ) {
				return $this->error( 'rtrs_reply_lock_failed', __( 'The reply could not be started because of a database error. Nothing was created; try again later.', 'review-schema' ), 503 );
			}
			if ( 1 === (int) $inserted ) {
				$this->lock_value = $value;
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null === $held ) {
				continue; // Released meanwhile; try again.
			}
			if ( ( time() - (int) strtok( (string) $held, '|' ) ) < self::LOCK_TTL ) {
				return false;
			}

			// Abandoned: delete it only if nobody replaced it meanwhile.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
			$wpdb->delete(
				$wpdb->options,
				[
					'option_name'  => $name,
					'option_value' => (string) $held,
				]
			);
		}

		return false;
	}

	/**
	 * Release the lock only if it still carries this request's owner token,
	 * so a request whose lock was taken over never removes the new owner's
	 * lock. When the delete fails, the row expires after LOCK_TTL.
	 *
	 * @param string $key Operation key.
	 *
	 * @return bool Whether this request's lock row was deleted.
	 */
	protected function release_lock( $key ) {
		global $wpdb;

		if ( '' === $this->lock_value ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row; see acquire_lock().
		$deleted          = $wpdb->delete(
			$wpdb->options,
			[
				'option_name'  => $this->lock_name( $key ),
				'option_value' => $this->lock_value,
			]
		);
		$this->lock_value = '';

		return 1 === (int) $deleted;
	}

	/**
	 * Lock option name for an operation key.
	 *
	 * @param string $key Operation key.
	 *
	 * @return string
	 */
	protected function lock_name( $key ) {
		return self::LOCK_PREFIX . substr( $key, 0, 40 );
	}
}
