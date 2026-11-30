<?php
/**
 * Ability: schemaengine/save-client-schema.
 *
 * MCP-first schema (no AI provider): saves JSON-LD written by the MCP client
 * as the post's AI schema, after the plugin validated, cleaned and protected
 * it (ClientSchema). Nothing is saved when a check fails.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\AIInit;
use Rtrs\AI\AiSchemaOutput;
use Rtrs\AI\ClientSchema;
use Rtrs\AI\RestApi;
use Rtrs\Modules\Schema\Helpers\PrintedSchema;
use Rtrs\Modules\Schema\Helpers\SchemaEvaluation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SaveClientSchemaAbility
 */
class SaveClientSchemaAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/save-client-schema';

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
			'label'         => __( 'Save schema you wrote', 'review-schema' ),
			'description'   => __( 'Saves JSON-LD you wrote for a post (after schemaengine-generate-schema) as the post\'s AI schema. Show the schema to the user and get their approval first; pass confirm = true, post_title and post_url (the post\'s current title and URL, from find-post; required, so the approval card shows which post changes). When the post already has saved AI schema, pass the state_token from schemaengine-get-saved-schema (it replaces that schema). The plugin checks everything (valid JSON, size, allowed @types, plain-text values, URLs), sets author, dates, URL, @id, mainEntityOfPage and the featured image itself, validates the result and saves only when there are no errors; otherwise nothing is saved and the errors say what to fix. Administrators and Editors only.', 'review-schema' ) . ' ' . AiSchemaOutput::render_notice_instruction(),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'     => $this->post_id_schema(),
					'schema'      => [
						'type'        => [ 'object', 'array', 'string' ],
						'description' => __( 'The JSON-LD: an object with "@graph": [ ...nodes ], a single node, or a list of nodes.', 'review-schema' ),
					],
					'classification' => [
						'type'                 => 'object',
						'description'          => __( 'SchemaEngine AI Pro: the schema types the user chose — primary_type, secondary_types, source (settings, suggested or combined) and a one-line reason per type. At most 5 types; no duplicates, site-wide types or FAQPage; each type needs a node in the schema. Without Pro, leave it out (the types come from the settings).', 'review-schema' ),
						'properties'           => [
							'primary_type'    => [ 'type' => 'string' ],
							'secondary_types' => [
								'type'  => 'array',
								'items' => [ 'type' => 'string' ],
							],
							'source'          => [
								'type' => 'string',
								'enum' => ClientSchema::CLASSIFICATION_SOURCES,
							],
							'reasons'         => [
								'type'                 => 'object',
								'additionalProperties' => [ 'type' => 'string' ],
							],
						],
						'required'             => [ 'primary_type', 'source' ],
						'additionalProperties' => false,
					],
					'state_token' => [
						'type'        => 'string',
						'maxLength'   => 64,
						'description' => __( 'Required when the post already has saved AI schema: state_token from schemaengine-get-saved-schema.', 'review-schema' ),
					],
					'post_title'  => PostTitleCheck::schema(),
					'post_url'    => PostTitleCheck::url_schema(),
					'confirm'     => [
						'type'        => 'boolean',
						'description' => __( 'true after the user approved saving this schema.', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'schema', 'confirm', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'        => [ 'type' => 'integer' ],
					'post_title'     => [ 'type' => 'string' ],
					'post_url'       => [ 'type' => 'string' ],
					'saved'          => [ 'type' => 'boolean' ],
					'printed_source' => [ 'type' => 'string' ],
					'saved_types'    => [ 'type' => 'array' ],
					'changes'        => [
						'type'        => 'array',
						'description' => 'What the plugin set itself (protected fields).',
					],
					'classification' => [ 'type' => [ 'object', 'null' ] ],
					'warnings'       => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'quality'        => [ 'type' => [ 'object', 'null' ] ],
					'state_token'    => [ 'type' => 'string' ],
				] + AiSchemaOutput::render_state_schema(),
				'required'   => [ 'post_id', 'saved' ],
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
	 * D1: Administrators and Editors (edit_others_posts) who can edit the post.
	 * Values are checked plain text (ClientSchema), so this write path does not
	 * need RawSchemaPolicy's unfiltered_html; sites can narrow it with the
	 * `rtrs_can_save_client_schema` filter, and a site that limits raw schema
	 * (`rtrs_can_edit_raw_schema` returning false) limits this too. Neither
	 * filter can drop below the edit_post floor: edit_post on the post is
	 * always required (here and in execute()).
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	public function check_permission( $input = [] ) {
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;

		return self::d1_allowed( $post_id ) && parent::check_permission( $input );
	}

	/**
	 * D1 for the MCP schema writes (save-client-schema, delete-saved-schema):
	 * edit_others_posts (Administrators and Editors by default), limited by
	 * `rtrs_can_edit_raw_schema` and filtered by `rtrs_can_save_client_schema`.
	 * edit_post on the post is checked on top of this by every caller.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function d1_allowed( $post_id ) {
		$post_id = absint( $post_id );
		$allowed = current_user_can( 'edit_others_posts' ) && false !== apply_filters( 'rtrs_can_edit_raw_schema', true, $post_id );

		/**
		 * Filters whether the current user may save or delete the saved AI
		 * schema through MCP (save-client-schema, delete-saved-schema).
		 *
		 * The filter widens or narrows the default only within the edit_post
		 * floor: the user must be able to edit this post in any case (checked
		 * after the filter, and again in execute()); returning true never lets a
		 * user without edit_post on the post save or delete.
		 *
		 * @param bool $allowed Default: edit_others_posts (Administrators and Editors).
		 * @param int  $post_id Post ID.
		 */
		return (bool) apply_filters( 'rtrs_can_save_client_schema', $allowed, $post_id );
	}

	/**
	 * Validate, protect and save.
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
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! self::d1_allowed( $post->ID ) ) {
			return new \WP_Error( 'rtrs_forbidden', __( 'Sorry, you are not allowed to edit this post.', 'review-schema' ), [ 'status' => 403 ] );
		}
		$title_error = PostTitleCheck::verify( $input, $post->ID, true );
		if ( is_wp_error( $title_error ) ) {
			return $title_error;
		}
		if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
			return new \WP_Error( 'rtrs_confirmation_required', __( 'Nothing was saved: pass confirm = true after the user approved this schema.', 'review-schema' ), [ 'status' => 400 ] );
		}
		if ( AiSchemaOutput::has_ai_schema( $post->ID ) ) {
			$current = GetSavedSchemaAbility::state_token( $post->ID );
			$given   = isset( $input['state_token'] ) && is_string( $input['state_token'] ) ? $input['state_token'] : '';
			if ( ! hash_equals( $current, $given ) ) {
				return new \WP_Error(
					'rtrs_state_changed',
					sprintf(
						/* translators: %s: current state token. */
						__( 'Nothing was saved: the post already has saved AI schema. Call schemaengine-get-saved-schema, show the user what will be replaced, and retry with its state_token (current: %s).', 'review-schema' ),
						$current
					),
					[
						'status'      => 409,
						'state_token' => $current,
					]
				);
			}
		}

		$result = $this->isolated(
			function () use ( $post, $input ) {
				return $this->save( $post, $input['schema'] ?? null, $input['classification'] ?? null );
			}
		);

		return is_wp_error( $result ) ? $this->public_error( $result ) : $result;
	}

	/**
	 * Clean, validate and persist.
	 *
	 * @param \WP_Post   $post           Post.
	 * @param mixed      $schema         Client JSON-LD.
	 * @param array|null $classification Chosen types (Pro), or null.
	 * @return array|\WP_Error
	 */
	private function save( \WP_Post $post, $schema, $classification = null ) {
		$clean = ClientSchema::clean( $schema, $post );
		if ( $clean['errors'] ) {
			return $this->refused( $clean['errors'] );
		}

		$schemas = $clean['schemas'];
		$invalid = RestApi::validate_schema_payload( $schemas );
		if ( is_wp_error( $invalid ) ) {
			return $this->refused( [ $invalid->get_error_message() ] );
		}

		// The validator on the graph as it will print (content + site nodes).
		$graph      = array_merge( $schemas, ( new \Rtrs\AI\SchemaRenderer() )->build_global_schemas( $post->ID, $schemas ) );
		$validation = ( new \Rtrs\AI\SchemaValidator() )->validate( $graph );
		// Only errors in the client's own nodes (items 1..n come first in the
		// graph) block the save; the site-wide nodes come from the settings.
		$own = array_values(
			array_filter(
				array_map( 'strval', (array) ( $validation['errors'] ?? [] ) ),
				static function ( $error ) use ( $schemas ) {
					return (bool) preg_match( '/^Item #(\d+)\b/', $error, $m ) && (int) $m[1] <= count( $schemas );
				}
			)
		);
		if ( $own ) {
			return $this->refused( $own );
		}

		$types = [];
		foreach ( $schemas as $node ) {
			$types[] = (string) ( is_array( $node['@type'] ) ? $node['@type'][0] : $node['@type'] );
		}
		$types = array_values( array_unique( $types ) );

		// Without Pro the types come from the settings (D8).
		if ( ! function_exists( 'rtrsp' ) && null === $classification ) {
			$free_error = ClientSchema::free_type_error( ClientSchema::settings_types( $post ), $types );
			if ( '' !== $free_error ) {
				return $this->refused( [ $free_error ] );
			}
		}

		// Chosen types (Pro): primary first, then secondary, then any other node types.
		$chosen   = null;
		$warnings = [];
		if ( null !== $classification ) {
			if ( ! function_exists( 'rtrsp' ) ) {
				return $this->refused( [ __( 'Choosing schema types needs SchemaEngine AI Pro; without Pro the types come from the settings (settings_types). Save without classification.', 'review-schema' ) ] );
			}
			$root = [];
			foreach ( $schemas as $node ) {
				$root = array_merge( $root, array_map( 'strval', (array) $node['@type'] ) );
			}
			$check = ClientSchema::check_classification( $classification, $root );
			if ( $check['errors'] ) {
				return $this->refused( $check['errors'] );
			}
			$chosen   = $check['value'];
			$warnings = $check['warnings'];
			$types    = array_values( array_unique( array_merge( [ $chosen['primary_type'] ], $chosen['secondary_types'], $types ) ) );
		}

		RestApi::persist_content_schemas( $post->ID, $schemas, $types[0], $types, 0, false );
		update_post_meta( $post->ID, ClientSchema::SOURCE_META_KEY, 'client' );
		if ( $chosen ) {
			update_post_meta(
				$post->ID,
				\Rtrs\AI\AIInit::CLASSIFICATION_META_KEY,
				wp_slash(
					wp_json_encode(
						[
							'source'  => $chosen['source'],
							'reasons' => (object) $chosen['reasons'],
						]
					)
				)
			);
		}
		PrintedSchema::flush( $post->ID );

		$printed = SchemaEvaluation::for_post( $post->ID );
		// D9: saving works while "Render AI-generated Schema" is off; say it won't display.
		$render = AiSchemaOutput::render_state( true );
		if ( isset( $render['render_notice'] ) ) {
			$warnings[] = $render['render_notice'];
		}

		return [
			'post_id'        => (int) $post->ID,
			'post_title'     => PostTitleCheck::current( $post->ID ),
			'post_url'       => PostTitleCheck::current_url( $post->ID ),
			'saved'          => AiSchemaOutput::has_ai_schema( $post->ID ),
			'printed_source' => $printed['source'],
			'saved_types'    => ReportFormatter::strings( $types ),
			'classification' => $chosen,
			'warnings'       => ReportFormatter::strings( $warnings ),
			'changes'        => ReportFormatter::strings( $clean['changes'] ),
			'quality'        => ReportFormatter::schema_section( $printed['validation'], $printed['evaluation'], $printed['detected_types'], SuggestionTargets::availability( (int) $post->ID ) ),
			'state_token'    => GetSavedSchemaAbility::state_token( $post->ID ),
		] + $render;
	}

	/**
	 * Nothing saved: the errors to fix.
	 *
	 * @param string[] $errors Errors.
	 * @return \WP_Error
	 */
	private function refused( array $errors ) {
		$errors = array_slice( array_values( array_filter( array_map( 'wp_strip_all_tags', $errors ) ) ), 0, 20 );

		return new \WP_Error(
			'rtrs_client_schema_invalid',
			__( 'Nothing was saved. Fix these and save again:', 'review-schema' ) . ' ' . implode( ' | ', $errors ),
			[
				'status' => 400,
				'errors' => $errors,
			]
		);
	}
}
