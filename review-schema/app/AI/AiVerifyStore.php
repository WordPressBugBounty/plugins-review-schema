<?php
/**
 * Persistence for "Review with AI" channel results (D30).
 *
 * A channel review (bounded AI re-score) is produced on demand by the Pro
 * ChannelAiVerifier and is otherwise ephemeral. This store keeps it in post
 * meta as a delta layer: the per-criterion adjustments and notes, plus the
 * review's basis (the analysis versions, the fingerprint of the saved post's
 * content, SEO title, meta description and focus keyword, and the channel).
 * Nothing deterministic (scores, values, check statuses or labels) is part of
 * the basis, so a check that reads a cache (the theme H1 probe) never drops a
 * review. On every read the headline is computed again: a fresh review (basis
 * unchanged) applies its adjustments to the live deterministic channel; a
 * stale one (content or analysis changed) is kept and reported, and the
 * deterministic score is the headline. The score, grade and values are still
 * stored for older readers.
 *
 * @package Rtrs\AI
 * @since   1.0.0
 */

namespace Rtrs\AI;

use Rtrs\Modules\Seo\Analysis\Grade;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;
use Rtrs\Modules\Schema\Helpers\ReportSnapshot;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AiVerifyStore
 */
class AiVerifyStore {

	/**
	 * Post-meta key prefix; the channel key ('seo'|'aeo'|'geo') is appended.
	 */
	const META_PREFIX = '_rtrs_ai_verify_';

	/**
	 * Version of Free's deterministic SEO/AEO/GEO analysis.
	 *
	 * Bump it (to the date of the change; a second change on the same day adds ".2") whenever an analyzer's output can
	 * change for the same content: scoring rules, weights, thresholds, check
	 * labels or statuses, criteria added or removed. AI reviews saved on the
	 * older analysis then show as stale ("analysis updated since"). Do not bump
	 * it for a plugin release that leaves the analysis unchanged;
	 * tests/wpcli-analysis-baseline.php fails when the output changes without a bump.
	 */
	const ANALYSIS_VERSION = '2026-11-25';

	/**
	 * Filter through which Pro reports its own analysis version.
	 */
	const PRO_VERSION_FILTER = 'rtrs_ai_verify_pro_analysis_version';

	/**
	 * Filter through which Pro applies a fresh review's stored adjustments to the
	 * live deterministic channel (ChannelAiVerifier::apply_review()).
	 */
	const APPLY_FILTER = 'rtrs_ai_review_apply';

	/**
	 * Largest adjustment of one criterion, in points (either direction).
	 */
	const ADJUSTMENT_MAX = 15;

	/**
	 * Most notes kept per criterion.
	 */
	const NOTES_MAX = 3;

	/**
	 * Longest note kept, in characters.
	 */
	const NOTE_LENGTH = 300;

	/**
	 * Channels that can carry a review.
	 */
	const CHANNELS = [ 'seo', 'aeo', 'geo' ];

	/**
	 * Where a review can come from ("editor": Review with AI in an editor).
	 */
	const SOURCES = [ 'editor', 'mcp' ];

