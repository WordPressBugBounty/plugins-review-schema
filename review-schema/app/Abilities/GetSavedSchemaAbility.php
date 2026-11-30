<?php
/**
 * Ability: schemaengine/get-saved-schema.
 *
 * Read-only view of a post's schema: the saved AI schema as the page uses it
 * (after the render-time filters on rtrs_ai_schema_before_render: live
 * featured image, author guard, live dates / URL), which schema is live,
 * the post's FAQ, the manual Override state and a state token for
 * schemaengine/delete-saved-schema. With `rendered` it also returns the
 * complete JSON-LD the page prints, built by the front-end output callbacks.
 * Works with AI off; Elementor pages are allowed.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\AI\AIInit;
use Rtrs\AI\AiSchemaOutput;
use Rtrs\AI\SchemaRenderer;
use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;
use Rtrs\Modules\Schema\Helpers\PrintedSchema;
use Rtrs\Modules\Schema\Helpers\SchemaEvaluation;
use Rtrs\Modules\Schema\Helpers\SchemaKeyOrder;
use Rtrs\Modules\Schema\Hooks\ElementorFaq;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GetSavedSchemaAbility
 */
class GetSavedSchemaAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/get-saved-schema';

	/**
	 * Largest `jsonld` returned (bytes of JSON). Larger graphs are cut node by
	 * node from the end and flagged `jsonld_truncated`.
	 */
	const MAX_JSONLD_BYTES = 262144;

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
			'label'         => __( 'Get Saved Schema', 'review-schema' ),
			'description'   => $this->post_identity_note() . ' ' . __( 'Shows a post\'s structured data: which schema the page prints now (live: ai, manual, automatic or none), the saved AI schema as the page uses it (after the live featured image, author and date/URL fixes; site-level nodes left out), the post\'s FAQ, the manual Override state, and a state_token for schemaengine-delete-saved-schema. It always returns printed_source (ai, manual, automatic or none) and printed_schema, the post\'s own nodes exactly as the page prints them (site-wide nodes left out), editable (AI schema only) and quality, the same schema validation, score and suggestions as get-schema-report and the editor panels. Pass rendered = true to also get the complete JSON-LD exactly as the page prints it. While the post has saved AI schema and "Render AI-generated Schema" is on, it is the schema the page prints, also with manual Override on; turning that setting off stops it printing and keeps it (printed_source ai_render_off when nothing else prints), deleting it removes it. Override and the manual schema are never changed and are used again once the AI schema is not printed. Password-protected posts whose password keeps the content schema off show printed_source protected. Read-only.', 'review-schema' ) . ' ' . AiSchemaOutput::render_notice_instruction(),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'    => $this->post_id_schema(),
					'post_title' => PostTitleCheck::read_schema(),
					'post_url'   => PostTitleCheck::read_url_schema(),
					'rendered'   => [
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Also return the complete JSON-LD the page prints (all nodes).', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'            => [ 'type' => 'integer' ],
					'post_title'         => [ 'type' => 'string' ],
					'post_url'           => [ 'type' => 'string' ],
					'live'               => [
						'type' => 'string',
						'enum' => [ 'ai', 'manual', 'automatic', 'none' ],
					],
					'ai_schema'          => [ 'type' => [ 'object', 'null' ] ],
					'faq'                => [ 'type' => 'object' ],
					'manual'             => [ 'type' => 'object' ],
					'state_token'        => [ 'type' => 'string' ],
					'elementor'          => [ 'type' => 'boolean' ],
					'jsonld'             => [ 'type' => 'array' ],
					'jsonld_truncated'   => [ 'type' => 'boolean' ],
					'printed_source'     => [
						'type'        => 'string',
						'enum'        => PrintedSchema::SOURCES,
						'description' => 'Which schema the page prints: saved AI schema, manual schema, the post type\'s automatic schema, none (no content schema), ai_render_off (saved AI schema kept but "Render AI-generated Schema" is off) or protected (the post\'s password keeps its content schema off).',
					],
					'printed_schema'     => [
						'type'        => 'array',
						'description' => 'The post\'s own JSON-LD nodes exactly as the page prints them (site-wide WebSite and site entity left out), after every render-time step and the password-protected mode. Capped like jsonld.',
					],
					'printed_reason'     => [ 'type' => [ 'string', 'null' ] ],
					'printed_truncated'  => [ 'type' => 'boolean' ],
					'editable'           => [
						'type'        => 'boolean',
						'description' => 'True only for AI schema (schemaengine-update-saved-schema / delete-saved-schema).',
					],
					'editable_hint'      => [ 'type' => [ 'string', 'null' ] ],
					'render_ai'          => AiSchemaOutput::render_state_schema()['render_ai'],
					'untrusted_content_notice' => [ 'type' => 'string' ],
					'render_notice'      => AiSchemaOutput::render_state_schema()['render_notice'],
					'quality'            => [
						'anyOf'       => [ ReportFormatter::schema_section_schema(), [ 'type' => 'null' ] ],
						'description' => 'The shared evaluation of the printed schema: the same validation, score, grade and suggestions as get-schema-report and the editor panels; null while the Schema module is off.',
					],
				],
				'required'   => [ 'post_id', 'live', 'ai_schema', 'faq', 'manual', 'state_token', 'printed_source', 'printed_schema', 'editable', 'render_ai' ],
			],
			'annotations'   => [
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
			'mcp_public'    => true,
		];
	}

	/**
	 * Build the view.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		$post = $this->resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// D13: required, like the write tools (was optional on this read tool).
		$title_error = $this->verify_post_identity( $input, $post->ID );
		if ( is_wp_error( $title_error ) ) {
			return $title_error;
		}

		$rendered = ! empty( $input['rendered'] );
		$result   = $this->isolated(
			function () use ( $post, $rendered ) {
				$out = [
					'post_id'            => (int) $post->ID,
					'post_title'         => PostTitleCheck::current( $post->ID ),
					'post_url'           => PostTitleCheck::current_url( $post->ID ),
					'live'               => self::live( $post->ID ),
					'ai_schema'          => SchemaKeyOrder::apply( self::ai_schema( $post->ID ) ), // D15.
					'faq'                => self::faq( $post ),
					'manual'             => [
						'override' => AiSchemaOutput::override_on( $post->ID ),
						'has_data' => AiSchemaOutput::manual_has_data( $post->ID ),
					],
					'state_token'        => self::state_token( $post->ID ),
					'elementor'          => class_exists( ElementorFaq::class ) && ElementorFaq::is_elementor_post( $post->ID ),
				];
				$out = array_merge( $out, self::printed( $post ), AiSchemaOutput::render_state( AiSchemaOutput::has_ai_schema( $post->ID ) ), [ 'untrusted_content_notice' => ReportFormatter::untrusted_notice() ] );
				if ( $rendered ) {
					$out = array_merge( $out, self::rendered_jsonld( $post ) );
				}

				return $out;
			}
		);

		return is_wp_error( $result ) ? $this->public_error( $result ) : $result;
	}

	/**
	 * What the page prints now: ai | manual (Override) | automatic (post type
	 * automatic schema) | none. Saved AI schema takes priority over Override
	 * and prints whatever the AI provider setting, while "Render AI-generated
	 * Schema" is on (AiSchemaOutput::state()).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function live( $post_id ) {
		$state = AiSchemaOutput::state( $post_id );
		if ( AiSchemaOutput::STATE_MANUAL === $state && ! AiSchemaOutput::override_on( $post_id ) ) {
			return 'automatic';
		}

		return $state;
	}

	/**
	 * Token of the current saved state (AI schema meta and FAQ count). Any
	 * change to the AI schema, its type / confidence or the FAQ size changes it.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function state_token( $post_id ) {
		$faq = get_post_meta( (int) $post_id, FaqPageMeta::META_KEY, true );

		return substr(
			hash(
				'sha256',
				(string) wp_json_encode(
					[
						(int) $post_id,
						get_post_meta( (int) $post_id, AIInit::META_KEY, true ),
						get_post_meta( (int) $post_id, AIInit::TYPE_META_KEY, true ),
						get_post_meta( (int) $post_id, AIInit::CONFIDENCE_META_KEY, true ),
						is_array( $faq ) ? count( $faq ) : 0,
					]
				)
			),
			0,
			32
		);
	}

	/**
	 * The saved AI schema after the render-time filters, without the site-level
	 * nodes the renderer adds; null without saved AI schema.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	private static function ai_schema( $post_id ) {
		$content = AIInit::normalizeSchemaData( get_post_meta( $post_id, AIInit::META_KEY, true ) );
		if ( empty( $content ) || ! is_array( $content ) ) {
			return null;
		}

		$globals    = ( new SchemaRenderer() )->build_global_schemas( $post_id, $content );
		$global_ids = [];
		foreach ( $globals as $node ) {
			if ( is_array( $node ) && isset( $node['@id'] ) && is_string( $node['@id'] ) ) {
				$global_ids[ $node['@id'] ] = true;
			}
		}
		$graph   = apply_filters( 'rtrs_ai_schema_before_render', array_merge( $content, $globals ), $post_id );
		// The same last author step the renderer applies before printing.
		$graph   = \Rtrs\Modules\Schema\Helpers\SchemaFns::sanitize_author_nodes( $graph );
		$schemas = [];
		foreach ( is_array( $graph ) ? $graph : [] as $node ) {
			if ( is_array( $node ) && ! ( isset( $node['@id'] ) && is_string( $node['@id'] ) && isset( $global_ids[ $node['@id'] ] ) ) ) {
				$schemas[] = $node;
			}
		}

		$types = [];
		foreach ( $content as $node ) {
			foreach ( is_array( $node ) && isset( $node['@type'] ) ? (array) $node['@type'] : [] as $type ) {
				if ( is_string( $type ) && ! in_array( $type, $types, true ) ) {
					$types[] = $type;
				}
			}
		}
		$confidence = get_post_meta( $post_id, AIInit::CONFIDENCE_META_KEY, true );

		return [
			'types'      => $types,
			'type'       => AIInit::get_saved_schema_type( $post_id ),
			'confidence' => is_numeric( $confidence ) ? (int) $confidence : null,
			'schemas'    => $schemas,
		];
	}

	/**
	 * The post's FAQ, read from FaqSources::locate() (F1): count (questions of
	 * the page's one visible FAQ — the FAQ block, an Elementor / Divi
	 * accordion, a FAQ section written as headings or the shown saved FAQ;
	 * never a mirror), visible_source (its locate() source, or null), where
	 * the printed FAQPage comes from (source, note), whether the saved FAQ is
	 * shown on the page (saved_faq_auto_displayed; shown_on_page is its
	 * deprecated alias), whether the saved FAQ is a mirror of the FAQ block or
	 * accordion, and notice: why no FAQPage prints and how to show the FAQ
	 * (null when a FAQPage prints or the post has no FAQ).
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	private static function faq( \WP_Post $post ) {
		$rows   = FaqSources::locate( $post );
		$winner = FaqSources::winner_row( $rows );
		$saved  = current( array_filter( $rows, static fn( $row ) => 'saved_faq' === $row['source'] ) );
		$shown  = is_array( $saved ) && ! empty( $saved['visible'] );
		$info   = FaqSources::printed_info( $post );

		return [
			'count'                    => $winner ? count( $winner['questions'] ) : 0,
			'visible_source'           => $winner ? $winner['source'] : null,
			'source'                   => $info['source'],
			'note'                     => $info['note'],
			// The saved FAQ is displayed on the page (shortcode, product FAQ tab, automatic display).
			'saved_faq_auto_displayed' => $shown,
			// Deprecated alias of saved_faq_auto_displayed (19.3; removed after one release).
			'shown_on_page'            => $shown,
			'mirror'                   => is_array( $saved ) && ! empty( $saved['mirror'] ),
			'notice'                   => FaqSources::notice( $post, $rows ),
		];
	}

	/**
	 * The JSON-LD the page prints (PrintedSchema::blocks()), capped at
	 * MAX_JSONLD_BYTES.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{jsonld: array, jsonld_truncated: bool}
	 */
	private static function rendered_jsonld( \WP_Post $post ) {
		return self::cap( PrintedSchema::blocks( $post ) );
	}

	/**
	 * What the page prints for the post (its own nodes, site-wide nodes left
	 * out), which schema it comes from, and the shared evaluation of it.
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	private static function printed( \WP_Post $post ) {
		$printed = SchemaEvaluation::for_post( $post->ID );
		$source  = $printed['source'];
		$nodes   = PrintedSchema::post_nodes( $printed['graph'] );
		$capped  = self::cap( [ [ '@graph' => $nodes ] ] );
		$nodes   = isset( $capped['jsonld'][0]['@graph'] ) ? $capped['jsonld'][0]['@graph'] : [];

		$reason = PrintedSchema::reason( $source, $post->ID, [] === $nodes );

		return [
			'printed_source'    => $source,
			'printed_schema'    => $nodes,
			'printed_reason'    => $reason,
			'printed_truncated' => $capped['jsonld_truncated'],
			'editable'          => PrintedSchema::SOURCE_AI === $source,
			'editable_hint'     => in_array( $source, [ PrintedSchema::SOURCE_MANUAL, PrintedSchema::SOURCE_AUTOMATIC ], true )
				? __( 'Automatic schema comes from your settings. Generate AI schema to customise it.', 'review-schema' )
				: null,
			'quality'           => Functions::schema_enabled()
				? ReportFormatter::schema_section( $printed['validation'], $printed['evaluation'], $printed['detected_types'], SuggestionTargets::availability( (int) $post->ID ) )
				: null,
		];
	}

	/**
	 * Cut the JSON-LD to MAX_JSONLD_BYTES, removing @graph nodes from the end.
	 *
	 * @param array $blocks Decoded JSON-LD blocks.
	 * @return array{jsonld: array, jsonld_truncated: bool}
	 */
	private static function cap( array $blocks ) {
		$truncated = false;
		while ( strlen( (string) wp_json_encode( $blocks ) ) > self::MAX_JSONLD_BYTES && [] !== $blocks ) {
			$truncated = true;
			$last      = count( $blocks ) - 1;
			if ( isset( $blocks[ $last ]['@graph'] ) && is_array( $blocks[ $last ]['@graph'] ) && count( $blocks[ $last ]['@graph'] ) > 1 ) {
				array_pop( $blocks[ $last ]['@graph'] );
			} else {
				array_pop( $blocks );
			}
		}

		return [
			'jsonld'           => $blocks,
			'jsonld_truncated' => $truncated,
		];
	}
}
