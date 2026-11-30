<?php
/**
 * Content parsing helpers shared by the GEO criteria.
 *
 * Pulls "citability" signals (named entities, outbound authority links) out of
 * rendered post HTML for the Generative Engine Optimization channel. Kept
 * stateless so every criterion can reuse the same parsing without side effects.
 *
 * @package Rtrs\Modules\Geo\Helpers
 * @since   1.0.0
 */

namespace Rtrs\Modules\Geo\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GeoContent
 */
class GeoContent {

	/**
	 * Words that should never start (or stand in for) a named entity.
	 *
	 * Sentence-initial capitalized words and common headers would otherwise be
	 * mistaken for proper nouns.
	 *
	 * @var string[]
	 */
	const NOISE_WORDS = [
		'The', 'This', 'That', 'These', 'Those', 'A', 'An', 'And', 'But', 'Or',
		'For', 'Nor', 'So', 'Yet', 'If', 'When', 'While', 'Because', 'Although',
		'Our', 'Your', 'Their', 'His', 'Her', 'Its', 'My', 'We', 'You', 'They',
		'It', 'He', 'She', 'How', 'What', 'Why', 'Where', 'Who', 'Which',
	];

	/**
	 * Generic section words ("FAQs", "Step Two", "Tips") that are never names:
	 * in the stoplist, never a camel-case name, and never the first word of a
	 * multi-word name.
	 */
	const SECTION_WORDS = [ 'FAQ', 'FAQs', 'Step', 'Steps', 'Tip', 'Tips' ];

	/**
	 * Number words that follow a section word ("Step One", "Tip Three"): part
	 * of the section label, never the start of a name.
	 */
	const NUMBER_WORDS = [
		'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
		'First', 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth', 'Seventh', 'Eighth', 'Ninth', 'Tenth',
	];

	/**
	 * Function words that never appear inside a real name. A capitalized run
	 * containing one ("Which One Is Best", "Free Version You") is a title-cased
	 * clause or fragment, not an entity.
	 */
	const CLAUSE_WORDS = [
		'Is', 'Are', 'Was', 'Were', 'Be', 'Been', 'Am', 'Do', 'Does', 'Did', 'Has', 'Have', 'Had',
		'Can', 'Could', 'Will', 'Would', 'Should', 'Shall', 'May', 'Might', 'Must', 'Not',
		'You', 'Your', 'We', 'Our', 'Us', 'I', 'Me', 'My', 'It', 'Its', 'They', 'Them', 'Their',
		'He', 'Him', 'His', 'She', 'Her', 'Here', 'There', 'Very', 'Really', 'Just', 'Also', 'Only',
	];

