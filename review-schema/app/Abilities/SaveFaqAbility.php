<?php
/**
 * Ability: schemaengine/save-faq.
 *
 * Adds or replaces a post's FAQ where it is shown (task 4b.3, Developer
 * 2026-11-12): our FAQ block in block content, an Elementor accordion with
 * our FAQ toggle, or the saved FAQ only (classic posts; shown after the
 * content automatically). Preview first: the dry run (the default) returns
 * the complete final FAQ, what happens and where, the questions before, the
 * diff, the FAQPage that will print and a state_token. The save needs
 * dry_run false, confirm true and the same state_token. The saved FAQ
 * (_rtrs_faqpage_data) always follows, so the page and the FAQPage schema
 * match; each save is logged (last 10 per post) and can be undone (undo:
 * <id>, same preview → confirm flow). Work happens in FaqPlacement.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Modules\Schema\Helpers\FaqPlacement;
use Rtrs\Modules\Schema\Helpers\FaqSectionMerge;
use Rtrs\Modules\Schema\Helpers\FaqSources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SaveFaqAbility
 */
class SaveFaqAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/save-faq';

	/**
	 * Post meta key of the saved FAQ.
	 */
	const FAQ_META = '_rtrs_faqpage_data';

	/**
	 * Ability name.
	 *
	 * @return string
	 */
	public function name() {
		return self::NAME;
	}

	/**
	 * JSON schema of a list of FAQ pairs.
	 *
	 * @return array
	 */
	public static function faq_schema() {
		return [
			'type'  => 'array',
			'items' => [
				'type'                 => 'object',
				'properties'           => [
					'question' => [
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => FaqPlacement::MAX_QUESTION,
					],
					'answer'   => [
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => FaqPlacement::MAX_ANSWER,
					],
				],
				'required'             => [ 'question', 'answer' ],
				'additionalProperties' => false,
			],
		];
	}

	/**
	 * Registration arguments.
	 *
	 * @return array
	 */
	protected function definition() {
		$faq             = self::faq_schema();
		$faq['minItems'] = 1;
		$faq['maxItems'] = GenerateSchemaAbility::MAX_FAQ;

		return [
			'label'         => __( 'Save FAQ', 'review-schema' ),
			'description'   => __( 'Adds or replaces the post\'s FAQ where it is shown: the SchemaEngine AI FAQ block (block editor), an Elementor accordion with "Enable FAQ Schema" (Elementor pages), or the saved FAQ only (classic posts: shown after the content automatically). Preview first: call with dry_run true (the default) — it returns final_faq (every question and answer exactly as it will appear), action, where, before, diff, the FAQPage that will print and a state_token. Show the user the complete final FAQ and where it goes, then save with dry_run false, confirm true and the same state_token. A new FAQ goes at the end, or right after a heading named exactly in after_heading. Yoast / Rank Math FAQ blocks are never edited: replace_third_party true (only after the user approves) puts our FAQ block in their place; without it only the saved FAQ is updated. Answers: plain text and simple http(s) links only. On a post with a FAQ section written as headings (faq_location content_section), only the post\'s one SchemaEngine AI FAQ block (the page\'s FAQ) can be updated (add, edit, reorder or remove questions), and not with a question already in that section (rtrs_faq_heading_duplicate names each one: move it into the FAQ block in the editor); any other write there (no FAQ block, location meta, replace_third_party, more than one FAQ block, Elementor) is refused (rtrs_faq_heading_section; undo is not refused): "Convert this section to the SchemaEngine FAQ block in the editor." On block-editor posts, from_section merge moves that section into the FAQ block in one step (preview, confirm, undo). A FAQ written into the FAQ block or accordion is also kept as a copy in the saved FAQ (marked as a mirror: never shown on its own, never a FAQPage source); a meta_only save makes the saved FAQ the post\'s own. For a user who cannot save unfiltered HTML, a change that would also alter other content on the post is refused (rtrs_faq_other_content; edit in the editor instead). Every save is logged; undo with undo: <id> (same preview → confirm flow). Always pass post_title and post_url (the post\'s current title and URL, from find-post); a mismatch refuses the change.', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'             => $this->post_id_schema(),
					'post_title'          => PostTitleCheck::schema(),
					'post_url'            => PostTitleCheck::url_schema(),
					'faq'                 => $faq,
					'dry_run'             => [
						'type'        => 'boolean',
						'default'     => true,
						'description' => __( 'true (default): preview only, nothing changes. false: save (needs confirm and state_token).', 'review-schema' ),
					],
					'confirm'             => [
						'type'        => 'boolean',
						'description' => __( 'true after the user approved the complete final FAQ and where it goes (needed to save).', 'review-schema' ),
					],
					'state_token'         => [
						'type'        => 'string',
						'maxLength'   => 128,
						'description' => __( 'The state_token of the preview the user approved (needed to save).', 'review-schema' ),
					],
					'location'            => [
						'type'        => 'string',
						'enum'        => [ 'our_block', 'elementor', 'meta' ],
						'description' => __( 'Where the FAQ goes. Default: the FAQ already shown on the post; else elementor on Elementor pages, our_block on block-editor posts, meta otherwise.', 'review-schema' ),
					],
					'after_heading'       => [
						'type'        => 'string',
						'maxLength'   => FaqPlacement::MAX_HEADING,
						'description' => __( 'Add a new FAQ right after the heading with exactly this text (it must exist exactly once). Default: the end of the content.', 'review-schema' ),
					],
					'replace_third_party' => [
						'type'        => 'boolean',
						'description' => __( 'Replace a Yoast / Rank Math FAQ block with the SchemaEngine AI FAQ block in the same place (only when the user approved it).', 'review-schema' ),
					],
					'undo'                => [
						'type'        => 'string',
						'maxLength'   => 40,
						'description' => __( 'Undo the FAQ change with this id (change_log); faq is not needed.', 'review-schema' ),
					],
					'from_section'        => [
						'type'        => 'string',
						'enum'        => [ 'merge' ],
						'description' => __( 'merge: move the FAQ written as headings (faq_location content_section) into the SchemaEngine AI FAQ block (block editor only; no faq, location, after_heading or replace_third_party). With a FAQ block its questions come first, then the section\'s in page order (a question in both is kept once, the block\'s version); without one the section becomes a FAQ block where its first question was. The question headings and answers are removed, the title heading stays. The preview lists merged and moved questions. Refused (rtrs_faq_merge_refused, use the editor): answers with anything but paragraphs of plain text and simple links, a FAQ grouped by topic, a section inside a group or column or without a clear end, a question twice in the section, classic or Elementor posts, posts over 256 KB. Undo restores the post content exactly.', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'        => [ 'type' => 'integer' ],
					'post_title'     => [ 'type' => 'string' ],
					'post_url'       => [ 'type' => 'string' ],
					'dry_run'        => [ 'type' => 'boolean' ],
					'saved'          => [ 'type' => 'boolean' ],
					'final_faq'      => self::faq_schema(),
					'action'         => [ 'type' => 'string' ],
					'location'       => [ 'type' => 'string' ],
					'where'          => [ 'type' => 'string' ],
					'before'         => self::faq_schema(),
					'diff'           => [ 'type' => 'object' ],
					'faqpage'        => [ 'type' => [ 'string', 'array', 'null' ] ],
					'state_token'    => [ 'type' => 'string' ],
					'must_show_user' => [ 'type' => 'string' ],
					'warning'        => [ 'type' => 'string' ],
					'log_id'         => [ 'type' => 'string' ],
					'faq_location'   => [ 'type' => 'array' ],
					'change_log'     => [ 'type' => 'array' ],
					'faq'            => self::faq_schema(),
				],
				'required'   => [ 'post_id', 'saved', 'dry_run' ],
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
	 * The manual route for a FAQ written as headings (F1 D3).
	 *
	 * @return string
	 */
	public static function heading_section_message() {
		return __( 'Convert this section to the SchemaEngine FAQ block in the editor.', 'review-schema' );
	}

	/**
	 * The one SchemaEngine AI FAQ block save-faq may update on a post that
	 * also has a FAQ section written as headings (F1e D3b): exactly one
	 * our_block row, the page's FAQ (winner), no Yoast / Rank Math FAQ block,
	 * and at least one content_section row. Null otherwise.
	 *
	 * @param array[] $rows FaqSources::locate() rows.
	 * @return array|null The our_block row.
	 */
	public static function heading_faq_block( array $rows ) {
		$by = [];
		foreach ( $rows as $row ) {
			$by[ $row['source'] ][] = $row;
		}
		if ( empty( $by[ FaqSources::CONTENT_SECTION ] ) || ! empty( $by['third_party'] ) || 1 !== count( $by['our_block'] ?? [] ) || empty( $by['our_block'][0]['winner'] ) ) {
			return null;
		}

		return $by['our_block'][0];
	}

	/**
	 * A question as compared with the questions of a FAQ written as headings
	 * (F1e D3b): entities decoded, compatibility forms folded (NFKC, when intl
	 * is available), curly quotes made straight, invisible format characters,
	 * variation selectors and punctuation (the final "?" too) dropped,
	 * whitespace collapsed, lower case. Other combining marks are kept (vowel
	 * signs of other scripts); look-alike letters of other alphabets are not
	 * folded.
	 *
	 * @param string $question Question.
	 * @return string
	 */
	public static function question_key( $question ) {
		$text = wp_check_invalid_utf8( html_entity_decode( (string) $question, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( class_exists( 'Normalizer' ) ) {
			$folded = \Normalizer::normalize( $text, \Normalizer::FORM_KC );
			$text   = is_string( $folded ) ? $folded : $text;
		}
		$text = str_replace( [ "\u{2018}", "\u{2019}", "\u{201A}", "\u{201B}", "\u{2032}", "\u{201C}", "\u{201D}", "\u{201E}", "\u{201F}", "\u{2033}" ], [ "'", "'", "'", "'", "'", '"', '"', '"', '"', '"' ], $text );
		$text = (string) preg_replace( '/[\p{Cf}\p{P}\x{034F}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]++/u', '', $text );
		$text = (string) preg_replace( '/[\s\p{Z}]++/u', ' ', $text );

		return trim( mb_strtolower( $text, 'UTF-8' ) );
	}

	/**
	 * The F1 D3 / F1e D3b check of a new FAQ write (not an undo) on a post
	 * with a FAQ section written as headings: only an update of the post's one
	 * SchemaEngine AI FAQ block is allowed, and never with a question that is
	 * already in that section.
	 *
	 * @param \WP_Post $post  Post.
	 * @param array    $input Ability input.
	 * @return \WP_Error|string|null Refusal; the ref of the FAQ block that may be updated; null (no FAQ section written as headings).
	 */
	public static function heading_check( \WP_Post $post, array $input ) {
		$rows     = FaqSources::locate( $post );
		$sections = array_filter( $rows, static fn( $row ) => FaqSources::CONTENT_SECTION === $row['source'] );
		if ( ! $sections ) {
			return null;
		}
		$block    = self::heading_faq_block( $rows );
		$location = isset( $input['location'] ) && is_string( $input['location'] ) ? $input['location'] : '';
		// Anything that would add a second FAQ keeps the D3 refusal.
		if ( null === $block || FaqPlacement::is_elementor( $post->ID ) || ! in_array( $location, [ '', 'our_block' ], true ) || ! empty( $input['replace_third_party'] ) ) {
			return new \WP_Error( 'rtrs_faq_heading_section', self::heading_section_message(), [ 'status' => 409 ] );
		}
		$pairs = FaqPlacement::pairs( $input['faq'] ?? null );
		if ( is_wp_error( $pairs ) ) {
			return (string) $block['ref']; // The normal path reports the invalid FAQ.
		}
		$taken = [];
		foreach ( $sections as $section ) {
			foreach ( $section['questions'] as $pair ) {
				$taken[ self::question_key( $pair['question'] ) ] = true;
			}
		}
		$dupes = [];
		foreach ( $pairs as $pair ) {
			$key = self::question_key( $pair['question'] );
			if ( '' !== $key && isset( $taken[ $key ] ) ) {
				$dupes[] = '"' . $pair['question'] . '"';
			}
		}
		if ( $dupes ) {
			return new \WP_Error(
				'rtrs_faq_heading_duplicate',
				/* translators: %s: the questions, quoted and separated by commas. */
				sprintf( __( '%s: This question is already on the page in the FAQ section written as headings. Move it into the FAQ block in the editor.', 'review-schema' ), implode( ', ', array_unique( $dupes ) ) ),
				[ 'status' => 409 ]
			);
		}

		return (string) $block['ref'];
	}

	/**
	 * Whether the post has a FAQ section written as headings (FaqSources::locate()).
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function has_heading_section( \WP_Post $post ) {
		foreach ( FaqSources::locate( $post ) as $row ) {
			if ( FaqSources::CONTENT_SECTION === $row['source'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Preview or save.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		$post = $this->resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'rtrs_forbidden', __( 'Sorry, you are not allowed to edit this post.', 'review-schema' ), [ 'status' => 403 ] );
		}
		// The approval card's post_title must name this post.
		$title_error = PostTitleCheck::verify( $input, $post->ID, true );
		if ( is_wp_error( $title_error ) ) {
			return $title_error;
		}
		$guard = FaqPlacement::guard( $post );
		if ( $guard ) {
			return $guard;
		}
		// F1 D3: a FAQ section written as headings is a FAQ on the page; save-faq never adds a second one (nothing written, nothing logged).
		// F1e D3b: the post's one SchemaEngine AI FAQ block (the page's FAQ) may still be updated, without the section's questions.
		// Undo is not a new FAQ: it restores the logged earlier state, and the render rules decide what shows.
		$is_undo  = isset( $input['undo'] ) && is_string( $input['undo'] ) && '' !== $input['undo'];
		$is_merge = isset( $input['from_section'] ) && 'merge' === $input['from_section'];
		// F1d: from_section merge builds the whole final FAQ itself; nothing else may come with it.
		if ( $is_merge && ( $is_undo || isset( $input['faq'] ) || ! empty( $input['location'] ) || ! empty( $input['after_heading'] ) || ! empty( $input['replace_third_party'] ) ) ) {
			return new \WP_Error( 'rtrs_invalid_faq', __( 'from_section merge takes no faq, location, after_heading, replace_third_party or undo.', 'review-schema' ), [ 'status' => 400 ] );
		}
		$block_ref = $is_undo || $is_merge ? null : self::heading_check( $post, $input );
		if ( is_wp_error( $block_ref ) ) {
			return $block_ref;
		}
		$dry_run = ! ( isset( $input['dry_run'] ) && false === $input['dry_run'] );
		if ( ! $dry_run ) {
			if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
				return new \WP_Error( 'rtrs_confirmation_required', __( 'Nothing was saved: pass confirm = true after the user approved the complete final FAQ and where it goes.', 'review-schema' ), [ 'status' => 400 ] );
			}
		}
		$given = isset( $input['state_token'] ) && is_string( $input['state_token'] ) ? $input['state_token'] : '';

		$result = $this->isolated(
			function () use ( $post, $input, $dry_run, $given, $block_ref, $is_merge ) {
				if ( isset( $input['undo'] ) && is_string( $input['undo'] ) && '' !== $input['undo'] ) {
					$plan = FaqPlacement::undo_plan( $post, sanitize_key( $input['undo'] ) );
				} elseif ( $is_merge ) {
					$plan = FaqSectionMerge::plan( $post );
				} else {
					$pairs = FaqPlacement::pairs( $input['faq'] ?? null );
					$plan  = is_wp_error( $pairs ) ? $pairs : FaqPlacement::plan(
						$post,
						$pairs,
						[
							'location'            => isset( $input['location'] ) && is_string( $input['location'] ) ? $input['location'] : '',
							'after_heading'       => isset( $input['after_heading'] ) && is_string( $input['after_heading'] ) ? mb_substr( $input['after_heading'], 0, FaqPlacement::MAX_HEADING ) : '',
							'replace_third_party' => ! empty( $input['replace_third_party'] ) && true === $input['replace_third_party'],
						]
					);
				}
				if ( is_wp_error( $plan ) ) {
					return $plan;
				}
				// F1e D3b: on a post with a FAQ written as headings, only a replace of that one FAQ block.
				if ( null !== $block_ref && ( 'replace' !== $plan['action'] || 'our_block' !== $plan['location'] || ( $plan['target']['ref'] ?? null ) !== $block_ref ) ) {
					return new \WP_Error( 'rtrs_faq_heading_section', self::heading_section_message(), [ 'status' => 409 ] );
				}
				// Without unfiltered_html the save filters the whole post: refuse when anything besides the FAQ would change.
				$other = FaqPlacement::other_content( $post, $plan );
				if ( is_wp_error( $other ) ) {
					return $other;
				}
				$base = [
					'post_id'    => (int) $post->ID,
					'post_title' => PostTitleCheck::current( $post->ID ),
					'post_url'   => PostTitleCheck::current_url( $post->ID ),
					'dry_run'    => $dry_run,
				];
				if ( $dry_run ) {
					return $base + [ 'saved' => false ] + FaqPlacement::preview( $post, $plan ) + [ 'change_log' => FaqPlacement::public_log( $post->ID ) ];
				}
				// The token approves this exact change on this post state.
				if ( '' === $given || ! hash_equals( FaqPlacement::state_token( $post, $plan ), $given ) ) {
					return new \WP_Error( 'rtrs_state_changed', __( 'The post changed since the preview; run the preview again.', 'review-schema' ), [ 'status' => 409 ] );
				}
				$saved = FaqPlacement::apply( $post, $plan );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
				$fresh = get_post( $post->ID );

				return $base + [
					'saved'        => true,
					'log_id'       => $saved['log_id'],
					'action'       => $saved['action'],
					'location'     => $saved['location'],
					'final_faq'    => FaqPlacement::questions( $plan['final'] ),
					'faq_location' => FaqPlacement::locations( $fresh ),
					'faqpage'      => '' !== FaqSources::third_party( $fresh->ID ) ? FaqSources::third_party( $fresh->ID ) : FaqPlacement::printed_questions( $fresh ),
					'faq'          => FaqPlacement::questions( FaqSources::meta_pairs( $fresh->ID ) ),
					'change_log'   => FaqPlacement::public_log( $fresh->ID ),
				] + ( isset( $saved['warning'] ) ? [ 'warning' => $saved['warning'] ] : [] );
			}
		);

		return is_wp_error( $result ) ? $this->public_error( $result ) : $result;
	}
}
