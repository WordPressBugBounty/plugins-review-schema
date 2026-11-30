<?php
/**
 * Which FAQ sources a post shows on its page, and which one prints FAQPage.
 *
 * Google requires FAQ content to be visible, and a page should carry at most
 * one FAQPage (task 4b.2, Developer 2026-11-12). This helper decides, from
 * the post's own content and settings only (no HTTP request, no extra
 * render), which FAQ sources are visible and in which order they win:
 *
 *   1. an on-page FAQ: the SchemaEngine AI FAQ block, an Elementor / Divi
 *      accordion with "Enable FAQ Schema", a Yoast or Rank Math FAQ block
 *      (when that plugin's own schema is off — otherwise its FAQPage wins
 *      and SchemaEngine AI prints none);
 *   2. the saved FAQ (_rtrs_faqpage_data) when it is shown: the
 *      [rtrs_faqpage] shortcode, the WooCommerce FAQ tab or the automatic
 *      display after the content ("Show saved FAQ on the page");
 *   3. a Schema-tab FAQ row (rtrs_faq_schema) whose questions are all in
 *      the post's text.
 *
 * FAQPage inside AI / client schema never wins (FAQs are saved with
 * save-faq). FaqPageFilter keeps the winner's node and drops every other
 * FAQPage; FaqPageFrontend shows the saved FAQ automatically (on WooCommerce
 * products in its own FAQ tab, F1 D1).
 *
 * F1: locate() is the one place that says where a post's FAQ is: one row per
 * source { source, questions, visible, shown_by, faqpage, winner, mirror }.
 * allowed() (output), FaqPlacement::locations() / plan(), get-saved-schema,
 * generate-faq and the AEO FAQ signals all read it. A FAQ section written as
 * headings (content_section, D2) is another FAQ on the page; a saved FAQ
 * marked as a mirror of the FAQ block or accordion (MIRROR_KEY, D4) is never
 * shown and never a FAQPage source.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\Abilities\ReportFormatter;
use Rtrs\Helpers\Functions;
use Rtrs\Modules\Aeo\Helpers\FaqSignals;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;
use Rtrs\Modules\Schema\Hooks\DiviFaq;
use Rtrs\Modules\Schema\Hooks\ElementorFaq;
use Rtrs\Modules\Schema\Hooks\FaqPageFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqSources
 */
class FaqSources {

	/** On-page FAQ: the FAQ block (also Yoast / Rank Math blocks whose own schema is off). */
	const BLOCK = 'block';

	/** On-page FAQ: an Elementor accordion with "Enable FAQ Schema". */
	const ELEMENTOR = 'elementor';

	/** On-page FAQ: a Divi accordion with "Enable FAQ Schema". */
	const DIVI = 'divi';

	/** The saved FAQ (_rtrs_faqpage_data). */
	const META = 'meta';

	/** A Schema-tab FAQ row (marker "schema_tab:{row}"). */
	const SCHEMA_TAB = 'schema_tab';

	/** Node key that names the source of a FAQPage node (removed before printing). */
	const MARKER = 'rtrs_faq_source';

	/** General setting "Show saved FAQ on the page" ('no' = off; default on). */
	const AUTO_DISPLAY_KEY = 'faq_auto_display';

	/**
	 * Post meta: the saved FAQ is a copy of the FAQ block ('block') or the
	 * Elementor accordion ('elementor') written with it (F1 D4). A mirror is
	 * never shown and never prints FAQPage. Protected (underscore) key.
	 */
	const MIRROR_KEY = '_rtrs_faq_mirror';

	/** locate() source of a FAQ section written as headings (F1 D2). */
	const CONTENT_SECTION = 'content_section';

	/** Filter: the heading titles that open a FAQ section (F1 D2). */
	const SECTION_TITLES_FILTER = 'rtrs_faq_section_titles';

	/** Most headings read by the FAQ section detector. */
	const MAX_HEADINGS = 500;

	/**
	 * FAQ sections found per HTML (md5 of the HTML and the titles), per request.
	 *
	 * @var array<string, array[]>
	 */
	private static $sections = [];

	/**
	 * Where the page's FAQPage comes from (19.3, finding #6): source is
	 * block | elementor_widget | divi | saved_faq | schema_tab | third_party,
	 * or null when no FAQPage prints; note says, for an on-page FAQ, that its
	 * own FAQ schema switch prints it and "Render AI-generated Schema" does not
	 * affect it.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{source: string|null, note: string|null}
	 */
	public static function printed_info( \WP_Post $post ) {
		PrintedSchema::blocks( $post ); // Resolves the page's FAQPage (cached per request).
		$winner = (string) FaqPageFilter::winner( $post->ID );
		$map    = [
			self::BLOCK     => 'block',
			self::ELEMENTOR => 'elementor_widget',
			self::DIVI      => 'divi',
			self::META      => 'saved_faq',
		];
		$source = $map[ $winner ] ?? ( 0 === strpos( $winner, self::SCHEMA_TAB ) ? 'schema_tab' : null );
		if ( null === $source && '' !== self::third_party( $post->ID ) ) {
			$source = 'third_party';
		}
		$labels = [
			'block'            => __( 'FAQ block', 'review-schema' ),
			'elementor_widget' => __( 'Elementor accordion', 'review-schema' ),
			'divi'             => __( 'Divi accordion', 'review-schema' ),
		];
		$note = isset( $labels[ $source ] )
			/* translators: %s: where the FAQ is, e.g. "FAQ block". */
			? sprintf( __( 'Printed by the %s\'s own FAQ schema switch; not affected by "Render AI-generated Schema".', 'review-schema' ), $labels[ $source ] )
			: null;

		return [
			'source' => $source,
			'note'   => $note,
		];
	}

