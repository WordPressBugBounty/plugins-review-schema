<?php
/**
 * Shared FAQ detection signals for the AEO FAQ criteria.
 *
 * Detects, once per post, whether a page has visible FAQ content, FAQPage
 * schema, and how many Q&A pairs it carries — pulling from the plugin FAQ block,
 * a definition list, the metabox FAQ (_rtrs_faqpage_data) and the AI FAQ schema
 * (_aise_schema_data). Used by FaqPresenceCriterion and FaqCoverageCriterion so
 * the two independent criteria score from one consistent source.
 *
 * @package Rtrs\Modules\Aeo\Helpers
 * @since   1.0.0
 */

namespace Rtrs\Modules\Aeo\Helpers;

use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqSignals
 */
class FaqSignals {

	/**
	 * Detect FAQ signals for a post.
	 *
	 * "schema" means a FAQPage prints for the page (F1): SchemaEngine AI's for
	 * the visible FAQ, or a third party's own for its FAQ block or accordion —
	 * not that something is stored. state says what the post's FAQ is
	 * (FaqSources::locate()): section (a FAQ written as headings), faq (a
	 * visible FAQ), hidden (a saved FAQ that is not shown; never a mirror) or
	 * none. A saved FAQ that mirrors the FAQ block or accordion never counts.
	 *
	 * @param AnalysisContext $context Per-post content context.
	 * @return array{content:bool,schema:bool,pairs:int,questions:string[],repeats:array[],state:string,product:bool} FAQ signal set.
	 */
	public static function detect( AnalysisContext $context ) {
		$html    = $context->content();
		$post_id = $context->post_id();
		$post    = $post_id ? get_post( $post_id ) : null;
		$rows    = $post instanceof \WP_Post ? FaqSources::locate( $post, $context->faq_live_content() ) : [];

		// Visible FAQ content: the plugin FAQ block (also emits FAQPage schema) or
		// a real definition list (HTML only — carries no schema).
		$has_faq_block = AeoContent::has_faq_block( $html );
		$has_dl        = AeoContent::has_definition_list( $html );

		// FAQ sources (task 4b.2: FAQPage prints only for a visible FAQ, one per
		// page — FaqSources). Stored sources count toward pairs; they count as
		// content only when they are on the page: the saved FAQ through the
		// analysed HTML (AnalysisContext adds it only while it is shown), a
		// Schema-tab row while its questions are in the text; Elementor / Divi
		// accordions and Yoast / Rank Math FAQ blocks are on the page. FAQPage
		// inside AI schema never prints (FAQs are saved with save-faq), so it
		// is not counted.
		$meta_questions      = $post_id && ! FaqSources::is_mirror( $post_id ) ? self::meta_faq_questions( $post_id ) : [];
		$trad_questions      = self::traditional_faq_questions( $post_id );
		$elementor_questions = self::elementor_faq_questions( $post_id );
		$divi_questions      = self::divi_faq_questions( $post_id );
		$block_questions     = $post_id ? FaqSources::third_party_block_questions( $post_id ) : [];
		$trad_visible        = $post_id && [] !== FaqSources::visible_tab_rows( $post_id );

		$meta_pairs      = count( $meta_questions );
		$trad_pairs      = count( $trad_questions );
		$elementor_pairs = count( $elementor_questions );
		$divi_pairs      = count( $divi_questions );
		$block_pairs     = count( $block_questions );

		// Plugin FAQ block question headings (class-scoped to
		// `rtrs-faq-question-text`, never arbitrary article headings).
		$faq_heading_questions = [];
		foreach ( $context->headings() as $heading ) {
			if ( ! empty( $heading['is_faq'] ) && ! empty( $heading['text'] ) ) {
				$faq_heading_questions[] = $heading['text'];
			}
		}

		// Manually-written FAQ pairs in the content — a question-shaped heading
		// followed by an answer paragraph, anywhere on the page. Counted like any
		// other FAQ, but carries NO FAQPage schema on its own.
		// D22: a question asked twice (a section heading repeating an accordion question,
		// in slightly different words) counts once; the repeats are reported.
		$content_unique    = self::dedupe( self::content_faq_questions( $html ) );
		$content_questions = $content_unique['unique'];
		$content_pairs     = count( $content_questions );

		// Schema: a FAQPage prints for the page (F1; FaqSources::locate()); a bare
		// <dl>, a manual content FAQ or a hidden saved FAQ prints none. Without a
		// post (raw HTML), the FAQ block in it emits FAQPage.
		// With the Schema module off nothing outputs FAQPage, so nothing is credited as schema.
		$prints      = $post instanceof \WP_Post ? (bool) array_filter( array_column( $rows, 'faqpage' ) ) : $has_faq_block;
		$has_schema  = $prints && \Rtrs\Helpers\Functions::schema_enabled();
		$on_page     = $has_faq_block || $trad_visible || $elementor_pairs > 0 || $divi_pairs > 0 || $block_pairs > 0;
		$has_content = $on_page || $has_dl || $content_pairs > 0;

		// Coverage counts the largest single FAQ source (schema sources or the
		// manual content FAQ) — pairs are not summed across sources.
		$pairs = max(
			count( $faq_heading_questions ),
			$meta_pairs,
			$trad_pairs,
			$elementor_pairs,
			$divi_pairs,
			$block_pairs,
			$content_pairs
		);

		// Surface the question texts from the richest text-bearing source so the
		// report can list exactly which Q&A pairs were counted.
		$questions = self::richest( [
			$faq_heading_questions,
			$meta_questions,
			$trad_questions,
			$elementor_questions,
			$divi_questions,
			$block_questions,
			$content_questions,
		] );

		return [
			'content'   => $has_content,
			'schema'    => $has_schema,
			'pairs'     => $pairs,
			'questions' => $questions,
			'repeats'   => $content_unique['repeats'],
			'state'     => self::state( $rows ),
			'product'   => $post instanceof \WP_Post && 'product' === $post->post_type && class_exists( 'WooCommerce' ),
		];
	}

