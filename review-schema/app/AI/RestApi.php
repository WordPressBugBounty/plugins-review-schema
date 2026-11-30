<?php
/**
 * REST API - Handles AJAX endpoints for the block editor sidebar panel.
 *
 * @package Rtrs\AI
 * @since   1.0.0
 */

namespace Rtrs\AI;

use Rtrs\Modules\Schema\Helpers\FaqPlacement;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Modules\Schema\Hooks\FaqPageFilter;

defined( 'ABSPATH' ) || exit;

class RestApi {

	const REST_NAMESPACE = 'rtrs-ai/v1';

	/**
	 * Default maximum size (bytes, JSON-encoded) of a saved schema payload.
	 * Filterable via `rtrs_ai_schema_max_bytes`.
	 *
	 * @var int
	 */
	const SCHEMA_MAX_BYTES = 524288;

	/**
	 * Default maximum number of schema nodes in one save.
	 * Filterable via `rtrs_ai_schema_max_nodes`.
	 *
	 * @var int
	 */
	const SCHEMA_MAX_NODES = 100;

	/**
	 * Maximum nesting depth of a saved schema payload.
	 *
	 * @var int
	 */
	const SCHEMA_MAX_DEPTH = 32;

	/**
	 * Transient prefix for the fingerprint of the last generated schema
	 * (per post + user). The free /save route only stores that exact schema.
	 *
	 * @var string
	 */
	const GENERATED_TRANSIENT = 'rtrs_ai_gen_';

	public function register_hooks() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes() {
		// The analysis report is standard (non-AI): available with AI off.
		$this->register_report_route();

		// Saved AI schema is ordinary post data: View / Edit / Delete are local
		// operations and work with AI off.
		$this->register_local_schema_routes();

		// Everything below calls the AI provider: AI setting ON only.
		if ( ! AIInit::ai_enabled() ) {
			return;
		}

		register_rest_route(
			self::REST_NAMESPACE,
			'/generate/(?P<post_id>\d+)',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_generate' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id'     => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'force_types' => [
						'type'     => 'array',
						'required' => false,
						'items'    => [ 'type' => 'string' ],
					],
					'faq_count'   => [
						'type'              => 'integer',
						'required'          => false,
						'sanitize_callback' => 'absint',
					],
					'include_faq' => [
						'type'     => 'boolean',
						'required' => false,
						'default'  => false,
					],
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/save-faq/(?P<post_id>\d+)',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_save_faq' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/generate-faq/(?P<post_id>\d+)',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_generate_faq' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id'   => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'faq_count' => [
						'type'              => 'integer',
						'required'          => false,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);


	}

