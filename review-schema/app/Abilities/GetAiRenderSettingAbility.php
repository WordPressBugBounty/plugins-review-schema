<?php
/**
 * MCP: read "Render AI-generated Schema" (D10, Free).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\AiRenderSetting;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GetAiRenderSettingAbility
 *
 * The setting's value (the front end's own check), how many published posts
 * have saved AI schema and how many of them do not print because of it, the
 * last change and a state_token for schemaengine-set-ai-render-setting.
 * Administrators only (a site-wide setting, like its settings page).
 */
class GetAiRenderSettingAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/get-ai-render-setting';

	/**
	 * Capability (per site on multisite).
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * The setting's label.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Render AI-generated Schema', 'review-schema' );
	}

	/**
	 * What the setting controls.
	 *
	 * @return string
	 */
	public static function controls() {
		return __( 'Whether saved AI-generated schema is printed on the front end. Saved schema is kept either way.', 'review-schema' );
	}

	/**
	 * Register the ability.
	 *
	 * @return void
	 */
	public function register() {
		wp_register_ability(
			self::NAME,
			[
				'label'               => __( 'Get "Render AI-generated Schema"', 'review-schema' ),
				'description'         => self::what_it_does() . ' ' . __( 'Read the site setting "Render AI-generated Schema": render_ai (whether saved AI-generated schema prints on the front end), what it controls, saved_ai_posts (published posts with saved AI schema), not_displayed (how many of them do not print now because the setting is off; 0 when on), last_change (who, when, source mcp | settings) and a state_token for schemaengine-set-ai-render-setting. Administrators only. Read-only.', 'review-schema' ),
				'category'            => AbilitiesInit::CATEGORY,
				'input_schema'        => [
					'type'                 => 'object',
					'additionalProperties' => false,
				],
				'output_schema'       => self::output_schema(),
				'execute_callback'    => [ $this, 'run' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'meta'                => [
					'annotations' => [
						'readonly'    => true,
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
	 * Output schema.
	 *
	 * @return array
	 */
	public static function output_schema() {
		return [
			'type'       => 'object',
			'properties' => [
				'render_ai'      => [ 'type' => 'boolean' ],
				'label'          => [ 'type' => 'string' ],
				'controls'       => [ 'type' => 'string' ],
				'saved_ai_posts' => [ 'type' => 'integer' ],
				'not_displayed'  => [ 'type' => 'integer' ],
				'last_change'    => [
					'type'       => [ 'object', 'null' ],
					'properties' => [
						'who'    => [ 'type' => 'string' ],
						'when'   => [ 'type' => 'string' ],
						'source' => [
							'type' => 'string',
							'enum' => AiRenderSetting::SOURCES,
						],
					],
				],
				'state_token'    => [ 'type' => 'string' ],
			],
			'required'   => [ 'render_ai', 'label', 'controls', 'saved_ai_posts', 'not_displayed', 'last_change', 'state_token' ],
		];
	}

	/**
	 * Permission: administrators of this site.
	 *
	 * @param array $input Ability input (unused).
	 * @return bool
	 */
	public function check_permission( $input = [] ) {
		return is_user_logged_in() && current_user_can( self::CAPABILITY );
	}

	/**
	 * Execute callback.
	 *
	 * @param array $input Ability input (none).
	 * @return array|\WP_Error
	 */
	public function run( $input = [] ) {
		if ( ! $this->check_permission() ) {
			return self::forbidden();
		}
		ModuleSwitch::refresh();
		if ( ! Functions::schema_enabled() ) {
			return ModuleSwitch::disabled_error( 'schema' );
		}

		return self::state();
	}

	/**
	 * The refusal for anyone but an administrator.
	 *
	 * @return \WP_Error
	 */
	public static function forbidden() {
		return new \WP_Error( 'rtrs_forbidden', __( 'Only administrators can read or change "Render AI-generated Schema".', 'review-schema' ), [ 'status' => 403 ] );
	}

	/**
	 * The current state.
	 *
	 * @return array
	 */
	public static function state() {
		$on   = AiRenderSetting::enabled();
		$last = AiRenderSetting::last_change();

		return [
			'render_ai'      => $on,
			'label'          => self::label(),
			'controls'       => self::controls(),
			'saved_ai_posts' => AiRenderSetting::saved_posts()['count'],
			'not_displayed'  => $on ? 0 : AiRenderSetting::saved_posts( true )['count'],
			'last_change'    => $last ? [
				'who'    => (string) ( $last['user_name'] ?? '' ),
				'when'   => (string) ( $last['time'] ?? '' ),
				'source' => in_array( $last['source'] ?? '', AiRenderSetting::SOURCES, true ) ? $last['source'] : 'settings',
			] : null,
			'state_token'    => AiRenderSetting::state_token(),
		];
	}

	/**
	 * What the setting does, in plain words: the first sentence of both render
	 * setting tools (Task 19.1: Claude described it as serving content to AI systems).
	 *
	 * @return string
	 */
	public static function what_it_does() {
		return __( '"Render AI-generated Schema" decides whether schema written by AI and saved for a post is printed on that post\'s page (JSON-LD). It doesn\'t affect anything else: not the page content, not other schema, and not what AI systems can read.', 'review-schema' );
	}
}