	/**
	 * What the post's FAQ is, from its FaqSources::locate() rows: section (a
	 * FAQ section written as headings), faq (a visible FAQ), hidden (a saved
	 * FAQ that is not shown and is not a mirror) or none.
	 *
	 * @param array[] $rows locate() rows.
	 * @return string
	 */
	private static function state( array $rows ) {
		$state = 'none';
		foreach ( $rows as $row ) {
			if ( FaqSources::CONTENT_SECTION === $row['source'] ) {
				return 'section';
			}
			if ( 'none' !== $row['source'] && ! empty( $row['visible'] ) ) {
				$state = 'faq';
			} elseif ( 'saved_faq' === $row['source'] && empty( $row['mirror'] ) && 'none' === $state ) {
				$state = 'hidden';
			}
		}

		return $state;
	}

	/**
	 * Words that don't change what a question asks (D22).
	 */
	const QUESTION_FILLER = [ 'a', 'an', 'the', 'do', 'does', 'did', 'i', 'you', 'we', 'my', 'your', 'our', 'should', 'can', 'could', 'would', 'to' ];

	/**
	 * A question's comparison key (D22, no AI): entities decoded, lower case,
	 * punctuation removed, filler words (QUESTION_FILLER) dropped, a simple
	 * plural made singular ("ferns" → "fern", "varieties" → "variety").
	 *
	 * @param string $text Question.
	 * @return string[] Key words.
	 */
	public static function question_key( $text ) {
		$text  = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$words = [];
		foreach ( (array) preg_split( '/\s+/u', trim( (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text ) ) ) as $word ) {
			if ( '' === $word || in_array( $word, self::QUESTION_FILLER, true ) ) {
				continue;
			}
			if ( preg_match( '/^(.{2,})ies$/u', $word, $m ) ) {
				$word = $m[1] . 'y';
			} elseif ( preg_match( '/^(.{3,}[^s])s$/u', $word, $m ) ) {
				$word = $m[1];
			}
			$words[] = $word;
		}

		return $words;
	}