	/**
	 * Distinct named entities in rendered HTML, for the Named Entities criterion.
	 *
	 * Stricter than a plain capitalised-run match: headings are left out (Title Case turns their
	 * words into false names and runs them into the next sentence: "How We
	 * Tested" + "Each builder" → "Tested Each"); other block elements
	 * (paragraphs, list items, table cells, summaries) are separate sentences; a
	 * capitalized word that only opens a sentence is not part of a
	 * name; runs containing function words are clauses ("One Is Best"); and runs
	 * whose every word is also used in lowercase on the page ("Good Read") are
	 * ordinary words, not names.
	 *
	 * @param string $html  Rendered post HTML.
	 * @param string $title Post title (a camel-case name in it counts once).
	 * @return string[] Distinct entity phrases in first-seen order.
	 */
	public static function named_entities( $html, $title = '' ) {
		// Headings are Title Case, so every word looks like a name: leave them out
		// (names in a heading normally recur in the body). UI references are left
		// out the same way: bold / code / keyboard / button / label text ("Click
		// Save", "Template Type: …") and link text that reads like a title (a
		// linked article "How to Display Product Badges for New Arrivals").
		// Linear tag split (no lazy scan to a closing tag on hostile markup).
		$parts = preg_split( '#(</?(?:h[1-6]|strong|b|code|kbd|samp|button|label|a)\b[^>]*+>)#i', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html      = '';
		$depth     = 0;
		$heading   = 0;
		$link      = null;
		$highlight = (string) $title . "\n"; // Title, heading and link text (for camel-case names).
		foreach ( is_array( $parts ) ? $parts : [] as $part ) {
			if ( preg_match( '#^<(/?)(h[1-6]|strong|b|code|kbd|samp|button|label|a)\b#i', $part, $tag ) ) {
				if ( 'a' === strtolower( $tag[2] ) ) {
					if ( '/' !== $tag[1] ) {
						$link = '';
					} elseif ( null !== $link ) {
						$is_title   = self::is_title_text( $link );
						$html      .= $is_title ? "\n" : $link;
						$highlight .= $is_title ? '' : $link . "\n";
						$link       = null;
					}
					continue;
				}
				if ( 'h' === strtolower( $tag[2][0] ) ) {
					$heading    = '/' === $tag[1] ? max( 0, $heading - 1 ) : $heading + 1;
					$highlight .= "\n";
				}
				$depth = '/' === $tag[1] ? max( 0, $depth - 1 ) : $depth + 1;
				$html .= "\n";
			} elseif ( $heading > 0 ) {
				$highlight .= $part;
			} elseif ( 0 === $depth ) {
				if ( null !== $link ) {
					$link .= $part;
				} else {
					$html .= $part;
				}
			}
		}
		if ( null !== $link ) {
			$html .= $link;
		}
		$html = preg_replace( '#<br\s*/?>|</(?:p|li|td|th|dt|dd|summary|figcaption|blockquote|caption|div|section|article)>#i', "$0\n", (string) $html );
		$text = wp_strip_all_tags( \Rtrs\Modules\Seo\Analysis\AnalysisContext::strip_css( (string) $html ) );
		$text = str_replace( "\xC2\xA0", ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		// Words the page also uses in lowercase are ordinary words.
		$lower = [];
		if ( preg_match_all( '/\b[a-z][a-z\'-]*\b/', $text, $m ) ) {
			$lower = array_fill_keys( $m[0], true );
		}

		// Short quoted labels ("Buy Now", "Men") are UI text, not names.
		$text = (string) preg_replace( '/[\x{201C}"\x{2018}][^\x{201C}\x{201D}"\x{2018}\x{2019}\n]{1,60}+[\x{201D}"\x{2019}]/u', ' ', $text );

		$sentences = preg_split( '/(?<=[.!?:])\s+|\n+/u', $text );

		// Step-by-step UI instructions ("Click …", "Adjust spacing with Margin
		// Left") name settings and buttons: they are kept apart. A name in one
		// ("Choose Elementor") still counts when the page also uses it elsewhere.
		$verbs = array_fill_keys( self::ui_instruction_verbs(), true );
		$instr = [];
		if ( $verbs ) {
			$plain = [];
			foreach ( (array) $sentences as $sentence ) {
				if ( preg_match( '/^[^\p{L}]*+(\p{L}+)/u', (string) $sentence, $w ) && isset( $verbs[ strtolower( $w[1] ) ] ) ) {
					$instr[] = $sentence;
				} else {
					$plain[] = $sentence;
				}
			}
			$sentences = $plain;
		}

		// Capitalized words seen away from the start of a sentence: a
		// sentence-opening word only counts as part of a name if it also
		// appears capitalized mid-sentence.
		$mid_caps = self::mid_caps( (array) $sentences );

		$generic = array_fill_keys( self::generic_head_words(), true );
		$stop    = self::stop_keys();

		$seen     = []; // Phrase key => still only generic (dropped unless used 2+ times).
		$uses     = []; // Phrase key => number of runs.
		$entities = [];
		foreach ( $sentences as $sentence ) {
			$sentence = trim( $sentence );
			if ( '' === $sentence || ! preg_match_all( '/\b([A-Z][a-z]+(?:[^\S\n]+[A-Z][a-z]+)+)\b/u', $sentence, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $matches[1] as $match ) {
				$first = (string) current( preg_split( '/\s+/u', $match[0], 2 ) );
				$words = self::name_words( $match[0], $stop, 0 === $match[1] && ! isset( $mid_caps[ $first ] ) );
				if ( ! $words ) {
					continue;
				}
				// A run ending in a generic noun ("Admin Panel", "Choose File",
				// "Holiday Sale Menu", "Free Version") is a UI label or a
				// title-cased phrase, not a name — unless it reads as a brand:
				// used 2+ times, or listed next to a camel-case name ("Max Mega
				// Menu and UberMenu").
				// Decided after the loop, once every run has been counted (one pass).
				$is_generic = isset( $generic[ strtolower( (string) end( $words ) ) ] )
					&& ! self::beside_camel_case( $sentence, $match[1], strlen( $match[0] ) );
				$ordinary = true;
				foreach ( $words as $word ) {
					if ( ! isset( $lower[ strtolower( $word ) ] ) ) {
						$ordinary = false;
						break;
					}
				}
				if ( $ordinary ) {
					continue;
				}

				$phrase = implode( ' ', $words );
				$key    = strtolower( $phrase );
				$uses[ $key ] = isset( $uses[ $key ] ) ? $uses[ $key ] + 1 : 1;
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = $is_generic;
					$entities[]   = $phrase;
				} elseif ( ! $is_generic ) {
					$seen[ $key ] = false; // Also seen in a brand context.
				}
			}
		}

		// A generic-ending run stays only when it was used 2+ times.
		$entities = array_values(
			array_filter(
				$entities,
				static function ( $phrase ) use ( $seen, $uses ) {
					$key = strtolower( $phrase );
					return ! $seen[ $key ] || $uses[ $key ] >= 2;
				}
			)
		);

		$entities = array_merge( $entities, self::single_word_entities( $sentences, $entities, $lower, $instr ) );

		return array_merge( $entities, self::camel_case_entities( $text, $highlight, $entities ) );
	}

	/**
	 * The name words of one capitalized run, or [] when the run is not a name.
	 *
	 * The multi-word name rules shared by named_entities() and is_factual():
	 * a run longer than MAX_NAME_WORDS + 1 is a title or a list; leading
	 * sentence starters, pronouns, function words and section words ("Step
	 * Two", "FAQs") are dropped, trailing function words too; what is left must
	 * be 2+ words with no function word inside ("Which One Is Best" is a
	 * clause) and not only stoplist words (months, weekdays, units).
	 *
	 * @param string $run        Capitalized run ("Whispering Pines Valley").
	 * @param array  $stop       Stoplist words, lower case, as keys (stop_keys()).
	 * @param bool   $drop_first Drop the first word (it only opens the sentence).
	 * @return string[]
	 */
	private static function name_words( $run, array $stop, $drop_first = false ) {
		$words = preg_split( '/\s+/u', trim( (string) $run ) );
		if ( ! is_array( $words ) || count( $words ) > self::MAX_NAME_WORDS + 1 ) {
			return [];
		}
		if ( $drop_first && in_array( array_shift( $words ), self::SECTION_WORDS, true ) && ! empty( $words ) && in_array( $words[0], self::NUMBER_WORDS, true ) ) {
			array_shift( $words ); // "Step One …" opening the sentence.
		}
		while ( ! empty( $words ) && ( in_array( $words[0], self::NOISE_WORDS, true ) || in_array( $words[0], self::CLAUSE_WORDS, true ) || in_array( $words[0], self::SECTION_WORDS, true ) ) ) {
			// A section word takes its number with it ("Step One", "Tip Three").
			$section = in_array( array_shift( $words ), self::SECTION_WORDS, true );
			if ( $section && ! empty( $words ) && in_array( $words[0], self::NUMBER_WORDS, true ) ) {
				array_shift( $words );
			}
		}
		while ( ! empty( $words ) && in_array( end( $words ), self::CLAUSE_WORDS, true ) ) {
			array_pop( $words );
		}
		if ( count( $words ) < 2 || array_intersect( $words, self::CLAUSE_WORDS ) ) {
			return [];
		}
		foreach ( $words as $word ) {
			if ( ! isset( $stop[ strtolower( $word ) ] ) ) {
				return array_values( $words );
			}
		}

		return []; // Only stoplist words ("January February").
	}

	/**
	 * Capitalized words seen away from the start of a sentence (as keys): a
	 * sentence-opening word only counts as part of a name if it is one.
	 *
	 * @param string[] $sentences Sentences of the page.
	 * @return array
	 */
	public static function mid_caps( array $sentences ) {
		$mid_caps = [];
		foreach ( $sentences as $sentence ) {
			$tokens = preg_split( '/\s+/u', trim( (string) $sentence ) );
			foreach ( array_slice( (array) $tokens, 1 ) as $token ) {
				if ( self::is_capitalized( $token ) ) {
					$mid_caps[ $token ] = true;
				}
			}
		}

		return $mid_caps;
	}

	/**
	 * The stoplist (entity_stoplist()) as lower-case keys.
	 *
	 * @return array
	 */
	private static function stop_keys() {
		return array_fill_keys( array_map( 'strtolower', self::entity_stoplist() ), true );
	}

	/**
	 * Whether a token is camel-case: a capital, then lowercase letters, with
	 * another capital after the first letter ("WooCommerce", "GTmetrix",
	 * "OceanWP"). All-caps acronyms are not camel-case.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	private static function is_camel_case( $token ) {
		return strlen( $token ) > 2 && ctype_alpha( $token ) && ctype_upper( $token[0] )
			&& strtoupper( $token ) !== $token && ! ctype_lower( substr( $token, 1 ) );
	}

	/**
	 * Whether a capitalized run is listed next to a camel-case name in its
	 * sentence ("Max Mega Menu and UberMenu", "UberMenu, Max Mega Menu").
	 *
	 * @param string $sentence Sentence.
	 * @param int    $offset   Byte offset of the run.
	 * @param int    $length   Byte length of the run.
	 * @return bool
	 */
	private static function beside_camel_case( $sentence, $offset, $length ) {
		$after  = substr( $sentence, $offset + $length, 40 );
		$before = substr( $sentence, max( 0, $offset - 40 ), min( 40, $offset ) );
		if ( preg_match( '/^\s*+(?:,|and|or|&)\s++([A-Za-z]++)/', $after, $m ) && self::is_camel_case( $m[1] ) ) {
			return true;
		}

		return (bool) ( preg_match( '/([A-Za-z]++)\s*+(?:,|and|or|&)\s*+$/', $before, $m ) && self::is_camel_case( $m[1] ) );
	}

	/**
	 * Camel-case names ("WooCommerce", "ShopBuilder", "SiteGround"): counted
	 * when used 2+ times in the body, or once in the title, a heading or a
	 * link. Bold / code / button / label text never counts (already removed).
	 *
	 * @param string   $text      Body text (UI references removed).
	 * @param string   $highlight Title, heading and link text.
	 * @param string[] $found     Entities already found.
	 * @return string[]
	 */
	private static function camel_case_entities( $text, $highlight, array $found ) {
		$known = [];
		foreach ( $found as $phrase ) {
			foreach ( preg_split( '/\s+/u', $phrase ) as $word ) {
				$known[ $word ] = true;
			}
		}
		$count = [];
		$order = [];
		foreach ( [ 'body' => $text, 'highlight' => $highlight ] as $where => $source ) {
			if ( ! preg_match_all( '/\b[A-Z][A-Za-z]++\b/', (string) $source, $m ) ) {
				continue;
			}
			foreach ( $m[0] as $token ) {
				if ( isset( $known[ $token ] ) || ! self::is_camel_case( $token ) || in_array( $token, self::SECTION_WORDS, true ) ) {
					continue;
				}
				if ( ! isset( $count[ $token ] ) ) {
					$count[ $token ] = 0;
					$order[]         = $token;
				}
				$count[ $token ] += 'highlight' === $where ? 2 : 1;
			}
		}

		return array_values(
			array_filter(
				$order,
				static function ( $token ) use ( $count ) {
					return $count[ $token ] >= 2;
				}
			)
		);
	}

	/**
	 * Whether a token is one capital followed by lowercase ASCII letters
	 * ("Wix"). String checks, not a regex per token.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	private static function is_capitalized( $token ) {
		return strlen( $token ) > 1 && ctype_upper( $token[0] ) && ctype_lower( substr( $token, 1 ) );
	}

	/**
	 * Whether a token is an acronym: 2-6 characters, capitals and digits,
	 * starting with a capital, with at least two capitals ("EPA", "B2B").
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	private static function is_acronym( $token ) {
		$len = strlen( $token );
		if ( $len < 2 || $len > 6 || ! ctype_upper( $token[0] ) || ! ctype_alnum( $token ) || strtoupper( $token ) !== $token ) {
			return false;
		}

		return $len - strlen( (string) preg_replace( '/[A-Z]/', '', $token ) ) >= 2;
	}

	/** Longest multi-word name counted (words). */
	const MAX_NAME_WORDS = 7;

	/** Verbs that open a UI instruction (English). */
	const UI_INSTRUCTION_VERBS = [
		'click', 'select', 'choose', 'set', 'enable', 'disable', 'go', 'open', 'navigate', 'toggle',
		'pick', 'adjust', 'press', 'tap', 'drag', 'switch', 'turn', 'type', 'enter', 'upload', 'save',
		'check', 'uncheck', 'hover', 'scroll',
	];

	/**
	 * Verbs that open a UI instruction sentence or list item; such sentences
	 * are skipped by the entity rules. English sites only; filterable.
	 *
	 * @return string[] Lower-case verbs.
	 */
	public static function ui_instruction_verbs() {
		/**
		 * Filters the verbs that mark a sentence as a UI instruction (its
		 * capitalized words are setting or button names, not entities).
		 *
		 * @param string[] $verbs  Lower-case verbs (empty on non-English sites).
		 * @param string   $locale Site locale.
		 */
		$verbs = apply_filters( 'rtrs_geo_ui_instruction_verbs', \Rtrs\Modules\Seo\Helpers\KeywordMatcher::is_english() ? self::UI_INSTRUCTION_VERBS : [], get_locale() );

		return array_values( array_map( 'strtolower', array_filter( (array) $verbs, 'is_string' ) ) );
	}

	/**
	 * Whether link text reads like a title (4+ words, mostly capitalized):
	 * a linked article or page title, not a name.
	 *
	 * @param string $html Link inner HTML.
	 * @return bool
	 */
	private static function is_title_text( $html ) {
		$words = preg_split( '/\s+/u', trim( wp_strip_all_tags( (string) $html ) ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $words ) < 4 ) {
			return false;
		}
		$small = [ 'a', 'an', 'and', 'as', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with', 'vs' ];
		$main  = 0;
		$caps  = 0;
		foreach ( $words as $word ) {
			if ( in_array( strtolower( $word ), $small, true ) ) {
				continue;
			}
			++$main;
			if ( preg_match( '/^\p{Lu}/u', $word ) ) {
				++$caps;
			}
		}

		return $main >= 3 && $caps / $main >= 0.6;
	}

	/** Generic nouns that never end a real name (English). */
	const GENERIC_HEAD_WORDS = [
		'panel', 'panels', 'file', 'files', 'rate', 'rates', 'menu', 'menus', 'version', 'versions',
		'sale', 'sales', 'campaign', 'campaigns', 'slide', 'slides', 'read', 'button', 'buttons',
		'tab', 'tabs', 'page', 'pages', 'setting', 'settings', 'option', 'options', 'section', 'sections',
		'field', 'fields', 'box', 'mode', 'effect', 'effects', 'animation', 'animations', 'template',
		'templates', 'layout', 'layouts', 'plan', 'plans', 'feature', 'features', 'step', 'steps',
		'tip', 'tips', 'item', 'items', 'link', 'links', 'image', 'images', 'icon', 'icons', 'widget',
		'widgets', 'column', 'columns', 'row', 'rows', 'style', 'styles', 'color', 'colors', 'colour',
		'colours', 'size', 'sizes', 'price', 'prices', 'discount', 'discounts', 'offer', 'offers',
		'deal', 'deals', 'order', 'orders', 'cart', 'checkout', 'category', 'categories', 'dashboard',
		'screen', 'window', 'list', 'label', 'labels', 'text', 'title', 'value', 'values', 'score',
	];

	/**
	 * Generic head words for the multi-word entity rule: a capitalized run
	 * ending in one of them is not a name. English sites only (the list is
	 * English); filterable.
	 *
	 * @return string[] Lower-case words.
	 */
	public static function generic_head_words() {
		/**
		 * Filters the generic nouns that never end a multi-word named entity.
		 *
		 * @param string[] $words  Lower-case words (empty on non-English sites).
		 * @param string   $locale Site locale.
		 */
		$words = apply_filters( 'rtrs_geo_generic_head_words', \Rtrs\Modules\Seo\Helpers\KeywordMatcher::is_english() ? self::GENERIC_HEAD_WORDS : [], get_locale() );

		return array_values( array_map( 'strtolower', array_filter( (array) $words, 'is_string' ) ) );
	}

	/**
	 * Single-word names and acronyms, for named_entities().
	 *
	 * Only words seen mid-sentence count (a sentence-opening capital proves
	 * nothing). A capitalized single word ("Wix", "Iceland") needs 2+ mid-sentence
	 * uses and an English site, since languages such as German capitalize every
	 * noun. An acronym ("EPA", "B2B": 2-6 capitals, digits after the first) counts
	 * once, in any language. Words of a multi-word name already found, function
	 * words, words the page also uses in lowercase and the stoplist are skipped.
	 *
	 * @param string[] $sentences Sentences (headings already removed).
	 * @param string[] $found     Multi-word entities already found.
	 * @param array    $lower     Lowercase words used on the page (as keys).
	 * @param string[] $instr     UI instruction sentences (count only names also used elsewhere).
	 * @return string[] Distinct single-word entities in first-seen order.
	 */
	private static function single_word_entities( array $sentences, array $found, array $lower, array $instr = [] ) {
		$skip = [];
		foreach ( $found as $phrase ) {
			foreach ( preg_split( '/\s+/u', $phrase ) as $word ) {
				$skip[ strtoupper( $word ) ] = true;
			}
		}
		foreach ( array_merge( self::entity_stoplist(), self::generic_head_words() ) as $word ) {
			$skip[ strtoupper( $word ) ] = true;
		}
		foreach ( array_merge( self::NOISE_WORDS, self::CLAUSE_WORDS ) as $word ) {
			$skip[ strtoupper( $word ) ] = true;
		}

		/**
		 * Filters whether single capitalized words count as named entities.
		 * Defaults to English sites only; acronyms always count.
		 *
		 * @param bool   $enabled Whether single words count.
		 * @param string $locale  Site locale.
		 */
		$singles = (bool) apply_filters( 'rtrs_geo_single_word_entities', \Rtrs\Modules\Seo\Helpers\KeywordMatcher::is_english(), get_locale() );

		$order = [];
		$count = [];
		foreach ( $sentences as $sentence ) {
			if ( ! preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'\x{2019}-]*/u', (string) $sentence, $m ) ) {
				continue;
			}
			foreach ( array_slice( $m[0], 1 ) as $token ) {
				$key = strtoupper( $token );
				if ( isset( $skip[ $key ] ) ) {
					continue;
				}
				$acronym = self::is_acronym( $token );
				$single  = $singles && self::is_capitalized( $token ) && ! isset( $lower[ strtolower( $token ) ] );
				if ( ! $acronym && ! $single ) {
					continue;
				}
				if ( ! isset( $count[ $token ] ) ) {
					$count[ $token ] = 0;
					$order[]         = $token;
				}
				$count[ $token ] += $acronym ? 2 : 1;
			}
		}

		// A name also used in a UI instruction ("Choose Elementor") counts that
		// use too, but only when the page names it outside instructions as well.
		foreach ( $instr as $sentence ) {
			if ( ! preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'\x{2019}-]*/u', (string) $sentence, $m ) ) {
				continue;
			}
			foreach ( array_slice( $m[0], 1 ) as $token ) {
				if ( isset( $count[ $token ] ) && ! self::is_acronym( $token ) ) {
					++$count[ $token ];
				}
			}
		}

		return array_values(
			array_filter(
				$order,
				static function ( $token ) use ( $count ) {
					return $count[ $token ] >= 2;
				}
			)
		);
	}

	/**
	 * Words that look like names or acronyms but are not entities: units,
	 * common abbreviations, month and weekday names (English and site language).
	 *
	 * @return string[]
	 */
	public static function entity_stoplist() {
		global $wp_locale;
		$list = array_merge( [ 'KB', 'MB', 'GB', 'TB', 'PB', 'OK', 'AM', 'PM', 'URL', 'SEO', 'HTML', 'PDF' ], self::SECTION_WORDS );
		$list = array_merge(
			$list,
			[ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ],
			[ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ]
		);
		if ( $wp_locale instanceof \WP_Locale ) {
			$list = array_merge( $list, array_values( (array) $wp_locale->month ), array_values( (array) $wp_locale->weekday ) );
		}

		/**
		 * Filters the words never counted as single-word named entities or acronyms.
		 *
		 * @param string[] $list Words (compared case-insensitively).
		 */
		$list = apply_filters( 'rtrs_geo_entity_stoplist', $list );

		return array_values( array_unique( array_filter( (array) $list, 'is_string' ) ) );
	}

	/**
	 * Quotable statistics in the body text.
	 *
	 * Captures the kinds of figures generative engines lift verbatim:
	 * percentages, currency amounts, "X out of Y", "N times", and measurements
	 * with units. Returns the distinct matched fragments.
	 *
	 * @param string $text Plain-text body.
	 * @return string[] Distinct statistic fragments, first-seen order.
	 */
	public static function statistics( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return [];
		}

		$patterns = [
			'/\d+(?:\.\d+)?\s?%/',                                            // 42% / 3.5 %
			'/[\$\x{20AC}\x{00A3}\x{00A5}]\s?\d[\d,\.]*(?:\s?(?:million|billion|k|m|bn))?/iu', // $1,200 / €3.5 million
			'/\b\d[\d,\.]*\s+(?:out\s+of|in|per)\s+\d[\d,\.]*\b/i',           // 3 out of 5 / 1 in 4
			'/\b\d+(?:\.\d+)?\s?(?:x|times)\b/i',                             // 2x / 3 times
			'/\b\d[\d,\.]*\s?(?:kg|g|mg|lb|lbs|oz|km|m|cm|mm|mph|kmh|kwh|gb|mb|tb|ghz|mhz|°[cf]|hours?|minutes?|seconds?|days?|years?|people|users|customers|reviews|ratings)\b/i',
		];

		$seen  = [];
		$stats = [];
		foreach ( $patterns as $pattern ) {
			if ( preg_match_all( $pattern, $text, $matches ) ) {
				foreach ( $matches[0] as $hit ) {
					$hit = trim( preg_replace( '/\s+/', ' ', $hit ) );
					$key = strtolower( $hit );
					if ( '' === $key || isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ] = true;
					$stats[]      = $hit;
				}
			}
		}

		return $stats;
	}