	/**
	 * Current analysis versions: Free's, and Pro's when Pro is active (Pro
	 * changes the scoring through rtrs_seo_analysis). '' without Pro, or with
	 * a Pro that does not report one.
	 *
	 * @return array{free:string,pro:string}
	 */
	public static function analysis_versions() {
		$pro = apply_filters( self::PRO_VERSION_FILTER, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::PRO_VERSION_FILTER is 'rtrs_ai_verify_pro_analysis_version'.

		return [
			'free' => self::ANALYSIS_VERSION,
			'pro'  => is_scalar( $pro ) ? substr( (string) $pro, 0, 64 ) : '',
		];
	}

	/**
	 * Basis of a review: what it is valid for (D30). The analysis versions,
	 * the fingerprint of the analysed content (AnalysisContext::fingerprint():
	 * content, saved SEO title, saved meta description, focus keyword) and the
	 * channel. Nothing deterministic (scores, values, checks) is part of it.
	 *
	 * @param string     $key         Channel key.
	 * @param string     $content_sig Content fingerprint.
	 * @param array|null $versions    Analysis versions ({free, pro}); null for the current ones.
	 * @return array{free:string,pro:string,content_sig:string,channel:string}
	 */
	public static function basis( $key, $content_sig, $versions = null ) {
		$versions = is_array( $versions ) ? array_merge( [ 'free' => '', 'pro' => '' ], $versions ) : self::analysis_versions();

		return [
			'free'        => (string) $versions['free'],
			'pro'         => (string) $versions['pro'],
			'content_sig' => (string) $content_sig,
			'channel'     => sanitize_key( (string) $key ),
		];
	}

	/**
	 * Fingerprint of the saved post (no live editor overrides): the content
	 * part of a review's basis.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function saved_content_sig( $post_id ) {
		return ( new AnalysisContext( (int) $post_id ) )->fingerprint();
	}

	/**
	 * Legacy fingerprint of a deterministic channel, kept only so a review
	 * stays readable by an older free plugin (its "sig" field). The current
	 * store never compares it: validity is the basis (basis()).
	 *
	 * @param array      $channel  Channel object.
	 * @param array|null $versions Analysis versions ({free, pro}); null for the current ones.
	 * @return string
	 */
	public static function signature( array $channel, $versions = null ) {
		$versions = is_array( $versions ) ? array_merge( [ 'free' => '', 'pro' => '' ], $versions ) : self::analysis_versions();
		$parts    = [
			'version'  => (string) $versions['free'],
			'content'  => isset( $channel['content_sig'] ) ? (string) $channel['content_sig'] : '',
			'score'    => isset( $channel['score'] ) ? (int) $channel['score'] : 0,
			'criteria' => [],
		];
		if ( '' !== (string) $versions['pro'] ) {
			$parts['pro_version'] = (string) $versions['pro'];
		}
		if ( ! empty( $channel['criteria'] ) && is_array( $channel['criteria'] ) ) {
			foreach ( $channel['criteria'] as $criterion ) {
				$key    = isset( $criterion['key'] ) ? (string) $criterion['key'] : '';
				$checks = [];
				foreach ( isset( $criterion['checks'] ) && is_array( $criterion['checks'] ) ? $criterion['checks'] : [] as $check ) {
					$checks[] = ( isset( $check['status'] ) ? (string) $check['status'] : '' ) . '|' . ( isset( $check['label'] ) ? (string) $check['label'] : '' );
				}
				$parts['criteria'][ $key ] = [ isset( $criterion['value'] ) ? (int) $criterion['value'] : 0, $checks ];
			}
		}

		return md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * Persist a review: the delta layer (adjustments, notes), its basis and
	 * provenance, plus score / grade / values for older readers.
	 *
	 * @param string $key           Channel key ('seo'|'aeo'|'geo').
	 * @param int    $post_id       Post ID.
	 * @param array  $deterministic The channel before the review (the saved post).
	 * @param array  $verified      The channel after the review.
	 * @param string $source        Where the review comes from (SOURCES); default editor.
	 * @return void
	 */
	public static function save( $key, $post_id, array $deterministic, array $verified, $source = 'editor' ) {
		$post_id = (int) $post_id;
		$key     = sanitize_key( (string) $key );
		if ( $post_id <= 0 || ! in_array( $key, self::CHANNELS, true ) || empty( $verified['scored_by'] ) || 'ai' !== $verified['scored_by'] ) {
			return;
		}
		$source = in_array( $source, self::SOURCES, true ) ? $source : 'editor';
		$now    = time();

		update_post_meta(
			$post_id,
			self::META_PREFIX . $key,
			[
				'score'               => max( 0, min( 100, isset( $verified['score'] ) ? (int) $verified['score'] : 0 ) ),
				'grade'               => isset( $verified['grade'] ) ? sanitize_text_field( (string) $verified['grade'] ) : '',
				'notes'               => self::collect_criteria_notes( $verified ),
				'values'              => self::collect_criteria_values( $verified ),
				'adjustments'         => self::collect_adjustments( $deterministic, $verified ),
				'basis'               => self::basis( $key, isset( $deterministic['content_sig'] ) ? (string) $deterministic['content_sig'] : '' ),
				'deterministic_score' => isset( $deterministic['score'] ) ? (int) $deterministic['score'] : 0,
				'reviewed_at'         => $now,
				'source'              => $source,
				// Legacy fields for an older free plugin.
				'sig'                 => self::signature( $deterministic ),
				'time'                => $now,
				// Provider that ran the review (the configured provider at save time).
				'provider'            => sanitize_key( (string) AIInit::getSetting( 'api_provider', '' ) ),
			]
		);
	}

	/**
	 * Build a `criterion key => notes[]` map from a verified channel.
	 *
	 * @param array $verified The channel after AI verification.
	 * @return array<string, array>
	 */
	private static function collect_criteria_notes( array $verified ) {
		$map = [];

		if ( empty( $verified['criteria'] ) || ! is_array( $verified['criteria'] ) ) {
			return $map;
		}

		foreach ( $verified['criteria'] as $criterion ) {
			$key = isset( $criterion['key'] ) ? sanitize_key( (string) $criterion['key'] ) : '';
			if ( '' === $key || empty( $criterion['ai_notes'] ) || ! is_array( $criterion['ai_notes'] ) ) {
				continue;
			}
			$notes = self::clean_notes( $criterion['ai_notes'] );
			if ( $notes ) {
				$map[ $key ] = $notes;
			}
		}

		return $map;
	}

	/**
	 * Notes as stored and returned: at most NOTES_MAX `{message, severity}`
	 * rows, plain text, at most NOTE_LENGTH characters each.
	 *
	 * @param mixed $notes Notes.
	 * @return array[]
	 */
	public static function clean_notes( $notes ) {
		$out = [];
		foreach ( is_array( $notes ) ? $notes : [] as $note ) {
			if ( count( $out ) >= self::NOTES_MAX ) {
				break;
			}
			if ( ! is_array( $note ) || ! isset( $note['message'] ) || ! is_string( $note['message'] ) ) {
				continue;
			}
			$message = trim( sanitize_text_field( wp_strip_all_tags( $note['message'] ) ) );
			if ( '' === $message ) {
				continue;
			}
			$out[] = [
				'message'  => function_exists( 'mb_substr' ) ? mb_substr( $message, 0, self::NOTE_LENGTH ) : substr( $message, 0, self::NOTE_LENGTH ),
				'severity' => isset( $note['severity'] ) && 'warning' === $note['severity'] ? 'warning' : 'info',
			];
		}

		return $out;
	}

	/**
	 * Build a `criterion key => AI-adjusted value` map from a verified channel
	 * (read by older free plugins only).
	 *
	 * @param array $verified The channel after AI verification.
	 * @return array<string, int>
	 */
	private static function collect_criteria_values( array $verified ) {
		$map = [];

		if ( empty( $verified['criteria'] ) || ! is_array( $verified['criteria'] ) ) {
			return $map;
		}

		foreach ( $verified['criteria'] as $criterion ) {
			$key = isset( $criterion['key'] ) ? sanitize_key( (string) $criterion['key'] ) : '';
			if ( '' === $key || ! empty( $criterion['locked'] ) ) {
				continue;
			}
			$map[ $key ] = max( 0, min( 100, isset( $criterion['value'] ) ? (int) $criterion['value'] : 0 ) );
		}

		return $map;
	}

	/**
	 * Build the `criterion key => adjustment` map of a review: the reviewer's
	 * own adjustments (ai_adjustments) when it reports them, otherwise the
	 * difference between the reviewed and the deterministic values. Locked and
	 * pending criteria carry none; every value is clamped to ±ADJUSTMENT_MAX.
	 *
	 * @param array $deterministic The channel before the review.
	 * @param array $verified      The channel after the review.
	 * @return array<string, int>
	 */
	private static function collect_adjustments( array $deterministic, array $verified ) {
		$before = [];
		$skip   = [];
		foreach ( isset( $deterministic['criteria'] ) && is_array( $deterministic['criteria'] ) ? $deterministic['criteria'] : [] as $criterion ) {
			$key = isset( $criterion['key'] ) ? sanitize_key( (string) $criterion['key'] ) : '';
			if ( '' === $key ) {
				continue;
			}
			$before[ $key ] = isset( $criterion['value'] ) ? (int) $criterion['value'] : 0;
			if ( ! empty( $criterion['locked'] ) || ! empty( $criterion['pending'] ) ) {
				$skip[ $key ] = true;
			}
		}

		$map = [];
		if ( isset( $verified['ai_adjustments'] ) && is_array( $verified['ai_adjustments'] ) ) {
			foreach ( $verified['ai_adjustments'] as $key => $adjustment ) {
				$key = sanitize_key( (string) $key );
				if ( isset( $before[ $key ] ) && ! isset( $skip[ $key ] ) && is_numeric( $adjustment ) ) {
					$map[ $key ] = self::clamp_adjustment( $adjustment );
				}
			}

			return $map;
		}

		foreach ( isset( $verified['criteria'] ) && is_array( $verified['criteria'] ) ? $verified['criteria'] : [] as $criterion ) {
			$key = isset( $criterion['key'] ) ? sanitize_key( (string) $criterion['key'] ) : '';
			if ( ! isset( $before[ $key ] ) || isset( $skip[ $key ] ) || ! empty( $criterion['locked'] ) || ! empty( $criterion['pending'] ) ) {
				continue;
			}
			$map[ $key ] = self::clamp_adjustment( ( isset( $criterion['value'] ) ? (int) $criterion['value'] : 0 ) - $before[ $key ] );
		}

		return $map;
	}

	/**
	 * Clamp one adjustment to ±ADJUSTMENT_MAX (integer points).
	 *
	 * @param mixed $adjustment Adjustment.
	 * @return int
	 */
	private static function clamp_adjustment( $adjustment ) {
		return max( -self::ADJUSTMENT_MAX, min( self::ADJUSTMENT_MAX, (int) $adjustment ) );
	}

	/**
	 * Add provenance to a fresh AI-scored channel: scored now, by the
	 * configured provider (matches what save() stores and restore() returns).
	 *
	 * @param array $channel Channel just verified.
	 * @return array
	 */
	public static function stamp( array $channel ) {
		if ( isset( $channel['scored_by'] ) && 'ai' === $channel['scored_by'] ) {
			$channel['scored_at'] = gmdate( 'c' );
			$provider             = sanitize_key( (string) AIInit::getSetting( 'api_provider', '' ) );
			if ( '' !== $provider ) {
				$channel['scored_provider'] = $provider;
			}
			$channel['scored_label'] = self::label( time(), $provider );
		}

		return $channel;
	}

	/**
	 * Text of the "AI reviewed" pill: the review date (site date format) and the
	 * provider, when known. Shared by every editor surface.
	 *
	 * @param int    $time     Review time (Unix), 0 when unknown.
	 * @param string $provider Provider key (openai|anthropic|gemini), '' when unknown.
	 * @return string
	 */
	public static function label( $time, $provider ) {
		$names = self::provider_names();
		$parts = [ __( 'AI reviewed', 'review-schema' ) ];
		if ( $time > 0 ) {
			$parts[] = wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) $time );
		}
		if ( isset( $names[ $provider ] ) ) {
			/* translators: %s: AI provider name, e.g. OpenAI. */
			$parts[] = sprintf( __( 'by %s', 'review-schema' ), $names[ $provider ] );
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Display names of the AI providers.
	 *
	 * @return array<string, string>
	 */
	private static function provider_names() {
		return [
			'openai'    => __( 'OpenAI', 'review-schema' ),
			'anthropic' => __( 'Claude', 'review-schema' ),
			'gemini'    => __( 'Gemini', 'review-schema' ),
		];
	}

	/**
	 * Text of a stale review's notice: "AI review from {date}, content changed
	 * since." or "…, analysis updated since.". Shared by every editor surface.
	 *
	 * @param int    $time   Review time (Unix), 0 when unknown.
	 * @param string $reason content_changed | analysis_updated.
	 * @return string
	 */
	public static function stale_label( $time, $reason ) {
		$date = $time > 0 ? wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) $time ) : '';
		if ( 'content_changed' === $reason ) {
			return '' !== $date
				/* translators: %s: date of the AI review. */
				? sprintf( __( 'AI review from %s, content changed since.', 'review-schema' ), $date )
				: __( 'Earlier AI review, content changed since.', 'review-schema' );
		}

		return '' !== $date
			/* translators: %s: date of the AI review. */
			? sprintf( __( 'AI review from %s, analysis updated since.', 'review-schema' ), $date )
			: __( 'Earlier AI review, analysis updated since.', 'review-schema' );
	}