	/**
	 * Questions with repeats removed (D22): two questions are the same when
	 * their keys (question_key()) are equal, or when one key's words are all
	 * in the other, both have at least 3 words and they differ by at most one
	 * word ("When should I repot ferns?" / "When do you repot an indoor
	 * fern?"). The first one is kept.
	 *
	 * @param string[] $questions Questions in document order.
	 * @return array{unique:string[],repeats:array[]} repeats: [ [ kept, repeat ], … ].
	 */
	public static function dedupe( array $questions ) {
		// Bounded work on any page: coverage is full long before 200 questions.
		$questions = array_slice( array_values( $questions ), 0, 200 );
		$kept      = [];
		$keys    = [];
		$repeats = [];
		foreach ( $questions as $question ) {
			$key  = self::question_key( $question );
			$same = null;
			foreach ( $keys as $i => $other ) {
				$small = count( $key ) <= count( $other ) ? $key : $other;
				$big   = count( $key ) <= count( $other ) ? $other : $key;
				if ( $key === $other || ( count( $small ) >= 3 && ! array_diff( $small, $big ) && count( $big ) - count( $small ) <= 1 ) ) {
					$same = $i;
					break;
				}
			}
			if ( null === $same ) {
				$kept[] = $question;
				$keys[] = $key;
			} else {
				$repeats[] = [ $kept[ $same ], $question ];
			}
		}

		return [
			'unique'  => $kept,
			'repeats' => $repeats,
		];
	}