	/**
	 * Whether a single sentence carries a concrete, citable claim.
	 *
	 * True when it contains a statistic, a named entity, or a four-digit
	 * year — i.e. a fact an engine could lift. Names follow the Named Entities
	 * rules (named_entities(), 17.7c) as far as one sentence allows: the
	 * multi-word rules of name_words() (section words such as "Step One",
	 * clauses, the stoplist), a run ending in a generic noun ("Admin Panel")
	 * only when listed next to a camel-case name, and a camel-case name
	 * ("WooCommerce") that is not a section or stoplist word. The page-level
	 * rules (2+ uses, words also used in lowercase) need the whole page and are
	 * not applied here.
	 *
	 * A capitalized word that opens the sentence is part of a name only when
	 * it is also seen mid-sentence: on the page ($mid_caps, from mid_caps()),
	 * else in this sentence.
	 *
	 * @param string     $sentence One sentence of plain text.
	 * @param array|null $mid_caps Capitalized words seen mid-sentence on the page (as keys), null = this sentence.
	 * @return bool
	 */
	public static function is_factual( $sentence, $mid_caps = null ) {
		$sentence = (string) $sentence;
		if ( '' === trim( $sentence ) ) {
			return false;
		}

		if ( ! empty( self::statistics( $sentence ) ) ) {
			return true;
		}
		if ( self::has_name( $sentence, is_array( $mid_caps ) ? $mid_caps : self::mid_caps( [ $sentence ] ) ) ) {
			return true;
		}

		return (bool) preg_match( '/\b(?:19|20)\d{2}\b/', $sentence ); // A year.
	}