	/**
	 * Delete a saved AI review so the channel reverts to its deterministic
	 * score. Used by the editor's "Remove AI review" action.
	 *
	 * @param string $key     Channel key ('seo'|'aeo'|'geo').
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public static function clear( $key, $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		delete_post_meta( $post_id, self::META_PREFIX . sanitize_key( (string) $key ) );
	}

	/**
	 * The ai_review block of a channel without a saved review.
	 *
	 * @return array
	 */
	public static function none() {
		return [
			'state'       => 'none',
			'reason'      => null,
			'source'      => null,
			'provider'    => null,
			'reviewed_at' => null,
			'score'       => null,
		];
	}

	/**
	 * Whether a saved review is fresh for a channel, and if not, why.
	 *
	 * A review without a basis (stored before D30) reads as stale with reason
	 * analysis_updated. An analysis version or channel mismatch is
	 * analysis_updated; otherwise a different content fingerprint is
	 * content_changed.
	 *
	 * @param array  $saved       Saved review.
	 * @param string $key         Channel key.
	 * @param string $content_sig Fingerprint of the saved post.
	 * @return array{state:string,reason:?string}
	 */
	public static function compare( array $saved, $key, $content_sig ) {
		$basis = isset( $saved['basis'] ) && is_array( $saved['basis'] ) ? $saved['basis'] : null;
		if ( null === $basis ) {
			return [
				'state'  => 'stale',
				'reason' => 'analysis_updated',
			];
		}
		$current = self::basis( $key, $content_sig );
		foreach ( [ 'free', 'pro', 'channel' ] as $part ) {
			if ( ! isset( $basis[ $part ] ) || ! is_string( $basis[ $part ] ) || ! hash_equals( $current[ $part ], $basis[ $part ] ) ) {
				return [
					'state'  => 'stale',
					'reason' => 'analysis_updated',
				];
			}
		}
		if ( ! isset( $basis['content_sig'] ) || ! is_string( $basis['content_sig'] ) || ! hash_equals( $current['content_sig'], $basis['content_sig'] ) ) {
			return [
				'state'  => 'stale',
				'reason' => 'content_changed',
			];
		}

		return [
			'state'  => 'fresh',
			'reason' => null,
		];
	}

