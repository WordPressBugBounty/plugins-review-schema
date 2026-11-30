<?php
/**
 * Score snapshot of a post's report, for the site-wide report (task 17.5a).
 *
 * SchemaReportAjax::build_report() (editor report, REST report route, MCP
 * get-schema-report, get-site-report refresh) stores a small snapshot of the scores it computed in the
 * post meta _rtrs_report_scores: { v, modified_gmt, time, schema, seo, aeo,
 * geo }; each content channel is { score, grade, scored_by, reviewed_at }
 * (D30: the headline score, and whether a fresh AI review set it). Saving or
 * removing an AI review in an editor refreshes that channel (store_channel()).
 * It is written with update_post_meta() only (the post's modified
 * date, save_post and revisions are untouched), only for published,
 * not password-protected posts of the supported post types, and only when
 * something changed. A snapshot is stale when its analysis version or the
 * post's modified date differs. No AI / provider call.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\AI\AIInit;
use Rtrs\AI\AiVerifyStore;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Seo\Analysis\Grade;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ReportSnapshot
 */
class ReportSnapshot {

	/**
	 * Post meta key.
	 */
	const META_KEY = '_rtrs_report_scores';

	/**
	 * Content channels.
	 */
	const CHANNELS = [ 'seo', 'aeo', 'geo' ];

	/**
	 * Current analysis version: Free's, and Pro's when Pro reports one.
	 *
	 * @return string
	 */
	public static function version() {
		$versions = AiVerifyStore::analysis_versions();

		return '' !== $versions['pro'] ? $versions['free'] . '|' . $versions['pro'] : $versions['free'];
	}

	/**
	 * Whether a post gets a snapshot: published, no password, a supported
	 * post type, not a revision or autosave.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return bool
	 */
	public static function eligible( $post ) {
		return $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& '' === (string) $post->post_password
			&& ! wp_is_post_revision( $post )
			&& ! wp_is_post_autosave( $post )
			&& in_array( $post->post_type, (array) AIInit::getSupportedPostTypes(), true );
	}

	/**
	 * Store the snapshot of a build_report() payload (nothing when the post is
	 * not eligible or nothing changed).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $report  build_report() payload.
	 * @return bool Whether it was written.
	 */
	public static function store( $post_id, array $report ) {
		$post = get_post( (int) $post_id );
		if ( ! self::eligible( $post ) ) {
			return false;
		}

		$old      = self::raw( $post->ID );
		$version  = self::version();
		$fresh    = $old && $version === ( $old['v'] ?? '' ) && $post->post_modified_gmt === ( $old['modified_gmt'] ?? '' );
		$analysis = ModuleSwitch::analysis_enabled();
		$entry    = [
			'v'            => $version,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'schema'       => Functions::schema_enabled() ? self::schema( $report ) : null,
		];
		foreach ( self::CHANNELS as $channel ) {
			$scored = self::channel( $report[ $channel ] ?? null );
			if ( ! $analysis ) {
				$entry[ $channel ] = null; // Module off.
			} elseif ( null !== $scored ) {
				$entry[ $channel ] = $scored;
			} else {
				// Not scored in this run: keep a fresh snapshot's value.
				$entry[ $channel ] = $fresh ? ( $old[ $channel ] ?? null ) : null;
			}
		}

		if ( $old ) {
			$same = $old;
			unset( $same['time'] );
			if ( $same === $entry ) {
				return false; // Nothing changed.
			}
		}
		$entry['time'] = gmdate( 'Y-m-d\TH:i:s\Z' );

		return (bool) update_post_meta( $post->ID, self::META_KEY, $entry );
	}