	/**
	 * Register the routes that store, delete or preview saved AI schema
	 * (rtrs-ai/v1/save|delete|preview/{id}). None of them calls the AI provider.
	 *
	 * @return void
	 */
	private function register_local_schema_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/save/(?P<post_id>\d+)',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_save' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/delete/(?P<post_id>\d+)',
			[
				'methods'             => 'DELETE',
				'callback'            => [ $this, 'handle_delete' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/preview/(?P<post_id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_preview' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * Register the analysis report route (rtrs-ai/v1/report/{id}).
	 *
	 * @return void
	 */
	private function register_report_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/report/(?P<post_id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_report' ],
				'permission_callback' => [ $this, 'check_edit_permission' ],
				'args'                => [
					'post_id' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * Return the full analysis report (validation, evaluation, SEO/AEO/GEO).
	 *
	 * REST equivalent of the `rtrs_get_schema_report` admin-ajax action. Used by
	 * the Elementor editor SEO report panel so the request rides the REST
	 * `X-WP-Nonce` (kept fresh by WordPress heartbeat) instead of a page-load
	 * static admin-ajax nonce that expires while the editor sits open.
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response
	 */
	public function handle_report( $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );

		// D20: the report panel's own request (after the editor loaded) may check the theme's H1 inline (3 s, cached).
		$report = \Rtrs\Modules\Seo\Analysis\ThemeH1Detector::with_probe(
			static function () use ( $post_id ) {
				return \Rtrs\Modules\Schema\Ajax\SchemaReportAjax::build_report( $post_id );
			}
		);

		if ( is_wp_error( $report ) ) {
			return new \WP_REST_Response( [ 'message' => $report->get_error_message() ], 400 );
		}

		return new \WP_REST_Response( $report, 200 );
	}

	public function check_edit_permission( $request ) {
		return self::current_user_can_edit( $request->get_param( 'post_id' ) );
	}

	/**
	 * Whether the current user may edit (and therefore analyze) a post.
	 *
	 * Shared by the REST routes and the MCP abilities so every surface applies
	 * the same rules, including the SureCart / FluentCart product exceptions.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool
	 */
	public static function current_user_can_edit( $post_id ) {
		// Standard WordPress capability check.
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}

		// SureCart products use a custom capability.
		$post = get_post( $post_id );
		if ( $post && 'sc_product' === $post->post_type ) {
			return current_user_can( 'edit_sc_products' );
		}

		// FluentCart products.
		if ( $post && 'fluent-products' === $post->post_type ) {
			return current_user_can( 'manage_options' );
		}

		return false;
	}

	public function handle_generate( $request ) {
		$post_id     = $request->get_param( 'post_id' );
		$force_types = $request->get_param( 'force_types' );

		// AI actions on Elementor-built posts belong in the Elementor editor
		// (workflow guard; runs after the route's permission callback).
		$elementor_guard = AIInit::elementorEditorGuard( $request, $post_id );
		if ( is_wp_error( $elementor_guard ) ) {
			return $elementor_guard;
		}
		$extractor   = new ContentExtractor();

		// Sanitize and filter force_types.
		if ( ! empty( $force_types ) && is_array( $force_types ) ) {
			// Exact schema.org names: an older panel state may send "touristattraction".
			$force_types = array_values( array_unique( array_filter( array_map( [ AIInit::class, 'canonical_schema_type' ], array_map( 'sanitize_text_field', $force_types ) ) ) ) );
		} else {
			$force_types = [];
		}

		if ( ! empty( $force_types ) ) {
			$primary   = array_shift( $force_types );
			$secondary = $force_types;

			$classification = [
				'primary_type'    => $primary,
				'secondary_types' => $secondary,
				'confidence'      => 100,
				'reasoning'       => __( 'Manually selected by user.', 'review-schema' ),
			];
		} else {
			// Auto-detect: delegate to filter. Default returns WP_Error (requires Pro).
			$classification = apply_filters(
				'rtrs_ai_auto_classify',
				new \WP_Error(
					'pro_required',
					__( 'Auto-detect requires Pro. Please select at least one schema type.', 'review-schema' ),
					[ 'status' => 403 ]
				),
				$post_id
			);

			if ( is_wp_error( $classification ) ) {
				return $classification;
			}
		}

		// Gate pro-only schema types at generation time.
		$pro_gated_types = apply_filters( 'rtrs_ai_pro_gated_types', AIInit::getProSchemaTypes() );

		if ( in_array( $classification['primary_type'], $pro_gated_types, true ) && ! function_exists( 'rtrsp' ) ) {
			return new \WP_Error(
				'pro_required',
				sprintf(
					/* translators: %s: Schema type name */
					__( '%s schema generation requires Pro.', 'review-schema' ),
					$classification['primary_type']
				),
				[ 'status' => 403 ]
			);
		}

		// An installed Pro older than the paired version lacks the Product, Course and
		// SoftwareApplication extraction that moved to Pro: ask for a Pro update.
		$moved_types = array_merge( AIInit::SOFTWARE_APPLICATION_TYPES, [ 'Product', 'ProductGroup', 'Course' ] );
		if ( in_array( $classification['primary_type'], $moved_types, true ) && function_exists( 'rtrsp' )
			&& ( \Rtrs\Controllers\Admin\ProCompatibilityNotice::is_pro_outdated() || ( in_array( $classification['primary_type'], AIInit::SOFTWARE_APPLICATION_TYPES, true ) && ! has_filter( 'rtrs_ai_fill_software_application_schema' ) ) ) ) {
			return new \WP_Error(
				'pro_update_required',
				sprintf(
					/* translators: 1: schema type, 2: minimum SchemaEngine AI Pro version */
					__( '%1$s schema generation requires SchemaEngine AI Pro %2$s or later. Please update the Pro plugin.', 'review-schema' ),
					$classification['primary_type'],
					\Rtrs\Controllers\Admin\ProCompatibilityNotice::MIN_PRO_VERSION
				),
				[ 'status' => 403 ]
			);
		}

		// Filter out pro-gated secondary types when free.
		if ( ! function_exists( 'rtrsp' ) ) {
			$classification['secondary_types'] = array_values(
				array_filter(
					$classification['secondary_types'],
					function ( $type ) use ( $pro_gated_types ) {
						return ! in_array( $type, $pro_gated_types, true );
					}
				)
			);
		}

		$full_payload = $extractor->extract( $post_id );

		if ( is_wp_error( $full_payload ) ) {
			return $full_payload;
		}

		// If the post has an FAQ block or existing FAQ meta, skip AI FAQPage generation.
		$has_existing_faq = ! empty( $full_payload['structural']['has_faq_block'] )
			|| ! empty( $full_payload['structural']['has_faq_meta'] );

		if ( $has_existing_faq ) {
			if ( 'FAQPage' === $classification['primary_type'] ) {
				$classification['primary_type'] = 'Article';
			}

			$classification['secondary_types'] = array_values(
				array_filter(
					$classification['secondary_types'],
					function ( $type ) {
						return 'FAQPage' !== $type;
					}
				)
			);
		}

		// FAQPage is generated in a SEPARATE AI call (below) rather than merged
		// into the main schema request. Asking the model for the full schema
		// graph AND every FAQ pair in one response overflows the output token
		// budget and truncates — the cause of the recurring "AI response was
		// truncated" error on the "Schema + FAQs" action. Splitting keeps each
		// call within max_tokens on every model.
		$include_faq  = $request->get_param( 'include_faq' );
		$generate_faq = $include_faq
			&& ! $has_existing_faq
			&& 'FAQPage' !== $classification['primary_type']
			&& ! in_array( 'FAQPage', $classification['secondary_types'], true );

		$schema_extractor = new SchemaExtractor();
		$extract_options  = [ 'post_id' => $post_id ];
		$faq_count        = $request->get_param( 'faq_count' );
		if ( $faq_count ) {
			$extract_options['faq_count'] = (int) $faq_count;
		}
		$schemas = $schema_extractor->extract(
			$full_payload,
			$classification['primary_type'],
			$classification['secondary_types'],
			$extract_options
		);

		if ( is_wp_error( $schemas ) ) {
			return $schemas;
		}

		if ( empty( $schemas ) ) {
			return new \WP_Error(
				'empty_schema',
				sprintf(
					/* translators: %s: Schema type name */
					__( 'AI could not generate %s schema from the available content. Please try again.', 'review-schema' ),
					$classification['primary_type']
				),
				[ 'status' => 422 ]
			);
		}

		// Generate the FAQPage in its own request and append it. Keeping this
		// separate from the main schema call is what prevents the combined
		// output from exceeding the model's max_tokens (the "Schema + FAQs"
		// truncation issue). A FAQ failure degrades to schema-only rather than
		// failing the whole generation.
		if ( $generate_faq ) {
			$faq_extractor = new SchemaExtractor();
			$faq_schemas   = $faq_extractor->extract( $full_payload, 'FAQPage', [], $extract_options );

			if ( ! is_wp_error( $faq_schemas ) && ! empty( $faq_schemas ) ) {
				foreach ( $faq_schemas as $faq_node ) {
					if ( 'FAQPage' === ( $faq_node['@type'] ?? '' ) ) {
						$schemas[] = $faq_node;

						if ( ! in_array( 'FAQPage', $classification['secondary_types'], true ) ) {
							$classification['secondary_types'][] = 'FAQPage';
						}
					}
				}
			}
		}

		// When existing FAQ meta data exists, build FAQPage schema from it
		// instead of AI-generating it — reuses the manually curated FAQ data.
		if ( $has_existing_faq && ! empty( $full_payload['structural']['has_faq_meta'] ) ) {
			$faq_schema = self::build_faqpage_from_meta( $post_id );
			if ( $faq_schema ) {
				$schemas[] = $faq_schema;
			}
		}

		// Merge with global schemas for validation/evaluation preview.
		$renderer       = new SchemaRenderer();
		$global_schemas = $renderer->build_global_schemas( $post_id, $schemas );
		$full_graph     = array_merge( $schemas, $global_schemas );
		$full_graph     = apply_filters( 'rtrs_ai_schema_before_render', $full_graph, $post_id );

		$validator  = new SchemaValidator();
		$validation = $validator->validate( $full_graph );

		$evaluation = self::real_evaluation( 'rtrs_ai_schema_evaluation', $full_graph );

		// The free /save route only stores exactly this generated schema.
		self::remember_generated_schemas( $post_id, $schemas );

		return rest_ensure_response(
			[
				'success'        => true,
				'schemas'        => $schemas,
				'full_graph'     => $full_graph,
				'classification' => $classification,
				'validation'     => $validation,
				'evaluation'     => $evaluation,
			]
		);
	}

	/**
	 * Remember the fingerprint of the schema just generated for a post.
	 *
	 * Stored per post and user for an hour; a new generation replaces it.
	 *
	 * @since 3.1.2
	 *
	 * @param int   $post_id Post ID.
	 * @param array $schemas Generated content schemas (as returned to the client).
	 * @return void
	 */
	public static function remember_generated_schemas( $post_id, $schemas ) {
		set_transient( self::generated_transient_key( $post_id ), self::schema_fingerprint( $schemas ), HOUR_IN_SECONDS );
	}

	/**
	 * Whether a save payload is exactly the schema last generated for this post and user.
	 *
	 * @since 3.1.2
	 *
	 * @param int   $post_id Post ID.
	 * @param array $schemas Normalized save payload.
	 * @return bool
	 */
	public static function is_generated_payload( $post_id, $schemas ) {
		$expected = get_transient( self::generated_transient_key( $post_id ) );

		return is_string( $expected ) && '' !== $expected && hash_equals( $expected, self::schema_fingerprint( $schemas ) );
	}

	/**
	 * Transient key for a post's generated-schema fingerprint (per user).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function generated_transient_key( $post_id ) {
		return self::GENERATED_TRANSIENT . absint( $post_id ) . '_' . get_current_user_id();
	}

	/**
	 * Keyed fingerprint of a schema list: a content comparison. The payload is
	 * decoded JSON, so encoding and escaping never matter; object key order and
	 * an integral float vs the equal integer (4.0 vs 4, a JSON round-trip
	 * artefact) do not matter either, while any edited value or type does.
	 *
	 * @param mixed $schemas Schema list.
	 * @return string
	 */
	private static function schema_fingerprint( $schemas ) {
		$canonical = (string) wp_json_encode( self::canonicalize( AIInit::normalizeSchemaData( $schemas ) ) );

		return hash_hmac( 'sha256', $canonical, wp_salt( 'auth' ) );
	}

	/**
	 * Recursively tag scalars with their type for fingerprinting.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonicalize( $value ) {
		if ( is_array( $value ) ) {
			$out = [];
			foreach ( $value as $key => $item ) {
				$out[ (string) $key ] = self::canonicalize( $item );
			}
			// Lists keep their order; object key order is not content, so
			// objects compare with sorted keys. The container kind is tagged, so
			// a list never matches an object with numeric keys.
			if ( [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
				return [ 'l' => array_values( $out ) ];
			}
			ksort( $out, SORT_STRING );
			return [ 'o' => $out ];
		}

		if ( is_int( $value ) || ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < PHP_INT_MAX ) ) {
			return 'i:' . (int) $value;
		}
		if ( is_float( $value ) ) {
			return 'f:' . $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'b:1' : 'b:0';
		}
		if ( is_string( $value ) ) {
			return 's:' . $value;
		}

		return 'n:';
	}

	/**
	 * Validate the structure and size of a schema save payload.
	 *
	 * Every top-level entry must be a schema object with a non-empty `@type`
	 * (a string, or a list of non-empty strings); the payload must stay within
	 * the size, node-count and nesting limits so a malformed or oversized body
	 * can never be stored and printed on the frontend.
	 *
	 * @since 3.1.2
	 *
	 * @param array $schemas Normalized schema list (AIInit::normalizeSchemaData()).
	 * @return \WP_Error|null WP_Error when invalid, null when valid.
	 */
	public static function validate_schema_payload( $schemas ) {
		if ( ! is_array( $schemas ) || array_values( $schemas ) !== $schemas ) {
			return new \WP_Error( 'invalid_schema', __( 'Schema data must be a list of schema objects.', 'review-schema' ), [ 'status' => 400 ] );
		}

		$max_nodes = (int) apply_filters( 'rtrs_ai_schema_max_nodes', self::SCHEMA_MAX_NODES );
		if ( $max_nodes > 0 && count( $schemas ) > $max_nodes ) {
			return new \WP_Error(
				'schema_too_large',
				/* translators: %d: maximum number of schema items. */
				sprintf( __( 'Too many schema items. The maximum is %d.', 'review-schema' ), $max_nodes ),
				[ 'status' => 413 ]
			);
		}

		$encoded = wp_json_encode( $schemas, 0, self::SCHEMA_MAX_DEPTH );
		if ( false === $encoded ) {
			return new \WP_Error( 'invalid_schema', __( 'Schema data is nested too deeply or cannot be encoded.', 'review-schema' ), [ 'status' => 400 ] );
		}

		$max_bytes = (int) apply_filters( 'rtrs_ai_schema_max_bytes', self::SCHEMA_MAX_BYTES );
		if ( $max_bytes > 0 && strlen( $encoded ) > $max_bytes ) {
			return new \WP_Error(
				'schema_too_large',
				/* translators: %s: maximum size, e.g. "512 KB". */
				sprintf( __( 'Schema data is too large. The maximum is %s.', 'review-schema' ), size_format( $max_bytes ) ),
				[ 'status' => 413 ]
			);
		}

		foreach ( $schemas as $index => $node ) {
			$type     = is_array( $node ) ? ( $node['@type'] ?? null ) : null;
			$valid    = is_string( $type ) && '' !== trim( $type );
			$is_list  = is_array( $type ) && ! empty( $type ) && array_values( $type ) === $type;
			$valid    = $valid || ( $is_list && count( array_filter( $type, function ( $t ) { return is_string( $t ) && '' !== trim( $t ); } ) ) === count( $type ) );

			// @id, when present, must be a string (it is used as a node reference).
			if ( $valid && is_array( $node ) && array_key_exists( '@id', $node ) && ! is_string( $node['@id'] ) ) {
				$valid = false;
			}

			if ( ! $valid ) {
				return new \WP_Error(
					'invalid_schema',
					/* translators: %d: 1-based position of the invalid schema item. */
					sprintf( __( 'Schema item %d is not a valid schema object (missing or invalid @type).', 'review-schema' ), (int) $index + 1 ),
					[ 'status' => 400 ]
				);
			}
		}

		return null;
	}

	/**
	 * Save the schema just generated by /generate (Free save-after-generate).
	 *
	 * Free only stores the exact schema this user was served by /generate for
	 * this post. Saving manually edited schema is not handled here; the Pro
	 * add-on provides that through its own REST route.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_save( $request ) {
		$post_id = $request->get_param( 'post_id' );
		$body    = $request->get_json_params();
		$schemas = AIInit::normalizeSchemaData( $body['schemas'] ?? [] );

		if ( empty( $schemas ) ) {
			return new \WP_Error( 'no_schema', __( 'No schema data provided.', 'review-schema' ), [ 'status' => 400 ] );
		}

		$invalid = self::validate_schema_payload( $schemas );
		if ( is_wp_error( $invalid ) ) {
			return $invalid;
		}

		if ( ! empty( $body['is_edit'] ) || ! self::is_generated_payload( $post_id, $schemas ) ) {
			// An installed Pro older than the paired version has no edited-schema
			// route yet: ask for a Pro update instead of a Pro purchase.
			if ( \Rtrs\Controllers\Admin\ProCompatibilityNotice::is_pro_outdated( null, \Rtrs\Controllers\Admin\ProCompatibilityNotice::MIN_PRO_VERSION_SCHEMA_TOOLS ) ) {
				return new \WP_Error(
					'pro_update_required',
					sprintf(
						/* translators: %s: minimum SchemaEngine AI Pro version */
						__( 'Saving edited schema requires SchemaEngine AI Pro %s or later. Please update the Pro plugin.', 'review-schema' ),
						\Rtrs\Controllers\Admin\ProCompatibilityNotice::MIN_PRO_VERSION_SCHEMA_TOOLS
					),
					[ 'status' => 403 ]
				);
			}

