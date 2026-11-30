<?php
/**
 * Base class for abilities that act on one post's SchemaEngine AI report.
 *
 * Shared by the free report abilities and the Pro report actions, so every
 * report tool selects posts, authorizes and isolates execution the same way:
 *
 * - Permission: the post must exist and the user must be able to edit it
 *   (RestApi::current_user_can_edit, the editor report's own rule). Unknown
 *   IDs are denied, so no tool is a post-existence oracle.
 * - Post selection: no revisions or autosaves, only supported post types and
 *   the statuses in ALLOWED_STATUSES.
 * - Isolation: globals touched by setup_postdata()/the_post are restored and
 *   stray output is discarded, even when the report throws.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\AIInit;
use Rtrs\AI\RestApi;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Helpers\ProtectedPost;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PostAbility
 */
abstract class PostAbility {

	/**
	 * Post statuses that may be analyzed.
	 *
	 * @var string[]
	 */
	const ALLOWED_STATUSES = [ 'publish', 'future', 'draft', 'pending', 'private' ];

	/**
	 * Globals touched by setup_postdata() / the `the_post` action (WooCommerce
	 * sets $product) and therefore restored after every run.
	 *
	 * @var string[]
	 */
	const GLOBALS = [ 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'product' ];

	/**
	 * REST namespace of the editor routes run by dispatch().
	 */
	const REST_NAMESPACE = 'rtrs-ai/v1';

	/**
	 * Ability name.
	 *
	 * @return string
	 */
	abstract public function name();

	/**
	 * Registration arguments: label, description, input_schema, output_schema,
	 * annotations and mcp_public.
	 *
	 * @return array
	 */
	abstract protected function definition();

	/**
	 * Run the ability.
	 *
	 * @param array $input Validated input.
	 *
	 * @return array|\WP_Error
	 */
	abstract public function execute( $input = [] );