	/**
	 * Whether one sentence names something (the is_factual() name rules).
	 *
	 * @param string $sentence One sentence of plain text.
	 * @param array  $mid_caps Capitalized words seen mid-sentence (as keys).
	 * @return bool
	 */
	private static function has_name( $sentence, array $mid_caps ) {
		$sentence = trim( $sentence );
		$stop     = self::stop_keys();
		if ( preg_match_all( '/\b([A-Z][a-z]+(?:[^\S\n]+[A-Z][a-z]+)+)\b/u', $sentence, $matches, PREG_OFFSET_CAPTURE ) ) {
			$generic = array_fill_keys( self::generic_head_words(), true );
			foreach ( $matches[1] as $match ) {
				$first = (string) current( preg_split( '/\s+/u', $match[0], 2 ) );
				$words = self::name_words( $match[0], $stop, 0 === $match[1] && ! isset( $mid_caps[ $first ] ) );
				if ( $words && ( ! isset( $generic[ strtolower( (string) end( $words ) ) ] ) || self::beside_camel_case( $sentence, $match[1], strlen( $match[0] ) ) ) ) {
					return true;
				}
			}
		}

		if ( preg_match_all( '/\b[A-Z][A-Za-z]++\b/', $sentence, $m ) ) {
			foreach ( $m[0] as $token ) {
				if ( self::is_camel_case( $token ) && ! in_array( $token, self::SECTION_WORDS, true ) && ! isset( $stop[ strtolower( $token ) ] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Count outbound links whose host is a high-authority domain.
	 *
	 * Recognizes government / education TLDs plus a curated set of widely
	 * trusted reference and research domains.
	 *
	 * @param string $html Rendered post HTML.
	 * @return int
	 */
	public static function authority_link_count( $html ) {
		$count = 0;

		if ( preg_match_all( '/href=["\']([^"\']+)/i', (string) $html, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				if ( 0 !== strpos( $url, 'http' ) ) {
					continue; // Internal / relative link.
				}
				if ( preg_match( '#https?://[^/]*(\.gov|\.edu|\.gov\.[a-z]{2}|\.ac\.[a-z]{2})(?:[/:]|$)#i', $url )
					|| preg_match( '#https?://[^/]*\b(wikipedia\.org|wikidata\.org|nih\.gov|who\.int|nature\.com|sciencedirect\.com|ncbi\.nlm\.nih\.gov|britannica\.com|reuters\.com|nasa\.gov|un\.org|oecd\.org|worldbank\.org)\b#i', $url ) ) {
					$count++;
				}
			}
		}

		return $count;
	}
}
