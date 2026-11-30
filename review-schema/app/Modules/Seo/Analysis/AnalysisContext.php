<?php
/**
 * Per-post content context, built once and shared by every criterion.
 *
 * Parses the rendered post content a single time and exposes the signals the
 * SEO criteria need (title, meta, headings incl. H1, links, word count). This
 * keeps each criterion cheap and side-effect free.
 *
 * @package Rtrs\Modules\Seo\Analysis
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Analysis;

use Rtrs\Helpers\ElementorContent;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AnalysisContext
 */
class AnalysisContext {

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Cached WP_Post.
	 *
	 * @var \WP_Post|null
	 */
	private $post;

	/**
	 * Cached rendered HTML content.
	 *
	 * @var string|null
	 */
	private $content;

	/**
	 * Cached plain-text content.
	 *
	 * @var string|null
	 */
	private $plain_text;

	/**
	 * Cached headings list.
	 *
	 * @var array[]|null
	 */
	private $headings;

	/**
	 * Cached answer_sections() (D22).
	 *
	 * @var array[]|null
	 */
	private $answer_sections;

	/**
	 * Cached sentences() (D22).
	 *
	 * @var string[]|null
	 */
	private $sentences;

	/**
	 * Cached FAQ question/answer pairs.
	 *
	 * @var array[]|null
	 */
	private $faqs;

	/**
	 * Cached main-article HTML (non-prose elements removed).
	 *
	 * @var string|null
	 */
	private $article_html;

	/**
	 * Cached main-article plain text.
	 *
	 * @var string|null
	 */
	private $article_text;

	/**
	 * Cached main-article word count.
	 *
	 * @var int|null
	 */
	private $article_word_count;

	/**
	 * Cached main-article paragraphs (plain text).
	 *
	 * @var string[]|null
	 */
	private $article_paragraphs;

	/**
	 * Optional live content override (unsaved editor content).
	 *
	 * When set, content-based checks (headings, links) score this instead of the
	 * saved post content — used by the editor's "re-analyze on change" path.
	 *
	 * Ignored for page-builder posts (see content()): a builder stores its layout
	 * outside the block-editor DOM, so an override cannot represent what the page
	 * renders. Builder posts always score the builder output so every editor
	 * surface reports an identical result.
	 *
	 * @var string|null
	 */
	private $content_override;

	/**
	 * The live content the FAQ sources are read from (the override of a
	 * non-builder post), set by content(); null = the saved content.
	 *
	 * @var string|null
	 */
	private $faq_live;

	/**
	 * Constructor.
	 *
	 * @param int         $post_id          Post ID.
	 * @param string|null $content_override Optional live content to score instead
	 *                                      of the saved post content.
	 */
	public function __construct( $post_id, $content_override = null ) {
		$this->post_id          = (int) $post_id;
		$this->post             = get_post( $this->post_id );
		$this->content_override = is_string( $content_override ) ? $content_override : null;
	}

	/**
	 * @return int
	 */
	public function post_id() {
		return $this->post_id;
	}

	/**
	 * SEO meta title (with plugin overrides).
	 *
	 * @return string
	 */
	public function meta_title() {
		return SeoMeta::get_meta_title( $this->post_id );
	}

	/**
	 * SEO meta description.
	 *
	 * @return string
	 */
	public function meta_description() {
		return SeoMeta::get_meta_description( $this->post_id );
	}

	/**
	 * Focus keyword (may be empty).
	 *
	 * @return string
	 */
	public function focus_keyword() {
		return SeoMeta::get_focus_keyword( $this->post_id );
	}

