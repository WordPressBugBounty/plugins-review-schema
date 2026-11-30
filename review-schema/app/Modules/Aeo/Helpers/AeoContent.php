<?php
/**
 * Content parsing helpers shared by the AEO criteria.
 *
 * Pulls answer-oriented signals (sections, paragraphs, sentences, questions,
 * lists/tables) out of rendered post HTML. Kept stateless so every criterion
 * can reuse the same parsing without side effects.
 *
 * @package Rtrs\Modules\Aeo\Helpers
 * @since   1.0.0
 */

namespace Rtrs\Modules\Aeo\Helpers;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AeoContent
 */
class AeoContent {

	/**
	 * Sentence boundary: terminal punctuation, optionally followed by a closing
	 * quote or bracket (e.g. a sentence that ends inside quotes — `…effect."`),
	 * then whitespace. Without the quote/bracket allowance the splitter never
	 * breaks after `."` / `?"` and merges every following sentence into one
	 * giant "sentence" (which then trips the too-long-sentence check).
	 */
	const FAQ_TITLE = '/\\b(?:frequently asked questions|faqs?|common questions|questions (?:and|&) answers|q ?& ?a)\\b/i';

	const SENTENCE_BOUNDARY = '/(?<=[.!?]|[.!?]["\')\]\x{201D}\x{2019}])\s+/u';

	/**
	 * Split content into heading-led sections.
	 *
	 * Each section pairs an H2-H6 heading with the paragraph that immediately
	 * follows it (the candidate "direct answer").
	 *
	 * @param string $html Rendered post HTML.
	 * @return array[] List of [ 'heading', 'level', 'first_para', 'first_para_words', 'is_faq' ].
	 */
	public static function sections( $html ) {
		$sections = [];

		foreach ( self::heading_blocks( (string) $html ) as $block ) {
			$body_html  = $block['body'];
			$first_para = self::first_paragraph( $body_html );

			$sections[] = [
				'heading'          => self::clean_text( $block['text'] ),
				'level'            => $block['level'],
				'first_para'       => $first_para,
				'first_para_words' => '' !== $first_para ? \Rtrs\Helpers\Functions::count_words( $first_para ) : 0,
				'body'             => self::clean_text( $body_html ),
				'is_faq'           => self::is_faq_heading( $block['open'] ),
				// D22: Q&A markup makes the heading a FAQ container only when nothing is
				// written before it (a section with its own answer, then an accordion, stays a section).
				'faq_markup'       => self::has_qa_markup( $body_html ) && '' === trim( self::clean_text( self::before_qa_markup( $body_html ) ) ),
			];
		}

		// A heading that introduces a FAQ block or Q&A list needs no lead answer
		// of its own: its answers are the questions below it.
		foreach ( $sections as $i => $section ) {
			$next = isset( $sections[ $i + 1 ] ) ? $sections[ $i + 1 ] : null;

			$sections[ $i ]['faq_container'] = (bool) preg_match( self::FAQ_TITLE, $section['heading'] )
				|| $section['faq_markup']
				|| ( '' === $section['body'] && null !== $next && ( ! empty( $next['is_faq'] ) || ( $next['level'] > $section['level'] && FaqSignals::is_question( $next['heading'] ) ) ) );
			unset( $sections[ $i ]['faq_markup'] );
		}

		return $sections;
	}

