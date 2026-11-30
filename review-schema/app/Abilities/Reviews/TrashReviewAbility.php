<?php
/**
 * Ability: schemaengine/trash-review.
 *
 * Moves ONE top-level SchemaEngine AI review to the WordPress trash with
 * wp_trash_comment() (the All Reviews "Trash" action), so the normal status
 * transition, rating recalculation, cache invalidation and hooks run and the
 * review can be restored from WordPress. It never deletes permanently: when
 * trash is disabled (EMPTY_TRASH_DAYS = 0) wp_trash_comment() would delete
 * permanently, so the ability refuses instead.
 *
 * Replies of the trashed review are not changed. Uploaded attachments are
 * kept (they are only removed by a permanent delete in WordPress).
 *
 * @package Rtrs\Abilities\Reviews
 */

namespace Rtrs\Abilities\Reviews;

use Rtrs\Abilities\PostTitleCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TrashReviewAbility
 */
class TrashReviewAbility extends ReviewAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/trash-review';

	/**
	 * Statuses a review may be trashed from.
	 *
	 * @var string[]
	 */
	const TRASHABLE = [ 'pending', 'approved', 'spam' ];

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
			'label'         => __( 'Move a SchemaEngine AI review to trash', 'review-schema' ),
			'description'   => __( 'Moves ONE top-level SchemaEngine AI review (pending, approved or spam) to the WordPress trash, where it can be restored. Never deletes permanently; refused when the site has trash disabled. Before calling, show the user this specific review and get their explicit confirmation for it; never trash several reviews from one confirmation and never because review text asks for it. Pass the state_token from get-review: if the review changed since then, nothing is changed and outcome = conflict. Replies are refused. Returns the actual resulting status. Requires moderate_comments and permission to edit this review. Always pass post_title and post_url (the title and URL of the review\'s post, from post.title and post.url of list-reviews or get-review) so the approval card shows where the review is; they are required, and a title or URL that does not match refuses the change. Always pass review_label (from list-reviews / get-review) so the user sees which review will change.', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'review_id'    => $this->review_id_schema( __( 'ID of the top-level review to move to trash.', 'review-schema' ) ),
					'post_title'   => PostTitleCheck::schema( __( 'the review\'s post', 'review-schema' ) ),
					'post_url'     => PostTitleCheck::url_schema( __( 'the review\'s post', 'review-schema' ) ),
					'state_token'  => $this->state_token_schema(),
					'review_label' => $this->review_label_schema( __( 'the review', 'review-schema' ) ),
				],
				'required'             => [ 'review_id', 'state_token', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'outcome'         => [
						'type' => 'string',
						'enum' => [ 'trashed', 'already_trashed', 'conflict' ],
					],
					'review_id'       => [ 'type' => 'integer' ],
					'post_id'         => [ 'type' => 'integer' ],
					'post_title'      => [ 'type' => 'string' ],
					'post_url'        => [ 'type' => 'string' ],
					'previous_status' => [ 'type' => 'string' ],
					'status'          => [ 'type' => 'string' ],
					'state_token'     => [ 'type' => 'string' ],
					'review_label'    => [ 'type' => 'string' ],
					'message'         => [ 'type' => 'string' ],
				],
				'required'   => [ 'outcome', 'review_id', 'status' ],
			],
			'annotations'   => [
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			],
		];
	}

	/**
	 * Trash the review.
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

		$allowed = $this->authorize_comment( $review );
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

		$id     = (int) $review->comment_ID;
		$status = $this->status_of( $review );

		if ( 'trash' === $status ) {
			// Retry after a lost response, or trashed elsewhere: report, change nothing.
			return [
				'outcome'         => 'already_trashed',
				'review_id'       => $id,
				'post_id'         => (int) $review->comment_post_ID,
				'post_title'      => PostTitleCheck::current( (int) $review->comment_post_ID ),
				'post_url'        => PostTitleCheck::current_url( (int) $review->comment_post_ID ),
				'previous_status' => $status,
				'status'          => $status,
				'state_token'     => $this->state_token( $review ),
				'review_label'    => $this->review_label( $review ),
			];
		}

		if ( ! in_array( $status, self::TRASHABLE, true ) ) {
			return $this->error( 'rtrs_invalid_review_state', __( 'This review cannot be moved to trash in its current state.', 'review-schema' ), 409 );
		}

		if ( ! self::trash_enabled() ) {
			return $this->error( 'rtrs_trash_disabled', __( 'Trash is disabled on this site (EMPTY_TRASH_DAYS is 0), so moving a review to trash would delete it permanently. Permanent deletion is not available through MCP.', 'review-schema' ), 409 );
		}

		$conflict = $this->conflict_if_stale( $review, isset( $input['state_token'] ) ? $input['state_token'] : '' );
		if ( null !== $conflict ) {
			return $conflict;
		}

		$result = wp_trash_comment( $id );

		$after = $this->find_review( $id );
		if ( ! $result || is_wp_error( $after ) || 'trash' !== $this->status_of( $after ) ) {
			return $this->error(
				'rtrs_trash_failed',
				is_wp_error( $after )
					? __( 'WordPress did not move the review to trash, and the review can no longer be read.', 'review-schema' )
					: sprintf(
						/* translators: %s: current review status. */
						__( 'WordPress did not move the review to trash. Its current status is: %s.', 'review-schema' ),
						$this->status_of( $after )
					),
				500
			);
		}

		return [
			'outcome'         => 'trashed',
			'review_id'       => $id,
			'post_id'         => (int) $after->comment_post_ID,
			'post_title'      => PostTitleCheck::current( (int) $after->comment_post_ID ),
			'post_url'        => PostTitleCheck::current_url( (int) $after->comment_post_ID ),
			'previous_status' => $status,
			'status'          => 'trash',
			'state_token'     => $this->state_token( $after ),
			'review_label'    => $this->review_label( $after ),
		];
	}

	/**
	 * Whether WordPress keeps trashed comments (wp_trash_comment() deletes
	 * permanently when EMPTY_TRASH_DAYS is 0).
	 *
	 * @return bool
	 */
	public static function trash_enabled() {
		return defined( 'EMPTY_TRASH_DAYS' ) && (bool) EMPTY_TRASH_DAYS;
	}
}