	/**
	 * Whether the saved FAQ is shown after the content automatically.
	 *
	 * @return bool
	 */
	public static function auto_display_on() {
		$settings = get_option( 'rtrs_general_settings', [] );

		return ! is_array( $settings ) || 'no' !== ( $settings[ self::AUTO_DISPLAY_KEY ] ?? '' );
	}

	/**
	 * A third-party FAQ that prints its own FAQPage, so SchemaEngine AI prints
	 * none: a Yoast / Rank Math FAQ block with that plugin's schema on, or an
	 * Elementor accordion with Elementor's own "FAQ Schema" switch on. Never
	 * switched off; '' when there is none.
	 *
	 * @param int $post_id Post ID.
	 * @return string yoast | rank_math | elementor | ''
	 */
	public static function third_party( $post_id ) {
		$blocks = self::block_types( $post_id );
		if ( isset( $blocks['yoast/faq-block'] ) && self::yoast_schema_on() ) {
			return 'yoast';
		}
		if ( isset( $blocks['rank-math/faq-block'] ) && self::rank_math_schema_on() ) {
			return 'rank_math';
		}
		if ( self::elementor_own_schema( $post_id ) ) {
			return 'elementor';
		}

		return '';
	}

	/**
	 * The FAQ sources allowed to print FAQPage, best first (FaqPageFilter keeps
	 * the first one that produced a node). Empty when nothing may print: a
	 * password-protected post (ProtectedPost rule), a third-party FAQPage, or
	 * no visible FAQ.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Sources (schema_tab rows as "schema_tab:{row}").
	 */
	public static function allowed( $post_id ) {
		$post = get_post( (int) $post_id );

		return $post instanceof \WP_Post ? self::sources( $post )['allowed'] : [];
	}

	/**
	 * Where the post's FAQ is (F1): one row per source, in this order: the
	 * FAQ blocks (ours: our_block; Yoast / Rank Math: third_party) or the
	 * Elementor accordions with "Enable FAQ Schema" (elementor), Divi
	 * accordions (divi), FAQ sections written as headings (content_section),
	 * the saved FAQ (saved_faq), Schema-tab FAQ rows (schema_tab); one row
	 * { source: none } when there is none.
	 *
	 * Every row: source, questions ([ question, answer ], plain text),
	 * visible (shown on the page), shown_by (block | elementor | divi |
	 * headings | shortcode | product_tab | auto_tab | auto | content | null),
	 * faqpage (this FAQ's FAQPage prints — SchemaEngine AI's, or the third
	 * party's own), winner (the page's one visible FAQ: the one whose
	 * FAQPage prints, else the first visible one; reports read it) and
	 * mirror (a saved FAQ that copies the FAQ block or accordion). Blocks keep
	 * position / ref (plugin for third_party), accordions widget_id /
	 * widget, sections title, Schema-tab rows row.
	 *
	 * @param \WP_Post    $post    Post.
	 * @param string|null $content Content to read instead of the saved one (live editor analysis).
	 * @return array[]
	 */
	public static function locate( \WP_Post $post, $content = null ) {
		return self::sources( $post, $content )['rows'];
	}