			return new \WP_Error(
				'pro_required',
				__( 'Editing schema requires the Pro version.', 'review-schema' ),
				[ 'status' => 403 ]
			);
		}

		$saved = self::persist_content_schemas( $post_id, $schemas, $body['schema_type'] ?? '', $body['schema_types'] ?? [], $body['confidence'] ?? 0, true );
		// The editor's panel saved the FAQ into the saved FAQ itself (not into an Elementor
		// accordion): the post's own saved FAQ, not a mirror (F1 D4). The bulk run's saves keep the marker.
		if ( ! empty( $saved['faq_data'] ) && ! FaqPlacement::is_elementor( $post_id ) ) {
			FaqSources::set_mirror( $post_id, '' );
		}

		return rest_ensure_response( $saved );
	}

	/**
	 * Persist a schema list as the post's AI schema.
	 *
	 * Callers: the editor's Save (after Generate; Generate itself writes
	 * nothing), MCP save-client-schema, Pro save-edited / update-saved-schema
	 * (SchemaEditController::persist_edited) and the Pro bulk run (CronBatch,
	 * which runs from WP-Cron without a user and only fills posts without
	 * saved AI schema). Request callers MUST authorize (edit_post) first;
	 * every caller runs validate_schema_payload() first. Strips site-level
	 * nodes, moves FAQPage into the FAQ storage, stores type/confidence and
	 * returns the panel response data.
	 *
	 * The save path for saved AI schema. The other writers are the explicit
	 * deletes (delete_ai_schema(); CronBatch removing its own empty result)
	 * and ArticleBodySync's provenance-guarded articleBody / wordCount sync
	 * (with its protected-post strip). Call it from explicit, user- or
	 * client-initiated operations (or the bulk fill) only, never from a
	 * post-save / update hook: saved AI schema is a snapshot that may hold
	 * AI-enriched or MCP-managed data, and a content update must not replace
	 * it (AI Schema Preservation Invariant, CLAUDE.md).
	 *
	 * @since 3.1.2
	 *
	 * @param int          $post_id      Post ID.
	 * @param array        $schemas      Normalized, validated schema list.
	 * @param string       $schema_type  Primary schema type.
	 * @param array|string $schema_types All schema types.
	 * @param int|string   $confidence   Classification confidence.
	 * @param bool         $is_generated True only for the unmodified generated payload;
	 *                                   false (edits) keeps user-changed article fields untracked.
	 * @return array Response data.
	 */
	public static function persist_content_schemas( $post_id, array $schemas, $schema_type = '', $schema_types = [], $confidence = 0, $is_generated = false ) {
		$post_id = absint( $post_id );
		// Who wrote it and how its types were chosen are recorded by the caller
		// (save-client-schema); a new save resets both.
		delete_post_meta( $post_id, ClientSchema::SOURCE_META_KEY );
		delete_post_meta( $post_id, AIInit::CLASSIFICATION_META_KEY );

		// Filter out global node types before saving (safety net).
		$always_global = [ 'WebPage', 'WebSite', 'BreadcrumbList', 'Organization', 'Person' ];
		$entity_id     = AIInit::getEntityData()['entity_id'];

		$content_schemas = array_values(
			array_filter(
				$schemas,
				function ( $s ) use ( $always_global, $entity_id ) {
					// @type may be a string or a list (both pass validation).
					if ( array_intersect( (array) ( $s['@type'] ?? [] ), $always_global ) ) {
						return false;
					}

					// Filter the site entity node (its real @id, e.g. #localbusiness)
					// and legacy #organization / #person nodes.
					if ( ! empty( $s['@id'] ) && is_string( $s['@id'] ) && ( $entity_id === $s['@id'] || preg_match( '/#(organization|person)$/i', $s['@id'] ) ) ) {
						return false;
					}

					return true;
				}
			)
		);

		// Extract FAQPage data for block insertion, then strip from saved schemas
		// (GutenbergFaq block will handle FAQPage schema at render time).
		$faq_main_entity = null;
		$content_schemas = array_values(
			array_filter(
				$content_schemas,
				function ( $s ) use ( &$faq_main_entity ) {
					if ( 1 === count( (array) ( $s['@type'] ?? '' ) ) && FaqPageFilter::is_faq_type( current( (array) ( $s['@type'] ?? '' ) ) ) && ! empty( $s['mainEntity'] ) ) {
						$faq_main_entity = $s['mainEntity'];

						return false;
					}

					return true;
				}
			)
		);
		// Any other FAQPage (nested, multi-typed, without questions) is dropped:
		// FAQs are saved with save-faq, not inside the schema.
		$faq_removed     = 0;
		$content_schemas = FaqPageFilter::strip( $content_schemas, $faq_removed );

		// A password-protected post's text never goes into public JSON-LD.
		if ( ArticleBodySync::is_protected( get_post( $post_id ) ) ) {
			$content_schemas = ArticleBodySync::omit_protected_body( $content_schemas );
		}

		// Save content-only schemas as JSON string to post meta.
		// wp_slash() counteracts the wp_unslash() inside update_post_meta(),
		// which would otherwise strip JSON escape backslashes (e.g. \" → ") and corrupt the JSON.
		update_post_meta( $post_id, AIInit::META_KEY, wp_slash( wp_json_encode( $content_schemas, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		wp_cache_delete( "rtrs_ai_schemas_{$post_id}", 'rtrs_ai' );

		// Which saved nodes carry the current featured image (AiSchemaImage).
		AiSchemaImage::record( $post_id, $content_schemas );

		// Provenance for articleBody / wordCount refresh on later post updates.
		if ( $is_generated ) {
			ArticleBodySync::mark_generated( $post_id, $content_schemas );
		} else {
			ArticleBodySync::reconcile_after_edit( $post_id, $content_schemas );
		}

		// Sync FAQPage data: Elementor pages through FaqPlacement, like the
		// FAQ save (task 4b.5); other editors save to the dedicated meta.
		$faq_result = null;
		if ( $faq_main_entity ) {
			if ( FaqPlacement::is_elementor( $post_id ) ) {
				$faq_pairs = [];
				$entities  = isset( $faq_main_entity['@type'] ) ? [ $faq_main_entity ] : $faq_main_entity;
				foreach ( (array) $entities as $entity ) {
					if ( is_array( $entity ) && ( $entity['@type'] ?? '' ) === 'Question' ) {
						$faq_pairs[] = [
							'question' => $entity['name'] ?? '',
							'answer'   => $entity['acceptedAnswer']['text'] ?? '',
						];
					}
				}
				$faq_post   = get_post( $post_id );
				$faq_result = $faq_post ? FaqPlacement::editor_save( $faq_post, $faq_pairs ) : null;
			} else {
				$faq_written = ( new self() )->save_faq_main_entity_to_meta( $post_id, $faq_main_entity );
				// An edited schema with a FAQPage (Pro's Edit Schema save) writes the saved FAQ
				// itself: the post's own saved FAQ, not a mirror (F1 D4). The bulk run (generated) keeps the marker.
				if ( $faq_written && ! $is_generated ) {
					FaqSources::set_mirror( $post_id, '' );
				}
			}
		}

		// Store primary type (backward compatible) or all types if provided.
		if ( ! empty( $schema_types ) && is_array( $schema_types ) ) {
			$clean_types = array_values( array_filter( array_map( [ AIInit::class, 'canonical_schema_type' ], array_map( 'sanitize_text_field', $schema_types ) ) ) );
			update_post_meta( $post_id, AIInit::TYPE_META_KEY, implode( ',', $clean_types ) );
		} elseif ( $schema_type ) {
			update_post_meta( $post_id, AIInit::TYPE_META_KEY, AIInit::canonical_schema_types( sanitize_text_field( $schema_type ) ) );
		}

		if ( $confidence ) {
			update_post_meta( $post_id, AIInit::CONFIDENCE_META_KEY, (int) $confidence );
		}

		// Validate/evaluate the full graph (content + global).
		$renderer       = new SchemaRenderer();
		$global_schemas = $renderer->build_global_schemas( $post_id, $content_schemas );
		$full_graph     = array_merge( $content_schemas, $global_schemas );
		$full_graph     = apply_filters( 'rtrs_ai_schema_before_render', $full_graph, $post_id );

		$validator  = new SchemaValidator();
		$validation = $validator->validate( $full_graph );

		$evaluation = self::real_evaluation( 'rtrs_ai_schema_evaluation', $full_graph );

		// Return the saved schema type so the panel can update the dropdown.
		$saved_type = AIInit::get_saved_schema_type( $post_id );

		$response = [
			'success'     => true,
			'schemas'     => $content_schemas,
			'faq_data'    => $faq_main_entity,
			'full_graph'  => $full_graph,
			'validation'  => $validation,
			'evaluation'  => $evaluation,
			'schema_type' => $saved_type,
		];
		if ( $faq_removed ) {
			$response['faq_notice'] = FaqPageFilter::message();
		}
		// Elementor pages: what happened to the FAQ (the schema is saved either way).
		if ( is_wp_error( $faq_result ) ) {
			$response['faq_error'] = $faq_result->get_error_message(); // Plain text; every consumer escapes it.
		} elseif ( is_array( $faq_result ) ) {
			$response['faq_message'] = $faq_result['message'];
			$response['faq_action']  = $faq_result['action'];
		}

		return $response;
	}

	/**
	 * A real schema quality evaluation of a graph, or null. Without Pro (no
	 * evaluator on the filter) the filter returns get_dummy_evaluation(), a
	 * fixed placeholder that is not about the post: it is never sent, so the
	 * panels show validation only.
	 *
	 * @param string $filter `rtrs_ai_schema_evaluation` or `rtrs_manual_schema_evaluation`.
	 * @param array  $graph  Graph nodes.
	 * @return array|null
	 */
	public static function real_evaluation( $filter, $graph ) {
		$evaluation = apply_filters( $filter, self::get_dummy_evaluation(), $graph ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $filter is rtrs_ai_schema_evaluation, rtrs_manual_schema_evaluation or rtrs_site_schema_evaluation (every caller passes the literal).
		if ( ! is_array( $evaluation ) || self::get_dummy_evaluation() === $evaluation ) {
			return null;
		}
		// One grade scale for every channel, whatever scale the evaluator used.
		if ( isset( $evaluation['overall'] ) && is_numeric( $evaluation['overall'] ) ) {
			$evaluation['grade'] = \Rtrs\Modules\Seo\Analysis\Grade::from_score( (int) $evaluation['overall'] );
		}

		return $evaluation;
	}

	/**
	 * Dummy evaluation result for the free version mockup.
	 *
	 * Returns placeholder data so the Quality Score UI section renders
	 * (behind the Pro overlay) for feature promotion.
	 *
	 * @return array
	 */
	public static function get_dummy_evaluation() {
		$placeholder = function ( $label, $score ) {
			return [
				'score'   => $score,
				'label'   => $label,
				'details' => [],
			];
		};

		return [
			'overall'  => 78,
			'grade'    => 'C',
			'criteria' => [
				'completeness'     => $placeholder( __( 'Completeness', 'review-schema' ), 85 ),
				'rich_results'     => $placeholder( __( 'Rich Results', 'review-schema' ), 90 ),
				'cross_references' => $placeholder( __( 'Cross-References', 'review-schema' ), 75 ),
				'content_depth'    => $placeholder( __( 'Content Depth', 'review-schema' ), 70 ),
				'identifiers'      => $placeholder( __( 'Identifiers', 'review-schema' ), 65 ),
				'graph_structure'  => $placeholder( __( 'Graph Structure', 'review-schema' ), 80 ),
			],
		];
	}

	/**
	 * Save the confirmed FAQ from the editor panel.
	 *
	 * Accepts an array of Question objects (same format returned by /generate-faq).
	 * Elementor pages: saved through FaqPlacement like MCP save-faq (the
	 * accordion's items replaced or an accordion added through Elementor's
	 * document API, the saved FAQ always updated; task 4b.5). Other posts: the
	 * saved FAQ (_rtrs_faqpage_data) only, as before (the block editor panel
	 * inserts the FAQ block itself). The message says what happened.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_save_faq( $request ) {
		$post_id = $request->get_param( 'post_id' );
		$body    = $request->get_json_params();
		$items   = $body['faq_data'] ?? [];

		if ( empty( $items ) || ! is_array( $items ) ) {
			return new \WP_Error(
				'no_faq_data',
				__( 'No FAQ data provided.', 'review-schema' ),
				[ 'status' => 400 ]
			);
		}

		if ( FaqPlacement::is_elementor( $post_id ) ) {
			$post = get_post( $post_id );
			$raw  = [];
			foreach ( $items as $item ) {
				// Both the mapped format (question/answer) and the schema format (name/acceptedAnswer).
				$raw[] = [
					'question' => is_array( $item ) ? ( $item['question'] ?? $item['name'] ?? '' ) : '',
					'answer'   => is_array( $item ) ? ( $item['answer'] ?? $item['acceptedAnswer']['text'] ?? '' ) : '',
				];
			}
			$saved = $post ? FaqPlacement::editor_save( $post, $raw ) : new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'review-schema' ), [ 'status' => 404 ] );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			return rest_ensure_response(
				[
					'success'  => true,
					'message'  => $saved['message'],
					'count'    => count( $raw ),
					'action'   => $saved['action'],
					'location' => $saved['location'],
					'log_id'   => $saved['log_id'],
				] + ( isset( $saved['warning'] ) ? [ 'warning' => $saved['warning'] ] : [] )
			);
		}

		$faq_data = [];
		foreach ( $items as $item ) {
			// Accept both mapped format (question/answer) and raw schema format (name/acceptedAnswer).
			$question = sanitize_text_field( $item['question'] ?? $item['name'] ?? '' );
			$answer   = sanitize_textarea_field( $item['answer'] ?? $item['acceptedAnswer']['text'] ?? '' );

			if ( $question && $answer ) {
				$faq_data[] = [
					'question' => $question,
					'answer'   => $answer,
				];
			}
		}

		if ( empty( $faq_data ) ) {
			return new \WP_Error(
				'invalid_faq_data',
				__( 'FAQ data is invalid or empty.', 'review-schema' ),
				[ 'status' => 400 ]
			);
		}

		update_post_meta( $post_id, '_rtrs_faqpage_data', $faq_data );
		// Saved in the editor's panel: the post's own saved FAQ, not a mirror of a FAQ block (F1 D4).
		FaqSources::set_mirror( $post_id, '' );

		return rest_ensure_response(
			[
				'success' => true,
				'message' => __( 'FAQ saved.', 'review-schema' ),
				'count'   => count( $faq_data ),
			]
		);
	}

	/**
	 * Generate FAQ content only — no schema saved to post meta.
	 *
	 * Forces FAQPage extraction and returns the raw question/answer pairs
	 * so the JS can insert them into the rtrs/faq block (block editor)
	 * or as HTML into TinyMCE (classic editor).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_generate_faq( $request ) {
		$post_id   = $request->get_param( 'post_id' );
		$faq_count = $request->get_param( 'faq_count' );

		// AI actions on Elementor-built posts belong in the Elementor editor
		// (workflow guard; runs after the route's permission callback).
		$elementor_guard = AIInit::elementorEditorGuard( $request, $post_id );
		if ( is_wp_error( $elementor_guard ) ) {
			return $elementor_guard;
		}

		$extractor    = new ContentExtractor();
		$full_payload = $extractor->extract( $post_id );

		if ( is_wp_error( $full_payload ) ) {
			return $full_payload;
		}

		$extract_options = [];
		if ( $faq_count ) {
			$extract_options['faq_count'] = (int) $faq_count;
		}

		$schema_extractor = new SchemaExtractor();
		$schemas          = $schema_extractor->extract( $full_payload, 'FAQPage', [], $extract_options );

		if ( is_wp_error( $schemas ) ) {
			return $schemas;
		}

		// Find the FAQPage schema and pull out its mainEntity.
		$faq_main_entity = null;
		foreach ( $schemas as $schema ) {
			if ( 'FAQPage' === ( $schema['@type'] ?? '' ) && ! empty( $schema['mainEntity'] ) ) {
				$faq_main_entity = $schema['mainEntity'];
				break;
			}
		}

		if ( empty( $faq_main_entity ) ) {
			return new \WP_Error(
				'faq_generation_failed',
				__( 'AI could not generate FAQ content from the available content. Please try again.', 'review-schema' ),
				[ 'status' => 422 ]
			);
		}

		// Normalise to a flat array of Question objects.
		$entities = isset( $faq_main_entity['@type'] ) ? [ $faq_main_entity ] : $faq_main_entity;
		$faq_data = array_values(
			array_filter(
				$entities,
				function ( $e ) {
					return 'Question' === ( $e['@type'] ?? '' )
						&& ! empty( $e['name'] )
						&& ! empty( $e['acceptedAnswer']['text'] );
				}
			)
		);

		if ( empty( $faq_data ) ) {
			return new \WP_Error(
				'faq_generation_failed',
				__( 'AI could not generate FAQ content from the available content. Please try again.', 'review-schema' ),
				[ 'status' => 422 ]
			);
		}

		return rest_ensure_response(
			[
				'success'  => true,
				'faq_data' => $faq_data,
			]
		);
	}

	public function handle_delete( $request ) {
		self::delete_ai_schema( $request->get_param( 'post_id' ) );

		return rest_ensure_response(
			[
				'success' => true,
				'message' => __( 'AI schema deleted. The FAQ is kept.', 'review-schema' ),
			]
		);
	}

	/**
	 * Delete a post's saved AI schema: the AI schema meta, its featured-image
	 * marker, the articleBody sync state and the cache. The post's FAQ
	 * (`_rtrs_faqpage_data`) is never deleted. Shared by the editors' Delete
	 * (handle_delete) and the MCP delete-saved-schema tool; callers authorize.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function delete_ai_schema( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return;
		}

		delete_post_meta( $post_id, AIInit::META_KEY );
		delete_post_meta( $post_id, ClientSchema::SOURCE_META_KEY );
		ArticleBodySync::forget( $post_id );
		AiSchemaImage::forget( $post_id );
		delete_post_meta( $post_id, AIInit::TYPE_META_KEY );
		delete_post_meta( $post_id, AIInit::CONFIDENCE_META_KEY );
		delete_post_meta( $post_id, AIInit::CLASSIFICATION_META_KEY );
		wp_cache_delete( "rtrs_ai_schemas_{$post_id}", 'rtrs_ai' );
	}

	public function handle_preview( $request ) {
		$post_id         = $request->get_param( 'post_id' );
		$content_schemas = AIInit::normalizeSchemaData( get_post_meta( $post_id, AIInit::META_KEY, true ) );

		// Merge with global schemas so the editor shows the full graph.
		$full_graph = [];
		$validation = null;
		$evaluation = null;

		if ( ! empty( $content_schemas ) ) {
			$renderer       = new SchemaRenderer();
			$global_schemas = $renderer->build_global_schemas( $post_id, $content_schemas );
			$full_graph     = array_merge( $content_schemas, $global_schemas );
			$full_graph     = apply_filters( 'rtrs_ai_schema_before_render', $full_graph, $post_id );

			$validator  = new SchemaValidator();
			$validation = $validator->validate( $full_graph );

			$evaluation = self::real_evaluation( 'rtrs_ai_schema_evaluation', $full_graph );
		}

		return rest_ensure_response(
			[
				'schemas'    => $content_schemas,
				'full_graph' => $full_graph,
				'type'       => AIInit::get_saved_schema_type( $post_id ),
				'confidence' => (int) get_post_meta( $post_id, AIInit::CONFIDENCE_META_KEY, true ),
				'validation' => $validation,
				'evaluation' => $evaluation,
			]
		);
	}

	/**
	 * Save FAQPage mainEntity data to dedicated FAQ meta.
	 *
	 * @param int   $post_id          Post ID.
	 * @param array $faq_main_entity  mainEntity array from FAQPage schema.
	 * @return bool Whether a saved FAQ was written.
	 */
	private function save_faq_main_entity_to_meta( $post_id, $faq_main_entity ) {
		$entities = isset( $faq_main_entity['@type'] )
			? [ $faq_main_entity ]
			: $faq_main_entity;

		$faq_data = [];
		foreach ( $entities as $entity ) {
			if ( ( $entity['@type'] ?? '' ) === 'Question'
				&& ! empty( $entity['name'] )
				&& ! empty( $entity['acceptedAnswer']['text'] )
			) {
				$faq_data[] = [
					'question' => sanitize_text_field( $entity['name'] ),
					'answer'   => sanitize_textarea_field( $entity['acceptedAnswer']['text'] ),
				];
			}
		}

		if ( ! empty( $faq_data ) ) {
			update_post_meta( $post_id, '_rtrs_faqpage_data', $faq_data );
			return true;
		}

		return false;
	}

	/**
	 * Build a FAQPage schema node from existing _rtrs_faqpage_data meta.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null FAQPage schema or null if no valid data.
	 */
	public static function build_faqpage_from_meta( $post_id ) {
		$faq_data = get_post_meta( $post_id, '_rtrs_faqpage_data', true );

		if ( empty( $faq_data ) || ! is_array( $faq_data ) ) {
			return null;
		}

		$questions = [];
		foreach ( $faq_data as $item ) {
			if ( empty( $item['question'] ) || empty( $item['answer'] ) ) {
				continue;
			}

			$questions[] = [
				'@type'          => 'Question',
				'name'           => $item['question'],
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => $item['answer'],
				],
			];
		}

		if ( empty( $questions ) ) {
			return null;
		}

		$permalink = trailingslashit( get_permalink( $post_id ) );

		return [
			'@type'      => 'FAQPage',
			'@id'        => $permalink . '#faqpage',
			'mainEntity' => $questions,
		];
	}

}
