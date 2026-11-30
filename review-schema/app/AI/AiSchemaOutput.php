<?php
/**
 * Saved AI schema output: the one place that decides whether a post's saved AI
 * schema is the schema the page prints.
 *
 * The AI provider setting ("Use AI provider (your API key)") controls the
 * plugin's own generation only. Saved AI schema is ordinary post data, whatever
 * wrote it (the provider or an MCP client): while it exists it prints whenever
 * the Schema module and "Render AI-generated Schema" are on, and takes priority
 * over the manual Override schema (Override is never changed; it decides again
 * once the AI schema is deleted or rendering is turned off). Turning rendering
 * off keeps the saved data; deleting the AI schema removes it.
 *
 * Every write path (editor save, Pro save-edited, MCP save / update, Pro
 * bulk generation) stores through RestApi::persist_content_schemas(), so the
 * same metadata always gives the same output.
 *
 * The renderer, the manual-schema skip, the report, the previews, MCP
 * get-saved-schema and every editor surface read this class, so what the editor
 * says always matches what the page prints.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Helpers\SchemaFns;

defined( 'ABSPATH' ) || exit;

/**
 * Class AiSchemaOutput
 */
class AiSchemaOutput {

	/**
	 * Former "Output saved AI schema when AI is off" key in `rtrs_ai_settings`.
	 * No longer read (AI schema always prints); a stored value is kept as is.
	 */
	const GUARD_KEY = 'ai_schema_output_when_off';

	/**
	 * "Render AI-generated Schema" key in `rtrs_ai_settings`: 'no' stops saved
	 * AI schema from printing (the data is kept); missing or anything else is on.
	 */
	const RENDER_KEY = 'render_ai_schema';

	/**
	 * Output states.
	 */
	const STATE_AI     = 'ai';
	const STATE_MANUAL = 'manual';
	const STATE_NONE   = 'none';

	/**
	 * Settings save: the former guard key is no longer in the form; a stored
	 * value is kept as it is (never removed, never changed).
	 *
	 * @param mixed $settings Submitted `rtrs_ai_settings`.
	 * @return mixed
	 */
	public static function sanitize_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$stored = get_option( AIInit::OPTION_NAME, [] );
		if ( is_array( $stored ) && array_key_exists( self::GUARD_KEY, $stored ) ) {
			$settings[ self::GUARD_KEY ] = $stored[ self::GUARD_KEY ];
		} else {
			unset( $settings[ self::GUARD_KEY ] );
		}

