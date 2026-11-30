<?php
/**
 * Shared focus-keyword matcher for the SEO analysis.
 *
 * One place decides whether a text "contains" the focus keyword, so every
 * keyword check (SEO title, meta description, first paragraph, subheadings)
 * and every report surface (sidebar, metabox, Elementor, MCP) agrees. A match
 * returns a tier:
 *   - exact     the keyword phrase, words in order;
 *   - all_words every keyword word is present, any order;
 *   - partial   some keyword words are present (with the share found);
 *   - none      no keyword word is present.
 *
 * Matching is case-insensitive, HTML is stripped, entities are decoded and
 * whitespace is normalised. Word edges are Unicode-aware (letters and numbers
 * of any script), so Bengali or accented keywords match like English ones.
 * Stopwords and simple plurals (s / es) apply on English sites only; both lists
 * are filterable. Works without mbstring (PCRE Unicode case folding is used).
 *
 * Keyword density does not use the tiers: it counts exact phrases only
 * ({@see KeywordMatcher::count_exact()}).
 *
 * @package Rtrs\Modules\Seo\Helpers
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class KeywordMatcher
 */
class KeywordMatcher {

	const EXACT     = 'exact';
	const ALL_WORDS = 'all_words';
	const PARTIAL   = 'partial';
	const NONE      = 'none';

	/** Characters that are part of a word (any script). */
	const WORD_CHARS = '\p{L}\p{N}\p{M}';

	/** Default English stopwords, ignored in the any-order and partial tiers. */
	const EN_STOPWORDS = [ 'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from', 'how', 'in', 'is', 'it', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'what', 'when', 'where', 'which', 'who', 'why', 'with', 'you', 'your' ];

	/** Default English plural suffixes (longest first). */
	const EN_PLURALS = [ 'es', 's' ];

	/** Keyword words considered (a focus keyword is a short phrase). */
	const MAX_WORDS = 12;

	/** Plural suffixes accepted from the filter (count and length). */
	const MAX_SUFFIXES   = 8;
	const MAX_SUFFIX_LEN = 6;

	/**
	 * Match a keyword against a text.
	 *
	 * @param string $text    Text (HTML allowed; it is stripped).
	 * @param string $keyword Focus keyword.
	 * @return array{tier:string,share:float,found:int,total:int}
	 */
	public static function match( $text, $keyword ) {
		$words = self::keyword_words( $keyword );
		$text  = self::normalize( $text );
		$none  = [
			'tier'  => self::NONE,
			'share' => 0.0,
			'found' => 0,
			'total' => count( self::significant( $words ) ),
		];
		if ( empty( $words ) || '' === $text ) {
			return $none;
		}

		if ( self::has_phrase( $text, $words ) ) {
			return [
				'tier'  => self::EXACT,
				'share' => 1.0,
				'found' => $none['total'],
				'total' => $none['total'],
			];
		}

		$significant = self::significant( $words );
		$found       = 0;
		foreach ( $significant as $word ) {
			if ( self::has_phrase( $text, [ $word ] ) ) {
				++$found;
			}
		}
		$total = count( $significant );
		if ( 0 === $found ) {
			return $none;
		}
		if ( $found === $total ) {
			// A single-word keyword found as a whole word is an exact match.
			return [
				'tier'  => 1 === count( $words ) ? self::EXACT : self::ALL_WORDS,
				'share' => 1.0,
				'found' => $found,
				'total' => $total,
			];
		}
		return [
			'tier'  => self::PARTIAL,
			'share' => round( $found / $total, 2 ),
			'found' => $found,
			'total' => $total,
		];
	}

	/**
	 * Best match of a keyword across several texts (e.g. all subheadings).
	 *
	 * @param string[] $texts   Texts.
	 * @param string   $keyword Focus keyword.
	 * @return array{tier:string,share:float,found:int,total:int}
	 */
	public static function best( array $texts, $keyword ) {
		$rank = [
			self::NONE      => 0,
			self::PARTIAL   => 1,
			self::ALL_WORDS => 2,
			self::EXACT     => 3,
		];
		$best = self::match( '', $keyword );
		foreach ( $texts as $text ) {
			$m = self::match( $text, $keyword );
			if ( $rank[ $m['tier'] ] > $rank[ $best['tier'] ] || ( $m['tier'] === $best['tier'] && $m['share'] > $best['share'] ) ) {
				$best = $m;
			}
			if ( self::EXACT === $best['tier'] ) {
				break;
			}
		}
		return $best;
	}

