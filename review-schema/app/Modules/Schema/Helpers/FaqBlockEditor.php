<?php
/**
 * The FAQ in block content (task 4b.3): find, build, replace and insert the
 * SchemaEngine AI FAQ block (rtrs/faq) with parse_blocks() /
 * serialize_blocks().
 *
 * The block markup is what the block's own save() produces: the parent
 * rtrs/faq is dynamic (render_callback; save() = InnerBlocks.Content), each
 * rtrs/faq-item is static — `<div class="wp-block-rtrs-faq-item
 * rtrs-faq-item"><div class="rtrs-faq-question"><h3
 * class="rtrs-faq-question-text">…</h3></div><div class="rtrs-faq-answer">
 * <div class="rtrs-faq-answer-inner">` + core/paragraph inner blocks +
 * `</div></div></div>` (src/js/blocks/faq/child/save.jsx). Only the FAQ block
 * changes: the content must serialise back to the same bytes before any edit
 * (otherwise the edit is refused), so every other block stays byte-for-byte.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqBlockEditor
 */
class FaqBlockEditor {

	/** Our FAQ block. */
	const BLOCK = 'rtrs/faq';

	/** Our FAQ item block. */
	const ITEM = 'rtrs/faq-item';

	/** Third-party FAQ blocks (never edited; replaced only on request). */
	const THIRD_PARTY = [
		'yoast/faq-block'     => 'yoast',
		'rank-math/faq-block' => 'rank_math',
	];

	/**
	 * Every FAQ block in the content (any depth), in order: our blocks and
	 * third-party ones, each with its path (indexes from the top level), a
	 * stable ref (hash of its markup) and its questions.
	 *
	 * @param string $content Post content.
	 * @return array[] { type: our_block | third_party, block, plugin?, path, ref, position, pairs }
	 */
	public static function find( $content ) {
		$out = [];
		if ( '' === (string) $content || ! has_blocks( $content ) ) {
			return $out;
		}
		$walk = static function ( array $blocks, array $path ) use ( &$walk, &$out ) {
			foreach ( $blocks as $i => $block ) {
				$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
				$here = array_merge( $path, [ $i ] );
				if ( self::BLOCK === $name || isset( self::THIRD_PARTY[ $name ] ) ) {
					$out[] = [
						'type'   => self::BLOCK === $name ? 'our_block' : 'third_party',
						'block'  => $name,
						'plugin' => isset( self::THIRD_PARTY[ $name ] ) ? self::THIRD_PARTY[ $name ] : '',
						'path'   => $here,
						'ref'    => 'b' . substr( md5( serialize_block( $block ) ), 0, 12 ),
						'pairs'  => self::pairs( $block ),
					];
					continue;
				}
				if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'], $here );
				}
			}
		};
		$walk( parse_blocks( $content ), [] );
		$n = 0;
		foreach ( $out as $k => $item ) {
			$out[ $k ]['position'] = ++$n;
		}

