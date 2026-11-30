<?php
/**
 * Ability: schemaengine/delete-saved-schema.
 *
 * Deletes a post's saved AI schema with the same function the editors'
 * Delete uses (RestApi::delete_ai_schema()): the AI schema meta, its
 * featured-image marker, the articleBody sync state and the cache. The
 * post's FAQ is never deleted. Needs confirm = true and the state_token from
 * schemaengine/get-saved-schema; a stale token is refused (409) and nothing
 * is deleted. Works with AI off; Elementor pages are allowed (these meta
 * keys are not Elementor data).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\AiSchemaOutput;
use Rtrs\AI\RestApi;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DeleteSavedSchemaAbility
 */
class DeleteSavedSchemaAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/delete-saved-schema';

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
			'label'         => __( 'Delete Saved AI Schema', 'review-schema' ),
			'description'   => __( 'Deletes the post\'s saved AI schema (as the editor\'s Delete does). The FAQ, the manual schema and the Override setting are never changed: afterwards the manual schema prints if Override is on and it has data, otherwise the post type\'s automatic schema, or none. First call schemaengine-get-saved-schema, show the user what will be removed and what prints afterwards, get their approval, then pass confirm = true and that call\'s state_token; if the schema changed since, nothing is deleted and the current token is returned. Always pass post_title and post_url (the post\'s current title and URL, from find-post) so the approval card shows which post changes; they are required, and a title or URL that does not match refuses the change. Administrators and Editors only (as saving schema).', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'     => $this->post_id_schema(),
					'post_title'  => PostTitleCheck::schema(),
					'post_url'    => PostTitleCheck::url_schema(),
					'state_token' => [
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 64,
						'description' => __( 'state_token from schemaengine-get-saved-schema for this post.', 'review-schema' ),
					],
					'confirm'     => [
						'type'        => 'boolean',
						'const'       => true,
						'description' => __( 'Must be true: the user explicitly approved deleting the AI schema.', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'state_token', 'confirm', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'    => [ 'type' => 'integer' ],
					'post_title' => [ 'type' => 'string' ],
					'post_url'   => [ 'type' => 'string' ],
					'deleted'    => [ 'type' => 'boolean' ],
					'removed'    => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'kept'       => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'live'       => [
						'type' => 'string',
						'enum' => [ 'ai', 'manual', 'automatic', 'none' ],
					],
				],
				'required'   => [ 'post_id', 'deleted', 'removed', 'kept', 'live' ],
			],
			'annotations'   => [
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			],
			'mcp_public'    => true,
		];
	}

	/**
	 * D1, as save-client-schema: Administrators and Editors (edit_others_posts)
	 * who can edit the post; the same filters (`rtrs_can_edit_raw_schema`,
	 * `rtrs_can_save_client_schema`) and the edit_post floor.
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	public function check_permission( $input = [] ) {
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;

		return SaveClientSchemaAbility::d1_allowed( $post_id ) && parent::check_permission( $input );
	}

	/**
	 * Delete the saved AI schema.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		$post = $this->resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// Re-checked here as in save-faq (22.2): the permission callback is the gate, this never relies on it alone.
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! SaveClientSchemaAbility::d1_allowed( $post->ID ) ) {
			return new \WP_Error( 'rtrs_forbidden', __( 'Sorry, you are not allowed to edit this post.', 'review-schema' ), [ 'status' => 403 ] );
		}
		$title_error = PostTitleCheck::verify( $input, $post->ID, true );
		if ( is_wp_error( $title_error ) ) {
			return $title_error;
		}
		if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
			return new \WP_Error( 'rtrs_confirmation_required', __( 'Nothing was deleted: pass confirm = true after the user approved deleting the AI schema.', 'review-schema' ), [ 'status' => 400 ] );
		}

		$current = GetSavedSchemaAbility::state_token( $post->ID );
		$given   = isset( $input['state_token'] ) && is_string( $input['state_token'] ) ? $input['state_token'] : '';
		if ( ! hash_equals( $current, $given ) ) {
			return new \WP_Error(
				'rtrs_state_changed',
				sprintf(
					/* translators: %s: current state token. */
					__( 'Nothing was deleted: the saved schema changed since schemaengine-get-saved-schema was called (current state_token: %s). Call it again, show the user the current state and retry with its state_token.', 'review-schema' ),
					$current
				),
				[
					'status'      => 409,
					'state_token' => $current,
				]
			);
		}

		$had_ai = AiSchemaOutput::has_ai_schema( $post->ID );
		RestApi::delete_ai_schema( $post->ID );
		$faq = get_post_meta( $post->ID, FaqPageMeta::META_KEY, true );

		return [
			'post_id'    => (int) $post->ID,
			'post_title' => PostTitleCheck::current( $post->ID ),
			'post_url'   => PostTitleCheck::current_url( $post->ID ),
			'deleted'    => $had_ai,
			'removed'    => $had_ai ? [ 'ai_schema' ] : [],
			'kept'       => ! empty( $faq ) ? [ 'faq' ] : [],
			'live'       => GetSavedSchemaAbility::live( $post->ID ),
		];
	}
}