	/**
	 * The row of the page's one visible FAQ (locate() winner), or null.
	 *
	 * @param array[] $rows locate() rows.
	 * @return array|null
	 */
	public static function winner_row( array $rows ) {
		foreach ( $rows as $row ) {
			if ( ! empty( $row['winner'] ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Whether a FAQPage prints for the post (SchemaEngine AI's, or a third
	 * party's own FAQPage for its FAQ block or accordion).
	 *
	 * @param \WP_Post    $post    Post.
	 * @param string|null $content Content to read instead of the saved one.
	 * @return bool
	 */
	public static function faqpage_prints( \WP_Post $post, $content = null ) {
		foreach ( self::locate( $post, $content ) as $row ) {
			if ( ! empty( $row['faqpage'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every FAQ source of a post and the ones allowed to print FAQPage, read
	 * once: locate() and allowed() both come from here.
	 *
	 * @param \WP_Post    $post    Post.
	 * @param string|null $content Content to read instead of the saved one.
	 * @return array{rows: array[], allowed: string[]}
	 */
	private static function sources( \WP_Post $post, $content = null ) {
		$id        = (int) $post->ID;
		$text      = null === $content ? (string) $post->post_content : (string) $content;
		$protected = Functions::is_schema_protected( $id );
		$third     = self::third_party( $id );
		$rows      = [];

		// 1. The FAQ on the page: blocks, or the Elementor accordions of an Elementor-built post.
		$block_rows = [];
		$el_rows    = [];
		if ( FaqPlacement::is_elementor( $id ) ) {
			foreach ( FaqElementorEditor::find( FaqElementorEditor::elements( $id ) ) as $acc ) {
				$el_rows[] = [
					'source'    => 'elementor',
					'widget_id' => $acc['widget_id'],
					'widget'    => $acc['widget'],
					'questions' => FaqPlacement::questions( $acc['pairs'] ),
					'visible'   => FaqElementorEditor::available(),
					'shown_by'  => 'elementor',
					'faqpage'   => false,
				];
			}
		} else {
			$parsed = '' !== $text && has_blocks( $text ) ? parse_blocks( $text ) : []; // Parsed once for every block below.
			foreach ( FaqBlockEditor::find( $text ) as $block ) {
				$row = [
					'source'    => 'our_block' === $block['type'] ? 'our_block' : 'third_party',
					'position'  => $block['position'],
					'ref'       => $block['ref'],
					'questions' => FaqPlacement::questions( $block['pairs'] ),
					'visible'   => true,
					'shown_by'  => 'block',
					'faqpage'   => false,
					'_prints'   => self::block_prints( $parsed, $block['path'] ),
				];
				if ( '' !== $block['plugin'] ) {
					$row['plugin'] = $block['plugin'];
				}
				$block_rows[] = $row;
			}
		}
		$divi_pairs = class_exists( DiviFaq::class ) ? DiviFaq::get_faqs( $id ) : [];
		$divi_rows  = $divi_pairs ? [
			[
				'source'    => 'divi',
				'questions' => FaqPlacement::questions( $divi_pairs ),
				'visible'   => true,
				'shown_by'  => 'divi',
				'faqpage'   => false,
			],
		] : [];
		$section_rows = [];
		foreach ( self::heading_sections( $id, $content ) as $section ) {
			$section_rows[] = [
				'source'    => self::CONTENT_SECTION,
				'title'     => ReportFormatter::text( $section['title'] ),
				'questions' => FaqPlacement::questions( $section['pairs'] ),
				'visible'   => true,
				'shown_by'  => 'headings',
				'faqpage'   => false,
			];
		}

		// 2. The saved FAQ and the Schema-tab rows.
		$meta      = self::meta_pairs( $id );
		$display   = $meta ? self::meta_display( $id, $content ) : '';
		$shown_map = [
			'shortcode' => 'shortcode',
			'tab'       => 'product_tab',
			'auto_tab'  => 'auto_tab',
			'auto'      => 'auto',
		];
		$meta_rows = $meta ? [
			[
				'source'    => 'saved_faq',
				'questions' => FaqPlacement::questions( $meta ),
				'visible'   => isset( $shown_map[ $display ] ),
				'shown_by'  => $shown_map[ $display ] ?? null,
				'faqpage'   => false,
				'mirror'    => self::is_mirror( $id ),
			],
		] : [];
		$tab_rows = [];
		$visible_tabs = self::visible_tab_rows( $id );
		foreach ( self::tab_rows( $id ) as $key => $questions ) {
			$tab_rows[] = [
				'source'    => self::SCHEMA_TAB,
				'row'       => (string) $key,
				'questions' => FaqPlacement::questions( array_map( static fn( $q ) => [ 'question' => $q, 'answer' => '' ], $questions ) ),
				'visible'   => in_array( (string) $key, $visible_tabs, true ),
				'shown_by'  => in_array( (string) $key, $visible_tabs, true ) ? 'content' : null,
				'faqpage'   => false,
			];
		}

		// 3. Allowed to print FAQPage, best first (unchanged rule, 4b.2).
		$allowed = [];
		if ( $id && ! $protected && '' === $third ) {
			$types = self::block_types( $id );
			if ( isset( $types['rtrs/faq'] ) || isset( $types['yoast/faq-block'] ) || isset( $types['rank-math/faq-block'] ) ) {
				$allowed[] = self::BLOCK;
			}
			if ( class_exists( ElementorFaq::class ) && ElementorFaq::has_elementor_faq( $id ) ) {
				$allowed[] = self::ELEMENTOR;
			}
			if ( $divi_pairs ) {
				$allowed[] = self::DIVI;
			}
			if ( in_array( $display, [ 'shortcode', 'tab', 'auto_tab', 'auto' ], true ) ) {
				$allowed[] = self::META;
			}
			foreach ( $visible_tabs as $key ) {
				$allowed[] = self::SCHEMA_TAB . ':' . $key;
			}
		}

		// 4. The FAQPage that prints: the third party's own, or the first allowed source that builds one.
		$prints = [
			self::BLOCK     => static fn() => (bool) array_filter( array_column( $block_rows, '_prints' ) ),
			self::ELEMENTOR => static fn() => [] !== ElementorFaq::get_faq_questions( $id ),
			self::DIVI      => static fn() => [] !== $divi_pairs,
			self::META      => static fn() => [] !== $meta,
		];
		$won = '';
		foreach ( $allowed as $source ) {
			if ( 0 === strpos( $source, self::SCHEMA_TAB . ':' ) || ( isset( $prints[ $source ] ) && $prints[ $source ]() ) ) {
				$won = $source;
				break;
			}
		}
		foreach ( $block_rows as $i => $row ) {
			$block_rows[ $i ]['faqpage'] = ( isset( $row['plugin'] ) && $third === $row['plugin'] ) || ( self::BLOCK === $won && $row['_prints'] );
			unset( $block_rows[ $i ]['_prints'] );
		}
		foreach ( $el_rows as $i => $row ) {
			$el_rows[ $i ]['faqpage'] = 'elementor' === $third || self::ELEMENTOR === $won;
		}
		foreach ( $divi_rows as $i => $row ) {
			$divi_rows[ $i ]['faqpage'] = self::DIVI === $won;
		}
		foreach ( $meta_rows as $i => $row ) {
			$meta_rows[ $i ]['faqpage'] = self::META === $won;
		}
		foreach ( $tab_rows as $i => $row ) {
			$tab_rows[ $i ]['faqpage'] = self::SCHEMA_TAB . ':' . $row['row'] === $won;
		}

		// 5. The page's one visible FAQ.
		$rows = array_merge( $block_rows, $el_rows, $divi_rows, $section_rows, $meta_rows, $tab_rows );
		$pick = null;
		foreach ( $rows as $i => $row ) {
			if ( $row['faqpage'] && $row['visible'] ) {
				$pick = $i;
				break;
			}
		}
		if ( null === $pick ) {
			foreach ( $rows as $i => $row ) {
				if ( $row['visible'] ) {
					$pick = $i;
					break;
				}
			}
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ] += [ 'mirror' => false ];
			$rows[ $i ]['winner'] = $i === $pick;
		}
		if ( ! $rows ) {
			$rows[] = [
				'source'    => 'none',
				'questions' => [],
				'visible'   => false,
				'shown_by'  => null,
				'faqpage'   => false,
				'winner'    => false,
				'mirror'    => false,
			];
		}

		return [
			'rows'    => $rows,
			'allowed' => $allowed,
		];
	}

	/**
	 * Whether the FAQ block at a path builds a FAQPage node (GutenbergFaq):
	 * our block with its FAQ schema on, or a Yoast / Rank Math FAQ block, with
	 * at least one question that has an answer.
	 *
	 * @param array $blocks Parsed blocks of the content.
	 * @param int[] $path   Block path (FaqBlockEditor::find()).
	 * @return bool
	 */
	private static function block_prints( array $blocks, array $path ) {
		$node = [ 'innerBlocks' => $blocks ];
		foreach ( $path as $i ) {
			if ( ! isset( $node['innerBlocks'][ $i ] ) ) {
				return false;
			}
			$node = $node['innerBlocks'][ $i ];
		}
		if ( 'rtrs/faq' === ( $node['blockName'] ?? '' ) && false === ( $node['attrs']['enableSchema'] ?? true ) ) {
			return false;
		}
		foreach ( FaqBlockEditor::pairs( $node ) as $pair ) {
			if ( '' !== trim( wp_strip_all_tags( (string) $pair['answer'] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Why no FAQPage prints for the post, and how to show the FAQ (F1:
	 * faq.notice of get-saved-schema and generate-faq); null when a FAQPage
	 * prints or the post has no FAQ at all.
	 *
	 * @param \WP_Post $post Post.
	 * @param array[]  $rows locate() rows (read when not given).
	 * @return string|null
	 */
	public static function notice( \WP_Post $post, $rows = null ) {
		$rows = is_array( $rows ) ? $rows : self::locate( $post );
		$by   = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $row['faqpage'] ) ) {
				return null;
			}
			$by[ $row['source'] ][] = $row;
		}
		if ( Functions::is_schema_protected( $post->ID ) && ( count( $by ) > 1 || ! isset( $by['none'] ) ) ) {
			return __( 'This post is password-protected, so no FAQ schema prints for it.', 'review-schema' );
		}
		if ( isset( $by[ self::CONTENT_SECTION ] ) ) {
			return __( 'This page has a FAQ section written as headings. It counts as the page\'s FAQ, so no FAQPage schema prints for it and a saved FAQ is not shown (one FAQ per page). Convert this section to the SchemaEngine FAQ block in the editor.', 'review-schema' );
		}
		foreach ( [ 'our_block', 'third_party', 'elementor', 'divi' ] as $source ) {
			if ( isset( $by[ $source ] ) && array_filter( array_column( $by[ $source ], 'visible' ) ) ) {
				return __( 'The FAQ on the page has its FAQ schema turned off, so no FAQPage schema prints. Turn on the FAQ schema of the FAQ block or accordion in the editor.', 'review-schema' );
			}
		}
		$saved = $by['saved_faq'][0] ?? null;
		if ( ! $saved ) {
			return null;
		}
		if ( ! empty( $saved['mirror'] ) ) {
			return __( 'The saved FAQ is a copy of a FAQ block or accordion that is no longer on the page, so it is not shown and no FAQPage schema prints. Add the FAQ back in the editor, or save the FAQ in the editor\'s saved-FAQ panel to use it on its own.', 'review-schema' );
		}
		if ( 'product' === $post->post_type && class_exists( 'WooCommerce' ) ) {
			return __( 'The saved FAQ is not shown on the product page, so no FAQPage schema prints (Google requires the FAQ to be visible). Turn on "Show saved FAQ on the page" (SchemaEngine AI → Settings → General; on products it shows in its own FAQ tab) or the product\'s "Show FAQ in WooCommerce Product Tab", or put the [rtrs_faqpage] shortcode in the product description.', 'review-schema' );
		}

		return __( 'The saved FAQ is not shown on the page, so no FAQPage schema prints (Google requires the FAQ to be visible). Turn on "Show saved FAQ on the page" (SchemaEngine AI → Settings → General), add the SchemaEngine FAQ block, or put the [rtrs_faqpage] shortcode in the content.', 'review-schema' );
	}

	/**
	 * Whether the saved FAQ is a mirror of the FAQ block or accordion (F1 D4).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_mirror( $post_id ) {
		return '' !== self::mirror_kind( $post_id );
	}

	/**
	 * What the saved FAQ mirrors: block | elementor, '' when it is not a
	 * mirror (no marker, or no saved FAQ).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function mirror_kind( $post_id ) {
		$kind = get_post_meta( (int) $post_id, self::MIRROR_KEY, true );
		if ( ! in_array( $kind, [ 'block', 'elementor' ], true ) || ! self::meta_pairs( (int) $post_id ) ) {
			return '';
		}

		return $kind;
	}

	/**
	 * Mark the saved FAQ as a mirror of the FAQ block ('block') or accordion
	 * ('elementor'), or clear the marker (''). Callers authorize the write.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $kind    block | elementor | ''.
	 * @return void
	 */
	public static function set_mirror( $post_id, $kind ) {
		$post_id = (int) $post_id;
		if ( ! $post_id ) {
			return;
		}
		if ( in_array( $kind, [ 'block', 'elementor' ], true ) ) {
			update_post_meta( $post_id, self::MIRROR_KEY, $kind );
		} else {
			delete_post_meta( $post_id, self::MIRROR_KEY );
		}
	}

	/**
	 * The visible text of FAQ pairs, for telling an edit from a save of the
	 * same FAQ (the metabox sanitizes answers, so markup is not compared).
	 *
	 * @param mixed $pairs [ { question, answer } ].
	 * @return string[]
	 */
	public static function faq_text( $pairs ) {
		$out = [];
		foreach ( is_array( $pairs ) ? $pairs : [] as $pair ) {
			if ( is_array( $pair ) && isset( $pair['question'], $pair['answer'] ) && is_scalar( $pair['question'] ) && is_scalar( $pair['answer'] ) ) {
				$out[] = self::plain( (string) $pair['question'] ) . "\n" . self::plain( (string) $pair['answer'] );
			}
		}

		return $out;
	}

	/**
	 * The editor panels' mirror label (F1 D4), or null when the saved FAQ is
	 * not a mirror.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $surface block | classic | elementor (what saving there does).
	 * @return array{kind: string, label: string, text: string}|null
	 */
	public static function mirror_label( $post_id, $surface = 'classic' ) {
		$kind = self::mirror_kind( $post_id );
		if ( '' === $kind ) {
			return null;
		}
		$what = 'elementor' === $kind ? __( 'the FAQ accordion', 'review-schema' ) : __( 'the FAQ block', 'review-schema' );
		$text = 'elementor' === $surface
			/* translators: %s: "the FAQ block" or "the FAQ accordion". */
			? sprintf( __( 'This saved FAQ mirrors %s on this page. It isn\'t shown on its own. Saving a FAQ here updates the accordion and this copy together.', 'review-schema' ), $what )
			/* translators: %s: "the FAQ block" or "the FAQ accordion". */
			: sprintf( __( 'This saved FAQ mirrors %s on this page. It isn\'t shown on its own. Saving it here makes it a separate saved FAQ.', 'review-schema' ), $what );

		return [
			'kind'  => $kind,
			'label' => 'elementor' === $kind ? __( 'Copy of the FAQ accordion', 'review-schema' ) : __( 'Copy of the FAQ block', 'review-schema' ),
			'text'  => $text,
		];
	}

	/**
	 * How the saved FAQ is shown on the page: shortcode, tab (the product's
	 * "Show FAQ in WooCommerce Product Tab"), auto_tab (a WooCommerce product
	 * on "Show saved FAQ on the page": the automatic FAQ tab, F1 D1), auto
	 * (after the content), mirror (a copy of the FAQ block or accordion: never
	 * shown, F1 D4), other (another FAQ is on the page — the
	 * FAQ block, an Elementor / Divi accordion with "Enable FAQ Schema", a
	 * Yoast or Rank Math FAQ block, an Elementor accordion with its own FAQ
	 * Schema switch —, so the saved FAQ is not shown automatically: one
	 * visible FAQ per page, Developer 2026-11-12) or '' (not shown: none saved,
	 * a password-protected post — the schema rule, Functions::is_schema_protected(),
	 * so only the "full" protected mode counts it —, the setting off, a post type
	 * without a page).
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $content Content to read instead of the saved one (live editor analysis).
	 * @return string
	 */
	public static function meta_display( $post_id, $content = null ) {
		$post = get_post( $post_id );
		if ( ! $post || ! self::meta_pairs( $post->ID ) || Functions::is_schema_protected( $post ) ) {
			return '';
		}
		// A copy of the FAQ block or accordion is never shown on its own (F1 D4).
		if ( self::is_mirror( $post->ID ) ) {
			return 'mirror';
		}
		$live    = $content;
		$content = null === $content ? (string) $post->post_content : (string) $content;
		if ( self::has_own_shortcode( $content, $post->ID ) || self::elementor_has_shortcode( $post->ID ) ) {
			return 'shortcode';
		}
		// WooCommerce products (F1 D1): the shortcode in the description, then the
		// product's FAQ tab setting, then the automatic FAQ tab — one FAQ tab at most.
		$product = 'product' === $post->post_type && class_exists( 'WooCommerce' );
		if ( $product && get_post_meta( $post->ID, FaqPageMeta::TAB_META_KEY, true ) ) {
			return 'tab';
		}
		if ( self::other_faq_on_page( $post->ID, $live ) ) {
			return 'other';
		}
		if ( ! self::auto_display_on() || ! is_post_type_viewable( $post->post_type ) ) {
			return '';
		}

		return $product ? 'auto_tab' : 'auto';
	}

	/**
	 * Whether a FAQ other than the saved one is on the page: the FAQ block, a
	 * Yoast / Rank Math FAQ block, an Elementor / Divi accordion with our
	 * toggle, an Elementor accordion with Elementor's own FAQ Schema switch.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $content Content to read instead of the saved one.
	 * @return bool
	 */
	public static function other_faq_on_page( $post_id, $content = null ) {
		return [] !== self::block_types( $post_id, $content )
			|| ( class_exists( ElementorFaq::class ) && ElementorFaq::has_elementor_faq( $post_id ) )
			|| ( class_exists( DiviFaq::class ) && DiviFaq::has_divi_faq( $post_id ) )
			|| self::elementor_own_schema( $post_id )
			|| [] !== self::heading_sections( $post_id, $content );
	}

	/**
	 * FAQ sections written as headings (F1 D2): a heading titled FAQ, FAQs or
	 * Frequently Asked Questions (SECTION_TITLES_FILTER) followed, before the
	 * next heading of the same or a higher level, by at least 2 question
	 * sub-headings (the first level below the title), each with an answer.
	 * Read from the block / classic content, or from the Elementor layout on
	 * an Elementor-built post. FAQ block questions never count.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $content Content to read instead of the saved one.
	 * @return array[] [ { title, level, pairs: [ question, answer ] } ]
	 */
	public static function heading_sections( $post_id, $content = null ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return [];
		}
		if ( null === $content && class_exists( ElementorFaq::class ) && ElementorFaq::is_elementor_post( $post->ID ) ) {
			$html = self::elementor_outline( self::elementor_elements( $post->ID ) );
		} else {
			$html = null === $content ? (string) $post->post_content : (string) $content;
		}

		return self::sections_in( $html );
	}

	/**
	 * The titles that open a FAQ section, compared in lower case.
	 *
	 * @return string[]
	 */
	public static function section_titles() {
		/**
		 * Filter the heading titles that open a FAQ section written as
		 * headings (F1 D2), e.g. to add another language's title.
		 *
		 * @param string[] $titles Titles (default FAQ, FAQs, Frequently Asked Questions).
		 */
		$titles = apply_filters( 'rtrs_faq_section_titles', [ 'FAQ', 'FAQs', 'Frequently Asked Questions' ] );
		$out    = [];
		foreach ( is_array( $titles ) ? $titles : [] as $title ) {
			$key = is_scalar( $title ) ? self::title_key( (string) $title ) : '';
			if ( '' !== $key ) {
				$out[ $key ] = $key;
			}
		}

		return array_values( $out );
	}

	/**
	 * FAQ sections in HTML (see heading_sections()). Linear: one tag split,
	 * no backtracking; cached per HTML for the request.
	 *
	 * @param string $html HTML.
	 * @return array[]
	 */
	public static function sections_in( $html ) {
		$html = (string) $html;
		if ( '' === $html || false === stripos( $html, '<h' ) ) {
			return [];
		}
		$titles = self::section_titles();
		if ( ! $titles ) {
			return [];
		}
		$key = md5( $html . "\0" . implode( "\n", $titles ) );
		if ( isset( self::$sections[ $key ] ) ) {
			return self::$sections[ $key ];
		}

		// Headings in order: level, text, whether it is a FAQ block question, and the HTML after it.
		$parts = preg_split( '#(<h[1-6]\b[^>]*+>|</h[1-6]\s*+>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts = is_array( $parts ) ? $parts : [];
		$heads = [];
		$open  = null;
		$text  = '';
		foreach ( $parts as $part ) {
			if ( preg_match( '#^<h([1-6])\b#i', $part, $m ) ) {
				$open = [ (int) $m[1], $part ];
				$text = '';
			} elseif ( preg_match( '#^</h[1-6]#i', $part ) ) {
				if ( null !== $open && count( $heads ) < self::MAX_HEADINGS ) {
					$heads[] = [
						'level' => $open[0],
						'text'  => self::plain( $text ),
						'item'  => (bool) preg_match( '#rtrs-faq-question-text|rank-math-question#i', $open[1] ),
						'after' => '',
					];
				}
				$open = null;
			} elseif ( null !== $open ) {
				$text .= $part;
			} elseif ( $heads ) {
				$heads[ count( $heads ) - 1 ]['after'] .= $part;
			}
		}

		$out = [];
		$n   = count( $heads );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( $heads[ $i ]['item'] || ! in_array( self::title_key( $heads[ $i ]['text'] ), $titles, true ) ) {
				continue;
			}
			$level = $heads[ $i ]['level'];
			$child = null;
			$pairs = [];
			$j     = $i + 1;
			for ( ; $j < $n && $heads[ $j ]['level'] > $level; $j++ ) {
				$child  = null === $child ? $heads[ $j ]['level'] : $child;
				$answer = self::plain( $heads[ $j ]['after'] );
				if ( $heads[ $j ]['level'] === $child && ! $heads[ $j ]['item'] && '' !== $answer && FaqSignals::is_question( $heads[ $j ]['text'] ) ) {
					$pairs[] = [
						'question' => $heads[ $j ]['text'],
						'answer'   => $answer,
					];
				}
			}
			if ( count( $pairs ) >= 2 ) {
				$out[] = [
					'title' => $heads[ $i ]['text'],
					'level' => $level,
					'pairs' => $pairs,
				];
			}
			$i = $j - 1;
		}
		self::$sections[ $key ] = $out;

		return $out;
	}

	/**
	 * An Elementor layout as headings and text, in reading order (Heading,
	 * Text Editor and the atomic Heading / Paragraph widgets); accordions and
	 * other widgets are left out.
	 *
	 * @param array $elements Element tree.
	 * @param int   $depth    Depth.
	 * @return string
	 */
	private static function elementor_outline( array $elements, $depth = 0 ) {
		if ( $depth > 64 ) {
			return '';
		}
		$value = static fn( $v ) => is_array( $v ) && array_key_exists( 'value', $v ) ? $v['value'] : $v;
		$tag   = static fn( $v ) => is_string( $v ) && preg_match( '/^h[1-6]$/', $v ) ? $v : 'h2';
		$html  = '';
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : [];
			switch ( $el['widgetType'] ?? '' ) {
				case 'heading':
					$t     = $tag( $settings['header_size'] ?? 'h2' );
					$title = $value( $settings['title'] ?? '' );
					$html .= is_string( $title ) ? "<$t>$title</$t>\n" : '';
					break;
				case 'e-heading':
					$t     = $tag( $value( $settings['tag'] ?? 'h2' ) );
					$title = $value( $settings['title'] ?? '' );
					$html .= is_string( $title ) ? "<$t>$title</$t>\n" : '';
					break;
				case 'text-editor':
					$html .= is_string( $settings['editor'] ?? null ) ? $settings['editor'] . "\n" : '';
					break;
				case 'e-paragraph':
					$para  = $value( $settings['paragraph'] ?? '' );
					$html .= is_string( $para ) ? "<p>$para</p>\n" : '';
					break;
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$html .= self::elementor_outline( $el['elements'], $depth + 1 );
			}
		}

		return $html;
	}

	/**
	 * A heading title as compared with the FAQ titles: plain text, lower
	 * case, apostrophes and trailing punctuation removed.
	 *
	 * @param string $text Title.
	 * @return string
	 */
	private static function title_key( $text ) {
		$text = mb_strtolower( self::plain( $text ) );
		$text = str_replace( [ "'", '’' ], '', $text );

		return trim( (string) preg_replace( '/[\s:.!?\-–—]+$/u', '', $text ) );
	}

	/**
	 * Visible text of an HTML fragment: tags, shortcode tags and entities
	 * removed, one space.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function plain( $html ) {
		$text = wp_strip_all_tags( (string) $html );
		$text = (string) preg_replace( '/\[\/?[a-z][\w-]*+[^\]]*+\]/i', ' ', $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/[\s\x{00A0}]++/u', ' ', $text ) );
	}

	/**
	 * Whether the saved FAQ is visible on the page.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $content Content to read instead of the saved one.
	 * @return bool
	 */
	public static function meta_visible( $post_id, $content = null ) {
		return in_array( self::meta_display( $post_id, $content ), [ 'shortcode', 'tab', 'auto_tab', 'auto' ], true );
	}

	/**
	 * Valid saved FAQ pairs (question and answer not empty).
	 *
	 * @param int $post_id Post ID.
	 * @return array[] [ question, answer ]
	 */
	public static function meta_pairs( $post_id ) {
		$meta = get_post_meta( (int) $post_id, FaqPageMeta::META_KEY, true );
		$out  = [];
		foreach ( is_array( $meta ) ? $meta : [] as $item ) {
			if ( is_array( $item ) && ! empty( $item['question'] ) && ! empty( $item['answer'] ) && is_scalar( $item['question'] ) && is_scalar( $item['answer'] ) ) {
				$out[] = [
					'question' => (string) $item['question'],
					'answer'   => (string) $item['answer'],
				];
			}
		}

		return $out;
	}

	/**
	 * Schema-tab FAQ rows that print (Override on, "faq" chosen, status show),
	 * with their questions.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,string[]> Row key => questions.
	 */
	public static function tab_rows( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || ! get_post_meta( $post_id, '_rtrs_custom_rich_snippet', true ) || ! in_array( 'faq', (array) get_post_meta( $post_id, '_rtrs_rich_snippet_cat', false ), true ) ) {
			return [];
		}
		$rows = get_post_meta( $post_id, 'rtrs_faq_schema', true );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $key => $row ) {
			if ( ! is_array( $row ) || 'show' !== ( $row['status'] ?? '' ) || empty( $row['faqs'] ) || ! is_array( $row['faqs'] ) ) {
				continue;
			}
			$questions = [];
			foreach ( $row['faqs'] as $item ) {
				if ( is_array( $item ) && ! empty( $item['ques'] ) && is_scalar( $item['ques'] ) ) {
					$questions[] = (string) $item['ques'];
				}
			}
			if ( $questions ) {
				$out[ (string) $key ] = $questions;
			}
		}

		return $out;
	}

	/**
	 * Schema-tab rows whose questions are all in the post's text (content,
	 * Elementor text, the saved FAQ when it is shown).
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Row keys.
	 */
	public static function visible_tab_rows( $post_id ) {
		$rows = self::tab_rows( $post_id );
		if ( ! $rows ) {
			return [];
		}
		$text = self::page_text( $post_id );
		$out  = [];
		foreach ( $rows as $key => $questions ) {
			$all = true;
			foreach ( $questions as $question ) {
				$needle = self::norm( $question );
				if ( '' === $needle || false === strpos( $text, $needle ) ) {
					$all = false;
					break;
				}
			}
			if ( $all ) {
				$out[] = (string) $key;
			}
		}

		return $out;
	}

	/**
	 * Questions of the Yoast / Rank Math FAQ blocks in the content.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public static function third_party_block_questions( $post_id ) {
		$post = get_post( $post_id );
		$out  = [];
		if ( ! $post || ! has_blocks( $post->post_content ) ) {
			return $out;
		}
		self::walk(
			parse_blocks( $post->post_content ),
			static function ( $block ) use ( &$out ) {
				$questions = isset( $block['attrs']['questions'] ) && is_array( $block['attrs']['questions'] ) ? $block['attrs']['questions'] : [];
				foreach ( $questions as $q ) {
					if ( ! is_array( $q ) ) {
						continue;
					}
					if ( 'yoast/faq-block' === $block['blockName'] ) {
						$text = isset( $q['jsonQuestion'] ) && is_scalar( $q['jsonQuestion'] ) ? $q['jsonQuestion'] : '';
						$ans  = isset( $q['jsonAnswer'] ) && is_scalar( $q['jsonAnswer'] ) ? $q['jsonAnswer'] : '';
					} elseif ( 'rank-math/faq-block' === $block['blockName'] && ( ! isset( $q['visible'] ) || $q['visible'] ) ) {
						$text = isset( $q['title'] ) && is_scalar( $q['title'] ) ? $q['title'] : '';
						$ans  = isset( $q['content'] ) && is_scalar( $q['content'] ) ? $q['content'] : '';
					} else {
						continue;
					}
					$text = trim( wp_strip_all_tags( (string) $text ) );
					if ( '' !== $text && '' !== trim( wp_strip_all_tags( (string) $ans ) ) ) {
						$out[] = $text;
					}
				}
			}
		);

		return $out;
	}

	/**
	 * FAQ block types in the content.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $content Content to read instead of the saved one.
	 * @return array<string,true>
	 */
	private static function block_types( $post_id, $content = null ) {
		if ( null === $content ) {
			$post    = get_post( $post_id );
			$content = $post ? (string) $post->post_content : '';
		}
		$out = [];
		if ( '' === $content || ! has_blocks( $content ) ) {
			return $out;
		}
		self::walk(
			parse_blocks( $content ),
			static function ( $block ) use ( &$out ) {
				// A FAQ block with its schema off is still a FAQ on the page (it just builds no FAQPage).
				$out[ $block['blockName'] ] = true;
			}
		);

		return $out;
	}

	/**
	 * Call back for every FAQ block (rtrs/faq, yoast/faq-block,
	 * rank-math/faq-block), at any depth.
	 *
	 * @param array    $blocks   Parsed blocks.
	 * @param callable $callback Callback( $block ).
	 * @return void
	 */
	private static function walk( array $blocks, callable $callback ) {
		foreach ( $blocks as $block ) {
			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			if ( in_array( $name, [ 'rtrs/faq', 'yoast/faq-block', 'rank-math/faq-block' ], true ) ) {
				$callback( $block );
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::walk( $block['innerBlocks'], $callback );
			}
		}
	}

	/**
	 * Whether Yoast prints its schema (active, and not switched off in
	 * SchemaEngine AI's Third Party Conflict settings).
	 *
	 * @return bool
	 */
	private static function yoast_schema_on() {
		$tpp = get_option( 'rtrs_schema_tpp_settings', [] );

		return defined( 'WPSEO_VERSION' ) && 'yes' !== ( is_array( $tpp ) ? ( $tpp['yoast_schema'] ?? '' ) : '' );
	}

	/**
	 * Whether Rank Math prints its schema (active with its Schema module, and
	 * not switched off in SchemaEngine AI's Third Party Conflict settings).
	 *
	 * @return bool
	 */
	private static function rank_math_schema_on() {
		$tpp = get_option( 'rtrs_schema_tpp_settings', [] );
		if ( ! class_exists( 'RankMath' ) || 'yes' === ( is_array( $tpp ) ? ( $tpp['rank_math_schema'] ?? '' ) : '' ) ) {
			return false;
		}

		return ! is_callable( [ '\RankMath\Helper', 'is_module_active' ] ) || \RankMath\Helper::is_module_active( 'rich-snippet' );
	}

	/**
	 * Whether an Elementor accordion on the post has Elementor's own
	 * "FAQ Schema" switch on (Elementor prints that FAQPage itself).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function elementor_own_schema( $post_id ) {
		$elements = self::elementor_elements( $post_id );
		$found    = false;
		array_walk_recursive(
			$elements,
			static function ( $value, $key ) use ( &$found ) {
				if ( 'faq_schema' === $key && 'yes' === $value ) {
					$found = true;
				}
			}
		);

		return $found;
	}

	/**
	 * Whether Elementor text on the post has the [rtrs_faqpage] shortcode for
	 * this post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function elementor_has_shortcode( $post_id ) {
		$elements = self::elementor_elements( $post_id );
		$found    = false;
		array_walk_recursive(
			$elements,
			static function ( $value ) use ( &$found, $post_id ) {
				if ( ! $found && is_string( $value ) && false !== strpos( $value, '[rtrs_faqpage' ) && self::has_own_shortcode( $value, $post_id ) ) {
					$found = true;
				}
			}
		);

		return $found;
	}

	/**
	 * The Elementor element tree of an Elementor-built post ([] otherwise).
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private static function elementor_elements( $post_id ) {
		if ( ! class_exists( ElementorFaq::class ) || ! ElementorFaq::is_elementor_post( $post_id ) ) {
			return [];
		}
		$data     = get_post_meta( $post_id, '_elementor_data', true );
		$elements = is_string( $data ) ? json_decode( $data, true ) : $data;

		return is_array( $elements ) ? $elements : [];
	}

	/**
	 * Whether a text has [rtrs_faqpage] showing this post's FAQ (no post_id,
	 * or this post's ID).
	 *
	 * @param string $text    Text.
	 * @param int    $post_id Post ID.
	 * @return bool
	 */
	private static function has_own_shortcode( $text, $post_id ) {
		if ( false === strpos( (string) $text, '[rtrs_faqpage' ) ) {
			return false;
		}
		// [[rtrs_faqpage]] is escaped: printed as text, not shown.
		if ( ! preg_match_all( '/(?<!\[)\[rtrs_faqpage\b([^\]]*+)\](?!\])/', (string) $text, $m ) ) {
			return false;
		}
		foreach ( $m[1] as $attrs ) {
			$atts = shortcode_parse_atts( trim( $attrs ) );
			// Own FAQ: no post_id at all, or this post's ID (an empty or invalid
			// post_id shows nothing, so it does not count).
			if ( ! is_array( $atts ) || ! array_key_exists( 'post_id', $atts ) ) {
				return true;
			}
			if ( is_scalar( $atts['post_id'] ) && ctype_digit( trim( (string) $atts['post_id'] ) ) && (int) $post_id === (int) $atts['post_id'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The post's own text, normalised: content, Elementor text and the saved
	 * FAQ when it is shown.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function page_text( $post_id ) {
		$post  = get_post( $post_id );
		$parts = [ $post ? (string) $post->post_content : '' ];
		$els   = self::elementor_elements( $post_id );
		array_walk_recursive(
			$els,
			static function ( $value ) use ( &$parts ) {
				if ( is_string( $value ) ) {
					$parts[] = $value;
				}
			}
		);
		if ( self::meta_visible( $post_id ) ) {
			foreach ( self::meta_pairs( $post_id ) as $pair ) {
				$parts[] = $pair['question'] . ' ' . $pair['answer'];
			}
		}

		return self::norm( implode( ' ', $parts ) );
	}

	/**
	 * Comparable text: no tags, entities decoded, lower case, one space.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function norm( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );

		return trim( (string) preg_replace( '/\s++/u', ' ', mb_strtolower( $text ) ) );
	}
}