	/**
	 * The ai_review block of a saved review.
	 *
	 * @param array       $saved  Saved review.
	 * @param string      $state  fresh | stale.
	 * @param string|null $reason Stale reason, or null.
	 * @return array
	 */
	private static function describe( array $saved, $state, $reason ) {
		$time     = self::reviewed_time( $saved );
		$provider = isset( $saved['provider'] ) && is_string( $saved['provider'] ) ? sanitize_key( $saved['provider'] ) : '';
		$source   = isset( $saved['source'] ) && in_array( $saved['source'], self::SOURCES, true ) ? $saved['source'] : null;

		return [
			'state'       => $state,
			'reason'      => $reason,
			// Reviews saved before D30 were all made in an editor.
			'source'      => null !== $source ? $source : 'editor',
			'provider'    => '' !== $provider ? $provider : null,
			'reviewed_at' => $time > 0 ? gmdate( 'c', $time ) : null,
			'score'       => isset( $saved['score'] ) && is_numeric( $saved['score'] ) ? max( 0, min( 100, (int) $saved['score'] ) ) : null,
		];
	}

	/**
	 * When a saved review was made (Unix), 0 when unknown.
	 *
	 * @param array $saved Saved review.
	 * @return int
	 */
	private static function reviewed_time( array $saved ) {
		if ( ! empty( $saved['reviewed_at'] ) && is_numeric( $saved['reviewed_at'] ) ) {
			return (int) $saved['reviewed_at'];
		}

		return ! empty( $saved['time'] ) && is_numeric( $saved['time'] ) ? (int) $saved['time'] : 0;
	}

