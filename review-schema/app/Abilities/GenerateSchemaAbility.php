<?php
/**
 * Ability: schemaengine/generate-schema.
 *
 * MCP never uses the site's AI provider: the MCP client (Claude or another
 * MCP app) chooses the type and writes the JSON-LD. This tool gives it
 * everything it needs — post basics, safe author, featured image, a clean
 * plain-text copy of the content, what prints now, type hints from the
 * plugin's own data and the rules (ClientSchema::context()). The client saves
 * the result with schemaengine/save-client-schema.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Helpers\ElementorRoute;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\AI\AiSchemaOutput;
use Rtrs\AI\ClientSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GenerateSchemaAbility
 */
class GenerateSchemaAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/generate-schema';

	/**
	 * Most schema types per request.
	 */
	const MAX_TYPES = 5;

	/**
	 * Most FAQ questions per request.
	 */
	const MAX_FAQ = 20;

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
			'label'         => __( 'Generate schema', 'review-schema' ),
			'description'   => $this->post_identity_note() . ' ' . __( 'Use this to write schema (JSON-LD) for one post. Returns the post basics, its safe author, featured image, a clean plain-text copy of the content (capped; truncated says so), the schema the page prints now (printed_source, printed_schema, quality), type_hints (likely schema types from the site\'s settings and data, each with a reason; they never force a type) and the rules: allowed @types, field guidance per type and the protected fields the plugin sets itself. You (the AI app) choose the schema type from the content and the type_hints, write the JSON-LD, show it to the user, then save it with schemaengine-save-client-schema. Read-only. protected = true means the post has a password: no schema prints for it by default (protected_notice says what prints); you can still write and save schema, which is kept and prints once the password is removed.', 'review-schema' ) . ' ' . __( 'Article, BlogPosting, NewsArticle and TechArticle always get the post\'s privacy-safe author: you may leave author out, the plugin adds it (no author when the author has no safe public name — never a login or an email address).', 'review-schema' ) . ' ' . AiSchemaOutput::render_notice_instruction(),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'      => $this->post_id_schema(),
					'post_title'   => PostTitleCheck::read_schema(),
					'post_url'     => PostTitleCheck::read_url_schema(),
					'schema_types' => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string' ],
						'maxItems'    => self::MAX_TYPES,
						'uniqueItems' => true,
						'description' => __( 'Types to get field guidance for (default: the type_hints, else Article).', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'        => [ 'type' => 'integer' ],
					'post'           => [ 'type' => 'object' ],
					'author'         => [ 'type' => [ 'object', 'null' ] ],
					'featured_image' => [ 'type' => [ 'object', 'null' ] ],
					'content'        => [ 'type' => 'object' ],
					'printed_source' => [ 'type' => 'string' ],
					'printed_schema' => [ 'type' => 'array' ],
					'type_hints'     => [
						'type'        => 'array',
						'description' => 'Likely schema types: { type, reason[, note] }. note: the type needs SchemaEngine AI Pro.',
					],
					'rules'          => [ 'type' => 'object' ],
					'how_to'         => [ 'type' => 'string' ],
					'faq'                      => [
						'type'        => 'object',
						'description' => 'Where the page\'s FAQPage comes from (source: block | elementor_widget | divi | saved_faq | schema_tab | third_party, or null when none prints) and, for an on-page FAQ, a note that its own FAQ schema switch prints it and "Render AI-generated Schema" does not affect it.',
					],
					'untrusted_content_notice' => [ 'type' => 'string' ],
				] + AiSchemaOutput::render_state_schema() + ElementorRoute::notice_schema(),
				'required'   => [ 'post_id', 'post', 'content', 'type_hints', 'rules', 'how_to', 'render_ai' ],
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
	 * Build the context.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		$post = $this->resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// D13: the approval card names the post (required, checked like the write tools).
		$identity = $this->verify_post_identity( $input, $post->ID );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$types = isset( $input['schema_types'] ) && is_array( $input['schema_types'] ) ? array_values( array_filter( $input['schema_types'], 'is_string' ) ) : [];

		$result = $this->isolated(
			static function () use ( $post, $types ) {
				// D9: generating stays allowed while "Render AI-generated Schema" is off; say it won't display.
				return array_merge( [ 'post_id' => (int) $post->ID ], ClientSchema::context( $post, $types ), AiSchemaOutput::render_state( false ), [ 'faq' => FaqSources::printed_info( $post ), 'untrusted_content_notice' => ReportFormatter::untrusted_notice() ] );
			}
		);

		// D21.1: an Elementor page says so up front.
		return is_wp_error( $result ) ? $this->public_error( $result ) : ElementorRoute::with_notice( $result, (int) $post->ID );
	}
}
