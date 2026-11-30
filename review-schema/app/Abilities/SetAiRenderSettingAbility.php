<?php
/**
 * MCP: turn "Render AI-generated Schema" on or off (D10, Free).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\AiRenderSetting;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Schema\Helpers\PrintedSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SetAiRenderSettingAbility
 *
 * Preview (dry run, the default) → the user confirms → save with confirm and
 * the preview's state_token. Saves through the settings page's own path and
 * changes only this field; saved AI schema is never changed or regenerated.
 * Logged (source mcp) with the user's reason. Administrators only. Only on
 * an explicit user request (D10): never as part of generating or saving.
 */
class SetAiRenderSettingAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/set-ai-render-setting';

	/**
	 * Register the ability.
	 *
	 * @return void
	 */
	public function register() {
		wp_register_ability(
			self::NAME,
			[
				'label'               => __( 'Turn "Render AI-generated Schema" on or off', 'review-schema' ),
				'description'         => GetAiRenderSettingAbility::what_it_does() . ' ' . __( 'Turning it off hides saved AI schema on every page; the schema stays saved and prints again when you turn it on.', 'review-schema' ) . ' ' . __( 'Call this only when the user explicitly asks to turn "Render AI-generated Schema" on or off. Never call it on your own, or as part of generating, saving or fixing schema. Always run the preview first, show it, and save only after the user confirms.', 'review-schema' )
					. ' ' . __( 'The setting decides whether saved AI-generated schema prints on the front end for the whole site; saved schema is never changed or regenerated. Preview (dry_run true, the default; nothing changes): current, requested, the effect (how many posts start or stop showing it), up to 10 example posts, global_change, state_token and must_ask_user. Save: dry_run false, confirm true and the preview\'s state_token; reason = the user\'s request in their words (plain text, up to 200 characters; logged). Returns saved, render_ai, change_id, a sample post with its printed_source after the change, and a message. Administrators only.', 'review-schema' ),
				'category'            => AbilitiesInit::CATEGORY,
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'enabled'     => [
							'type'        => 'boolean',
							'description' => __( 'true: show saved AI schema on the front end; false: stop showing it (it stays saved).', 'review-schema' ),
						],
						'dry_run'     => [
							'type'        => 'boolean',
							'default'     => true,
							'description' => __( 'true (default): preview only, nothing changes.', 'review-schema' ),
						],
						'confirm'     => [
							'type'        => 'boolean',
							'description' => __( 'Required to save: true, after the user confirmed the preview.', 'review-schema' ),
						],
						'state_token' => [
							'type'        => 'string',
							'maxLength'   => 64,
							'description' => __( 'Required to save: state_token from the preview (or get-ai-render-setting).', 'review-schema' ),
						],
						'reason'      => [
							'type'        => 'string',
							'maxLength'   => AiRenderSetting::REASON_MAX,
							'description' => __( 'The user\'s request in their words (plain text, up to 200 characters). Stored in the change log.', 'review-schema' ),
						],
					],
					'required'             => [ 'enabled' ],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'dry_run'       => [ 'type' => 'boolean' ],
						'saved'         => [ 'type' => 'boolean' ],
						'current'       => [ 'type' => 'boolean' ],
						'requested'     => [ 'type' => 'boolean' ],
						'effect'        => [ 'type' => 'string' ],
						'affected'      => [ 'type' => 'integer' ],
						'examples'      => [
							'type'  => 'array',
							'items' => [
								'type'       => 'object',
								'properties' => [
									'post_id' => [ 'type' => 'integer' ],
									'title'   => [ 'type' => 'string' ],
									'url'     => [ 'type' => 'string' ],
								],
							],
						],
						'global_change' => [ 'type' => 'string' ],
						'must_ask_user' => [ 'type' => 'string' ],
						'render_ai'     => [ 'type' => 'boolean' ],
						'change_id'     => [ 'type' => 'string' ],
						'sample'        => [
							'type'       => [ 'object', 'null' ],
							'properties' => [
								'post_id'        => [ 'type' => 'integer' ],
								'title'          => [ 'type' => 'string' ],
								'url'            => [ 'type' => 'string' ],
								'printed_source' => [
									'type' => 'string',
									'enum' => PrintedSchema::SOURCES,
								],
							],
						],
						'message'       => [ 'type' => 'string' ],
						'state_token'   => [ 'type' => 'string' ],
					],
					'required'   => [ 'dry_run', 'saved', 'current', 'requested', 'render_ai', 'message', 'state_token' ],
				],
				'execute_callback'    => [ $this, 'run' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'meta'                => [
					'annotations' => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					],
					'mcp'         => [
						'public' => true,
					],
				],
			]
		);
	}

	/**
	 * Permission: administrators of this site.
	 *
	 * @param array $input Ability input (unused).
	 * @return bool
	 */
	public function check_permission( $input = [] ) {
		return is_user_logged_in() && current_user_can( GetAiRenderSettingAbility::CAPABILITY );
	}

	/**
	 * Execute callback.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function run( $input = [] ) {
		if ( ! $this->check_permission() ) {
			return GetAiRenderSettingAbility::forbidden();
		}
		ModuleSwitch::refresh();
		if ( ! Functions::schema_enabled() ) {
			return ModuleSwitch::disabled_error( 'schema' );
		}
		$input   = is_array( $input ) ? $input : [];
		$enabled = $input['enabled'] ?? null;
		if ( ! is_bool( $enabled ) ) {
			return new \WP_Error( 'rtrs_invalid_enabled', __( 'enabled must be true or false.', 'review-schema' ), [ 'status' => 400 ] );
		}
		$dry_run = $input['dry_run'] ?? true;
		if ( ! is_bool( $dry_run ) ) {
			return new \WP_Error( 'rtrs_invalid_dry_run', __( 'dry_run must be true or false.', 'review-schema' ), [ 'status' => 400 ] );
		}
		$reason = $input['reason'] ?? '';
		if ( ! is_string( $reason ) || self::length( $reason ) > AiRenderSetting::REASON_MAX ) {
			return new \WP_Error( 'rtrs_invalid_reason', __( 'reason must be plain text of up to 200 characters.', 'review-schema' ), [ 'status' => 400 ] );
		}
		if ( '' !== $reason && '' === wp_check_invalid_utf8( $reason ) ) {
			return new \WP_Error( 'rtrs_invalid_reason', __( 'reason must be plain text (valid UTF-8).', 'review-schema' ), [ 'status' => 400 ] );
		}
		// wp_strip_all_tags() also trims, so compare with the trimmed reason.
		if ( wp_strip_all_tags( $reason ) !== trim( $reason ) ) {
			return new \WP_Error( 'rtrs_invalid_reason', __( 'reason must be plain text (no HTML).', 'review-schema' ), [ 'status' => 400 ] );
		}

		$current = AiRenderSetting::enabled();
		if ( $dry_run ) {
			return self::preview( $current, $enabled );
		}

		if ( true !== ( $input['confirm'] ?? false ) ) {
			return new \WP_Error( 'rtrs_confirm_required', __( 'Saving needs confirm: true, after the user confirmed the preview.', 'review-schema' ), [ 'status' => 400 ] );
		}
		$token = isset( $input['state_token'] ) && is_string( $input['state_token'] ) ? $input['state_token'] : '';
		if ( ! hash_equals( AiRenderSetting::state_token(), $token ) ) {
			return new \WP_Error( 'rtrs_state_changed', __( 'The setting changed since the preview; run the preview again.', 'review-schema' ), [ 'status' => 409 ] );
		}

		$saved = AiRenderSetting::save( $enabled, $reason );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$now = AiRenderSetting::enabled();
		$out = [
			'dry_run'     => false,
			'saved'       => $saved['saved'],
			'current'     => $now,
			'requested'   => $enabled,
			'render_ai'   => $now,
			'change_id'   => $saved['change_id'],
			'sample'      => self::sample(),
			'message'     => ! $saved['saved']
				? ( $now ? __( 'Nothing to save: "Render AI-generated Schema" is already on.', 'review-schema' ) : __( 'Nothing to save: "Render AI-generated Schema" is already off.', 'review-schema' ) )
				: ( $now ? __( 'Saved AI schema is now shown on the front end.', 'review-schema' ) : __( 'Saved AI schema is no longer shown on the front end. It\'s still saved.', 'review-schema' ) ),
			'state_token' => AiRenderSetting::state_token(),
		];

		return $out;
	}

	/**
	 * Dry run: nothing changes.
	 *
	 * @param bool $current   On now.
	 * @param bool $requested Requested.
	 * @return array
	 */
	private static function preview( $current, $requested ) {
		$affected = $current === $requested ? 0 : AiRenderSetting::saved_posts( true )['count'];
		if ( $current === $requested ) {
			$effect = $current
				? __( '"Render AI-generated Schema" is already on: nothing changes.', 'review-schema' )
				: __( '"Render AI-generated Schema" is already off: nothing changes.', 'review-schema' );
		} else {
			$effect = sprintf(
				$requested
					/* translators: %d: number of posts. */
					? _n( '%d post with saved AI schema will start showing it on the front end.', '%d posts with saved AI schema will start showing it on the front end.', $affected, 'review-schema' )
					/* translators: %d: number of posts. */
					: _n( '%d post with saved AI schema will stop showing it on the front end.', '%d posts with saved AI schema will stop showing it on the front end.', $affected, 'review-schema' ),
				$affected
			) . ' ' . __( 'Saved schema is not changed or regenerated.', 'review-schema' )
				// 19.3, finding #6: on-page FAQs print through their own FAQ schema switch.
				. ' ' . __( 'FAQs from FAQ blocks and Elementor / Divi widgets keep printing.', 'review-schema' );
		}

		return [
			'dry_run'       => true,
			'saved'         => false,
			'current'       => $current,
			'requested'     => $requested,
			'effect'        => $effect,
			'affected'      => $affected,
			'examples'      => $current === $requested ? [] : AiRenderSetting::examples(),
			'global_change' => __( 'This changes your whole site.', 'review-schema' ),
			'must_ask_user' => __( 'Show this to the user and ask them to confirm before saving.', 'review-schema' ),
			'render_ai'     => $current,
			'message'       => __( 'Preview only: nothing was changed.', 'review-schema' ),
			'state_token'   => AiRenderSetting::state_token(),
		];
	}

	/**
	 * One published post with saved AI schema and what it prints now.
	 *
	 * @return array|null
	 */
	private static function sample() {
		$posts = AiRenderSetting::examples( 1 );
		if ( ! $posts ) {
			return null;
		}
		PrintedSchema::flush( $posts[0]['post_id'] );

		return $posts[0] + [ 'printed_source' => PrintedSchema::source( $posts[0]['post_id'] ) ];
	}

	/**
	 * Characters in a string.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}
}