	/**
	 * Re-apply a saved review onto a freshly built deterministic channel and
	 * describe it (D30: one headline rule).
	 *
	 * Always returns deterministic_score (the channel's own score) and
	 * ai_review { state, reason, source, provider, reviewed_at, score }:
	 * - fresh (basis matches): the stored adjustments are applied to this
	 *   channel (Pro's rtrs_ai_review_apply; hard-miss guard, pending and
	 *   locked criteria excluded), scored_by ai;
	 * - stale (basis differs): the deterministic channel, the review is kept
	 *   and stale_label says why;
	 * - none: the deterministic channel.
	 *
	 * @param string $key     Channel key ('seo'|'aeo'|'geo').
	 * @param int    $post_id Post ID.
	 * @param array  $channel Freshly built deterministic channel.
	 * @param array  $args    { live: bool } live: the channel was built from
	 *                        unsaved editor values, so the basis is compared
	 *                        with the saved post instead of the channel.
	 * @return array
	 */
	public static function restore( $key, $post_id, array $channel, $args = [] ) {
		$post_id                        = (int) $post_id;
		$key                            = sanitize_key( (string) $key );
		$channel['deterministic_score'] = isset( $channel['score'] ) ? (int) $channel['score'] : 0;
		$channel['ai_review']           = self::none();
		if ( $post_id <= 0 || ! in_array( $key, self::CHANNELS, true ) ) {
			return $channel;
		}

		$saved = get_post_meta( $post_id, self::META_PREFIX . $key, true );
		if ( ! is_array( $saved ) || ( empty( $saved['basis'] ) && empty( $saved['sig'] ) ) ) {
			return $channel;
		}

		$live        = is_array( $args ) && ! empty( $args['live'] );
		$content_sig = $live ? self::saved_content_sig( $post_id ) : ( isset( $channel['content_sig'] ) ? (string) $channel['content_sig'] : '' );
		$state       = self::compare( $saved, $key, $content_sig );
		$time        = self::reviewed_time( $saved );

		$channel['ai_review'] = self::describe( $saved, $state['state'], $state['reason'] );
		if ( 'fresh' !== $state['state'] ) {
			$channel['stale_label'] = self::stale_label( $time, (string) $state['reason'] );
			return $channel;
		}

		$review  = $channel['ai_review'];
		$base    = $channel['deterministic_score'];
		$channel = self::apply( $key, $channel, $saved );

		$channel['score']               = max( 0, min( 100, isset( $channel['score'] ) ? (int) $channel['score'] : 0 ) );
		$channel['grade']               = Grade::from_score( $channel['score'] );
		$channel['scored_by']           = 'ai';
		$channel['deterministic_score'] = $base;
		$channel['ai_review']           = $review;
		unset( $channel['stale_label'] );

		// Provenance: when the review was made, and by which provider.
		if ( $time > 0 ) {
			$channel['scored_at'] = gmdate( 'c', $time );
		}
		if ( null !== $review['provider'] ) {
			$channel['scored_provider'] = $review['provider'];
		}
		$channel['scored_label'] = self::label( $time, null !== $review['provider'] ? $review['provider'] : '' );

		return $channel;
	}

