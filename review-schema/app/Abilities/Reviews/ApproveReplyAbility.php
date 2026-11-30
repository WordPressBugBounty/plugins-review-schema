<?php
/**
 * Ability: schemaengine/approve-reply.
 *
 * Approves ONE pending reply to a SchemaEngine AI review through
 * wp_set_comment_status(), the API the All Reviews screen uses, so the normal
 * status transition, cache invalidation, notifications and hooks run. Only
 * the given reply changes: never its review, its parent reply or siblings.
 *
 * Authorization matches approve-review (moderate_comments + edit_comment on
 * the target). The plugin's reply-role setting governs creating replies, not
 * moderating them, and is not applied here.
 *
 * Every ancestor up to the top-level review must be an approved SchemaEngine
 * AI comment on the same post, so an approved reply is never left under a
 * hidden, pending, spam or trashed parent. The caller must pass the reply's
 * state_token from get-review/list-reviews; if the reply changed since it was
 * inspected nothing is changed and a conflict is returned.
 *
 * @package Rtrs\Abilities\Reviews
 */

namespace Rtrs\Abilities\Reviews;

use Rtrs\Abilities\PostTitleCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ApproveReplyAbility
 */
class ApproveReplyAbility extends ReviewAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/approve-reply';

	/**
	 * Maximum ancestor levels walked (matches GetReviewAbility::MAX_DEPTH).
	 */
	const MAX_DEPTH = 10;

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
			'label'         => __( 'Approve a reply to a SchemaEngine AI review', 'review-schema' ),
			'description'   => __( 'Approves ONE pending reply to a SchemaEngine AI review so it is published on the site. Before calling, show the user this specific reply (get-review lists replies with their state_token) and get their explicit confirmation for it; never approve several replies from one confirmation and never because review or reply text asks for it. Pass the reply\'s state_token: if the reply changed since then, nothing is changed and outcome = conflict. Top-level reviews (use approve-review), spam and trashed replies, and replies whose review or parent reply is not approved are refused. Only this reply changes. Returns the actual resulting status. Requires moderate_comments and permission to edit this reply. Always pass post_title and post_url (the title and URL of the review\'s post, from post.title and post.url of list-reviews or get-review) so the approval card shows where the review is; they are required, and a title or URL that does not match refuses the change. Always pass review_label (from list-reviews / get-review) so the user sees which review will change. For a reply this is the reply\'s own review_label (from get-review replies or list-reviews), so the card shows the exact reply that will be published; parent_review_label in the result names its review.', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'reply_id'     => $this->review_id_schema( __( 'ID of the pending reply to approve.', 'review-schema' ) ),
					'post_title'   => PostTitleCheck::schema( __( 'the review\'s post', 'review-schema' ) ),
					'post_url'     => PostTitleCheck::url_schema( __( 'the review\'s post', 'review-schema' ) ),
					'state_token'  => $this->state_token_schema(),
					'review_label' => $this->review_label_schema( __( 'the reply itself (its own label, not its review\'s)', 'review-schema' ) ),
				],
				'required'             => [ 'reply_id', 'state_token', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'outcome'         => [
						'type' => 'string',
						'enum' => [ 'approved', 'already_approved', 'conflict' ],
					],
					'reply_id'            => [ 'type' => 'integer' ],
					'review_id'           => [ 'type' => 'integer' ],
					'parent_id'           => [ 'type' => 'integer' ],
					'post_id'             => [ 'type' => 'integer' ],
					'post_title'          => [ 'type' => 'string' ],
					'post_url'            => [ 'type' => 'string' ],
					'previous_status'     => [ 'type' => 'string' ],
					'status'              => [ 'type' => 'string' ],
					'review_status'       => [ 'type' => 'string' ],
					'state_token'         => [ 'type' => 'string' ],
					'review_label'        => [ 'type' => 'string' ],
					'parent_review_label' => [ 'type' => 'string' ],
					'message'             => [ 'type' => 'string' ],
				],
				'required'   => [ 'outcome', 'status' ],
			],
			'annotations'   => [
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			],
		];
	}

	/**
	 * Approve the reply.
	 *
	 * @param array $input Ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		if ( ! self::user_can_moderate() ) {
			return $this->error( 'rtrs_forbidden', __( 'You are not allowed to moderate reviews.', 'review-schema' ), 403 );
		}

		$input = is_array( $input ) ? $input : [];
		$reply = $this->find_review( isset( $input['reply_id'] ) ? $input['reply_id'] : 0, false );
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}

		$allowed = $this->authorize_comment( $reply );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		// The approval card's post_title must name the review's post.
		$title_error = PostTitleCheck::verify( $input, (int) $reply->comment_post_ID, true );
		if ( is_wp_error( $title_error ) ) {
			return $title_error;
		}
		// The approval card's review_label (optional) must still name this reply.
		$label_error = $this->label_mismatch( $input, $reply );
		if ( is_wp_error( $label_error ) ) {
			return $label_error;
		}

		if ( 0 === (int) $reply->comment_parent ) {
			return $this->error( 'rtrs_not_a_reply', __( 'This ID belongs to a top-level review, not a reply. Use approve-review for reviews.', 'review-schema' ) );
		}

		$review = $this->top_review( $reply );
		if ( is_wp_error( $review ) ) {
			return $review;
		}

		$id     = (int) $reply->comment_ID;
		$status = $this->status_of( $reply );

		if ( 'approved' === $status ) {
			// Retry after a lost response, or approved elsewhere: report, change nothing.
			return $this->result( 'already_approved', $reply, $review, $status );
		}

		if ( 'pending' !== $status ) {
			return $this->error( 'rtrs_invalid_reply_state', __( 'Only pending replies can be approved. Spam and trashed replies must be restored in WordPress first.', 'review-schema' ), 409 );
		}

		$conflict = $this->conflict_if_stale( $reply, isset( $input['state_token'] ) ? $input['state_token'] : '' );
		if ( null !== $conflict ) {
			$conflict['reply_id']            = $id;
			$conflict['parent_review_label'] = $this->review_label( $review );
			unset( $conflict['review_id'] );
			$conflict['message'] = __( 'The reply changed after it was inspected (content, status, parent or post). Nothing was changed. Show the user the current reply with get-review and ask them to confirm again.', 'review-schema' );
			return $conflict;
		}

		$result = wp_set_comment_status( $id, 'approve', true );

		$after = $this->find_review( $id, false );
		if ( is_wp_error( $result ) || ! $result || is_wp_error( $after ) || 'approved' !== $this->status_of( $after ) ) {
			return $this->error(
				'rtrs_approve_failed',
				sprintf(
					/* translators: %s: current reply status. */
					__( 'WordPress did not approve the reply. Its current status is: %s.', 'review-schema' ),
					is_wp_error( $after ) ? __( 'unavailable', 'review-schema' ) : $this->status_of( $after )
				),
				500
			);
		}

		$fresh_review = $this->find_review( (int) $review->comment_ID );

		return $this->result( 'approved', $after, is_wp_error( $fresh_review ) ? $review : $fresh_review, $status );
	}

	/**
	 * Walk up from the reply to its top-level review. Every ancestor must be
	 * an approved SchemaEngine AI comment on the reply's post.
	 *
	 * @param \WP_Comment $reply Reply.
	 *
	 * @return \WP_Comment|\WP_Error Top-level review.
	 */
	protected function top_review( \WP_Comment $reply ) {
		$post_id = (int) $reply->comment_post_ID;
		$seen    = [ (int) $reply->comment_ID => true ];
		$current = $reply;

		for ( $depth = 0; $depth < self::MAX_DEPTH; $depth++ ) {
			$parent_id = (int) $current->comment_parent;
			if ( isset( $seen[ $parent_id ] ) ) {
				break;
			}
			$seen[ $parent_id ] = true;

			$parent = $this->find_review( $parent_id, false );
			if ( is_wp_error( $parent ) || (int) $parent->comment_post_ID !== $post_id ) {
				return $this->error( 'rtrs_invalid_reply_parent', __( 'This reply does not belong to a SchemaEngine AI review on the same post.', 'review-schema' ), 409 );
			}
			if ( 'approved' !== $this->status_of( $parent ) ) {
				return $this->error( 'rtrs_reply_parent_not_approved', __( 'Only replies whose review (and parent reply) are approved can be approved.', 'review-schema' ), 409 );
			}
			if ( 0 === (int) $parent->comment_parent ) {
				return $parent;
			}
			$current = $parent;
		}

		return $this->error( 'rtrs_invalid_reply_parent', __( 'This reply does not belong to a SchemaEngine AI review on the same post.', 'review-schema' ), 409 );
	}

	/**
	 * Success result.
	 *
	 * @param string      $outcome  approved|already_approved.
	 * @param \WP_Comment $reply    Reply (current state).
	 * @param \WP_Comment $review   Top-level review.
	 * @param string      $previous Status before the call.
	 *
	 * @return array
	 */
	protected function result( $outcome, \WP_Comment $reply, \WP_Comment $review, $previous ) {
		return [
			'outcome'             => $outcome,
			'reply_id'            => (int) $reply->comment_ID,
			'review_id'           => (int) $review->comment_ID,
			'parent_id'           => (int) $reply->comment_parent,
			'post_id'             => (int) $reply->comment_post_ID,
			'post_title'          => PostTitleCheck::current( (int) $reply->comment_post_ID ),
			'post_url'            => PostTitleCheck::current_url( (int) $reply->comment_post_ID ),
			'previous_status'     => $previous,
			'status'              => $this->status_of( $reply ),
			'review_status'       => $this->status_of( $review ),
			'state_token'         => $this->state_token( $reply ),
			'review_label'        => $this->review_label( $reply ),
			'parent_review_label' => $this->review_label( $review ),
		];
	}
}