	/**
	 * Best match of a keyword across the subheadings (H2-H6) of a page.
	 *
	 * The post title is the page H1 and FAQ-block questions are Q&A, not
	 * document structure, so neither counts. Every "keyword in a subheading"
	 * check uses this, so they always agree.
	 *
	 * @param array[] $headings Headings from AnalysisContext::headings().
	 * @param string  $keyword  Focus keyword.
	 * @return array{tier:string,share:float,found:int,total:int}
	 */
	public static function in_subheadings( array $headings, $keyword ) {
		$texts = [];
		foreach ( $headings as $h ) {
			if ( isset( $h['level'], $h['text'] ) && (int) $h['level'] >= 2 && empty( $h['is_faq'] ) ) {
				$texts[] = (string) $h['text'];
			}
		}
		return self::best( $texts, $keyword );
	}

	/**
	 * Where "focus keyword in a subheading" is scored: the single decision point
	 * for Heading Hierarchy and Keyword Coverage, so the fact is scored exactly
	 * once in every setup.
	 *
	 * True when Keyword Coverage is available (Pro active and compatible: it
	 * returns true through the filter when it provides the criterion); the
	 * Heading Hierarchy row is then informational. False otherwise (free only,
	 * or Pro with a free version it cannot extend): Heading Hierarchy scores it.
	 *
	 * @return bool
	 */
	public static function subheading_scored_in_coverage() {
		/**
		 * Filters whether Keyword Coverage scores "focus keyword in a subheading".
		 *
		 * @param bool $active Whether Keyword Coverage is available.
		 */
		return (bool) apply_filters( 'rtrs_seo_keyword_coverage_active', false );
	}

	/**
	 * Whether a tier counts as "keyword found" (exact or all words).
	 *
	 * @param string $tier Tier.
	 * @return bool
	 */
	public static function is_hit( $tier ) {
		return self::EXACT === $tier || self::ALL_WORDS === $tier;
	}

	/**
	 * Count exact, whole-word keyword phrase occurrences (keyword density).
	 *
	 * Words must appear in order; no stopword or plural tolerance, so common
	 * words never inflate the density.
	 *
	 * @param string $text    Plain text.
	 * @param string $keyword Focus keyword.
	 * @return int
	 */
	public static function count_exact( $text, $keyword ) {
		$words = self::keyword_words( $keyword );
		$text  = self::normalize( $text );
		if ( empty( $words ) || '' === $text ) {
			return 0;
		}
		$quoted = array_map(
			static function ( $word ) {
				return preg_quote( $word, '/' );
			},
			$words
		);
		$count  = preg_match_all( self::pattern( $quoted ), $text );
		return false === $count ? 0 : (int) $count;
	}

	/**
	 * Unicode-aware word count for keyword density (str_word_count() only
	 * knows ASCII letters, so Bengali or accented text is miscounted).
	 *
	 * A word is a run of letters (any script) with their combining marks;
	 * apostrophes and hyphens inside a word keep it whole and digits are not
	 * words, as with str_word_count() on English text.
	 *
	 * @param string $text Plain text.
	 * @return int
	 */
	public static function word_count( $text ) {
		$count = preg_match_all( "/\\p{L}[\\p{L}\\p{M}]*(?:['\\x{2019}-][\\p{L}\\p{M}]+)*/u", (string) $text );
		return false === $count ? 0 : (int) $count;
	}

