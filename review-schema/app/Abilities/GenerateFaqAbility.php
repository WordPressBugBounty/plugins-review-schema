<?php
/**
 * Ability: schemaengine/generate-faq.
 *
 * MCP never uses the site's AI provider: the MCP client writes the FAQ. This
 * tool gives it the post's clean content, the FAQ already saved and the rules;
 * the client saves the approved pairs with schemaengine/save-faq.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Helpers\ElementorRoute;
use Rtrs\AI\AIInit;
use Rtrs\AI\ArticleBodySync;
use Rtrs\Modules\Schema\Helpers\FaqPlacement;
use Rtrs\Modules\Schema\Helpers\FaqSources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GenerateFaqAbility
 */
class GenerateFaqAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/generate-faq';

	/**
	 * Most characters of content returned.
	 */
	const MAX_CONTENT_CHARS = 20000;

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
			'label'         => __( 'Generate FAQ', 'review-schema' ),
			'description'   => $this->post_identity_note() . ' ' . __( 'Use this to write FAQ question/answer pairs for one post. Returns the post\'s clean plain-text content (capped; truncated says so), the FAQ visitors see now (existing_faq), faq_location (every FAQ on the post: the SchemaEngine AI FAQ block with its position and ref, an Elementor accordion with "Enable FAQ Schema" and its widget_id, a Yoast / Rank Math FAQ block, a Divi accordion, a FAQ section written as headings (content_section), the saved FAQ (mirror: a copy of the FAQ block or accordion), a Schema-tab FAQ, or none — each with its questions, whether it is visible, whether its FAQPage prints and which one is the page\'s FAQ), faq.notice (why no FAQPage prints and how to show the FAQ), how many pairs to write and the rules. You (the AI app) write the pairs from the content, show them to the user, then preview and save them with schemaengine-save-faq. Read-only.', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'    => $this->post_id_schema(),
					'post_title' => PostTitleCheck::read_schema(),
					'post_url'   => PostTitleCheck::read_url_schema(),
					'faq_count'  => [
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => GenerateSchemaAbility::MAX_FAQ,
						'description' => __( 'Number of pairs to write. Defaults to the site\'s FAQ setting.', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'      => [ 'type' => 'integer' ],
					'post'         => [ 'type' => 'object' ],
					'content'      => [ 'type' => 'object' ],
					'existing_faq' => SaveFaqAbility::faq_schema(),
					'faq_location' => [
						'type'        => 'array',
						'description' => 'Every FAQ on the post: { source: our_block | third_party | elementor | divi | content_section | saved_faq | schema_tab | none, position / ref (our_block, third_party), widget_id / widget (elementor), plugin (third_party), title (content_section: a FAQ section written as headings), row (schema_tab), questions, visible (shown on the page), shown_by (block | elementor | divi | headings | shortcode | product_tab | auto_tab | auto | content | null), faqpage (its FAQPage prints), winner (the page\'s one visible FAQ), mirror (a saved FAQ that copies the FAQ block or accordion: never shown, never a FAQPage source) }.',
					],
					'faq'          => [
						'type'        => 'object',
						'description' => 'count (questions of the visible FAQ, the same as existing_faq), visible_source (its faq_location source, or null) and notice (why no FAQPage prints and how to show the FAQ; null when one prints or the post has no FAQ).',
					],
					'faq_count'    => [ 'type' => 'integer' ],
					'rules'        => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'how_to'       => [ 'type' => 'string' ],
					'untrusted_content_notice' => [ 'type' => 'string' ],
				] + ElementorRoute::notice_schema(),
				'required'   => [ 'post_id', 'post', 'content', 'existing_faq', 'faq_count', 'rules', 'how_to' ],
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
	 * Build the FAQ context.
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
		$count = isset( $input['faq_count'] ) ? absint( $input['faq_count'] ) : (int) AIInit::getSetting( 'faq_count', 5 );
		$count = min( GenerateSchemaAbility::MAX_FAQ, max( 1, $count ) );

		$result = $this->isolated(
			static function () use ( $post, $count ) {
				$text      = ArticleBodySync::get_plain_text( $post, true );
				$truncated = mb_strlen( $text ) > self::MAX_CONTENT_CHARS;
				// F1: the FAQ visitors see (FaqSources::locate() winner), never a mirror copy.
				$rows      = FaqPlacement::locations( $post );
				$winner    = FaqSources::winner_row( $rows );
				$existing  = $winner ? $winner['questions'] : [];
				$section   = SaveFaqAbility::has_heading_section( $post );
				// F1e D3b: the FAQ block is the page's FAQ and a second FAQ is written as headings.
				$titles    = SaveFaqAbility::heading_faq_block( $rows ) ? implode( '", "', array_column( array_filter( $rows, static fn( $row ) => FaqSources::CONTENT_SECTION === $row['source'] ), 'title' ) ) : '';

				return [
					'post_id'      => (int) $post->ID,
					'post'         => [
						'title' => PostTitleCheck::current( $post->ID ), // As the write tools' identity check expects it (no "Protected: ").
						'url'   => (string) get_permalink( $post ),
					],
					'content'      => [
						'text'      => $truncated ? mb_substr( $text, 0, self::MAX_CONTENT_CHARS ) : $text,
						'truncated' => $truncated,
					],
					'existing_faq' => $existing,
					'faq_location' => $rows,
					'faq'          => [
						'count'          => count( $existing ),
						'visible_source' => $winner ? $winner['source'] : null,
						'notice'         => FaqSources::notice( $post, $rows ),
					],
					'faq_count'    => $count,
					'rules'        => [
						__( 'Write questions a reader of this post would ask, answered only with facts from the content. Never invent facts.', 'review-schema' ),
						__( 'Plain text only, except simple links written as <a href="https://…">text</a>: no other HTML, no markdown. Each answer one to three sentences.', 'review-schema' ),
						__( 'Do not repeat a question the post already has (existing_faq), unless the user asks to replace them.', 'review-schema' ),
					],
					'how_to'       => '' !== $titles
						? sprintf(
							/* translators: %s: the title(s) of the FAQ section written as headings. */
							__( 'This post\'s FAQ is the SchemaEngine FAQ block (faq_location our_block, the winner), and the post has a SECOND FAQ written as headings ("%s", faq_location content_section). schemaengine-save-faq can update the SchemaEngine FAQ block (add, edit, reorder or remove questions: call it with dry_run true, show the user the complete final_faq and where it goes, and save with dry_run false, confirm true and the same state_token), but not with questions already in that section (rtrs_faq_heading_duplicate): those have to be moved into the FAQ block in the editor.', 'review-schema' ),
							$titles
						) . ' ' . __( 'Or move the whole section into the FAQ block with schemaengine-save-faq from_section "merge" (block editor; the preview lists merged and moved questions, the user confirms, undo restores the post).', 'review-schema' )
						: ( $section
						// F1 D3: a FAQ written as headings is the page's FAQ; save-faq refuses a second one.
						? __( 'This post\'s FAQ is a section written as headings (faq_location content_section), so schemaengine-save-faq refuses to add another FAQ. Tell the user: Convert this section to the SchemaEngine FAQ block in the editor.', 'review-schema' )
							// F1d: on a block-editor post, save-faq from_section merge does that in one step.
							. ( has_blocks( (string) $post->post_content ) && ! FaqPlacement::is_elementor( $post->ID ) ? ' ' . __( 'On this block-editor post, schemaengine-save-faq from_section "merge" can do it in one step: preview first (dry_run true), the user confirms, and undo restores the post.', 'review-schema' ) : '' )
						: __( 'You (the AI app) write the FAQ pairs from the content and show them to the user. Then call schemaengine-save-faq with dry_run true, show the user the complete final_faq and where it goes, and save with dry_run false, confirm true and the same state_token.', 'review-schema' ) ),
					'untrusted_content_notice' => ReportFormatter::untrusted_notice(),
				];
			}
		);

		// D21.1: an Elementor page says so up front.
		return is_wp_error( $result ) ? $this->public_error( $result ) : ElementorRoute::with_notice( $result, (int) $post->ID );
	}
}
