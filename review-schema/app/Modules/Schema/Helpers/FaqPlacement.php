<?php
/**
 * FAQ add / replace through MCP (task 4b.3, Developer 2026-11-12): where a
 * post's FAQ is, the plan for a save (dry run), the state token, the save
 * itself, and the per-post change log with undo.
 *
 * Locations: our FAQ block (Gutenberg; FaqBlockEditor), an Elementor
 * accordion with our FAQ toggle (FaqElementorEditor), the saved FAQ meta
 * only. A new FAQ goes at the end, or after an existing heading named
 * exactly once (never guessed). Yoast / Rank Math FAQ blocks are never
 * edited — replaced by our block in the same place only with
 * replace_third_party; otherwise only the saved FAQ is updated. Classic
 * posts: the saved FAQ only (shown by the automatic display). The saved FAQ
 * meta is always updated too, so the page and the FAQPage schema match.
 * Answers: plain text and simple http(s) links only.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\Abilities\ReportFormatter;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqPlacement
 */
class FaqPlacement {

	/** Change log (post meta; post meta is never autoloaded). */
	const LOG_META = '_rtrs_faq_changes';

	/** Entries kept. */
	const LOG_MAX = 10;

	/** Most pairs. */
	const MAX_PAIRS = 20;

	/** Most characters per question / answer. */
	const MAX_QUESTION = 300;

	/** Most characters per answer. */
	const MAX_ANSWER = 3000;

	/** Most characters of after_heading. */
	const MAX_HEADING = 300;

	/**
	 * Largest third-party FAQ block kept in the change log for undo (bytes).
	 */
	const MAX_THIRD_BLOCK = 65536;