	/**
	 * Strip HTML, decode entities and collapse whitespace.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return null === $text ? '' : trim( $text );
	}

	/**
	 * Split a keyword into its words (punctuation dropped, capped at MAX_WORDS
	 * so an oversized keyword cannot exceed the regex size limit).
	 *
	 * @param string $keyword Focus keyword.
	 * @return string[]
	 */
	private static function keyword_words( $keyword ) {
		$words = preg_split( '/[^' . self::WORD_CHARS . ']+/u', self::normalize( $keyword ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? array_slice( $words, 0, self::MAX_WORDS ) : [];
	}

	/**
	 * Keyword words without stopwords (all words when every word is a stopword).
	 *
	 * @param string[] $words Keyword words.
	 * @return string[]
	 */
	private static function significant( array $words ) {
		$stop = self::stopwords();
		if ( empty( $stop ) ) {
			return $words;
		}
		$kept = array_values(
			array_filter(
				$words,
				static function ( $word ) use ( $stop ) {
					return ! in_array( self::lower( $word ), $stop, true );
				}
			)
		);
		return empty( $kept ) ? $words : $kept;
	}

	/**
	 * Whether the words appear in order, as whole words, in the text.
	 *
	 * @param string   $text  Normalised text.
	 * @param string[] $words Words.
	 * @return bool
	 */
	private static function has_phrase( $text, array $words ) {
		$parts = array_map( [ __CLASS__, 'word_pattern' ], $words );
		return 1 === preg_match( self::pattern( $parts ), $text );
	}

	/**
	 * Regex for words in order with Unicode word edges, case-insensitive.
	 *
	 * @param string[] $parts Regex fragments, one per word.
	 * @return string
	 */
	private static function pattern( array $parts ) {
		$w = self::WORD_CHARS;
		return '/(?<![' . $w . '])' . implode( '[^' . $w . ']+', $parts ) . '(?![' . $w . '])/iu';
	}

	/**
	 * Regex fragment for one word, with the site's plural variants.
	 *
	 * @param string $word Word.
	 * @return string
	 */
	private static function word_pattern( $word ) {
		$variants = [ $word ];
		foreach ( self::plural_suffixes() as $suffix ) {
			$variants[] = $word . $suffix;
			$len        = strlen( $suffix );
			if ( strlen( $word ) > $len + 2 && 0 === strcasecmp( substr( $word, -$len ), $suffix ) ) {
				$variants[] = substr( $word, 0, -$len );
			}
		}
		$variants = array_unique( $variants );
		usort(
			$variants,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return '(?:' . implode( '|', array_map( static function ( $v ) { return preg_quote( $v, '/' ); }, $variants ) ) . ')';
	}

	/**
	 * Whether the site language is English (locale starts with "en").
	 *
	 * Shared by the analyses that apply English-only rules.
	 *
	 * @return bool
	 */
	public static function is_english() {
		return 0 === strpos( strtolower( (string) get_locale() ), 'en' );
	}

	/**
	 * Stopwords for the site language (lower-case).
	 *
	 * @return string[]
	 */
	private static function stopwords() {
		/**
		 * Filters the stopwords ignored by the keyword matcher's any-order and
		 * partial tiers. Defaults to an English list on English sites, none otherwise.
		 *
		 * @param string[] $stopwords Lower-case stopwords.
		 * @param string   $locale    Site locale.
		 */
		$list = apply_filters( 'rtrs_seo_keyword_stopwords', self::is_english() ? self::EN_STOPWORDS : [], get_locale() );
		return array_map( [ __CLASS__, 'lower' ], array_filter( (array) $list, 'is_string' ) );
	}

	/**
	 * Plural suffixes for the site language.
	 *
	 * @return string[]
	 */
	private static function plural_suffixes() {
		/**
		 * Filters the plural suffixes the keyword matcher accepts on keyword words
		 * (e.g. "menu" matches "menus"). Defaults to s / es on English sites, none
		 * otherwise. Keyword density never uses them.
		 *
		 * @param string[] $suffixes Suffixes.
		 * @param string   $locale   Site locale.
		 */
		$list = apply_filters( 'rtrs_seo_keyword_plural_suffixes', self::is_english() ? self::EN_PLURALS : [], get_locale() );
		$list = array_filter(
			(array) $list,
			static function ( $s ) {
				// Valid UTF-8 only (an invalid suffix would break the /u pattern).
				return is_string( $s ) && '' !== $s && strlen( $s ) <= self::MAX_SUFFIX_LEN && 1 === preg_match( '//u', $s );
			}
		);
		return array_slice( array_values( $list ), 0, self::MAX_SUFFIXES );
	}

	/**
	 * Lower-case a word (mbstring when available, ASCII otherwise).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}
}