	/**
	 * H2-H6 headings with their text and the HTML that follows them, up to the
	 * next heading. Linear tag walk: a heading never extends past its own
	 * closing tag (a lazy scan to `</hN>` could run across later headings).
	 *
	 * Public (read-only) since 4.0.0: sections() is built from it, one entry
	 * per section in the same order.
	 *
	 * @param string $html Rendered post HTML.
	 * @return array[] List of [ 'level' => int, 'open' => opening tag, 'text' => inner HTML, 'body' => HTML after it ].
	 */
	public static function heading_blocks( $html ) {
		$parts  = preg_split( '#(<h[2-6]\b[^>]*+>|</h[2-6]\s*+>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$blocks = [];
		$cur    = null;
		$inside = false;
		foreach ( is_array( $parts ) ? $parts : [] as $part ) {
			if ( preg_match( '#^<h([2-6])\b#i', $part, $tag ) ) {
				// A heading that never closed is dropped (not a section).
				if ( null !== $cur && ! $inside ) {
					$blocks[] = $cur;
				}
				$cur    = [ 'level' => (int) $tag[1], 'open' => $part, 'text' => '', 'body' => '' ];
				$inside = true;
			} elseif ( $inside && preg_match( '#^</h[2-6]#i', $part ) ) {
				$inside = false;
			} elseif ( null !== $cur ) {
				$cur[ $inside ? 'text' : 'body' ] .= $part;
			}
		}
		if ( null !== $cur && ! $inside ) {
			$blocks[] = $cur;
		}

		return $blocks;
	}

	/**
	 * Inner HTML of every <tag>…</tag> element, found with plain string search
	 * (linear; no lazy regex scan to the closing tag).
	 *
	 * @param string $html  HTML.
	 * @param string $tag   Tag name, e.g. 'p'.
	 * @param int    $limit Maximum elements to return (0 = all).
	 * @return string[]
	 */
	public static function elements( $html, $tag, $limit = 0 ) {
		$html  = (string) $html;
		$out   = [];
		$from  = 0;
		$close = '</' . $tag;
		while ( false !== ( $start = self::tag_pos( $html, $tag, $from ) ) ) {
			$gt = strpos( $html, '>', $start );
			if ( false === $gt ) {
				break;
			}
			$end = self::close_pos( $html, $tag, $gt );
			if ( false === $end ) {
				break;
			}
			$out[] = substr( $html, $gt + 1, $end - $gt - 1 );
			if ( $limit && count( $out ) >= $limit ) {
				break;
			}
			$from = $end + strlen( $close );
		}

		return $out;
	}

	/**
	 * Position of the next closing </tag (followed by '>' or whitespace).
	 *
	 * @param string $html   HTML.
	 * @param string $tag    Tag name.
	 * @param int    $offset Start offset.
	 * @return int|false
	 */
	public static function close_pos( $html, $tag, $offset ) {
		$needle = '</' . $tag;
		$len    = strlen( $needle );
		while ( false !== ( $pos = stripos( $html, $needle, $offset ) ) ) {
			$next = substr( $html, $pos + $len, 1 );
			if ( '>' === $next || ( '' !== $next && ctype_space( $next ) ) ) {
				return $pos;
			}
			$offset = $pos + $len;
		}

		return false;
	}

	/**
	 * Position of the next opening <tag (followed by '>', '/', or whitespace).
	 *
	 * @param string $html   HTML.
	 * @param string $tag    Tag name.
	 * @param int    $offset Start offset.
	 * @return int|false
	 */
	public static function tag_pos( $html, $tag, $offset ) {
		$needle = '<' . $tag;
		$len    = strlen( $needle );
		while ( false !== ( $pos = stripos( $html, $needle, $offset ) ) ) {
			$next = substr( $html, $pos + $len, 1 );
			if ( '' === $next || '>' === $next || '/' === $next || ctype_space( $next ) ) {
				return $pos;
			}
			$offset = $pos + $len;
		}

		return false;
	}

	/**
	 * Strip tags, decode HTML entities, and normalise whitespace.
	 *
	 * wp_strip_all_tags() removes tags but leaves entities like &nbsp; / &amp;
	 * intact, which then surface literally in labels (e.g. "3.&nbsp;Cooked") and
	 * skew word counts. Decoding + collapsing whitespace yields clean text.
	 *
	 * @param string $html Raw HTML fragment.
	 * @return string
	 */
	private static function clean_text( $html ) {
		// Block-aware strip (Functions::html_to_text(), no decode yet): paragraphs,
		// list items and <br> lines in one section are never glued ("here.Second").
		$text = Functions::html_to_text( AnalysisContext::strip_css( (string) $html ), false, false );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xC2\xA0", ' ', $text ); // U+00A0 non-breaking space.
		$text = preg_replace( '/\s+/', ' ', $text );

		return trim( (string) $text );
	}

	/**
	 * A section body's HTML before its first Q&A markup (D22); the whole body
	 * when there is none or the split fails.
	 *
	 * @param string $body_html Section HTML.
	 * @return string
	 */
	private static function before_qa_markup( $body_html ) {
		$html = (string) $body_html;
		$cut  = strlen( $html );
		// Plain string search (linear on any markup): the earliest Q&A tag or FAQ / accordion class.
		foreach ( [ '<details', '<summary', '<dl', '<dt' ] as $tag ) {
			$at = stripos( $html, $tag );
			if ( false !== $at && $at < $cut ) {
				$cut = $at;
			}
		}
		foreach ( [ 'rtrs-faq-question-text', 'schema-faq-question', 'rank-math-question', 'rtrs-faq', 'e-n-accordion', 'elementor-accordion', 'elementor-widget-n-accordion', 'elementor-widget-accordion' ] as $class ) {
			$at = stripos( $html, $class );
			if ( false !== $at && $at < $cut ) {
				$lt  = strrpos( substr( $html, 0, $at ), '<' );
				$cut = false === $lt ? $at : $lt;
			}
		}

		return substr( $html, 0, $cut );
	}

	/**
	 * Whether a section body holds Q&A markup: an accordion (<details> with a
	 * <summary>), a definition list, or a FAQ block (SchemaEngine AI, Yoast,
	 * Rank Math).
	 *
	 * @param string $body_html Section HTML.
	 * @return bool
	 */
	private static function has_qa_markup( $body_html ) {
		return (bool) preg_match( '/<summary\b|<dt\b|\b(?:rtrs-faq-question-text|schema-faq-question|rank-math-question)\b/i', (string) $body_html );
	}

	/**
	 * Whether a heading belongs to a generated FAQ block.
	 *
	 * The plugin's FAQ blocks render the question as
	 * <h3 class="rtrs-faq-question-text">. FAQ answers are intentionally concise
	 * Q&A and carry FAQPage schema, so they are scored under a gentler rule.
	 *
	 * @param string $heading_tag Full heading element (open tag, text, close tag).
	 * @return bool
	 */
	private static function is_faq_heading( $heading_tag ) {
		return false !== stripos( (string) $heading_tag, 'rtrs-faq-question-text' );
	}

	/**
	 * Extract the first answer paragraph from a section body.
	 *
	 * Prefers a real <p>; falls back to the first sentence of the stripped body.
	 *
	 * @param string $body_html Section HTML (between two headings).
	 * @return string
	 */
	private static function first_paragraph( $body_html ) {
		$first = self::elements( $body_html, 'p', 1 );
		if ( $first ) {
			return self::clean_text( $first[0] );
		}

		$text = self::clean_text( (string) $body_html );
		if ( '' === $text ) {
			return '';
		}

		$parts = preg_split( self::SENTENCE_BOUNDARY, $text, 2 );
		return isset( $parts[0] ) ? trim( $parts[0] ) : $text;
	}

	/**
	 * All body paragraphs as plain text.
	 *
	 * @param string $html Rendered post HTML.
	 * @return string[]
	 */
	public static function paragraphs( $html ) {
		$paragraphs = [];

		foreach ( self::elements( $html, 'p' ) as $paragraph ) {
			$text = self::clean_text( $paragraph );
			if ( '' !== $text ) {
				$paragraphs[] = $text;
			}
		}

		return $paragraphs;
	}

	/**
	 * Split plain text into sentences.
	 *
	 * @param string $text Plain text.
	 * @return string[]
	 */
	public static function sentences( $text ) {
		$text = self::clean_text( (string) $text );
		if ( '' === $text ) {
			return [];
		}

		$parts = preg_split( self::SENTENCE_BOUNDARY, $text );

		return array_values(
			array_filter(
				array_map( 'trim', (array) $parts ),
				static function ( $sentence ) {
					return '' !== $sentence;
				}
			)
		);
	}

	/**
	 * Whether a string reads as a question.
	 *
	 * True when it ends with "?" or opens with a common interrogative word.
	 *
	 * @param string $text Heading or sentence.
	 * @return bool
	 */
	public static function is_question( $text ) {
		$text = self::clean_text( (string) $text );
		if ( '' === $text ) {
			return false;
		}

		if ( '?' === substr( $text, -1 ) ) {
			return true;
		}

		$first   = strtolower( (string) strtok( $text, " \t\n" ) );
		$openers = [ 'who', 'what', 'when', 'where', 'why', 'how', 'which', 'can', 'does', 'do', 'is', 'are', 'should', 'will', 'could', 'would', 'has', 'have' ];

		return in_array( $first, $openers, true );
	}

	/**
	 * Whether the content contains a bullet or numbered list.
	 *
	 * @param string $html Rendered post HTML.
	 * @return bool
	 */
	public static function has_list( $html ) {
		return (bool) preg_match( '/<(ul|ol)\b/i', (string) $html );
	}

	/**
	 * Whether the content contains a table.
	 *
	 * @param string $html Rendered post HTML.
	 * @return bool
	 */
	public static function has_table( $html ) {
		return (bool) preg_match( '/<table\b/i', (string) $html );
	}

	/**
	 * Whether the content contains a numbered (ordered) list.
	 *
	 * Ordered lists signal step-by-step "how to" answers, which answer engines
	 * lift as list snippets.
	 *
	 * @param string $html Rendered post HTML.
	 * @return bool
	 */
	public static function has_ordered_list( $html ) {
		return (bool) preg_match( '/<ol\b/i', (string) $html );
	}

	/**
	 * Whether the content contains a definition list (<dl>).
	 *
	 * Definition lists are a valid, machine-readable Q&A structure.
	 *
	 * @param string $html Rendered post HTML.
	 * @return bool
	 */
	public static function has_definition_list( $html ) {
		// Require a real term + description pair — a bare or styling-only <dl>
		// (no <dt>/<dd>) is not a machine-readable Q&A structure.
		$html = (string) $html;
		$dl   = self::tag_pos( $html, 'dl', 0 );
		$dt   = false === $dl ? false : self::tag_pos( $html, 'dt', $dl );

		return false !== $dt && false !== self::tag_pos( $html, 'dd', $dt );
	}

	/**
	 * Whether the content contains a generated FAQ block.
	 *
	 * The plugin's FAQ blocks render each question with the
	 * `rtrs-faq-question-text` class and emit FAQPage schema, so their presence
	 * is a strong structured-Q&A signal.
	 *
	 * @param string $html Rendered post HTML.
	 * @return bool
	 */
	public static function has_faq_block( $html ) {
		// Require the class on an actual FAQ question *heading* element — not the
		// bare class string, which can appear in inline CSS, escaped text, or an
		// empty/removed block and would otherwise falsely report a FAQ.
		return (bool) preg_match( '/<h[1-6]\b[^>]*\brtrs-faq-question-text\b/i', (string) $html );
	}

	/**
	 * Whether an answer opening is self-contained (not pronoun-led).
	 *
	 * Answer engines quote sentences out of context, so a lead that opens with a
	 * bare pronoun ("It", "This", "They") loses its subject when lifted. Returns
	 * false only when the first word is such a pronoun.
	 *
	 * @param string $text Answer/lead text.
	 * @return bool
	 */
	public static function is_self_contained( $text ) {
		$text = self::clean_text( (string) $text );
		if ( '' === $text ) {
			return true;
		}

		$first = strtolower( (string) strtok( $text, " \t\n" ) );
		$first = preg_replace( '/[^a-z]/', '', (string) $first );

		$pronouns = [ 'it', 'this', 'that', 'they', 'these', 'those', 'he', 'she', 'there', 'them', 'its', 'their' ];

		return '' !== $first && ! in_array( $first, $pronouns, true );
	}

	/**
	 * Whether a sentence reads as passive voice.
	 *
	 * Heuristic: a "to be" verb followed (optionally past an adverb) by a word
	 * ending in "-ed" or "-en" (e.g. "was written", "is carefully reviewed").
	 * Passive answers sound clunky when read aloud by voice assistants.
	 *
	 * @param string $sentence Sentence text.
	 * @return bool
	 */
	public static function is_passive( $sentence ) {
		$sentence = self::clean_text( (string) $sentence );

		return (bool) preg_match( '/\b(?:is|are|was|were|be|been|being)\b\s+(?:\w+ly\s+)?\w+(?:ed|en)\b/i', $sentence );
	}
}