	/**
	 * Apply a fresh review to the deterministic channel: Pro's apply_review()
	 * through rtrs_ai_review_apply (the stored adjustments and notes, on the
	 * live channel), or — with a Pro that does not offer it — the stored
	 * score and values as before D30.
	 *
	 * @param string $key     Channel key.
	 * @param array  $channel Deterministic channel.
	 * @param array  $saved   Saved review.
	 * @return array
	 */
	private static function apply( $key, array $channel, array $saved ) {
		$notes = [];
		foreach ( isset( $saved['notes'] ) && is_array( $saved['notes'] ) ? $saved['notes'] : [] as $ckey => $list ) {
			$ckey = sanitize_key( (string) $ckey );
			if ( '' !== $ckey ) {
				$notes[ $ckey ] = self::clean_notes( $list );
			}
		}

		if ( isset( $saved['adjustments'] ) && is_array( $saved['adjustments'] ) && has_filter( self::APPLY_FILTER ) ) {
			$adjustments = [];
			foreach ( $saved['adjustments'] as $ckey => $adjustment ) {
				$ckey = sanitize_key( (string) $ckey );
				if ( '' !== $ckey && is_numeric( $adjustment ) ) {
					$adjustments[ $ckey ] = self::clamp_adjustment( $adjustment );
				}
			}

			/**
			 * Apply a fresh review's stored adjustments and notes to the live
			 * deterministic channel (SchemaEngine AI Pro). Return the reviewed
			 * channel, or null to leave it.
			 *
			 * @param array|null $applied     Null.
			 * @param array      $channel     Deterministic channel.
			 * @param array      $adjustments criterion key => int (±15).
			 * @param array      $notes       criterion key => notes[].
			 * @param string     $key         Channel key.
			 */
			$applied = apply_filters( self::APPLY_FILTER, null, $channel, $adjustments, $notes, $key ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::APPLY_FILTER is 'rtrs_ai_review_apply'.
			if ( is_array( $applied ) && isset( $applied['score'] ) && is_numeric( $applied['score'] ) && isset( $applied['criteria'] ) && is_array( $applied['criteria'] ) ) {
				// Any callback may answer: its notes are cleaned again here.
				foreach ( $applied['criteria'] as $index => $criterion ) {
					if ( is_array( $criterion ) && isset( $criterion['ai_notes'] ) ) {
						$applied['criteria'][ $index ]['ai_notes'] = self::clean_notes( $criterion['ai_notes'] );
					}
				}
				return $applied;
			}
		}

		// Older Pro: the stored score and per-criterion values.
		$channel['score'] = isset( $saved['score'] ) ? (int) $saved['score'] : ( isset( $channel['score'] ) ? (int) $channel['score'] : 0 );
		$values_map       = isset( $saved['values'] ) && is_array( $saved['values'] ) ? $saved['values'] : [];
		if ( ! empty( $channel['criteria'] ) && is_array( $channel['criteria'] ) ) {
			foreach ( $channel['criteria'] as $index => $criterion ) {
				$ckey = isset( $criterion['key'] ) ? (string) $criterion['key'] : '';

				$channel['criteria'][ $index ]['ai_notes'] = ( '' !== $ckey && isset( $notes[ $ckey ] ) ) ? $notes[ $ckey ] : [];

				if ( '' !== $ckey && empty( $criterion['locked'] ) && isset( $values_map[ $ckey ] ) ) {
					$value                                   = max( 0, min( 100, (int) $values_map[ $ckey ] ) );
					$channel['criteria'][ $index ]['value']  = $value;
					$channel['criteria'][ $index ]['status'] = Grade::criterion_status( $value, isset( $channel['criteria'][ $index ]['checks'] ) ? $channel['criteria'][ $index ]['checks'] : [] );
				}
			}
		}

		return $channel;
	}

	/**
	 * The one read path every surface uses (D30): Pro re-applies a saved
	 * review (rtrs_ai_verify_restore → restore()); without Pro, or with
	 * restore off, the deterministic channel. Either way the channel carries
	 * deterministic_score and ai_review. Unavailable sections pass unchanged.
	 *
	 * @param string $key     Channel key.
	 * @param int    $post_id Post ID.
	 * @param mixed  $channel Deterministic channel.
	 * @param array  $args    { restore: bool (default true), live: bool (default false) }.
	 * @return mixed
	 */
	public static function restore_channel( $key, $post_id, $channel, array $args = [] ) {
		if ( ! is_array( $channel ) || ! isset( $channel['criteria'] ) || ! is_array( $channel['criteria'] ) ) {
			return $channel;
		}
		$base = $channel;
		if ( ! isset( $args['restore'] ) || $args['restore'] ) {
			// Pro stores and re-applies saved "Review with AI" results.
			$restored = apply_filters( 'rtrs_ai_verify_restore', $channel, $key, $post_id, [ 'live' => ! empty( $args['live'] ) ] );
			$channel  = is_array( $restored ) && isset( $restored['criteria'] ) && is_array( $restored['criteria'] ) ? $restored : $base;
		}

		return self::with_review_fields( $channel, $base );
	}

	/**
	 * Make sure a channel carries a valid deterministic_score and ai_review
	 * (a filter may have returned a channel without them, or with odd values).
	 *
	 * @param array $channel Channel (restored or deterministic).
	 * @param array $base    The deterministic channel.
	 * @return array
	 */
	private static function with_review_fields( array $channel, array $base ) {
		$ai                             = isset( $channel['scored_by'] ) && 'ai' === $channel['scored_by'];
		$channel['score']               = max( 0, min( 100, isset( $channel['score'] ) ? (int) $channel['score'] : 0 ) );
		$channel['deterministic_score'] = isset( $channel['deterministic_score'] ) && is_numeric( $channel['deterministic_score'] )
			? max( 0, min( 100, (int) $channel['deterministic_score'] ) )
			: max( 0, min( 100, isset( $base['score'] ) ? (int) $base['score'] : 0 ) );

		$review = isset( $channel['ai_review'] ) && is_array( $channel['ai_review'] ) ? $channel['ai_review'] : null;
		if ( null === $review || ! isset( $review['state'] ) || ! in_array( $review['state'], [ 'fresh', 'stale', 'none' ], true ) ) {
			$review = self::none();
			if ( $ai ) {
				// Restored by a Pro without D30: a fresh review it applied.
				$review['state']       = 'fresh';
				$review['source']      = 'editor';
				$review['provider']    = isset( $channel['scored_provider'] ) && is_string( $channel['scored_provider'] ) ? sanitize_key( $channel['scored_provider'] ) : null;
				$review['reviewed_at'] = isset( $channel['scored_at'] ) && is_string( $channel['scored_at'] ) ? sanitize_text_field( $channel['scored_at'] ) : null;
				$review['score']       = $channel['score'];
			}
		}
		// The headline follows the state: only a fresh review is AI-scored.
		if ( 'fresh' !== $review['state'] && $ai ) {
			$channel = $base + [ 'ai_review' => $review ];
			$channel['deterministic_score'] = max( 0, min( 100, isset( $base['score'] ) ? (int) $base['score'] : 0 ) );
		}
		$channel['ai_review'] = $review;

		return $channel;
	}

	/**
	 * After a review was obtained in an editor: store it (rtrs_ai_verified; Pro
	 * writes it through save()), read it back through the one headline rule,
	 * and refresh the post's report snapshot.
	 *
	 * @param string $key           Channel key.
	 * @param int    $post_id       Post ID.
	 * @param array  $deterministic Deterministic channel of the saved post.
	 * @param mixed  $verified      Reviewed channel from the verifier.
	 * @return mixed The channel to return to the editor.
	 */
	public static function after_review( $key, $post_id, array $deterministic, $verified ) {
		do_action( 'rtrs_ai_verified', $key, $post_id, $deterministic, $verified );
		if ( ! is_array( $verified ) ) {
			return $verified;
		}

		$channel = self::restore_channel( $key, $post_id, $deterministic );
		if ( ! is_array( $channel ) || 'fresh' !== ( $channel['ai_review']['state'] ?? '' ) ) {
			// Not stored (e.g. a Pro without the store): show the review just made.
			$channel                        = self::stamp( $verified );
			$channel['deterministic_score'] = isset( $deterministic['score'] ) ? (int) $deterministic['score'] : 0;
			$channel['ai_review']           = array_merge(
				self::none(),
				[
					'state'       => 'ai' === ( $verified['scored_by'] ?? '' ) ? 'fresh' : 'none',
					'source'      => 'editor',
					'provider'    => isset( $channel['scored_provider'] ) ? $channel['scored_provider'] : null,
					'reviewed_at' => isset( $channel['scored_at'] ) ? $channel['scored_at'] : null,
					'score'       => isset( $verified['score'] ) ? max( 0, min( 100, (int) $verified['score'] ) ) : null,
				]
			);
		}
		ReportSnapshot::store_channel( $post_id, $key, $channel );

		return $channel;
	}

	/**
	 * After "Remove AI review": delete it (rtrs_ai_verify_clear; Pro removes
	 * it through clear()), and refresh the post's report snapshot with the
	 * saved post's deterministic channel.
	 *
	 * @param string $key     Channel key.
	 * @param int    $post_id Post ID.
	 * @param mixed  $channel Deterministic channel to return (may use live editor values).
	 * @param bool   $live    Whether $channel was built from live editor values.
	 * @return mixed
	 */
	public static function after_clear( $key, $post_id, $channel, $live = false ) {
		do_action( 'rtrs_ai_verify_clear', $key, $post_id );
		$channel = self::restore_channel( $key, $post_id, $channel, [ 'restore' => false ] );
		$saved   = $live ? self::analyze_saved( $key, $post_id ) : $channel;
		if ( is_array( $saved ) ) {
			ReportSnapshot::store_channel( $post_id, $key, self::restore_channel( $key, $post_id, $saved ) );
		}

		return $channel;
	}

	/**
	 * Deterministic channel of the saved post.
	 *
	 * @param string $key     Channel key.
	 * @param int    $post_id Post ID.
	 * @return array|null
	 */
	public static function analyze_saved( $key, $post_id ) {
		switch ( $key ) {
			case 'seo':
				return \Rtrs\Modules\Seo\Analyzers\SeoAnalyzer::analyze( (int) $post_id );
			case 'aeo':
				return \Rtrs\Modules\Aeo\Analyzers\AeoAnalyzer::analyze( (int) $post_id );
			case 'geo':
				return \Rtrs\Modules\Geo\Analyzers\GeoAnalyzer::analyze( (int) $post_id );
		}

		return null;
	}
}