		return $settings;
	}

	/**
	 * Whether saved AI schema may print at all right now (post-independent):
	 * the Schema module is on and "Render AI-generated Schema" is on. The AI
	 * provider setting does not matter.
	 *
	 * @return bool
	 */
	public static function ai_prints() {
		return Functions::schema_enabled() && self::render_enabled();
	}

	/**
	 * Whether "Render AI-generated Schema" is on. Only an explicit 'no' turns it
	 * off, so installs without the key (new or updated) keep printing.
	 *
	 * @return bool
	 */
	public static function render_enabled() {
		$settings = get_option( AIInit::OPTION_NAME, [] );

		return ! ( is_array( $settings ) && 'no' === ( $settings[ self::RENDER_KEY ] ?? '' ) );
	}

	/**
	 * Render state for the MCP tools (D9, Developer 2026-11-15): render_ai is
	 * the front end's "Render AI-generated Schema" check (render_enabled());
	 * while it is off, render_notice tells the user the schema is (or will be)
	 * saved but not displayed until they turn the setting on. Only
	 * schemaengine-set-ai-render-setting changes it, on the user's explicit
	 * request (D10); generating or saving never does.
	 *
	 * @param bool $saved True once the schema is saved (or the post has saved
	 *                    AI schema); false before saving (generate-schema).
	 * @return array{render_ai: bool, render_notice?: string}
	 */
	public static function render_state( $saved = true ) {
		if ( self::render_enabled() ) {
			return [ 'render_ai' => true ];
		}

		return [
			'render_ai'     => false,
			'render_notice' => $saved
				? __( 'Schema generated and saved. It won’t be displayed on your site while “Render AI-generated Schema” is off. Turn it on in SchemaEngine AI → Settings → AI Settings, or ask me to turn it on.', 'review-schema' )
				: __( 'Schema will be saved, but won’t be displayed on your site while “Render AI-generated Schema” is off. Turn it on in SchemaEngine AI → Settings → AI Settings, or ask me to turn it on.', 'review-schema' ),
		];
	}

	/**
	 * Output schema properties of render_state() (shared by the MCP tools).
	 *
	 * @return array
	 */
	public static function render_state_schema() {
		return [
			'render_ai'     => [
				'type'        => 'boolean',
				'description' => 'Whether "Render AI-generated Schema" is on (saved AI schema can print). Read-only for MCP.',
			],
			'render_notice' => [
				'type'        => 'string',
				'description' => 'Only while the setting is off: tell the user exactly this.',
			],
		];
	}

	/**
	 * The sentence every schema tool description adds (D9).
	 *
	 * @return string
	 */
	public static function render_notice_instruction() {
		return __( 'If render_notice is present, tell the user exactly that: the schema is saved but not displayed until they turn on “Render AI-generated Schema”.', 'review-schema' )
			. ' ' . __( 'You may offer to turn it on. Change it only if the user says yes, with schemaengine-set-ai-render-setting.', 'review-schema' );
	}

	/**
	 * Whether manual Override is on for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function override_on( $post_id ) {
		return (bool) get_post_meta( (int) $post_id, '_rtrs_custom_rich_snippet', true );
	}

	/**
	 * Whether the post's manual (Override) schema has data, i.e. whether the
	 * Override branch of Schema::rich_snippet() / header_schema_data() would
	 * print a content node:
	 *
	 * - "Use Manual Snippet JSON String" (`_rtrs_disable_snippet_generator`) on:
	 *   only with Pro active and a `_rtrs_generated_snippet_code` that is not
	 *   empty(), "0" or whitespace only
	 *   (without Pro that switch makes the generator print nothing).
	 * - Otherwise: a type in `_rtrs_rich_snippet_cat` (skipping "[Pro]" types
	 *   while Pro is inactive) whose `rtrs_{type}_schema` meta holds at least one
	 *   entry with status "show".
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function manual_has_data( $post_id ) {
		$post_id = (int) $post_id;
		$pro     = function_exists( 'rtrsp' );

		if ( get_post_meta( $post_id, '_rtrs_disable_snippet_generator', true ) ) {
			$code = (string) get_post_meta( $post_id, '_rtrs_generated_snippet_code', true );

			// Pro prints the snippet only when ! empty(); whitespace prints nothing.
			return $pro && ! empty( $code ) && '' !== trim( $code );
		}

		$pro_types = [];
		if ( ! $pro ) {
			foreach ( Functions::rich_snippet_cats() as $type => $label ) {
				if ( false !== strpos( (string) $label, '[Pro]' ) ) {
					$pro_types[] = $type;
				}
			}
		}

		foreach ( (array) get_post_meta( $post_id, '_rtrs_rich_snippet_cat', false ) as $type ) {
			if ( ! is_string( $type ) || '' === $type || in_array( $type, $pro_types, true ) ) {
				continue;
			}
			$rows = get_post_meta( $post_id, 'rtrs_' . $type . '_schema', true );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( is_array( $row ) && 'show' === ( $row['status'] ?? '' ) ) {
					return true;
				}
			}
		}

		return false;
	}


	/**
	 * Whether a post has saved AI content schema.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_ai_schema( $post_id ) {
		return ! empty( AIInit::normalizeSchemaData( get_post_meta( (int) $post_id, AIInit::META_KEY, true ) ) );
	}

	/**
	 * Whether the post's saved AI schema is the schema the page prints.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_live( $post_id ) {
		$post_id = (int) $post_id;

		return $post_id > 0
			&& self::ai_prints()
			&& in_array( get_post_type( $post_id ), AIInit::getSupportedPostTypes(), true )
			&& self::has_ai_schema( $post_id );
	}

	/**
	 * What the page prints when the AI schema does not: 'manual' (Override on
	 * with manual data, or automatic schema for the post type), else 'none'
	 * (Override on with an empty manual schema prints no content node).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function fallback( $post_id ) {
		if ( self::override_on( $post_id ) ) {
			return self::manual_has_data( $post_id ) ? self::STATE_MANUAL : self::STATE_NONE;
		}

		$auto = SchemaFns::getPostTypeAutoSchemaConfig( get_post_type( $post_id ) );

		return ! empty( $auto['schema_type'] ) && 'yes' === ( $auto['auto_generate'] ?? '' ) ? self::STATE_MANUAL : self::STATE_NONE;
	}

	/**
	 * Output state of a post: ai | manual | none.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function state( $post_id ) {
		if ( ! Functions::schema_enabled() ) {
			return self::STATE_NONE;
		}
		if ( self::is_live( $post_id ) ) {
			return self::STATE_AI;
		}

		return self::fallback( $post_id );
	}

	/**
	 * Editor data: the current state plus what the editors need to recompute it
	 * after a local save or delete (no request needed).
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function editor_data( $post_id ) {
		return [
			'state'      => self::state( $post_id ),
			'schemaOn'   => Functions::schema_enabled(),
			// "Render AI-generated Schema": off, saved AI schema is kept but not printed.
			'renderAi'   => self::render_enabled(),
			'override'   => self::override_on( $post_id ),
			// What prints after the AI schema is deleted (Override on: manual or none).
			'manualData' => self::manual_has_data( $post_id ),
			'fallback'   => self::fallback( $post_id ),
			'auto'       => ! self::override_on( $post_id ) && self::STATE_MANUAL === self::fallback( $post_id ),
		];
	}
}