	/**
	 * Refresh one content channel of a post's snapshot after an AI review was
	 * saved or removed (D30). Only a fresh snapshot (same analysis version and
	 * modified date) is updated; otherwise the next report rebuilds it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Channel key (seo|aeo|geo).
	 * @param mixed  $channel The channel as the report shows it now.
	 * @return bool Whether it was written.
	 */
	public static function store_channel( $post_id, $key, $channel ) {
		$post = get_post( (int) $post_id );
		$key  = sanitize_key( (string) $key );
		if ( ! in_array( $key, self::CHANNELS, true ) || ! self::eligible( $post ) || ! ModuleSwitch::analysis_enabled() ) {
			return false;
		}
		$old    = self::raw( $post->ID );
		$scored = self::channel( $channel );
		if ( ! $old || null === $scored || ( $old['v'] ?? '' ) !== self::version() || ( $old['modified_gmt'] ?? '' ) !== (string) $post->post_modified_gmt ) {
			return false;
		}
		if ( ( $old[ $key ] ?? null ) === $scored ) {
			return false; // Nothing changed.
		}
		$old[ $key ] = $scored;
		$old['time'] = gmdate( 'Y-m-d\TH:i:s\Z' );

		return (bool) update_post_meta( $post->ID, self::META_KEY, $old );
	}

	/**
	 * A post's snapshot with its stale flag, or null.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Snapshot + stale (bool: analysis version or the post's
	 *                    modified date changed since it was taken).
	 */
	public static function get( $post_id ) {
		$snapshot = self::raw( $post_id );
		if ( ! $snapshot ) {
			return null;
		}
		$post              = get_post( (int) $post_id );
		$snapshot['stale'] = ! $post instanceof \WP_Post
			|| self::version() !== ( $snapshot['v'] ?? '' )
			|| (string) $post->post_modified_gmt !== ( $snapshot['modified_gmt'] ?? '' );

		return $snapshot;
	}

	/**
	 * The stored snapshot, or null.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	private static function raw( $post_id ) {
		$snapshot = get_post_meta( (int) $post_id, self::META_KEY, true );

		return is_array( $snapshot ) && isset( $snapshot['v'] ) ? $snapshot : null;
	}

	/**
	 * Schema part: whether schema prints and validates; score and grade with
	 * the Pro evaluation only (Free shows validation only, like the panels).
	 *
	 * @param array $report Report.
	 * @return array
	 */
	private static function schema( array $report ) {
		$validation = isset( $report['validation'] ) && is_array( $report['validation'] ) ? $report['validation'] : null;
		$out        = [
			'present' => null !== $validation,
			'valid'   => null !== $validation ? ! empty( $validation['valid'] ) : null,
		];
		$evaluation = isset( $report['evaluation'] ) && is_array( $report['evaluation'] ) ? $report['evaluation'] : null;
		if ( null !== $validation && function_exists( 'rtrsp' ) && $evaluation && isset( $evaluation['overall'] ) ) {
			$out['score'] = (int) $evaluation['overall'];
			$out['grade'] = Grade::from_score( (int) $evaluation['overall'] );
		}

		return $out;
	}

	/**
	 * Score, grade and source of a scored channel, or null (unavailable / not
	 * scored). scored_by is ai only for a fresh AI review (D30), with
	 * reviewed_at (ISO 8601, UTC); otherwise deterministic and null.
	 *
	 * @param mixed $channel Channel payload.
	 * @return array|null
	 */
	private static function channel( $channel ) {
		if ( ! is_array( $channel ) || ! isset( $channel['score'] ) || ! is_numeric( $channel['score'] ) || 'unavailable' === ( $channel['status'] ?? '' ) ) {
			return null;
		}
		$review = isset( $channel['ai_review'] ) && is_array( $channel['ai_review'] ) ? $channel['ai_review'] : [];
		$ai     = 'ai' === ( $channel['scored_by'] ?? '' ) && 'fresh' === ( $review['state'] ?? 'fresh' );
		$at     = $ai && isset( $review['reviewed_at'] ) && is_string( $review['reviewed_at'] ) ? $review['reviewed_at'] : ( $ai && isset( $channel['scored_at'] ) && is_string( $channel['scored_at'] ) ? $channel['scored_at'] : null );

		return [
			'score'       => max( 0, min( 100, (int) $channel['score'] ) ),
			'grade'       => Grade::from_score( (int) $channel['score'] ),
			'scored_by'   => $ai ? 'ai' : 'deterministic',
			'reviewed_at' => null !== $at ? sanitize_text_field( $at ) : null,
		];
	}
}