	/**
	 * Rendered post content HTML (blocks expanded, shortcodes stripped).
	 *
	 * Uses do_blocks() rather than the_content to avoid page-builder side
	 * effects (see Schema::get_page_description note). For Elementor-built posts
	 * the raw post_content is empty/stale, so the builder output is rendered
	 * instead — safe here because the SEO analyzer runs in an isolated REST
	 * request, not early in wp_head.
	 *
	 * @return string
	 */
	public function content() {
		if ( null !== $this->content ) {
			return $this->content;
		}

		// Page-builder posts (e.g. Elementor) store their layout in meta, not in
		// post_content or the block-editor DOM. A client-supplied live override
		// therefore cannot represent what the page actually renders, so the
		// builder output always wins — this keeps every surface (metabox,
		// Gutenberg sidebar, Elementor panel) scoring one identical source.
		// Non-builder posts keep the live override for "re-analyze on change".
		$builder = $this->elementor_content();

		if ( null !== $builder ) {
			$raw = $builder;
		} elseif ( null !== $this->content_override ) {
			$raw = $this->content_override;
		} else {
			$raw = $this->post ? (string) $this->post->post_content : '';
		}

		$raw = do_blocks( $raw );
		// Builder tags first: strip_shortcodes() drops a registered enclosing
		// shortcode's inner text, and leaves an unregistered one as literal text.
		$raw = self::strip_builder_shortcodes( $raw );
		$raw = strip_shortcodes( $raw );

		// Metabox FAQ (_rtrs_faqpage_data) is stored outside post_content and
		// shown by the [rtrs_faqpage] shortcode, the WooCommerce FAQ tab or the
		// automatic display, so it never appears in the analyzed body. Append it
		// as FAQ-block markup — only while it is shown on the page (a hidden FAQ
		// is not content: "Show your FAQ on the page").
		$this->faq_live = null !== $this->content_override && null === $builder ? (string) $this->content_override : null;
		$raw            = $this->append_faq_meta( $raw, $this->faq_live );

		$this->content = $raw;

		return $this->content;
	}

	/**
	 * The live editor content the post's FAQ sources are read from
	 * (FaqSources::locate()): the override of a non-builder post; null for
	 * the saved content (no override, or a builder post).
	 *
	 * @return string|null
	 */
	public function faq_live_content() {
		$this->content();

		return $this->faq_live;
	}

	/**
	 * Rendered Elementor builder HTML for the post, or null when not applicable.
	 *
	 * Elementor stores its layout in the `_elementor_data` meta, leaving
	 * `post_content` empty or stale. Rendering the builder output lets the
	 * heading / link / word-count criteria analyze what actually reaches the
	 * front end. Shared with ArticleBodySync::get_plain_text() through
	 * ElementorContent::render() (output buffer, global post and REST server
	 * handling documented there).
	 *
	 * @return string|null
	 */
	private function elementor_content() {
		// D22: visitor text mode, the same render as ArticleBodySync::get_plain_text()
		// (no logged-in user, no review widgets, no element cache), so every channel
		// and every call reads the same text whoever asks.
		return $this->post ? ElementorContent::render( $this->post_id, true ) : null;
	}

	/**
	 * Append the metabox FAQ (_rtrs_faqpage_data) as FAQ-block markup.
	 *
	 * Uses the same `rtrs-faq-question-text` heading class the AEO criteria look
	 * for, so both FAQ / Q&A Structure and Direct Answer Blocks detect metabox
	 * FAQ. No-op when the content already carries FAQ-block markup (an rtrs/faq
	 * block was in the body — avoid double-counting), no metabox FAQ is saved,
	 * or the saved FAQ is not shown on the page (FaqSources::meta_visible()).
	 *
	 * @param string      $html Analyzed content so far.
	 * @param string|null $live Live editor content (shortcode / block detection), null = saved.
	 * @return string
	 */
	private function append_faq_meta( $html, $live = null ) {
		if ( ! $this->post_id || false !== stripos( $html, 'rtrs-faq-question-text' ) ) {
			return $html;
		}
		if ( class_exists( FaqSources::class ) && ! FaqSources::meta_visible( $this->post_id, $live ) ) {
			return $html;
		}

		$faq = get_post_meta( $this->post_id, '_rtrs_faqpage_data', true );
		if ( empty( $faq ) || ! is_array( $faq ) ) {
			return $html;
		}

		$markup = '';
		foreach ( $faq as $item ) {
			$question = isset( $item['question'] ) ? trim( wp_strip_all_tags( (string) $item['question'] ) ) : '';
			$answer   = isset( $item['answer'] ) ? trim( (string) $item['answer'] ) : '';
			if ( '' === $question || '' === $answer ) {
				continue;
			}
			$markup .= '<div class="rtrs-faq-item">'
				. '<h3 class="rtrs-faq-question-text">' . esc_html( $question ) . '</h3>'
				. '<div class="rtrs-faq-answer-inner"><p>' . wp_kses_post( $answer ) . '</p></div>'
				. '</div>';
		}

		return '' === $markup ? $html : $html . '<div class="rtrs-faq">' . $markup . '</div>';
	}