	/**
	 * Validate and normalise FAQ pairs: plain-text questions; answers in plain
	 * text and simple links (<a href="http(s)://…">text</a>) only — anything
	 * else is refused, never silently stripped.
	 *
	 * @param mixed $faq Pairs.
	 * @return array[]|\WP_Error
	 */
	public static function pairs( $faq ) {
		if ( ! is_array( $faq ) || [] === $faq || count( $faq ) > self::MAX_PAIRS ) {
			/* translators: %d: most pairs. */
			return self::error( 'rtrs_invalid_faq', sprintf( __( 'Send 1 to %d question/answer pairs.', 'review-schema' ), self::MAX_PAIRS ) );
		}
		$out = [];
		foreach ( array_values( $faq ) as $n => $item ) {
			// Entities are decoded once, so every location stores the same plain text.
			$q = is_array( $item ) && isset( $item['question'] ) && is_string( $item['question'] ) ? trim( html_entity_decode( $item['question'], ENT_QUOTES, 'UTF-8' ) ) : '';
			$a = is_array( $item ) && isset( $item['answer'] ) && is_string( $item['answer'] ) ? trim( $item['answer'] ) : '';
			/* translators: %d: pair number. */
			$at = sprintf( __( 'Pair %d', 'review-schema' ), $n + 1 );
			if ( '' === $q || '' === $a || mb_strlen( $q ) > self::MAX_QUESTION || mb_strlen( $a ) > self::MAX_ANSWER ) {
				/* translators: 1: pair, 2: question limit, 3: answer limit. */
				return self::error( 'rtrs_invalid_faq', sprintf( __( '%1$s: a question (at most %2$d characters) and an answer (at most %3$d characters) are required.', 'review-schema' ), $at, self::MAX_QUESTION, self::MAX_ANSWER ) );
			}
			if ( preg_match( '/[<>]|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $q ) ) {
				return self::error( 'rtrs_invalid_faq', $at . ': ' . __( 'the question must be plain text (no HTML).', 'review-schema' ) );
			}
			$answer = self::answer_html( $a );
			if ( null === $answer ) {
				return self::error( 'rtrs_invalid_faq', $at . ': ' . __( 'the answer may contain only plain text and simple links (<a href="https://…">text</a>); nothing was saved.', 'review-schema' ) );
			}
			$out[] = [
				'question' => $q,
				'answer'   => $answer,
			];
		}

		return $out;
	}

	/**
	 * An answer as safe HTML: text escaped, <a href="http(s)://…">text</a>
	 * kept; null when it has any other markup. Escaped the way the block
	 * editor serialises it (text: & and < only; href: & as &amp;), so the
	 * FAQ block's markup is exactly what the editor's save() produces.
	 *
	 * @param string $answer Answer.
	 * @return string|null
	 */
	public static function answer_html( $answer ) {
		$answer = (string) $answer;
		if ( preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $answer ) ) {
			return null;
		}
		$parts = preg_split( '#<a\s++href="(https?://[^"<>\s]++)"\s*+>([^<>]*+)</a>#i', $answer, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( (array) $parts as $i => $part ) {
			$kind = $i % 3;
			if ( 0 === $kind ) {
				if ( false !== strpos( $part, '<' ) || false !== strpos( $part, '>' ) ) {
					return null;
				}
				$html .= self::text_html( $part );
			} elseif ( 1 === $kind ) {
				$url = esc_url( $part, [ 'http', 'https' ] );
				if ( '' === $url ) {
					return null;
				}
				// esc_url's &#038; / &#039; as the editor writes them (inside double quotes).
				$html .= '<a href="' . str_replace( [ '&#038;', '&#039;' ], [ '&amp;', "'" ], $url ) . '">';
			} else {
				$html .= self::text_html( $part ) . '</a>';
			}
		}

		return $html;
	}

	/**
	 * Plain text as HTML text, escaped like the block editor does (& and <;
	 * quotes stay as they are). Entities in the input are decoded first, so
	 * nothing is double-encoded.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function text_html( $text ) {
		$text = wp_check_invalid_utf8( html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return str_replace( [ '&', '<', '>' ], [ '&amp;', '&lt;', '&gt;' ], $text );
	}

	/**
	 * Hash of what the preview read (modified time, content, Elementor data,
	 * the saved FAQ and its mirror marker) and of the change it showed (action, location, place,
	 * final FAQ), so a token approves exactly that change on that post state.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $plan Plan (see plan() / undo_plan()).
	 * @return string
	 */
	public static function state_token( \WP_Post $post, array $plan ) {
		$post = get_post( $post->ID );

		return hash(
			'sha256',
			wp_json_encode(
				[
					(int) $post->ID,
					(string) $post->post_modified_gmt,
					(string) $post->post_content,
					(string) get_post_meta( $post->ID, '_elementor_data', true ),
					get_post_meta( $post->ID, FaqPageMeta::META_KEY, true ),
					(string) get_post_meta( $post->ID, FaqSources::MIRROR_KEY, true ),
					[ $plan['action'] ?? '', $plan['location'] ?? '', $plan['target'] ?? [], $plan['final'] ?? [], $plan['undo_of'] ?? '' ],
				]
			)
		);
	}

	/**
	 * Whether the post is built with Elementor (whether or not Elementor runs).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_elementor( $post_id ) {
		return 'builder' === get_post_meta( (int) $post_id, '_elementor_edit_mode', true );
	}

	/**
	 * Refusals that apply to any save: trash, another user editing the post,
	 * an Elementor page while Elementor is not active.
	 *
	 * @param \WP_Post $post Post.
	 * @return \WP_Error|null
	 */
	public static function guard( \WP_Post $post ) {
		if ( 'trash' === $post->post_status ) {
			return self::error( 'rtrs_post_trashed', __( 'The post is in the trash: nothing was changed.', 'review-schema' ), 409 );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$lock = wp_check_post_lock( $post->ID );
		if ( $lock ) {
			$user = get_userdata( $lock );
			/* translators: %s: user display name. */
			return self::error( 'rtrs_post_locked', sprintf( __( '%s is editing this post right now: nothing was changed. Try again when they are done.', 'review-schema' ), $user ? $user->display_name : __( 'Another user', 'review-schema' ) ), 409 );
		}
		if ( self::is_elementor( $post->ID ) && ! FaqElementorEditor::available() ) {
			return self::error( 'rtrs_elementor_unavailable', __( 'This page is built with Elementor, but Elementor is not active: activate Elementor to change its FAQ.', 'review-schema' ), 409 );
		}

		return null;
	}

	/**
	 * Every FAQ source on the post (generate-faq faq_location): a thin
	 * wrapper of FaqSources::locate() (F1).
	 *
	 * @param \WP_Post $post Post.
	 * @return array[]
	 */
	public static function locations( \WP_Post $post ) {
		return FaqSources::locate( $post );
	}

	/**
	 * The plan of a save (the dry run's content and what the save does).
	 *
	 * @param \WP_Post $post  Post.
	 * @param array[]  $pairs Normalised pairs.
	 * @param array    $opts  location, after_heading, replace_third_party.
	 * @return array|\WP_Error
	 */
	public static function plan( \WP_Post $post, array $pairs, array $opts ) {
		$is_el    = self::is_elementor( $post->ID );
		$content  = (string) $post->post_content;
		$blocks   = $is_el ? [] : FaqBlockEditor::find( $content );
		$ours     = current( array_filter( $blocks, static fn( $b ) => 'our_block' === $b['type'] ) );
		$third    = current( array_filter( $blocks, static fn( $b ) => 'third_party' === $b['type'] ) );
		$accs     = $is_el ? FaqElementorEditor::find( FaqElementorEditor::elements( $post->ID ) ) : [];
		$heading  = isset( $opts['after_heading'] ) && is_string( $opts['after_heading'] ) ? trim( $opts['after_heading'] ) : '';
		$location = isset( $opts['location'] ) && is_string( $opts['location'] ) ? $opts['location'] : '';
		$classic  = ! $is_el && '' !== trim( $content ) && ! has_blocks( $content );
		$meta     = FaqSources::meta_pairs( $post->ID );
		// Whether the saved FAQ is shown (FaqSources::locate(); never a mirror, F1 D4).
		$shown = (bool) array_filter( FaqSources::locate( $post ), static fn( $row ) => 'saved_faq' === $row['source'] && $row['visible'] );
		if ( '' === $location ) {
			if ( $is_el ) {
				$location = $accs || ! ( $meta && $shown ) ? 'elementor' : 'meta';
			} elseif ( $ours || $third ) {
				$location = 'our_block';
			} elseif ( $meta && $shown ) {
				$location = 'meta';
			} else {
				$location = $classic || '' === trim( $content ) ? 'meta' : 'our_block';
			}
		}
		$base = [
			'location' => $location,
			'final'    => $pairs,
			'meta_before' => $meta,
		];

		if ( 'elementor' === $location ) {
			if ( ! $is_el ) {
				return self::error( 'rtrs_invalid_location', __( 'location elementor: this post is not built with Elementor.', 'review-schema' ) );
			}
			if ( $accs ) {
				if ( '' !== $heading ) {
					return self::error( 'rtrs_invalid_location', __( 'after_heading only applies when a new FAQ is added; this page already has a FAQ accordion, which is replaced.', 'review-schema' ) );
				}
				return $base + [
					'action' => 'replace',
					'target' => [ 'widget_id' => $accs[0]['widget_id'], 'widget' => $accs[0]['widget'] ],
					'before' => $accs[0]['pairs'],
					/* translators: 1: widget type, 2: widget ID. */
					'where'  => sprintf( __( 'Replaces the questions of the FAQ accordion (%1$s, Elementor widget %2$s); its other settings stay.', 'review-schema' ), $accs[0]['widget'], $accs[0]['widget_id'] ),
				];
			}
			$after  = null;
			$nested = FaqElementorEditor::has_nested();
			if ( '' !== $heading ) {
				$found = FaqElementorEditor::headings( FaqElementorEditor::elements( $post->ID ), $heading );
				if ( 1 !== count( $found ) ) {
					return self::heading_error( count( $found ) );
				}
				$after = $found[0];
			}
			return $base + [
				'action' => 'add',
				'target' => [ 'after' => $after, 'nested' => $nested ],
				'before' => [],
				'where'  => ( $nested ? __( 'Adds a Nested Accordion with "Enable FAQ Schema" on', 'review-schema' ) : __( 'Adds an Accordion with "Enable FAQ Schema" on', 'review-schema' ) ) . ' ' . ( null === $after
					? __( 'at the end of the page.', 'review-schema' )
					/* translators: %s: heading text. */
					: sprintf( __( 'right after the heading "%s".', 'review-schema' ), $heading ) ),
			];
		}
		if ( 'our_block' === $location && $is_el ) {
			return self::error( 'rtrs_invalid_location', __( 'This page is built with Elementor: use location elementor (or meta).', 'review-schema' ) );
		}
		if ( 'our_block' === $location && $third ) {
			if ( empty( $opts['replace_third_party'] ) ) {
				return $base + [
					'action' => 'meta_only',
					'target' => [],
					'before' => $meta,
					'where'  => sprintf(
						/* translators: %s: plugin name. */
						__( 'The %s FAQ block is kept (never edited). Only the saved FAQ is updated; it is not shown while that FAQ block is on the page (one FAQ per page). To show this FAQ instead, preview again with replace_third_party: true (the user must approve replacing their block).', 'review-schema' ),
						'yoast' === $third['plugin'] ? 'Yoast' : 'Rank Math'
					),
					'note'   => 'third_party_kept',
				];
			}
			if ( ! FaqBlockEditor::round_trips( $content ) ) {
				return self::round_trip_error();
			}
			$third_block = self::block_markup( $content, $third['path'] );
			if ( strlen( $third_block ) > self::MAX_THIRD_BLOCK ) {
				return self::error( 'rtrs_third_party_too_large', __( 'That FAQ block is too large to keep for undo: nothing was changed.', 'review-schema' ) );
			}
			return $base + [
				'action' => 'replace_third_party',
				'target' => [ 'path' => $third['path'], 'ref' => $third['ref'], 'plugin' => $third['plugin'] ],
				'before' => $third['pairs'],
				'third_block' => $third_block,
				/* translators: 1: plugin name, 2: block position. */
				'where'  => sprintf( __( 'Removes the %1$s FAQ block (FAQ block %2$d on the page) and puts the SchemaEngine AI FAQ block in the same place.', 'review-schema' ), 'yoast' === $third['plugin'] ? 'Yoast' : 'Rank Math', $third['position'] ),
			];
		}
		if ( 'our_block' === $location && ( $classic || '' === trim( $content ) ) ) {
			$location = 'meta';
		}
		if ( 'our_block' === $location ) {
			if ( ! FaqBlockEditor::round_trips( $content ) ) {
				return self::round_trip_error();
			}
			if ( $ours ) {
				if ( '' !== $heading ) {
					return self::error( 'rtrs_invalid_location', __( 'after_heading only applies when a new FAQ is added; this post already has a FAQ block, which is replaced.', 'review-schema' ) );
				}
				return array_merge(
					$base,
					[
						'action' => 'replace',
						'target' => [ 'path' => $ours['path'], 'ref' => $ours['ref'] ],
						'before' => $ours['pairs'],
						/* translators: %d: block position. */
						'where'  => sprintf( __( 'Replaces the questions of the SchemaEngine AI FAQ block (FAQ block %d on the page); every other block stays as it is.', 'review-schema' ), $ours['position'] ),
					]
				);
			}
			$after = null;
			if ( '' !== $heading ) {
				$found = FaqBlockEditor::headings( $content, $heading );
				if ( 1 !== count( $found ) ) {
					return self::heading_error( count( $found ) );
				}
				$after = $found[0];
			}
			return array_merge(
				$base,
				[
					'action' => 'add',
					'target' => [ 'after' => $after ],
					'before' => [],
					'where'  => null === $after
						? __( 'Adds a SchemaEngine AI FAQ block at the end of the content.', 'review-schema' )
						/* translators: %s: heading text. */
						: sprintf( __( 'Adds a SchemaEngine AI FAQ block right after the heading "%s".', 'review-schema' ), $heading ),
				]
			);
		}
		if ( ! in_array( $location, [ 'meta', 'our_block' ], true ) ) {
			return self::error( 'rtrs_invalid_location', __( 'location must be our_block, elementor or meta.', 'review-schema' ) );
		}
		$base['location'] = 'meta';
		$shown            = $classic || '' === trim( $content ) ? __( 'This post has no blocks: the FAQ is saved as the post\'s FAQ and shown after the content automatically ("Show saved FAQ on the page").', 'review-schema' ) : __( 'Only the saved FAQ is updated.', 'review-schema' );

		return $base + [
			'action' => 'meta_only',
			'target' => [],
			'before' => $meta,
			'where'  => $shown,
		];
	}

	/**
	 * The undo plan of a log entry (restores "before" at that location).
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $id   Log entry ID.
	 * @return array|\WP_Error
	 */
	public static function undo_plan( \WP_Post $post, $id ) {
		$log   = self::log( $post->ID );
		$index = null;
		foreach ( $log as $i => $entry ) {
			if ( $entry['id'] === $id ) {
				$index = $i;
			}
		}
		if ( null === $index ) {
			return self::error( 'rtrs_undo_unknown', __( 'No FAQ change with that id in this post\'s change log.', 'review-schema' ), 404 );
		}
		$entry = $log[ $index ];
		$later = array_slice( $log, $index + 1 );
		if ( $later ) {
			$next = $later[0];
			return self::changed_again( $next['time'], $next['user_name'] );
		}
		// F1d: a merge's undo writes the whole earlier content back, so it needs the post exactly as the merge saved it.
		if ( 'merge_section' === $entry['action'] && ( ! isset( $entry['content_after'] ) || md5( (string) get_post( $post->ID )->post_content ) !== $entry['content_after'] ) ) {
			$user = get_userdata( (int) get_post_meta( $post->ID, '_edit_last', true ) );
			return self::changed_again( (string) get_post( $post->ID )->post_modified_gmt, $user ? $user->display_name : __( 'someone', 'review-schema' ) );
		}
		$now = self::current_at( $post, $entry );
		if ( null === $now || array_column( $now, 'question' ) !== array_column( $entry['after'], 'question' ) || array_column( $now, 'answer' ) !== array_column( $entry['after'], 'answer' ) || FaqSources::meta_pairs( $post->ID ) != $entry['after_meta'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
			$author = get_the_modified_author();
			$user   = get_userdata( (int) get_post_meta( $post->ID, '_edit_last', true ) );
			return self::changed_again( (string) $post->post_modified_gmt, $user ? $user->display_name : ( $author ? $author : __( 'someone', 'review-schema' ) ) );
		}

		return [
			'location'    => $entry['location'],
			'action'      => 'undo',
			'undo_of'     => $entry['id'],
			'undo_action' => $entry['action'],
			'target'      => $entry['after_target'],
			'final'       => $entry['before'],
			'before'      => $entry['after'],
			'meta_before' => FaqSources::meta_pairs( $post->ID ),
			'meta_after'  => $entry['meta_before'],
			// The mirror marker as it was before that change (entries before F1: unchanged).
			'mirror_after' => array_key_exists( 'mirror_before', $entry ) ? (string) $entry['mirror_before'] : null,
			'third_block' => $entry['third_block'] ?? '',
			// F1d: the whole content before a merge (undo restores it byte for byte).
			'content_before' => isset( $entry['content_before'] ) && is_string( $entry['content_before'] ) ? $entry['content_before'] : null,
			/* translators: %s: date. */
			'where'       => 'merge_section' === $entry['action']
				/* translators: %s: date. */
				? sprintf( __( 'Undoes the FAQ merge of %s: restores the whole post content as it was before the merge (the FAQ written as headings comes back, the FAQ block as it was).', 'review-schema' ), $entry['time'] )
				/* translators: %s: date. */
				: sprintf( __( 'Undoes the FAQ change of %s: restores the FAQ as it was before, in the same place.', 'review-schema' ), $entry['time'] ),
		];
	}

	/**
	 * The dry-run output of a plan.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $plan Plan.
	 * @return array
	 */
	public static function preview( \WP_Post $post, array $plan ) {
		$final = $plan['final'];
		$prev  = array_column( $plan['before'], 'answer', 'question' );
		$next  = array_column( $final, 'answer', 'question' );
		$diff  = [
			'added'   => array_values( array_diff( array_keys( $next ), array_keys( $prev ) ) ),
			'changed' => array_values( array_filter( array_keys( array_intersect_key( $next, $prev ) ), static fn( $q ) => $prev[ $q ] !== $next[ $q ] ) ),
			'removed' => array_values( array_diff( array_keys( $prev ), array_keys( $next ) ) ),
		];
		$third = FaqSources::third_party( $post->ID );
		if ( 'meta_only' === $plan['action'] ) {
			$prints = '' !== $third
				? sprintf( /* translators: %s: plugin. */ __( 'The %s FAQPage keeps printing; SchemaEngine AI prints none.', 'review-schema' ), $third )
				: ( FaqSources::meta_visible( $post->ID ) || ! FaqSources::other_faq_on_page( $post->ID ) ? __( 'FAQPage of the saved FAQ (these questions), while it is shown on the page.', 'review-schema' ) : __( 'The FAQPage of the FAQ already on the page; the saved FAQ is not shown, so it prints none.', 'review-schema' ) );
		} elseif ( 'undo' === $plan['action'] ) {
			$prints = __( 'The FAQPage of the restored FAQ (exactly one per page).', 'review-schema' );
		} else {
			$prints = __( 'FAQPage of this FAQ (these questions) — exactly one per page.', 'review-schema' );
		}

		return [
			'final_faq'      => $final,
			'action'         => $plan['action'],
			'location'       => $plan['location'],
			'where'          => $plan['where'],
			'before'         => self::questions( $plan['before'] ),
			'diff'           => $diff,
			'faqpage'        => $prints,
			'state_token'    => self::state_token( $post, $plan ),
			'must_show_user' => __( 'Show the user the complete final_faq and where it goes before asking to save.', 'review-schema' ),
		] + ( 'merge_section' === $plan['action'] ? [
			'merged' => array_values( (array) ( $plan['merged'] ?? [] ) ),
			'moved'  => array_values( (array) ( $plan['moved'] ?? [] ) ),
		] : [] );
	}

	/**
	 * Whether a merged post reads back as F1d requires: exactly one visible
	 * FAQ, the SchemaEngine AI FAQ block (the winner), no FAQ written as
	 * headings left, and the printed FAQPage has every question of $final.
	 *
	 * @param \WP_Post $post  Post (fresh).
	 * @param array[]  $final Final FAQ.
	 * @return bool
	 */
	private static function merge_ok( \WP_Post $post, array $final ) {
		$rows    = FaqSources::locate( $post );
		$visible = array_filter( $rows, static fn( $r ) => ! empty( $r['visible'] ) );
		$winner  = FaqSources::winner_row( $rows );
		$section = array_filter( $rows, static fn( $r ) => FaqSources::CONTENT_SECTION === $r['source'] );
		$printed = self::printed_questions( $post );

		return 1 === count( $visible ) && 'our_block' === ( $winner['source'] ?? '' ) && ! $section
			&& ( ! class_exists( PrintedSchema::class ) || ( null !== $printed && array_column( $final, 'question' ) === array_map( static fn( $q ) => html_entity_decode( $q, ENT_QUOTES, 'UTF-8' ), $printed ) ) );
	}

	/**
	 * The content change of a plan, not written yet: the new post content or
	 * Elementor elements, and where the FAQ is in it.
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $plan Plan.
	 * @return array|\WP_Error { kind: none | blocks | elementor, new, faq_id, faq_ref, after_target }
	 */
	private static function change( \WP_Post $post, array $plan ) {
		$target = $plan['target'];
		$undo   = 'undo' === $plan['action'];
		$action = $undo ? $plan['undo_action'] : $plan['action'];
		$out    = [
			'kind'         => 'none',
			'new'          => null,
			'faq_id'       => '',
			'faq_ref'      => '',
			'after_target' => $target,
		];
		if ( 'meta_only' === $action ) {
			return $out;
		}
		if ( 'elementor' === $plan['location'] ) {
			$elements = FaqElementorEditor::elements( $post->ID );
			$faq_id   = (string) ( $target['widget_id'] ?? '' );
			if ( $undo && 'add' === $action ) {
				$new    = FaqElementorEditor::without( $elements, $target['widget_id'] );
				$faq_id = '';
			} elseif ( 'replace' === $action || $undo ) {
				$new = FaqElementorEditor::with_items( $elements, $target['widget_id'], $plan['final'] );
			} else {
				$widget              = FaqElementorEditor::build( $plan['final'], ! empty( $target['nested'] ) );
				$new                 = FaqElementorEditor::with_added( $elements, $widget, $target['after'] );
				$faq_id              = (string) $widget['id'];
				$out['after_target'] = [ 'widget_id' => $widget['id'], 'widget' => $widget['widgetType'] ];
			}
			if ( null === $new ) {
				return self::error( 'rtrs_location_gone', __( 'The FAQ accordion is no longer on the page: nothing was changed. Run the preview again.', 'review-schema' ), 409 );
			}
			return array_merge( $out, [ 'kind' => 'elementor', 'new' => $new, 'faq_id' => $faq_id ] );
		}
		if ( 'our_block' !== $plan['location'] ) {
			return $out;
		}
		// F1d: a FAQ written as headings moved into the FAQ block; its undo puts the whole content back as it was.
		if ( 'merge_section' === $action ) {
			if ( $undo ) {
				return isset( $plan['content_before'] ) && is_string( $plan['content_before'] )
					? array_merge( $out, [ 'kind' => 'blocks', 'new' => $plan['content_before'] ] )
					: self::error( 'rtrs_undo_unknown', __( 'This FAQ change can\'t be undone: its earlier content was not kept.', 'review-schema' ), 409 );
			}
			return array_merge(
				$out,
				[
					'kind'    => 'blocks',
					'new'     => (string) $plan['content_after'],
					'faq_ref' => 'b' . substr( md5( serialize_block( FaqBlockEditor::build( $plan['final'] ) ) ), 0, 12 ),
				]
			);
		}
		$content = (string) get_post( $post->ID )->post_content;
		$block   = null;
		if ( $undo ) {
			$found = current( array_filter( FaqBlockEditor::find( $content ), static fn( $b ) => $b['ref'] === $target['ref'] ) );
			if ( ! $found ) {
				return self::error( 'rtrs_location_gone', __( 'The FAQ block is no longer on the page: nothing was changed.', 'review-schema' ), 409 );
			}
			if ( 'add' === $action ) {
				$new = FaqBlockEditor::remove( $content, $found['path'] );
			} elseif ( 'replace_third_party' === $action ) {
				$orig  = parse_blocks( (string) $plan['third_block'] );
				$block = $orig ? $orig[0] : null;
				$new   = $block ? FaqBlockEditor::replace( $content, $found['path'], $block ) : null;
			} else {
				$block = FaqBlockEditor::build( $plan['final'] );
				$new   = FaqBlockEditor::replace( $content, $found['path'], $block );
			}
		} else {
			$block = FaqBlockEditor::build( $plan['final'] );
			if ( 'add' === $action ) {
				$new = null === $target['after'] ? FaqBlockEditor::append( $content, $block ) : FaqBlockEditor::insert_after( $content, $target['after'], $block );
			} else {
				$new = FaqBlockEditor::replace( $content, $target['path'], $block );
			}
		}
		if ( null === $new ) {
			return self::error( 'rtrs_location_gone', __( 'The place for the FAQ is no longer in the content: nothing was changed. Run the preview again.', 'review-schema' ), 409 );
		}

		return array_merge(
			$out,
			[
				'kind'    => 'blocks',
				'new'     => $new,
				'faq_ref' => $block ? 'b' . substr( md5( serialize_block( $block ) ), 0, 12 ) : '',
			]
		);
	}

	/**
	 * Elementor's elementor/document/save/data filter for a simulated save,
	 * run with Elementor's and Elementor Pro's own callbacks only (21, item 7):
	 * this is not a save, so an add-on's callback must not act on it (store,
	 * log, send). Elementor's and Elementor Pro's callbacks only clean the data.
	 * The hook is restored as it was.
	 *
	 * @param array  $data     Document data ( 'elements' => … ).
	 * @param object $document Elementor document.
	 * @return mixed
	 */
	private static function elementor_save_data( array $data, $document ) {
		global $wp_filter;
		$hook  = 'elementor/document/save/data';
		$saved = isset( $wp_filter[ $hook ] ) && $wp_filter[ $hook ] instanceof \WP_Hook ? clone $wp_filter[ $hook ] : null;
		if ( $saved ) {
			foreach ( $saved->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! self::is_elementor_callback( $callback['function'] ) ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
		try {
			return apply_filters( $hook, $data, $document ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Elementor's own elementor/document/save/data filter, run for a simulated save.
		} finally {
			if ( $saved ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the hook as it was.
				$wp_filter[ $hook ] = $saved;
			}
		}
	}

	/**
	 * Whether a callback is defined in Elementor or Elementor Pro.
	 *
	 * @param mixed $callback Callback.
	 * @return bool
	 */
	private static function is_elementor_callback( $callback ) {
		$dirs = [];
		foreach ( [ 'ELEMENTOR_PATH', 'ELEMENTOR_PRO_PATH' ] as $constant ) {
			if ( defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
				$dirs[] = wp_normalize_path( trailingslashit( (string) realpath( constant( $constant ) ) ) );
			}
		}
		try {
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$ref = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$ref = new \ReflectionMethod( $callback );
			} elseif ( $callback instanceof \Closure || is_string( $callback ) ) {
				$ref = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return false;
			}
		} catch ( \ReflectionException $e ) {
			return false;
		}
		$file = $ref->getFileName();
		if ( ! is_string( $file ) || '' === $file ) {
			return false;
		}
		$file = wp_normalize_path( (string) realpath( $file ) );
		foreach ( $dirs as $dir ) {
			if ( '/' !== $dir && 0 === strpos( $file, $dir ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Refusal when the save would also change other content: for a user
	 * without unfiltered_html, WordPress (wp_filter_post_kses on save) or
	 * Elementor (Utils::kses_post_deep in Document::save) filters the whole
	 * post, not just the FAQ (Elementor: its elementor/document/save/data
	 * filter too). Everything outside the FAQ block / widget is
	 * compared before and after that filter (entity-only differences such as
	 * & → &amp; render the same and do not count).
	 *
	 * @param \WP_Post $post Post.
	 * @param array    $plan Plan.
	 * @return \WP_Error|null
	 */
	public static function other_content( \WP_Post $post, array $plan ) {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return null;
		}
		$change = self::change( $post, $plan );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$changed = [];
		if ( 'elementor' === $change['kind'] ) {
			// Elementor's own save/data filter first (its content sanitizer cleans heading titles), then its kses.
			$document = FaqElementorEditor::available() ? \Elementor\Plugin::$instance->documents->get( (int) $post->ID, false ) : null;
			$data     = $document ? self::elementor_save_data( [ 'elements' => $change['new'] ], $document ) : [ 'elements' => $change['new'] ];
			$elements = is_array( $data ) && isset( $data['elements'] ) && is_array( $data['elements'] ) ? $data['elements'] : [];
			$filtered = class_exists( '\Elementor\Utils' ) && method_exists( '\Elementor\Utils', 'kses_post_deep' )
				? \Elementor\Utils::kses_post_deep( $elements )
				: map_deep( $elements, static fn( $v ) => is_string( $v ) ? wp_kses_post( $v ) : $v );
			$changed  = self::changed_elements( $change['new'], (array) $filtered, $change['faq_id'] );
		} elseif ( 'blocks' === $change['kind'] ) {
			$filtered = wp_unslash( wp_filter_post_kses( wp_slash( $change['new'] ) ) );
			$skip     = null;
			foreach ( FaqBlockEditor::find( $change['new'] ) as $b ) {
				if ( '' !== $change['faq_ref'] && $b['ref'] === $change['faq_ref'] ) {
					$skip = $b['path'];
				}
			}
			$changed = self::changed_blocks( parse_blocks( $change['new'] ), parse_blocks( $filtered ), $skip, [] );
		}
		if ( ! $changed ) {
			return null;
		}

		return self::error(
			'rtrs_faq_other_content',
			__( 'Saving would also change other content on this post, because your role can\'t save unfiltered HTML. Edit this post in the editor instead, or ask an editor or administrator.', 'review-schema' )
			/* translators: 1: number of blocks or widgets, 2: their block names or widget types. */
			. ' ' . sprintf( _n( '%1$d block or widget would change: %2$s.', '%1$d blocks or widgets would change: %2$s.', count( $changed ), 'review-schema' ), count( $changed ), implode( ', ', $changed ) ),
			403,
			[
				'count' => count( $changed ),
				'names' => $changed,
			]
		);
	}

	/**
	 * Names of the blocks whose own markup or attributes differ (the FAQ
	 * block at $skip and its inner blocks not compared).
	 *
	 * @param array      $a    Blocks before the filter.
	 * @param array      $b    Blocks after the filter.
	 * @param int[]|null $skip Path of the FAQ block.
	 * @param int[]      $path Path of this level.
	 * @return string[]
	 */
	private static function changed_blocks( array $a, array $b, $skip, array $path ) {
		$out  = [];
		$name = static fn( $blk ) => preg_replace( '#[^a-z0-9/_-]#', '', (string) ( $blk['blockName'] ?? 'core/freeform' ) );
		$own  = static fn( $blk ) => self::decoded( [ $blk['blockName'] ?? null, $blk['attrs'] ?? [], array_values( array_filter( (array) ( $blk['innerContent'] ?? [] ), 'is_string' ) ) ] );
		// Blocks the filter would add at this level (none expected) count as changes too.
		foreach ( array_slice( $b, count( $a ) ) as $extra ) {
			$out[] = $name( $extra );
		}
		foreach ( $a as $i => $blk ) {
			$here = array_merge( $path, [ $i ] );
			if ( $here === $skip ) {
				continue;
			}
			$other = $b[ $i ] ?? null;
			if ( ! is_array( $other ) || $own( $blk ) !== $own( $other ) ) {
				if ( null !== ( $blk['blockName'] ?? null ) || '' !== trim( (string) ( $blk['innerHTML'] ?? '' ) ) ) {
					$out[] = $name( $blk );
				}
				if ( ! is_array( $other ) ) {
					continue;
				}
			}
			$out = array_merge( $out, self::changed_blocks( (array) ( $blk['innerBlocks'] ?? [] ), (array) ( $other['innerBlocks'] ?? [] ), $skip, $here ) );
		}

		return $out;
	}

	/**
	 * Types of the Elementor elements whose settings differ (the FAQ widget
	 * and its children not compared).
	 *
	 * @param array  $a      Elements before the filter.
	 * @param array  $b      Elements after the filter.
	 * @param string $faq_id FAQ widget ID.
	 * @return string[]
	 */
	private static function changed_elements( array $a, array $b, $faq_id ) {
		$out = [];
		foreach ( $a as $i => $el ) {
			if ( ! is_array( $el ) || ( '' !== $faq_id && (string) ( $el['id'] ?? '' ) === $faq_id ) ) {
				continue;
			}
			$other = isset( $b[ $i ] ) && is_array( $b[ $i ] ) ? $b[ $i ] : null;
			$mine  = $el;
			$theirs = (array) $other;
			unset( $mine['elements'], $theirs['elements'] );
			if ( null === $other || self::decoded( $mine ) !== self::decoded( $theirs ) ) {
				$out[] = sanitize_key( (string) ( $el['widgetType'] ?? $el['elType'] ?? 'element' ) );
			}
			if ( null !== $other ) {
				$out = array_merge( $out, self::changed_elements( (array) ( $el['elements'] ?? [] ), (array) ( $other['elements'] ?? [] ), $faq_id ) );
			}
		}

		return $out;
	}

	/**
	 * A value with HTML entities decoded in every string (for comparing what
	 * renders, not how it is encoded).
	 *
	 * @param mixed $value Value.
	 * @return string JSON.
	 */
	private static function decoded( $value ) {
		return (string) wp_json_encode( map_deep( $value, static fn( $v ) => is_string( $v ) ? html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $v ) );
	}

	/**
	 * Save a plan (the caller checked confirm, the state token and other
	 * content). Order: 1. the saved FAQ (previous value kept), 2. the content
	 * (wp_update_post / Elementor Document::save), 3. the change log. When 2
	 * fails the saved FAQ is put back exactly and nothing is logged; when 3
	 * fails the save stands with a warning.
	 *
	 * @param \WP_Post $post   Post.
	 * @param array    $plan   Plan.
	 * @param string   $source Change-log source: mcp (save-faq) or settings (the editor).
	 * @return array|\WP_Error { log_id, action, location, warning? }
	 */
	public static function apply( \WP_Post $post, array $plan, $source = 'mcp' ) {
		$undo   = 'undo' === $plan['action'];
		$change = self::change( $post, $plan );
		if ( is_wp_error( $change ) ) {
			return $change;
		}

		// 1. The saved FAQ, keeping the previous value; its mirror marker (F1 D4):
		// a FAQ written into the block or accordion is a copy of it (set), an
		// explicit meta_only write makes it the user's own (cleared), undo puts
		// the marker back as it was.
		$had_meta    = metadata_exists( 'post', $post->ID, FaqPageMeta::META_KEY );
		$prev_meta   = get_post_meta( $post->ID, FaqPageMeta::META_KEY, true );
		$prev_mirror = (string) get_post_meta( $post->ID, FaqSources::MIRROR_KEY, true );
		$meta_after  = $undo ? $plan['meta_after'] : $plan['final'];
		$action      = $undo ? $plan['undo_action'] : $plan['action'];
		if ( $undo ) {
			$mirror_after = null === ( $plan['mirror_after'] ?? null ) ? $prev_mirror : (string) $plan['mirror_after'];
		} else {
			$mirror_after = 'meta_only' === $action ? '' : ( 'elementor' === $plan['location'] ? 'elementor' : 'block' );
		}
		if ( $meta_after ) {
			$meta_ok = false !== update_post_meta( $post->ID, FaqPageMeta::META_KEY, wp_slash( $meta_after ) ) || get_post_meta( $post->ID, FaqPageMeta::META_KEY, true ) == $meta_after; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- unchanged value: update_post_meta returns false.
		} else {
			delete_post_meta( $post->ID, FaqPageMeta::META_KEY );
			$meta_ok      = ! metadata_exists( 'post', $post->ID, FaqPageMeta::META_KEY );
			$mirror_after = '';
		}
		if ( ! $meta_ok ) {
			self::restore_meta( $post->ID, $had_meta, $prev_meta, $prev_mirror );
			return self::save_failed();
		}
		FaqSources::set_mirror( $post->ID, $mirror_after );

		// 2. The content.
		$content_before = self::content_state( $post->ID );
		$failed         = false;
		try {
			if ( 'elementor' === $change['kind'] ) {
				$saved  = FaqElementorEditor::save( $post->ID, $change['new'] );
				$failed = true !== $saved;
			} elseif ( 'blocks' === $change['kind'] ) {
				$saved  = wp_update_post(
					[
						'ID'           => $post->ID,
						'post_content' => wp_slash( $change['new'] ),
					],
					true
				);
				$failed = is_wp_error( $saved ) || ! $saved;
			}
		} catch ( \Throwable $e ) {
			$failed = true;
		}
		$partial = false;
		if ( $failed ) {
			if ( self::content_state( $post->ID ) === $content_before ) {
				self::restore_meta( $post->ID, $had_meta, $prev_meta, $prev_mirror );
				return self::save_failed();
			}
			// The content was written before the error (e.g. a later save hook threw): keep the saved FAQ with it and log it.
			$partial = true;
		}
		clean_post_cache( $post->ID );
		// F1d: read back the merge; any other result than one visible FAQ (the block, no FAQ written as headings) printing every question is rolled back.
		if ( ! $undo && 'merge_section' === $action && ! $partial && ! self::merge_ok( get_post( $post->ID ), $plan['final'] ) ) {
			$back = wp_update_post(
				[
					'ID'           => $post->ID,
					'post_content' => wp_slash( (string) $plan['content_before'] ),
				],
				true
			);
			self::restore_meta( $post->ID, $had_meta, $prev_meta, $prev_mirror );
			if ( class_exists( PrintedSchema::class ) ) {
				PrintedSchema::flush( $post->ID );
			}
			clean_post_cache( $post->ID );
			if ( is_wp_error( $back ) || ! $back || (string) get_post( $post->ID )->post_content !== (string) $plan['content_before'] ) {
				return self::error( 'rtrs_faq_merge_partial', __( 'The merged FAQ did not read back as the only FAQ on the page, and the post could not be put back exactly as it was: check the post (its revisions keep the earlier content).', 'review-schema' ), 500 );
			}
			return self::error( 'rtrs_faq_merge_failed', __( 'The merged FAQ did not read back as the only FAQ on the page, so the post was put back as it was. Use the editor.', 'review-schema' ), 500 );
		}
		$after_target = $change['after_target'];
		if ( 'blocks' === $change['kind'] && ! $undo ) {
			// The ref of the block as saved (kses may have changed its markup).
			$ours         = array_values( array_filter( FaqBlockEditor::find( (string) get_post( $post->ID )->post_content ), static fn( $b ) => 'our_block' === $b['type'] ) );
			$after_target = 1 === count( $ours ) ? [ 'ref' => $ours[0]['ref'] ] : [];
		}
		if ( class_exists( PrintedSchema::class ) ) {
			PrintedSchema::flush( $post->ID );
		}

		// 3. The change log ("after" is the FAQ as saved, so undo can compare it).
		$saved_at = $undo ? $plan['target'] : $after_target;
		$now      = self::current_at( get_post( $post->ID ), [ 'location' => $plan['location'], 'after_target' => $saved_at ] );
		$entry    = self::record(
			$post->ID,
			[
				'source'       => 'settings' === $source ? 'settings' : 'mcp',
				'location'     => $plan['location'],
				'action'       => $plan['action'],
				'undo_of'      => $undo ? $plan['undo_of'] : '',
				'before'       => $plan['before'],
				'after'        => null === $now ? $plan['final'] : $now,
				'meta_before'  => $plan['meta_before'],
				'after_meta'   => FaqSources::meta_pairs( $post->ID ),
				'after_target' => $saved_at,
				'third_block'  => $plan['third_block'] ?? '',
				'mirror_before' => $prev_mirror,
				'mirror_after'  => $mirror_after,
			] + ( ! $undo && 'merge_section' === $action ? [
				'content_before' => (string) $plan['content_before'],
				// The content as saved: undo restores content_before only while the post is still exactly this.
				'content_after'  => md5( (string) get_post( $post->ID )->post_content ),
			] : [] )
		);
		$out      = [
			'log_id'   => $entry ? $entry['id'] : '',
			'action'   => $plan['action'],
			'location' => $plan['location'],
		];
		$warnings = [];
		if ( $partial ) {
			$warnings[] = __( 'The FAQ was saved, but WordPress reported an error after saving: check the post.', 'review-schema' );
		}
		if ( ! $entry ) {
			$warnings[] = __( 'The FAQ was saved, but the change log could not be written: undo is not available for this save.', 'review-schema' );
		}
		if ( $warnings ) {
			$out['warning'] = implode( ' ', $warnings );
		}

		return $out;
	}

	/**
	 * What a content save changes: the post content and the Elementor data,
	 * read fresh from the database.
	 *
	 * @param int $post_id Post ID.
	 * @return string Hash.
	 */
	private static function content_state( $post_id ) {
		clean_post_cache( $post_id );
		wp_cache_delete( $post_id, 'post_meta' );
		$post = get_post( $post_id );

		return md5( (string) ( $post ? $post->post_content : '' ) . "\0" . (string) get_post_meta( $post_id, '_elementor_data', true ) );
	}

	/**
	 * Save a FAQ from the editor (the rtrs-ai/v1/save-faq route and an editor
	 * schema save with a top-level FAQPage) on an Elementor page, through the
	 * same placement as MCP save-faq (Developer 2026-11-12, task 4b.5): the
	 * visible FAQ, else an accordion; replaced or added through Elementor's
	 * document API; the saved FAQ always updated. No preview step (the editor
	 * shows the user what is saved); the same refusals as a save-faq save
	 * (post lock, trash, Elementor inactive, answer rule, other content for
	 * users without unfiltered_html) and the same write order with rollback.
	 * Logged with source settings, so MCP undo can undo it.
	 *
	 * @param \WP_Post $post Post.
	 * @param mixed    $faq  [ { question, answer } ].
	 * @return array|\WP_Error { action, location, message, log_id, warning? }
	 */
	public static function editor_save( \WP_Post $post, $faq ) {
		$guard = self::guard( $post );
		if ( $guard ) {
			return $guard;
		}
		$pairs = self::pairs( $faq );
		if ( is_wp_error( $pairs ) ) {
			return $pairs;
		}
		$plan = self::plan( $post, $pairs, [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$other = self::other_content( $post, $plan );
		if ( is_wp_error( $other ) ) {
			return $other;
		}
		$saved = self::apply( $post, $plan, 'settings' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( 'add' === $saved['action'] ) {
			$message = __( 'FAQ added to the page.', 'review-schema' );
		} elseif ( 'replace' === $saved['action'] ) {
			$message = 'elementor' === $saved['location'] ? __( 'FAQ updated in the accordion.', 'review-schema' ) : __( 'FAQ updated in the FAQ block.', 'review-schema' );
		} else {
			$message = __( 'FAQ saved.', 'review-schema' );
		}

		return $saved + [ 'message' => $message ];
	}

	/**
	 * Put the saved FAQ and its mirror marker back exactly as they were
	 * (deleted when there was none).
	 *
	 * @param int    $post_id     Post ID.
	 * @param bool   $had_meta    Whether there was a saved FAQ.
	 * @param mixed  $prev        Previous value.
	 * @param string $prev_mirror Previous mirror marker ('' = none).
	 * @return void
	 */
	private static function restore_meta( $post_id, $had_meta, $prev, $prev_mirror = '' ) {
		if ( $had_meta ) {
			update_post_meta( $post_id, FaqPageMeta::META_KEY, wp_slash( $prev ) );
		} else {
			delete_post_meta( $post_id, FaqPageMeta::META_KEY );
		}
		if ( '' !== (string) $prev_mirror ) {
			update_post_meta( $post_id, FaqSources::MIRROR_KEY, $prev_mirror );
		} else {
			delete_post_meta( $post_id, FaqSources::MIRROR_KEY );
		}
		clean_post_cache( $post_id );
	}

	/**
	 * The error of a save that was rolled back.
	 *
	 * @return \WP_Error
	 */
	private static function save_failed() {
		return self::error( 'rtrs_faq_save_failed', __( 'The FAQ could not be saved, so nothing was changed. Try again, or edit the post in the editor.', 'review-schema' ), 500 );
	}

	/**
	 * The post's FAQ change log (oldest first).
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function log( $post_id ) {
		$log = get_post_meta( (int) $post_id, self::LOG_META, true );

		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : [];
	}

	/**
	 * The log as returned to the client (no stored markup).
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function public_log( $post_id ) {
		return array_map(
			static fn( $e ) => [
				'id'        => $e['id'],
				'time'      => $e['time'],
				'user'      => $e['user_name'],
				'source'    => $e['source'],
				'location'  => $e['location'],
				'action'    => $e['action'],
				'before'    => self::questions( $e['before'] ),
				'after'     => self::questions( $e['after'] ),
			],
			self::log( $post_id )
		);
	}

	/**
	 * Append a log entry (the last LOG_MAX kept).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    Entry data.
	 * @return array|null Entry; null when it could not be written.
	 */
	private static function record( $post_id, array $data ) {
		$user  = wp_get_current_user();
		$entry = array_merge(
			[
				'id'        => 'faq' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 ),
				'time'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'user_id'   => (int) $user->ID,
				'user_name' => $user->ID ? (string) $user->display_name : '',
				'source'    => 'mcp',
			],
			$data
		);
		$log   = array_slice( array_merge( self::log( $post_id ), [ $entry ] ), -self::LOG_MAX );

		// wp_slash() counteracts the wp_unslash() inside update_post_meta() (backslashes kept for undo).
		return false === update_post_meta( $post_id, self::LOG_META, wp_slash( $log ) ) ? null : $entry;
	}

	/**
	 * The FAQ now at a log entry's location (null when it is gone).
	 *
	 * @param \WP_Post $post  Post.
	 * @param array    $entry Entry.
	 * @return array[]|null
	 */
	private static function current_at( \WP_Post $post, array $entry ) {
		$t = (array) ( $entry['after_target'] ?? [] );
		if ( 'elementor' === $entry['location'] && isset( $t['widget_id'] ) ) {
			foreach ( FaqElementorEditor::find( FaqElementorEditor::elements( $post->ID ) ) as $acc ) {
				if ( $acc['widget_id'] === $t['widget_id'] ) {
					return $acc['pairs'];
				}
			}
			return null;
		}
		if ( 'our_block' === $entry['location'] && isset( $t['ref'] ) ) {
			foreach ( FaqBlockEditor::find( (string) $post->post_content ) as $b ) {
				if ( $b['ref'] === $t['ref'] ) {
					return $b['pairs'];
				}
			}
			return null;
		}

		return FaqSources::meta_pairs( $post->ID );
	}

	/**
	 * The questions of the FAQPage the page prints now (null: none).
	 *
	 * @param \WP_Post $post Post.
	 * @return string[]|null
	 */
	public static function printed_questions( \WP_Post $post ) {
		if ( ! class_exists( PrintedSchema::class ) ) {
			return null;
		}
		foreach ( PrintedSchema::graph( $post ) as $node ) {
			if ( is_array( $node ) && in_array( 'FAQPage', (array) ( $node['@type'] ?? [] ), true ) ) {
				$items = isset( $node['mainEntity']['@type'] ) ? [ $node['mainEntity'] ] : (array) ( $node['mainEntity'] ?? [] );
				return array_values( array_map( static fn( $q ) => html_entity_decode( (string) ( $q['name'] ?? '' ), ENT_QUOTES, 'UTF-8' ), array_filter( $items, 'is_array' ) ) );
			}
		}

		return null;
	}

	/**
	 * Pairs for output: text capped as everywhere in the MCP output.
	 *
	 * @param array[] $pairs Pairs.
	 * @return array[]
	 */
	public static function questions( array $pairs ) {
		return array_values(
			array_map(
				static fn( $p ) => [
					'question' => ReportFormatter::text( (string) ( $p['question'] ?? '' ) ),
					'answer'   => ReportFormatter::text( wp_strip_all_tags( (string) ( $p['answer'] ?? '' ) ) ),
				],
				array_filter( $pairs, 'is_array' )
			)
		);
	}

	/**
	 * The serialised block at a path (to restore a replaced third-party block).
	 *
	 * @param string $content Content.
	 * @param int[]  $path    Path.
	 * @return string
	 */
	private static function block_markup( $content, array $path ) {
		$node = [ 'innerBlocks' => parse_blocks( (string) $content ) ];
		foreach ( $path as $i ) {
			if ( ! isset( $node['innerBlocks'][ $i ] ) ) {
				return '';
			}
			$node = $node['innerBlocks'][ $i ];
		}

		return serialize_block( $node );
	}

	/**
	 * "Changed again" refusal.
	 *
	 * @param string $time GMT time.
	 * @param string $user User name.
	 * @return \WP_Error
	 */
	private static function changed_again( $time, $user ) {
		/* translators: 1: date, 2: user. */
		return self::error( 'rtrs_undo_conflict', sprintf( __( 'This FAQ was changed again on %1$s by %2$s; undo would overwrite that.', 'review-schema' ), $time, '' !== (string) $user ? $user : __( 'someone', 'review-schema' ) ), 409 );
	}

	/**
	 * after_heading not found exactly once.
	 *
	 * @param int $count Matches.
	 * @return \WP_Error
	 */
	private static function heading_error( $count ) {
		return self::error(
			'rtrs_heading_not_unique',
			0 === $count
				? __( 'after_heading: no heading with exactly that text. Nothing was planned; use the exact text of an existing heading, or leave after_heading out to add the FAQ at the end.', 'review-schema' )
				/* translators: %d: matches. */
				: sprintf( __( 'after_heading: %d headings have exactly that text, so the place is not clear. Nothing was planned.', 'review-schema' ), $count )
		);
	}

	/**
	 * Content that does not serialise back to the same bytes.
	 *
	 * @return \WP_Error
	 */
	private static function round_trip_error() {
		return self::error( 'rtrs_content_not_safe', __( 'This post\'s content cannot be changed without also changing other blocks, so nothing was planned. Add the FAQ block in the editor, or use location meta.', 'review-schema' ), 409 );
	}

	/**
	 * An error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param array  $other   Other content that would change (count, names).
	 * @return \WP_Error
	 */
	private static function error( $code, $message, $status = 400, array $other = [] ) {
		$data = [ 'status' => $status ];
		if ( $other ) {
			$data['other_content'] = $other;
		}

		return new \WP_Error( $code, $message, $data );
	}
}
