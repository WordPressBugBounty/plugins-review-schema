<?php
/**
 * F1d: move a FAQ written as headings into the SchemaEngine AI FAQ block.
 *
 * @package Rtrs
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\Abilities\SaveFaqAbility;

// Do not allow directly accessing this file.
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'This script cannot be accessed directly.' );
}

/**
 * Builds the save-faq from_section "merge" plan (Developer 2026-11-29, F1d):
 * block editor posts only. The FAQ block's questions come first, then the
 * section's in page order (a question in both is kept once, the block's
 * version). With a FAQ block the section's questions are merged into it;
 * without one the section becomes a new FAQ block at the place of its first
 * question heading. The section's question headings and answers are removed;
 * its title heading stays; every other block is left byte for byte. The plan
 * carries the whole content before the change, so undo restores it exactly.
 */
class FaqSectionMerge {

	/**
	 * Largest post content the mode accepts (bytes): the whole content is
	 * kept in the change log for undo.
	 */
	const MAX_CONTENT = 262144;

	/**
	 * Most paragraphs the last answer may take when the section runs to the
	 * end of the post (more: the section has no clear end, F1d.1).
	 */
	const MAX_TAIL_PARAGRAPHS = 3;

	/**
	 * The merge plan for FaqPlacement::apply(), or the refusal.
	 *
	 * @param \WP_Post $post Post.
	 * @return array|\WP_Error
	 */
	public static function plan( \WP_Post $post ) {
		$content = (string) get_post( $post->ID )->post_content;
		if ( FaqPlacement::is_elementor( $post->ID ) || '' === trim( $content ) || ! has_blocks( $content ) ) {
			return self::refuse( __( 'from_section works in the block editor only. On this post, move the questions into the SchemaEngine FAQ block in the editor.', 'review-schema' ) );
		}
		if ( strlen( $content ) > self::MAX_CONTENT ) {
			return self::refuse( __( 'This post is too large to merge safely; use the editor.', 'review-schema' ) );
		}
		if ( ! FaqBlockEditor::round_trips( $content ) ) {
			return self::refuse( __( 'The post content can\'t be changed without touching other blocks; use the editor.', 'review-schema' ) );
		}

		$rows     = FaqSources::locate( $post );
		$sections = array_values( array_filter( $rows, static fn( $r ) => FaqSources::CONTENT_SECTION === $r['source'] ) );
		$third    = array_filter( $rows, static fn( $r ) => 'third_party' === $r['source'] );
		if ( 1 !== count( $sections ) || $third ) {
			return self::refuse( __( 'This post has no single FAQ written as headings that can be moved (or it has another plugin\'s FAQ block); use the editor.', 'review-schema' ) );
		}
		$ours = array_values( array_filter( FaqBlockEditor::find( $content ), static fn( $b ) => 'our_block' === $b['type'] ) );
		if ( count( $ours ) > 1 ) {
			return self::refuse( __( 'This post has more than one SchemaEngine FAQ block; use the editor.', 'review-schema' ) );
		}
		$ours = $ours ? $ours[0] : null;

		$section = self::section( $content, $sections[0] );
		if ( is_wp_error( $section ) ) {
			return $section;
		}

		// Final FAQ: the block's questions first, then the section's (a question in both is kept once, the block's version).
		$final  = $ours ? $ours['pairs'] : [];
		$taken  = [];
		$merged = [];
		$moved  = [];
		foreach ( $final as $pair ) {
			$taken[ SaveFaqAbility::question_key( $pair['question'] ) ] = true;
		}
		foreach ( $section['pairs'] as $pair ) {
			if ( isset( $taken[ SaveFaqAbility::question_key( $pair['question'] ) ] ) ) {
				$merged[] = $pair['question'];
				continue;
			}
			$final[] = $pair;
			$moved[] = $pair['question'];
		}
		$final = FaqPlacement::pairs( $final );
		if ( is_wp_error( $final ) ) {
			return self::refuse( $final->get_error_message() );
		}

		$block  = FaqBlockEditor::build( $final );
		$blocks = parse_blocks( $content );
		if ( $ours ) {
			if ( ! self::put( $blocks, $ours['path'], $block ) ) {
				return self::refuse( __( 'The FAQ block moved while reading the post; run the preview again.', 'review-schema' ) );
			}
		} else {
			$blocks[ $section['first'] ] = $block;
		}
		// Remove the section's question headings and answers (from the end; whitespace after each removed block too).
		$drop = $section['remove'];
		if ( ! $ours ) {
			$drop = array_values( array_diff( $drop, [ $section['first'] ] ) );
		}
		rsort( $drop );
		foreach ( $drop as $i ) {
			$next = $i + 1;
			if ( isset( $blocks[ $next ] ) && self::is_space( $blocks[ $next ] ) ) {
				array_splice( $blocks, $next, 1 );
			}
			array_splice( $blocks, $i, 1 );
		}
		$after = serialize_blocks( $blocks );

		return [
			'location'       => 'our_block',
			'action'         => 'merge_section',
			'final'          => $final,
			'before'         => $ours ? $ours['pairs'] : [],
			'meta_before'    => FaqSources::meta_pairs( $post->ID ),
			'target'         => [ 'path' => $ours ? $ours['path'] : [ $section['first'] ], 'ref' => $ours ? $ours['ref'] : '', 'section' => $section['title'] ],
			'content_before' => $content,
			'content_after'  => $after,
			'merged'         => $merged,
			'moved'          => $moved,
			'where'          => $ours
				/* translators: %s: section title. */
				? sprintf( __( 'Moves the questions of the FAQ written as headings ("%s") into the SchemaEngine AI FAQ block and removes those question headings and answers; the title heading and every other block stay as they are.', 'review-schema' ), $section['title'] )
				/* translators: %s: section title. */
				: sprintf( __( 'Turns the FAQ written as headings ("%s") into a SchemaEngine AI FAQ block at the place of its first question; the title heading and every other block stay as they are.', 'review-schema' ), $section['title'] ),
		];
	}