	/**
	 * Remove page-builder shortcode tags, keeping the text they enclose.
	 *
	 * Divi (et_pb_*), WPBakery (vc_*) and Avada (fusion_*) store their layout as
	 * shortcodes in post_content. In REST / admin / MCP requests those tags are
	 * often not registered, so strip_shortcodes() cannot see them. Only the
	 * opening and closing tags are removed, by tag-name prefix, registered or
	 * not; the content between them is analyzed as normal text.
	 *
	 * @param string $html Post content.
	 * @return string
	 */
	public static function strip_builder_shortcodes( $html ) {
		$html = (string) $html;
		if ( false === strpos( $html, '[' ) ) {
			return $html;
		}

		/**
		 * Filter the page-builder shortcode tag prefixes removed before analysis.
		 *
		 * @param string[] $prefixes Tag-name prefixes, e.g. 'et_pb_'.
		 */
		$prefixes = (array) apply_filters( 'rtrs_analysis_builder_shortcodes', [ 'et_pb_', 'vc_', 'fusion_' ] );
		$prefixes = array_filter( array_map( 'strval', $prefixes ), static fn( $p ) => '' !== $p && (bool) preg_match( '/^[A-Za-z0-9_-]+$/', $p ) );
		if ( empty( $prefixes ) ) {
			return $html;
		}

		$names = implode( '|', array_map( static fn( $p ) => preg_quote( $p, '/' ), $prefixes ) );

		// [tag attr="…"], [tag/] and [/tag]; quoted attribute values may contain "]".
		$stripped = preg_replace( '/\[\/?(?:' . $names . ')[A-Za-z0-9_-]*(?:"[^"]*"|\'[^\']*\'|[^\]"\'])*\]/', ' ', $html );

		return null === $stripped ? $html : $stripped;
	}

	/**
	 * Remove CSS from rendered content so it is never scored as prose.
	 *
	 * do_blocks() and some block plugins (e.g. gtnbrg / core layout containers)
	 * emit style rules two ways: tag-wrapped <style>…</style>, and as bare
	 * "selector{ … }" text that survives tag stripping. Both are removed here.
	 * The bare-rule pattern requires a leading class/id selector (.foo / #bar) so
	 * it targets CSS only and never eats prose that happens to contain braces.
	 *
	 * Shared choke point: every AEO/SEO text path routes through this.
	 *
	 * @param string $html Rendered HTML (or already-flattened text).
	 * @return string
	 */
	public static function strip_css( $html ) {
		$html = preg_replace( '/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', (string) $html );
		$out  = preg_replace( '/(?:[.#][A-Za-z0-9_\-]+\s*)+\{[^{}]*\}/', ' ', (string) $html );

		return is_string( $out ) ? $out : (string) $html;
	}

	/**
	 * The editor's live content as an analysis override, or null when it is
	 * the saved content (D30): wp_kses_post() on the REST content parameter
	 * removes iframes, forms and SVG, so unchanged content would otherwise
	 * score differently from the saved post every other surface analyses.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $content Live content (already wp_kses_post()), or null.
	 * @return string|null
	 */
	public static function live_override( $post_id, $content ) {
		if ( ! is_string( $content ) ) {
			return null;
		}
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && in_array( $content, [ (string) $post->post_content, wp_kses_post( $post->post_content ) ], true ) ) {
			return null;
		}