	/**
	 * Register the ability. Must run on `wp_abilities_api_init`.
	 *
	 * @return void
	 */
	public function register() {
		$def = $this->definition();

		// Post tools report whether the post is password protected (see run()).
		if ( isset( $def['output_schema']['properties']['post_id'] ) ) {
			$def['output_schema']['properties']['protected']        = [
				'type'        => 'boolean',
				'description' => 'Present and true when the post has a password: by default no schema prints for it (basic or full only through the rtrs_protected_post_schema_mode filter); saved schema is kept; its meta description prints only when typed.',
			];
			$def['output_schema']['properties']['protected_notice'] = [
				'type'        => 'string',
				'description' => 'With protected: what the page prints while the post has a password, e.g. "Password-protected: no schema is printed while the post has a password."',
			];
		}

		wp_register_ability(
			$this->name(),
			[
				'label'               => $def['label'],
				'description'         => $def['description'],
				'category'            => AbilitiesInit::CATEGORY,
				'input_schema'        => $def['input_schema'],
				'output_schema'       => $def['output_schema'],
				'execute_callback'    => [ $this, 'run' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'meta'                => [
					'annotations' => $def['annotations'],
					'mcp'         => [
						'public' => ! empty( $def['mcp_public'] ),
					],
				],
			]
		);
	}

	/**
	 * Execute callback: refuse while the ability's module is disabled
	 * (ModuleSwitch::ABILITIES — Free's and Pro's abilities, which all inherit
	 * this registration), then run the ability. Abilities stay registered, so
	 * MCP clients get this error instead of a missing tool.
	 *
	 * @param array $input Ability input.
	 *
	 * @return mixed
	 */
	public function run( $input = [] ) {
		ModuleSwitch::refresh();
		$module = isset( ModuleSwitch::ABILITIES[ $this->name() ] ) ? ModuleSwitch::ABILITIES[ $this->name() ] : '';
		if ( '' !== $module && ! ModuleSwitch::module_enabled( $module ) ) {
			return ModuleSwitch::disabled_error( $module );
		}

		$result = $this->execute( $input );
		if ( is_array( $result ) && ! empty( $result['post_id'] ) && ProtectedPost::is_protected( (int) $result['post_id'] ) ) {
			$result['protected']        = true;
			$result['protected_notice'] = ProtectedPost::notice( (int) $result['post_id'] );
		}

		return $result;
	}

	/**
	 * Permission: the post exists and the current user can edit it.
	 *
	 * @param array $input Ability input.
	 *
	 * @return bool
	 */
	public function check_permission( $input = [] ) {
		$post_id = self::post_id_from_input( $input );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		return RestApi::current_user_can_edit( $post->ID );
	}

	/**
	 * Resolve and validate the post: existence, type, revision/autosave, status.
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return \WP_Post|\WP_Error
	 */
	protected function resolve_post( $input ) {
		$post_id = self::post_id_from_input( $input );
		if ( ! $post_id ) {
			return new \WP_Error( 'rtrs_invalid_post_id', __( 'A valid post ID is required.', 'review-schema' ) );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'rtrs_post_not_found', __( 'Post not found.', 'review-schema' ) );
		}

		// A revision/autosave ID is not the post: name its parent so the caller can
		// retry with the right ID (an editor revision link shows the revision ID).
		// The user already passed check_permission(), i.e. can edit that parent.
		$autosave  = wp_is_post_autosave( $post );
		$parent_id = $autosave ? $autosave : wp_is_post_revision( $post );
		if ( $parent_id ) {
			return new \WP_Error(
				'rtrs_unsupported_post',
				sprintf(
					/* translators: 1: requested ID, 2: "revision" or "autosave", 3: parent post ID. */
					__( 'ID %1$d is a %2$s of post %3$d, not a post. Revisions and autosaves cannot be analyzed; use post_id %3$d.', 'review-schema' ),
					(int) $post->ID,
					$autosave ? __( 'autosave', 'review-schema' ) : __( 'revision', 'review-schema' ),
					(int) $parent_id
				),
				[
					'status'    => 400,
					'parent_id' => (int) $parent_id,
				]
			);
		}

		if ( ! in_array( $post->post_type, AIInit::getSupportedPostTypes(), true ) ) {
			return new \WP_Error( 'rtrs_unsupported_post', __( 'This post type is not supported.', 'review-schema' ) );
		}

		if ( ! in_array( $post->post_status, self::ALLOWED_STATUSES, true ) ) {
			return new \WP_Error( 'rtrs_unsupported_post', __( 'Posts with this status cannot be analyzed.', 'review-schema' ) );
		}

		return $post;
	}

	/**
	 * Run a callback with globals restored and stray output discarded.
	 *
	 * A thrown error becomes a generic WP_Error; exception details are never
	 * exposed.
	 *
	 * @param callable $callback Work to run.
	 *
	 * @return mixed|\WP_Error Callback result.
	 */
	protected function isolated( callable $callback ) {
		$saved        = self::snapshot_globals();
		$buffer_level = ob_get_level();
		$result       = null;

		// Keep stray output out of the response (and the MCP STDIO stream).
		ob_start();
		try {
			$result = $callback();
		} catch ( \Throwable $e ) {
			$result = new \WP_Error( 'rtrs_report_failed', __( 'The report could not be generated.', 'review-schema' ) );
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				if ( ! ob_end_clean() ) {
					break;
				}
			}
			self::restore_globals( $saved );
		}