	/**
	 * Manually-written FAQ pairs in the content: a question-shaped heading
	 * (h2-h6) immediately followed by an answer paragraph, or an accordion item
	 * (<details> whose <summary> is a question, with answer text). Excludes the
	 * plugin's own FAQ-block headings (counted separately) so nothing is
	 * double-counted.
	 *
	 * @param string $html Rendered post HTML.
	 * @return string[] Question texts, in document order.
	 */
	private static function content_faq_questions( $html ) {
		if ( '' === (string) $html ) {
			return [];
		}

		$questions = [];
		// Question-shaped heading (h2-h6) immediately followed by its answer.
		// Linear heading walk: a heading never spans into the next one (a lazy
		// scan to `</hN>` ran past a heading without a following <p> and
		// swallowed every Q&A pair up to the next same-level heading). The
		// answer may sit in wrapper <div>s (Rank Math FAQ block) and may be a list.
		$parts = preg_split( '#(<h[2-6]\b[^>]*+>|</h[2-6]\s*+>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts = is_array( $parts ) ? $parts : [];
		$open  = null;
		$text  = '';
		foreach ( $parts as $i => $part ) {
			if ( preg_match( '#^<h[2-6]\b#i', $part ) ) {
				$open = $part;
				$text = '';
			} elseif ( null !== $open && preg_match( '#^</h[2-6]#i', $part ) ) {
				// Skip the plugin FAQ block's own question headings.
				if ( false === stripos( $open, 'rtrs-faq-question-text' ) ) {
					$question = trim( wp_strip_all_tags( $text ) );
					$answer   = self::lead_answer( isset( $parts[ $i + 1 ] ) ? $parts[ $i + 1 ] : '' );
					// A Rank Math FAQ question is a question by definition.
					$faq_item = false !== stripos( $open, 'rank-math-question' );
					if ( '' !== $question && '' !== $answer && ( $faq_item || self::is_question( $question ) ) ) {
						$questions[] = $question;
					}
				}
				$open = null;
			} elseif ( null !== $open ) {
				$text .= $part;
			}
		}

		// Yoast FAQ block: <strong class="schema-faq-question"> + <p class="schema-faq-answer">.
		// Linear tag split (no lazy scan to a closing tag on hostile markup).
		if ( false !== stripos( $html, 'schema-faq-question' ) ) {
			// Plain tags with possessive quantifiers (one pass per tag); the class is
			// checked in PHP so the pattern never backtracks over a tag.
			$parts = preg_split( '#(<strong\b[^>]*+>|</strong>|<p\b[^>]*+>|</p>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
			$state = '';
			$q     = '';
			$a     = '';
			foreach ( is_array( $parts ) ? $parts : [] as $part ) {
				if ( preg_match( '#^<strong\b#i', $part ) && false !== stripos( $part, 'schema-faq-question' ) ) {
					$state = 'q';
					$q     = '';
				} elseif ( '</strong>' === strtolower( $part ) && 'q' === $state ) {
					$state = 'between';
				} elseif ( 'between' === $state && preg_match( '#^<p\b#i', $part ) && false !== stripos( $part, 'schema-faq-answer' ) ) {
					$state = 'a';
					$a     = '';
				} elseif ( '</p>' === strtolower( $part ) && 'a' === $state ) {
					$question = trim( wp_strip_all_tags( $q ) );
					if ( '' !== $question && '' !== trim( wp_strip_all_tags( $a ) ) ) {
						$questions[] = $question;
					}
					$state = '';
				} elseif ( 'q' === $state ) {
					$q .= $part;
				} elseif ( 'a' === $state ) {
					$a .= $part;
				} elseif ( 'between' === $state && '' !== trim( wp_strip_all_tags( $part ) ) ) {
					$state = ''; // Text between question and answer: not a Yoast pair.
				}
			}
		}

		// Accordion FAQ (core Details block and similar): the question is the
		// summary, the answer is the rest of the item.
		// Linear tag split (no lazy scan to a closing tag on hostile markup).
		$parts = preg_split( '#(</?(?:details|summary)\b[^>]*+>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$item  = null; // [ 'q' => summary text, 'a' => answer text, 'in_q' => bool ] while inside <details>.
		foreach ( is_array( $parts ) ? $parts : [] as $part ) {
			if ( preg_match( '#^<(/?)(details|summary)\b#i', $part, $tag ) ) {
				$close = '/' === $tag[1];
				if ( 'details' === strtolower( $tag[2] ) ) {
					if ( ! $close ) {
						$item = [ 'q' => '', 'a' => '', 'in_q' => false ];
					} elseif ( null !== $item ) {
						$question = trim( wp_strip_all_tags( $item['q'] ) );
						$answer   = trim( wp_strip_all_tags( $item['a'] ) );
						if ( '' !== $question && '' !== $answer && self::is_question( $question ) ) {
							$questions[] = $question;
						}
						$item = null;
					}
				} elseif ( null !== $item ) {
					$item['in_q'] = ! $close;
				}
			} elseif ( null !== $item ) {
				$item[ $item['in_q'] ? 'q' : 'a' ] .= $part;
			}
		}

		return $questions;
	}

	/**
	 * Text of the element that opens a heading's following HTML, when it is an
	 * answer (<p>, list or <div>, optionally inside wrapper <div>s). '' when
	 * anything else comes first (an image, a quote, another block).
	 *
	 * @param string $html HTML after a heading, up to the next heading.
	 * @return string
	 */
	private static function lead_answer( $html ) {
		// Step through leading whitespace and wrapper <div>s one tag at a time
		// (anchored, possessive): linear, and never hits a PCRE stack or
		// recursion limit however deep the wrappers go.
		$html = (string) $html;
		$pos  = 0;
		$divs = 0;
		while ( true ) {
			$pos += strspn( $html, " \t\r\n", $pos );
			if ( ! preg_match( '#\G<div\b[^>]*+>#i', $html, $m, 0, $pos ) ) {
				break;
			}
			$pos += strlen( $m[0] );
			++$divs;
		}
		if ( preg_match( '#\G<(p|ul|ol|div)\b[^>]*+>#i', $html, $m, 0, $pos ) ) {
			$tag   = strtolower( $m[1] );
			$start = $pos + strlen( $m[0] );
		} elseif ( $divs > 0 ) {
			// The last wrapper <div> holds the answer text itself (Rank Math).
			$tag   = 'div';
			$start = $pos;
		} else {
			return '';
		}
		$end = AeoContent::close_pos( $html, $tag, $start );
		$end = false === $end ? strlen( $html ) : $end;

		return trim( wp_strip_all_tags( substr( $html, $start, $end - $start ) ) );
	}


	/**
	 * Whether a heading reads as a real question. Ends with '?', or is phrased
	 * as one: an interrogative followed by a verb or quantity ("What is …",
	 * "How do I …", "How long …"), or an auxiliary followed by a subject
	 * ("Can I …", "Is it …"). Section titles that merely open with such a word
	 * ("How We Tested", "What You Need", "How to Choose") are not questions.
	 *
	 * @param string $text Heading text.
	 * @return bool
	 */
	public static function is_question( $text ) {
		$text = trim( (string) $text );

		return (bool) (
			preg_match( '/\?\s*$/', $text )
			|| preg_match( '/^(who|what|when|where|why|how|which)\s+(is|are|was|were|do|does|did|can|could|should|would|will|has|have|much|many|long|often|old|far)\b/i', $text )
			|| preg_match( '/^(can|could|does|do|did|is|are|should|will|would|has|have)\s+(i|you|we|it|they|my|your|our|the|a|an|this|that|there)\b/i', $text )
		);
	}

	/**
	 * Return the longest of several question lists (the source that found the
	 * most Q&A pairs), sanitized and capped for display.
	 *
	 * @param array[] $lists Candidate question-string lists.
	 * @return string[]
	 */
	private static function richest( array $lists ) {
		$best = [];
		foreach ( $lists as $list ) {
			if ( count( $list ) > count( $best ) ) {
				$best = $list;
			}
		}

		// No cap — the listed questions must always match the "N found" count so
		// every counted Q&A pair is shown.
		$clean = [];
		foreach ( $best as $question ) {
			$question = trim( wp_strip_all_tags( (string) $question ) );
			if ( '' !== $question ) {
				$clean[] = $question;
			}
		}

		return $clean;
	}

	/**
	 * Question texts saved in the metabox / AI FAQ meta.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private static function meta_faq_questions( $post_id ) {
		$data = $post_id ? get_post_meta( $post_id, '_rtrs_faqpage_data', true ) : '';
		if ( ! is_array( $data ) ) {
			return [];
		}

		$questions = [];
		foreach ( $data as $item ) {
			if ( is_array( $item ) && ! empty( $item['question'] ) && ! empty( $item['answer'] ) ) {
				$questions[] = $item['question'];
			}
		}

		return $questions;
	}

	/**
	 * Question texts from the traditional schema tab.
	 *
	 * The FAQ rich-snippet type stores its rows in `rtrs_faq_schema` (each
	 * { status, faqs: [ { ques, ans } ] }), printed with Override on and `faq`
	 * in `_rtrs_rich_snippet_cat` (FaqSources::tab_rows()). The largest row
	 * counts (one FAQPage per page).
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private static function traditional_faq_questions( $post_id ) {
		$best = [];
		foreach ( $post_id ? FaqSources::tab_rows( $post_id ) : [] as $questions ) {
			if ( count( $questions ) > count( $best ) ) {
				$best = $questions;
			}
		}

		return $best;
	}

	/**
	 * Question texts from an Elementor accordion FAQ with the schema toggle on.
	 *
	 * Parses `_elementor_data` for the real question titles so coverage reflects
	 * the actual number of Q&A pairs, not a nominal estimate. Only accordions
	 * with the plugin's "Enable FAQ Schema" toggle are counted — the same ones
	 * that emit FAQPage structured data.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private static function elementor_faq_questions( $post_id ) {
		if ( ! $post_id || ! class_exists( '\Rtrs\Modules\Schema\Hooks\ElementorFaq' ) ) {
			return [];
		}

		return \Rtrs\Modules\Schema\Hooks\ElementorFaq::get_faq_questions( $post_id );
	}

	/**
	 * Question texts from a Divi accordion with the "Enable FAQ Schema" toggle on.
	 *
	 * Same pairs DiviFaq emits as FAQPage (empty, duplicate, placeholder and
	 * dynamic-content items excluded).
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private static function divi_faq_questions( $post_id ) {
		if ( ! $post_id || ! class_exists( '\Rtrs\Modules\Schema\Hooks\DiviFaq' ) ) {
			return [];
		}

		return \Rtrs\Modules\Schema\Hooks\DiviFaq::get_faq_questions( $post_id );
	}
}