		return $content;
	}

	/**
	 * Fingerprint of everything the analysis reads: content, SEO title, meta
	 * description and focus keyword. A saved AI review applies only while this
	 * is unchanged (the basis, see AiVerifyStore::basis()).
	 *
	 * Blocks such as core/search number their IDs per request (wp_unique_id(),
	 * e.g. wp-block-search__input-2), so the trailing "-N" of each id, for and
	 * aria-labelledby / aria-describedby / aria-controls value is normalised
	 * before hashing: the same content gives the same fingerprint in any
	 * request.
	 *
	 * @return string
	 */
	public function fingerprint() {
		$content = preg_replace_callback(
			'/\b(id|for|aria-labelledby|aria-describedby|aria-controls)\s*=\s*(["\'])([^"\']*)\2/i',
			static function ( $m ) {
				return $m[1] . '=' . $m[2] . preg_replace( '/-\d+(?=\s|$)/', '-N', $m[3] ) . $m[2];
			},
			(string) $this->content()
		);

		return md5( (string) wp_json_encode( [ null === $content ? (string) $this->content() : $content, $this->meta_title(), $this->meta_description(), $this->focus_keyword() ] ) );
	}

	/**
	 * Plain-text body (tags stripped, whitespace collapsed).
	 *
	 * Block-aware (Functions::html_to_text()): headings, paragraphs and list
	 * items are separated by a space, so their text is never glued together
	 * ("Activate.You can"). Entities are left as they are (no decode), so only
	 * the spacing differs from a plain tag strip.
	 *
	 * @return string
	 */
	public function plain_text() {
		if ( null !== $this->plain_text ) {
			return $this->plain_text;
		}

		$text             = \Rtrs\Helpers\Functions::html_to_text( self::strip_css( $this->content() ), false, false );
		$this->plain_text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );

		return $this->plain_text;
	}

	/**
	 * Word count of the body.
	 *
	 * @return int
	 */
	public function word_count() {
		return \Rtrs\Helpers\Functions::count_words( $this->plain_text() );
	}

	/**
	 * Main-article HTML: content() with non-prose elements removed.
	 *
	 * Strips headings, tables, code/pre blocks, navigation, figure captions and
	 * script/style so density and prose metrics reflect only the readable
	 * article body — not structural or repeated UI markup. Site menus/widgets
	 * are not part of post_content, so they are already excluded.
	 *
	 * @return string
	 */
	public function article_html() {
		if ( null !== $this->article_html ) {
			return $this->article_html;
		}

		$html     = $this->content();
		$patterns = [
			'/<h[1-6]\b[^>]*>.*?<\/h[1-6]>/is',
			'/<table\b[^>]*>.*?<\/table>/is',
			'/<pre\b[^>]*>.*?<\/pre>/is',
			'/<code\b[^>]*>.*?<\/code>/is',
			'/<nav\b[^>]*>.*?<\/nav>/is',
			'/<figcaption\b[^>]*>.*?<\/figcaption>/is',
			'/<(script|style)\b[^>]*>.*?<\/\1>/is',
		];
		$stripped = preg_replace( $patterns, ' ', $html );
		$stripped = self::strip_css( is_string( $stripped ) ? $stripped : $html );

		$this->article_html = is_string( $stripped ) ? $stripped : $html;

		return $this->article_html;
	}

	/**
	 * Main-article plain text (tags stripped, whitespace collapsed).
	 *
	 * @return string
	 */
	public function article_text() {
		if ( null !== $this->article_text ) {
			return $this->article_text;
		}

		// Block-aware like plain_text(): list items, paragraphs and <br> lines are never glued.
		$text               = \Rtrs\Helpers\Functions::html_to_text( $this->article_html(), false, false );
		$this->article_text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );

		return $this->article_text;
	}

	/**
	 * Word count of the main-article text (the keyword-density denominator),
	 * Unicode-aware via the shared KeywordMatcher::word_count().
	 *
	 * @return int
	 */
	public function article_word_count() {
		if ( null !== $this->article_word_count ) {
			return $this->article_word_count;
		}

		$this->article_word_count = \Rtrs\Modules\Seo\Helpers\KeywordMatcher::word_count( $this->article_text() );

		return $this->article_word_count;
	}

	/**
	 * Main-article paragraphs as plain-text strings, in document order.
	 *
	 * @return string[]
	 */
	public function article_paragraphs() {
		if ( null !== $this->article_paragraphs ) {
			return $this->article_paragraphs;
		}

		$paragraphs = [];
		if ( preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', $this->article_html(), $matches ) ) {
			foreach ( $matches[1] as $raw ) {
				$text = trim( preg_replace( '/\s+/', ' ', (string) \Rtrs\Helpers\Functions::html_to_text( $raw, false, false ) ) );
				if ( '' !== $text ) {
					$paragraphs[] = $text;
				}
			}
		}

		$this->article_paragraphs = $paragraphs;

		return $paragraphs;
	}

	/**
	 * Headings found in the content, in document order.
	 *
	 * Captures H1-H6 (ContentExtractor only captures H2-H6). Note that most
	 * themes render the post title as the page H1 outside the content, so the
	 * Heading criterion treats the title as the implicit H1.
	 *
	 * The `is_faq` flag marks questions rendered by the plugin's FAQ block
	 * (`<h3 class="rtrs-faq-question-text">`). These are concise Q&A carrying
	 * FAQPage schema, not document structure, so consumers can exclude them.
	 *
	 * @return array[] List of [ 'level' => int, 'text' => string, 'is_faq' => bool ].
	 */
	public function headings() {
		if ( null !== $this->headings ) {
			return $this->headings;
		}

		$headings = [];
		foreach ( self::heading_matches( $this->content() ) as $match ) {
			$text       = trim( wp_strip_all_tags( $match[2] ) );
			$headings[] = [
				'level'    => (int) $match[1],
				'text'     => $text,
				'is_faq'   => false !== stripos( $match[0], 'rtrs-faq-question-text' ),
				// D22: an empty heading (no visible text, e.g. an empty Elementor heading widget) is
				// only an empty heading: never the page's H1 nor an H2 section.
				'is_empty' => '' === trim( str_replace( "\xC2\xA0", ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
			];
		}

		$this->headings = $headings;

		return $headings;
	}

	/**
	 * The section headings every channel agrees on (D22, one outline per
	 * analysis run): the H2-H6 sections of content() (AeoContent::sections())
	 * that have text and do not introduce a FAQ block or Q&A list. SEO Heading
	 * Hierarchy (H2 subheadings present), AEO Direct Answer Blocks and Featured
	 * Snippet Fit (question-style heading) read this one list.
	 *
	 * @return array[] AeoContent::sections() entries.
	 */
	public function answer_sections() {
		if ( null !== $this->answer_sections ) {
			return $this->answer_sections;
		}
		$this->answer_sections = array_values(
			array_filter(
				\Rtrs\Modules\Aeo\Helpers\AeoContent::sections( $this->content() ),
				static function ( $section ) {
					return '' !== trim( (string) $section['heading'] ) && empty( $section['faq_container'] );
				}
			)
		);

		return $this->answer_sections;
	}

	/**
	 * Body sentences (D22), one definition for every criterion that counts
	 * sentences (GEO Statement Density, AEO Voice Phrasing length, Answer
	 * Conciseness passive voice): from article_html() (no headings, tables,
	 * code or captions), accordion titles (<summary>) and definition terms
	 * (<dt>) left out, a sentence never runs across a paragraph, list item or
	 * cell, and a fragment without end punctuation under 4 words (a list label)
	 * is not a sentence.
	 *
	 * @return string[]
	 */
	public function sentences() {
		if ( null !== $this->sentences ) {
			return $this->sentences;
		}
		$html = self::without_elements( $this->article_html(), [ 'summary', 'dt' ] );
		$out  = [];
		foreach ( (array) preg_split( '#</(?:p|li|dd|td|th|blockquote|div|section|article|details)\s*>|<br\s*/?>#i', $html ) as $block ) {
			foreach ( \Rtrs\Modules\Aeo\Helpers\AeoContent::sentences( wp_strip_all_tags( (string) $block ) ) as $sentence ) {
				if ( preg_match( '/[.!?…]["”’)\]]*$/u', $sentence ) || \Rtrs\Helpers\Functions::count_words( $sentence ) >= 4 ) {
					$out[] = $sentence;
				}
			}
		}
		$this->sentences = $out;

		return $out;
	}

	/**
	 * HTML with every <tag>…</tag> of the given names removed, found by plain
	 * string search in one forward pass (linear on any markup: an element that
	 * never closes ends the removal of that name, the rest is kept).
	 *
	 * @param string   $html HTML.
	 * @param string[] $tags Lower-case tag names.
	 * @return string
	 */
	private static function without_elements( $html, array $tags ) {
		$html = (string) $html;
		foreach ( $tags as $tag ) {
			$out  = '';
			$from = 0;
			while ( false !== ( $open = stripos( $html, '<' . $tag, $from ) ) ) {
				$next = substr( $html, $open + strlen( $tag ) + 1, 1 );
				if ( '' !== $next && ! in_array( $next, [ '>', ' ', "\t", "\n", "\r", '/' ], true ) ) {
					$out .= substr( $html, $from, $open + 1 - $from );
					$from = $open + 1;
					continue;
				}
				$close = stripos( $html, '</' . $tag . '>', $open );
				if ( false === $close ) {
					break;
				}
				$out .= substr( $html, $from, $open - $from ) . ' ';
				$from = $close + strlen( $tag ) + 3;
			}
			$html = $out . substr( $html, $from );
		}

		return $html;
	}

	/**
	 * The headings of an HTML string in document order: the same matches as
	 * preg_match_all( '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is' ) — an opening tag
	 * pairs with the next closing tag of its level, the scan resumes after
	 * it, an opening without one is skipped — found in linear time (the lazy
	 * regex took seconds on many unclosed headings).
	 *
	 * @param string $html HTML.
	 * @return array[] [ 0 => whole element, 1 => level, 2 => inner HTML ].
	 */
	public static function heading_matches( $html ) {
		$html = (string) $html;
		if ( false === stripos( $html, '<h' ) ) {
			return [];
		}
		preg_match_all( '#<h([1-6])\b#i', $html, $opens, PREG_OFFSET_CAPTURE );
		preg_match_all( '#</h([1-6])>#i', $html, $closes, PREG_OFFSET_CAPTURE );
		preg_match_all( '#>#', $html, $gts, PREG_OFFSET_CAPTURE );
		$by_level = [];
		foreach ( $closes[1] as $i => $level ) {
			$by_level[ (int) $level[0] ][] = (int) $closes[0][ $i ][1];
		}
		$gt_pos = array_column( $gts[0], 1 );
		$gt_i   = 0;
		$ptr    = array_fill( 1, 6, 0 );
		$from   = 0;
		$out    = [];
		foreach ( $opens[0] as $i => $open ) {
			$start = (int) $open[1];
			if ( $start < $from ) {
				continue;
			}
			// End of the opening tag: the next '>' after it.
			while ( isset( $gt_pos[ $gt_i ] ) && $gt_pos[ $gt_i ] < $start ) {
				++$gt_i;
			}
			if ( ! isset( $gt_pos[ $gt_i ] ) ) {
				break;
			}
			$tag_end = $gt_pos[ $gt_i ];
			$level   = (int) $opens[1][ $i ][0];
			$list    = isset( $by_level[ $level ] ) ? $by_level[ $level ] : [];
			while ( isset( $list[ $ptr[ $level ] ] ) && $list[ $ptr[ $level ] ] <= $tag_end ) {
				++$ptr[ $level ];
			}
			if ( ! isset( $list[ $ptr[ $level ] ] ) ) {
				continue; // No closing tag of this level after it.
			}
			$close = $list[ $ptr[ $level ] ];
			$end   = $close + 5;
			$out[] = [ substr( $html, $start, $end - $start ), (string) $level, substr( $html, $tag_end + 1, $close - $tag_end - 1 ) ];
			$from  = $end;
		}

		return $out;
	}

	/**
	 * FAQ question/answer pairs found in the content, in document order.
	 *
	 * Parses the plugin's FAQ markup (`rtrs-faq-item` with a
	 * `rtrs-faq-question-text` heading and a `rtrs-faq-answer-inner` body) that
	 * both the FAQ block and the metabox/AI-generated FAQ (injected by
	 * append_faq_meta()) render into. Exposing the answers as discrete pairs lets
	 * consumers (e.g. the AEO AI review) evaluate the complete Q&A even when the
	 * flattened body text would be truncated before the FAQ — the FAQ block sits
	 * at the end of the content, so a long article would otherwise cut it off.
	 *
	 * @return array[] List of [ 'question' => string, 'answer' => string ].
	 */
	public function faqs() {
		if ( null !== $this->faqs ) {
			return $this->faqs;
		}

		$faqs = [];
		if ( preg_match_all( '/<div[^>]*\brtrs-faq-item\b[^>]*>.*?<\/div>\s*<\/div>\s*<\/div>/is', $this->content(), $items ) ) {
			foreach ( $items[0] as $item ) {
				$question = '';
				if ( preg_match( '/class="[^"]*rtrs-faq-question-text[^"]*"[^>]*>(.*?)<\/h[1-6]>/is', $item, $q ) ) {
					$question = trim( preg_replace( '/\s+/', ' ', (string) wp_strip_all_tags( $q[1] ) ) );
				}

				$answer = '';
				if ( preg_match( '/class="[^"]*rtrs-faq-answer-inner[^"]*"[^>]*>(.*?)<\/div>/is', $item, $a ) ) {
					$answer = trim( preg_replace( '/\s+/', ' ', (string) wp_strip_all_tags( $a[1] ) ) );
				}

				if ( '' !== $question && '' !== $answer ) {
					$faqs[] = [
						'question' => $question,
						'answer'   => $answer,
					];
				}
			}
		}

		$this->faqs = $faqs;

		return $faqs;
	}

	/**
	 * Count internal links in the content.
	 *
	 * Mirrors ContentExtractor::count_internal_links() (home-relative or same-host).
	 *
	 * @return int
	 */
	public function internal_link_count() {
		return $this->count_links( true );
	}

	/**
	 * Count external links in the content.
	 *
	 * @return int
	 */
	public function external_link_count() {
		return $this->count_links( false );
	}

	/**
	 * Shared link counter.
	 *
	 * @param bool $internal Whether to count internal (true) or external (false).
	 * @return int
	 */
	private function count_links( $internal ) {
		$home  = home_url();
		$count = 0;

		if ( preg_match_all( '/href=["\']([^"\']+)/i', $this->content(), $matches ) ) {
			foreach ( $matches[1] as $url ) {
				$is_internal = ( 0 === strpos( $url, $home ) ) || ( 0 === strpos( $url, '/' ) );
				if ( $internal && $is_internal ) {
					$count++;
				} elseif ( ! $internal && 0 === strpos( $url, 'http' ) && 0 !== strpos( $url, $home ) ) {
					$count++;
				}
			}
		}

		return $count;
	}
}