		return $out;
	}

	/**
	 * Question / answer pairs of a FAQ block (answers as the plain text and
	 * links they show).
	 *
	 * @param array $block Parsed block.
	 * @return array[] [ question, answer ]
	 */
	public static function pairs( array $block ) {
		$pairs = [];
		$name  = isset( $block['blockName'] ) ? $block['blockName'] : '';
		if ( self::BLOCK === $name ) {
			foreach ( isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : [] as $item ) {
				if ( self::ITEM !== ( $item['blockName'] ?? '' ) ) {
					continue;
				}
				$question = preg_match( '#class="[^"]*rtrs-faq-question-text[^"]*"[^>]*>(.*?)</h[1-6]>#s', (string) ( $item['innerHTML'] ?? '' ), $m ) ? trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) ) : '';
				$answer   = '';
				foreach ( (array) ( $item['innerBlocks'] ?? [] ) as $inner ) {
					$answer .= ' ' . trim( wp_kses( serialize_block( $inner ), [ 'a' => [ 'href' => [] ] ] ) );
				}
				$answer = trim( (string) preg_replace( '/\s+/', ' ', preg_replace( '/<!--.*?-->/s', '', $answer ) ) );
				if ( '' !== $question ) {
					$pairs[] = [ 'question' => $question, 'answer' => $answer ];
				}
			}
			return $pairs;
		}
		foreach ( isset( $block['attrs']['questions'] ) && is_array( $block['attrs']['questions'] ) ? $block['attrs']['questions'] : [] as $q ) {
			if ( ! is_array( $q ) ) {
				continue;
			}
			$question = 'yoast/faq-block' === $name ? ( $q['jsonQuestion'] ?? '' ) : ( $q['title'] ?? '' );
			$answer   = 'yoast/faq-block' === $name ? ( $q['jsonAnswer'] ?? '' ) : ( $q['content'] ?? '' );
			if ( is_scalar( $question ) && '' !== trim( wp_strip_all_tags( (string) $question ) ) ) {
				$pairs[] = [ 'question' => trim( wp_strip_all_tags( (string) $question ) ), 'answer' => trim( wp_strip_all_tags( (string) $answer ) ) ];
			}
		}

		return $pairs;
	}

	/**
	 * Our FAQ block for the pairs (validated, normalised answers).
	 *
	 * @param array[] $pairs [ question, answer ] (answer: plain text and <a href> links, already normalised).
	 * @return array Parsed-block array.
	 */
	public static function build( array $pairs ) {
		$items   = [];
		$content = [ "\n" ];
		foreach ( $pairs as $i => $pair ) {
			$paragraph = [
				'blockName'    => 'core/paragraph',
				'attrs'        => [],
				'innerBlocks'  => [],
				'innerHTML'    => "\n<p>" . $pair['answer'] . "</p>\n",
				'innerContent' => [ "\n<p>" . $pair['answer'] . "</p>\n" ],
			];
			$open      = '<div class="wp-block-rtrs-faq-item rtrs-faq-item"><div class="rtrs-faq-question"><h3 class="rtrs-faq-question-text">' . htmlspecialchars( $pair['question'], ENT_NOQUOTES, 'UTF-8' ) . '</h3></div><div class="rtrs-faq-answer"><div class="rtrs-faq-answer-inner">';
			$close     = '</div></div></div>';
			$items[]   = [
				'blockName'    => self::ITEM,
				'attrs'        => [],
				'innerBlocks'  => [ $paragraph ],
				'innerHTML'    => "\n" . $open . $close . "\n",
				'innerContent' => [ "\n" . $open, null, $close . "\n" ],
			];
			$content[] = null;
			$content[] = $i < count( $pairs ) - 1 ? "\n\n" : "\n";
		}

		return [
			'blockName'    => self::BLOCK,
			'attrs'        => [ 'layout' => 'list' ],
			'innerBlocks'  => $items,
			'innerHTML'    => str_repeat( "\n", count( $pairs ) + 1 ),
			'innerContent' => $content,
		];
	}

	/**
	 * Whether the content serialises back to the same bytes (then a change to
	 * one block leaves every other block as it is).
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	public static function round_trips( $content ) {
		return serialize_blocks( parse_blocks( (string) $content ) ) === (string) $content;
	}

	/**
	 * Replace the block at a path with a new block.
	 *
	 * @param string $content Content.
	 * @param int[]  $path    Path of the block.
	 * @param array  $block   New block.
	 * @return string|null New content, null when the path is not there.
	 */
	public static function replace( $content, array $path, array $block ) {
		$blocks = parse_blocks( (string) $content );
		$done   = self::set_at( $blocks, $path, $block );

		return $done ? serialize_blocks( $blocks ) : null;
	}

	/**
	 * Remove the block at a path (undo of an added FAQ block).
	 *
	 * @param string $content Content.
	 * @param int[]  $path    Path.
	 * @return string|null
	 */
	public static function remove( $content, array $path ) {
		$blocks = parse_blocks( (string) $content );
		$done   = self::set_at( $blocks, $path, null );

		return $done ? serialize_blocks( $blocks ) : null;
	}

	/**
	 * Add a block at the end of the content.
	 *
	 * @param string $content Content.
	 * @param array  $block   Block.
	 * @return string
	 */
	public static function append( $content, array $block ) {
		$content = (string) $content;

		return ( '' === trim( $content ) ? '' : rtrim( $content, "\n" ) . "\n\n" ) . serialize_block( $block );
	}

	/**
	 * Headings whose text is exactly the given text (any depth).
	 *
	 * @param string $content Content.
	 * @param string $text    Heading text.
	 * @return int[][] Paths.
	 */
	public static function headings( $content, $text ) {
		$want = self::norm( $text );
		$out  = [];
		$walk = static function ( array $blocks, array $path ) use ( &$walk, &$out, $want ) {
			foreach ( $blocks as $i => $block ) {
				$here = array_merge( $path, [ $i ] );
				if ( 'core/heading' === ( $block['blockName'] ?? '' ) && self::norm( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ) ) === $want ) {
					$out[] = $here;
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'], $here );
				}
			}
		};
		if ( '' !== $want && has_blocks( $content ) ) {
			$walk( parse_blocks( (string) $content ), [] );
		}

		return $out;
	}

	/**
	 * Insert a block right after the block at a path (same parent).
	 *
	 * @param string $content Content.
	 * @param int[]  $path    Path of the block to insert after.
	 * @param array  $block   Block.
	 * @return string|null
	 */
	public static function insert_after( $content, array $path, array $block ) {
		$blocks = parse_blocks( (string) $content );
		$index  = array_pop( $path );
		if ( [] === $path ) {
			if ( ! isset( $blocks[ $index ] ) ) {
				return null;
			}
			$gap = [ 'blockName' => null, 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => "\n\n", 'innerContent' => [ "\n\n" ] ];
			array_splice( $blocks, $index + 1, 0, [ $gap, $block ] );

			return serialize_blocks( $blocks );
		}
		$parent = &self::ref_at( $blocks, $path );
		if ( null === $parent || ! isset( $parent['innerBlocks'][ $index ] ) ) {
			return null;
		}
		array_splice( $parent['innerBlocks'], $index + 1, 0, [ $block ] );
		// The parent's markup: the new block's slot goes right after the heading's slot.
		$seen = -1;
		foreach ( $parent['innerContent'] as $k => $chunk ) {
			if ( null === $chunk && ++$seen === $index ) {
				array_splice( $parent['innerContent'], $k + 1, 0, [ "\n\n", null ] );
				break;
			}
		}

		return serialize_blocks( $blocks );
	}

	/**
	 * Set (or remove, with null) the block at a path.
	 *
	 * @param array      $blocks Blocks (by reference).
	 * @param int[]      $path   Path.
	 * @param array|null $block  Block, null to remove.
	 * @return bool
	 */
	private static function set_at( array &$blocks, array $path, $block ) {
		$index = array_pop( $path );
		if ( [] === $path ) {
			if ( ! isset( $blocks[ $index ] ) ) {
				return false;
			}
			if ( null === $block ) {
				array_splice( $blocks, $index, 1 );
			} else {
				$blocks[ $index ] = $block;
			}
			return true;
		}
		$parent = &self::ref_at( $blocks, $path );
		if ( null === $parent || ! isset( $parent['innerBlocks'][ $index ] ) ) {
			return false;
		}
		if ( null !== $block ) {
			$parent['innerBlocks'][ $index ] = $block;
			return true;
		}
		array_splice( $parent['innerBlocks'], $index, 1 );
		$seen = -1;
		foreach ( $parent['innerContent'] as $k => $chunk ) {
			if ( null === $chunk && ++$seen === $index ) {
				array_splice( $parent['innerContent'], $k, 1 );
				break;
			}
		}

		return true;
	}

	/**
	 * Reference to the block at a path.
	 *
	 * @param array $blocks Blocks.
	 * @param int[] $path   Path.
	 * @return array|null
	 */
	private static function &ref_at( array &$blocks, array $path ) {
		$null = null;
		$node = &$blocks;
		foreach ( $path as $n => $i ) {
			$list = &$node;
			if ( $n > 0 ) {
				if ( ! isset( $node['innerBlocks'] ) ) {
					return $null;
				}
				$list = &$node['innerBlocks'];
			}
			if ( ! isset( $list[ $i ] ) ) {
				return $null;
			}
			$node = &$list[ $i ];
		}

		return $node;
	}

	/**
	 * Comparable heading text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function norm( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) );
	}
}