		return $result;
	}

	/**
	 * Run an existing editor REST route in-process for the current user.
	 *
	 * The route's own permission callback, argument sanitization, Elementor
	 * workflow guard and business logic run exactly as for the editor; abilities
	 * only adapt input and output.
	 *
	 * @param string $route  Route below rtrs-ai/v1, e.g. 'generate/12'.
	 * @param array  $params Request parameters.
	 * @param bool   $json   Send $params as a JSON body (routes reading get_json_params()).
	 * @return array|\WP_Error Response data.
	 */
	protected function dispatch( $route, array $params, $json = false ) {
		$result = $this->isolated(
			static function () use ( $route, $params, $json ) {
				$request = new \WP_REST_Request( 'POST', '/' . self::REST_NAMESPACE . '/' . $route );
				if ( $json ) {
					$request->set_header( 'Content-Type', 'application/json' );
					$request->set_body( wp_json_encode( $params ) );
				} else {
					$request->set_body_params( $params );
				}

				$response = rest_do_request( $request );
				if ( $response->is_error() ) {
					return $response->as_error();
				}

				return $response->get_data();
			}
		);

		if ( is_wp_error( $result ) ) {
			return $this->public_error( $result );
		}

		return is_array( $result ) ? $result : new \WP_Error( 'rtrs_report_failed', __( 'The action could not be completed.', 'review-schema' ) );
	}

	/**
	 * Keep an error's code, message and HTTP status only.
	 *
	 * Route errors can carry extra data (e.g. the Elementor edit URL); only the
	 * status — and, for a module-disabled refusal, the module — is passed on.
	 *
	 * @param \WP_Error $error Route error.
	 * @return \WP_Error
	 */
	protected function public_error( \WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
		$public = [ 'status' => $status ];
		if ( ModuleSwitch::ERROR_CODE === $error->get_error_code() && is_array( $data ) && isset( $data['module'] ) && is_string( $data['module'] ) ) {
			$public['module'] = sanitize_key( $data['module'] );
		}
		// FAQ saves refused for other content: how many blocks / widgets and their names only.
		if ( is_array( $data ) && isset( $data['other_content']['count'], $data['other_content']['names'] ) && is_array( $data['other_content']['names'] ) ) {
			$public['other_content'] = [
				'count' => (int) $data['other_content']['count'],
				'names' => array_values( array_map( static fn( $n ) => preg_replace( '#[^a-z0-9/_-]#', '', strtolower( (string) $n ) ), array_slice( $data['other_content']['names'], 0, 50 ) ) ),
			];
		}

		return new \WP_Error( $error->get_error_code(), wp_strip_all_tags( $error->get_error_message() ), $public );
	}

	/**
	 * Read the post ID from the ability input.
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return int
	 */
	public static function post_id_from_input( $input ) {
		return is_array( $input ) && isset( $input['post_id'] ) && is_numeric( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
	}

	/**
	 * The first sentence of the read tools that require the post's title and
	 * URL (D13; wording 19.2).
	 *
	 * @return string
	 */
	protected function post_identity_note() {
		return PostTitleCheck::read_note();
	}

	/**
	 * Refuse when post_title / post_url are missing or do not name the post
	 * (PostTitleCheck, the same check and messages as the write tools).
	 *
	 * @param mixed $input   Ability input.
	 * @param int   $post_id Post ID.
	 * @return \WP_Error|null
	 */
	protected function verify_post_identity( $input, $post_id ) {
		return PostTitleCheck::verify( $input, $post_id, true, true );
	}

	/**
	 * Input schema of the required post ID.
	 *
	 * @return array
	 */
	protected function post_id_schema() {
		return [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'ID of the post, page or supported custom post (the post itself, not one of its revisions).', 'review-schema' ),
		];
	}

	/**
	 * Capture the globals the report may change.
	 *
	 * @return array Map of global name => [ set, value ].
	 */
	protected static function snapshot_globals() {
		$saved = [];
		foreach ( self::GLOBALS as $name ) {
			$saved[ $name ] = array_key_exists( $name, $GLOBALS ) ? [ true, $GLOBALS[ $name ] ] : [ false, null ];
		}

		return $saved;
	}

	/**
	 * Restore globals captured by snapshot_globals().
	 *
	 * @param array $saved Snapshot.
	 *
	 * @return void
	 */
	protected static function restore_globals( array $saved ) {
		foreach ( $saved as $name => $state ) {
			if ( $state[0] ) {
				$GLOBALS[ $name ] = $state[1]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring the caller's value of a core global saved above.
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
	}
}