	/**
	 * The section's question / answer pairs and the top-level block indexes
	 * to remove, or the refusal: the FAQ title heading at the top level; its
	 * question sub-headings one level below; answers made only of paragraphs
	 * with plain text and simple links; the section ends at the next heading of
	 * the same or a higher level, or at the end of the content.
	 *
	 * @param string $content Post content.
	 * @param array  $row     The content_section row (FaqSources::locate()).
	 * @return array|\WP_Error { title, pairs, remove (indexes), first (index) }
	 */
	private static function section( $content, array $row ) {
		$title = (string) $row['title'];
		$found = FaqBlockEditor::headings( $content, $title );
		if ( 1 !== count( $found ) || 1 !== count( $found[0] ) ) {
			return self::refuse( __( 'The FAQ written as headings is inside a group, column or other block (or its title is on the page twice); move it in the editor.', 'review-schema' ) );
		}
		$blocks = parse_blocks( $content );
		$start  = $found[0][0];
		$level  = self::level( $blocks[ $start ] );
		$pairs  = [];
		$remove = [];
		$open   = null;
		$keys   = [];
		$ended  = false;
		for ( $i = $start + 1, $n = count( $blocks ); $i < $n; $i++ ) {
			$b    = $blocks[ $i ];
			$name = (string) ( $b['blockName'] ?? '' );
			if ( self::is_space( $b ) ) {
				continue;
			}
			if ( 'core/heading' === $name ) {
				$l = self::level( $b );
				if ( $l <= $level ) {
					$ended = true;
					break;
				}
				if ( $l !== $level + 1 ) {
					return self::refuse( __( 'This FAQ is grouped by topic (sub-headings under the questions); move it into the FAQ block in the editor.', 'review-schema' ) );
				}
				$q   = trim( html_entity_decode( wp_strip_all_tags( (string) $b['innerHTML'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$key = SaveFaqAbility::question_key( $q );
				if ( isset( $keys[ $key ] ) ) {
					/* translators: %s: question. */
					return self::refuse( sprintf( __( 'The question "%s" is twice in the FAQ written as headings; fix it in the editor.', 'review-schema' ), $q ) );
				}
				$keys[ $key ] = true;
				if ( null !== $open && ! $pairs[ $open ]['answer'] ) {
					return self::refuse( __( 'A question in the FAQ written as headings has no answer; fix it in the editor.', 'review-schema' ) );
				}
				$pairs[]  = [ 'question' => $q, 'answer' => [] ];
				$open     = count( $pairs ) - 1;
				$remove[] = $i;
				continue;
			}
			if ( null === $open ) {
				continue; // An introduction between the title and the first question stays.
			}
			if ( 'core/paragraph' !== $name || ! empty( $b['innerBlocks'] ) ) {
				return self::refuse( __( 'An answer in the FAQ written as headings has a list, image, table or another block (or the section has no clear end); move it in the editor.', 'review-schema' ) );
			}
			$inner = trim( (string) preg_replace( '#^\s*<p\b[^>]*>(.*)</p>\s*$#s', '$1', (string) $b['innerHTML'] ) );
			if ( wp_kses( $inner, [ 'a' => [ 'href' => true ] ] ) !== $inner ) {
				return self::refuse( __( 'An answer in the FAQ written as headings has formatting other than simple links, which the FAQ block can\'t keep word for word; move it in the editor.', 'review-schema' ) );
			}
			$pairs[ $open ]['answer'][] = html_entity_decode( $inner, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$remove[]                   = $i;
		}
		if ( ! $pairs || ( null !== $open && ! $pairs[ $open ]['answer'] ) ) {
			return self::refuse( __( 'A question in the FAQ written as headings has no answer; fix it in the editor.', 'review-schema' ) );
		}
		// F1d.1: a section that runs to the end of the post would give its last answer every paragraph after it.
		if ( ! $ended && count( $pairs[ $open ]['answer'] ) > self::MAX_TAIL_PARAGRAPHS ) {
			return self::refuse( __( 'The FAQ written as headings has no clear end (or part of it is inside another block); move it in the editor.', 'review-schema' ) );
		}
		$section_keys = array_map( static fn( $p ) => SaveFaqAbility::question_key( $p['question'] ), (array) $row['questions'] );
		$read_keys    = array_map( static fn( $p ) => SaveFaqAbility::question_key( $p['question'] ), $pairs );
		if ( $section_keys !== $read_keys ) {
			return self::refuse( __( 'The FAQ written as headings has no clear end (or part of it is inside another block); move it in the editor.', 'review-schema' ) );
		}

		return [
			'title'  => $title,
			'pairs'  => array_map( static fn( $p ) => [ 'question' => $p['question'], 'answer' => implode( "\n\n", $p['answer'] ) ], $pairs ),
			'remove' => $remove,
			'first'  => $remove[0],
		];
	}

	/**
	 * Heading level of a core/heading block (2 when not set).
	 *
	 * @param array $block Parsed block.
	 * @return int
	 */
	private static function level( array $block ) {
		$level = isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 0;
		if ( $level < 1 && preg_match( '#<h([1-6])\b#i', (string) ( $block['innerHTML'] ?? '' ), $m ) ) {
			$level = (int) $m[1];
		}

		return $level >= 1 && $level <= 6 ? $level : 2;
	}

	/**
	 * Whether a parsed block is only whitespace between blocks.
	 *
	 * @param array $block Parsed block.
	 * @return bool
	 */
	private static function is_space( array $block ) {
		return null === ( $block['blockName'] ?? null ) && '' === trim( (string) ( $block['innerHTML'] ?? '' ) );
	}

	/**
	 * Put a block at a path in a parsed block tree.
	 *
	 * @param array $blocks Blocks (changed).
	 * @param int[] $path   Path.
	 * @param array $block  Block.
	 * @return bool
	 */
	private static function put( array &$blocks, array $path, array $block ) {
		$ref = &$blocks;
		$last = array_pop( $path );
		foreach ( $path as $i ) {
			if ( ! isset( $ref[ $i ]['innerBlocks'] ) ) {
				return false;
			}
			$ref = &$ref[ $i ]['innerBlocks'];
		}
		if ( ! isset( $ref[ $last ] ) ) {
			return false;
		}
		$ref[ $last ] = $block;

		return true;
	}

	/**
	 * A refusal of the merge (nothing written, nothing logged).
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function refuse( $message ) {
		return new \WP_Error( 'rtrs_faq_merge_refused', $message, [ 'status' => 409 ] );
	}
}
