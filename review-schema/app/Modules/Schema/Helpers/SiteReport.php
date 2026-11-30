<?php
/**
 * Site-wide report from the per-post score snapshots (tasks 17.5b, 17.5c).
 *
 * Reads the snapshots ReportSnapshot stores (_rtrs_report_scores) of the
 * published posts of the supported post types the current user may edit,
 * in batches of compact rows (ID, type, date, password flag, modified date
 * and the snapshot) — never post content. System pages (shop, cart,
 * checkout, account, wishlist, LMS checkout…) and noindex posts are left out
 * unless asked for. Free builds the summary (all included types and per
 * type); Pro adds the full list through the `rtrs_site_report_details`
 * filter (SiteReportAbility). Grades are recomputed from the score with the
 * one shared scale (Grade::from_score()). No AI / provider call.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\AI\AIInit;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Seo\Analysis\Grade;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SiteReport
 */
class SiteReport {

	/**
	 * Rows read (and posts checked with edit_post) per query.
	 */
	const BATCH = 200;

	/**
	 * Lowest posts in the Free summary.
	 */
	const TEASER = 5;

	/**
	 * Most excluded posts named (per run) with their reason.
	 */
	const EXCLUDED_NAMED = 50;

	/**
	 * Channels in report order.
	 */
	const CHANNELS = [ 'schema', 'seo', 'aeo', 'geo' ];

	/**
	 * Posts left out while the last rows() ran: { system, noindex }.
	 *
	 * @var array{system:int,noindex:int}
	 */
	private static $excluded = [
		'system'  => 0,
		'noindex' => 0,
	];

	/**
	 * Excluded posts named while the last rows() ran (up to EXCLUDED_NAMED).
	 *
	 * @var array<int,array{post_id:int,reason:string}>
	 */
	private static $excluded_posts = [];

	/**
	 * Channels whose module is on (a channel whose module is off is left out).
	 *
	 * @return string[]
	 */
	public static function channels() {
		$out = [];
		if ( Functions::schema_enabled() ) {
			$out[] = 'schema';
		}
		if ( ModuleSwitch::analysis_enabled() ) {
			$out = array_merge( $out, ReportSnapshot::CHANNELS );
		}

		return $out;
	}

	/**
	 * Post types the current user may edit published posts of, each with
	 * whether only their own posts (no edit_others_posts); edit_post is still
	 * checked per post in rows().
	 *
	 * @param string $post_type Only this post type ('' = every supported type).
	 * @return array<string,bool> Post type => own posts only.
	 */
	public static function scope( $post_type = '' ) {
		$scope = [];
		foreach ( (array) AIInit::getSupportedPostTypes() as $type ) {
			if ( '' !== $post_type && $type !== $post_type ) {
				continue;
			}
			$object = get_post_type_object( $type );
			if ( ! $object || ! current_user_can( $object->cap->edit_published_posts ) ) {
				continue;
			}
			$scope[ $type ] = ! current_user_can( $object->cap->edit_others_posts );
		}

		return $scope;
	}

	/**
	 * Grade of a score: the one scale every channel uses.
	 *
	 * @param int|null $score Score.
	 * @return string|null
	 */
	public static function grade( $score ) {
		return null === $score ? null : Grade::from_score( (int) $score );
	}

	/**
	 * Posts left out by default: system pages of e-commerce, LMS and wishlist
	 * plugins (their own page settings, never titles) plus the
	 * `rtrs_site_report_excluded_post_ids` filter, and posts set to noindex in
	 * the active SEO plugin (Yoast SEO, Rank Math, All in One SEO, SEOPress).
	 *
	 * @return array{system:array<int,bool>,noindex:array<int,bool>}
	 */
	public static function exclusions() {
		$system = [];
		// WooCommerce: shop, cart, checkout, my account, terms.
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( [ 'shop', 'cart', 'checkout', 'myaccount', 'terms' ] as $page ) {
				$system[] = (int) wc_get_page_id( $page );
			}
		}
		// Easy Digital Downloads: checkout, success, failure, purchase history.
		if ( function_exists( 'edd_get_option' ) ) {
			foreach ( [ 'purchase_page', 'success_page', 'failure_page', 'purchase_history_page' ] as $key ) {
				$system[] = (int) edd_get_option( $key, 0 );
			}
		}
		// LearnPress checkout.
		if ( defined( 'LEARNPRESS_VERSION' ) || class_exists( 'LearnPress' ) ) {
			$system[] = (int) get_option( 'learn_press_checkout_page_id' );
		}
		// Tutor LMS cart / checkout (Tutor's own settings array).
		if ( function_exists( 'tutor_utils' ) || defined( 'TUTOR_VERSION' ) ) {
			$tutor = get_option( 'tutor_option', [] );
			foreach ( [ 'tutor_cart_page_id', 'tutor_checkout_page_id' ] as $key ) {
				$system[] = is_array( $tutor ) ? (int) ( $tutor[ $key ] ?? 0 ) : 0;
			}
		}
		// LifterLMS checkout and dashboard.
		if ( function_exists( 'llms' ) || defined( 'LLMS_PLUGIN_FILE' ) ) {
			$system[] = (int) get_option( 'lifterlms_checkout_page_id' );
			$system[] = (int) get_option( 'lifterlms_myaccount_page_id' );
		}
		// YITH WooCommerce Wishlist.
		if ( defined( 'YITH_WCWL' ) || function_exists( 'yith_wcwl_object_id' ) ) {
			$system[] = (int) get_option( 'yith_wcwl_wishlist_page_id' );
		}

		/**
		 * Post IDs the site-wide report leaves out by default (system pages).
		 *
		 * @param int[] $ids Post IDs detected from the plugins' page settings.
		 */
		$system = (array) apply_filters( 'rtrs_site_report_excluded_post_ids', array_values( array_filter( $system ) ) );
		$system = array_fill_keys( array_filter( array_map( 'intval', $system ) ), true );

		return [
			'system'  => $system,
			'noindex' => array_fill_keys( self::noindex_ids(), true ),
		];
	}

	/**
	 * IDs of posts set to noindex in the active SEO plugin.
	 *
	 * @return int[]
	 */
	private static function noindex_ids() {
		global $wpdb;

		$ids = [];
		if ( defined( 'WPSEO_VERSION' ) ) {
			// Yoast SEO: '1' = noindex ('0' post type default, '2' index).
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", '_yoast_wpseo_meta-robots-noindex' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report read of the SEO plugins' noindex meta / table; nothing to cache.
		}
		if ( class_exists( 'RankMath' ) ) {
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", 'rank_math_robots', '%' . $wpdb->esc_like( 'noindex' ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report read of the SEO plugins' noindex meta / table; nothing to cache.
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'yes'", '_seopress_robots_index' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report read of the SEO plugins' noindex meta / table; nothing to cache.
		}
		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			$table = $wpdb->prefix . 'aioseo_posts';
			if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report read of the SEO plugins' noindex meta / table; nothing to cache.
				$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE robots_default = 0 AND robots_noindex = 1', $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report read of the SEO plugins' noindex meta / table; nothing to cache.
			}
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Posts left out while the last rows() ran.
	 *
	 * @return array{system:int,noindex:int}
	 */
	public static function excluded() {
		return self::$excluded;
	}

	/**
	 * Posts left out while the last rows() ran, with their reason (system |
	 * noindex), up to EXCLUDED_NAMED.
	 *
	 * @return array<int,array{post_id:int,reason:string}>
	 */
	public static function excluded_posts() {
		return self::$excluded_posts;
	}

	/**
	 * Compact rows of the published posts in scope that the current user can
	 * edit (edit_post checked per post, so map_meta_cap filters apply), in
	 * batches; excluded posts are skipped, counted and named with their reason
	 * (excluded(), excluded_posts()). Drafts, pending, private, scheduled and
	 * trashed posts are not part of the report. Each
	 * batch's posts are loaded for the check and dropped from the object
	 * cache again, so no more than one batch is held.
	 *
	 * @param array      $scope   Post type => own posts only (scope()).
	 * @param array|null $exclude exclusions(), or null to include every post.
	 * @return \Generator<array{id:int,type:string,date_gmt:string,protected:bool,modified_gmt:string,snapshot:array|null}>
	 */
	public static function rows( array $scope, $exclude = null ) {
		global $wpdb;

		self::$excluded       = [
			'system'  => 0,
			'noindex' => 0,
		];
		self::$excluded_posts = [];
		if ( ! $scope ) {
			return;
		}
		$user  = get_current_user_id();
		$where = [];
		foreach ( $scope as $type => $own ) {
			$where[] = $own
				? $wpdb->prepare( '( p.post_type = %s AND p.post_author = %d )', $type, $user )
				: $wpdb->prepare( 'p.post_type = %s', $type );
		}
		$where = '( ' . implode( ' OR ', $where ) . ' )';
		$last  = 0;
		do {
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Batched report read; $where is built only from $wpdb->prepare() parts above; nothing to cache.
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built from prepared parts above; table names only.
					"SELECT p.ID, p.post_type, p.post_date_gmt, ( p.post_password <> '' ) AS protected, p.post_modified_gmt, m.meta_value FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_status = 'publish' AND {$where} AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
					ReportSnapshot::META_KEY,
					$last,
					self::BATCH
				),
				ARRAY_A
			);
			$ids     = array_values( array_unique( array_map( 'intval', wp_list_pluck( (array) $rows, 'ID' ) ) ) );
			$primed  = array_values(
				array_filter(
					$ids,
					static function ( $id ) {
						return false === wp_cache_get( $id, 'posts' );
					}
				)
			);
			if ( $primed ) {
				_prime_post_caches( $primed, false, false );
			}
			$allowed = [];
			foreach ( $ids as $id ) {
				$allowed[ $id ] = current_user_can( 'edit_post', $id );
			}
			foreach ( $primed as $id ) {
				wp_cache_delete( $id, 'posts' );
			}
			foreach ( (array) $rows as $row ) {
				if ( (int) $row['ID'] === $last ) {
					continue; // A duplicate snapshot meta row: the post is counted once.
				}
				$last = (int) $row['ID'];
				if ( empty( $allowed[ $last ] ) ) {
					continue;
				}
				if ( is_array( $exclude ) ) {
					$reason = isset( $exclude['system'][ $last ] ) ? 'system' : ( isset( $exclude['noindex'][ $last ] ) ? 'noindex' : '' );
					if ( '' !== $reason ) {
						// Counted and named with its reason, never dropped silently.
						self::$excluded[ $reason ]++;
						if ( count( self::$excluded_posts ) < self::EXCLUDED_NAMED ) {
							self::$excluded_posts[] = [
								'post_id' => $last,
								'reason'  => $reason,
							];
						}
						continue;
					}
				}
				$snapshot = null === $row['meta_value'] ? null : maybe_unserialize( $row['meta_value'] );
				yield [
					'id'           => $last,
					'type'         => (string) $row['post_type'],
					'date_gmt'     => (string) $row['post_date_gmt'],
					'protected'    => (bool) (int) $row['protected'],
					'modified_gmt' => (string) $row['post_modified_gmt'],
					'snapshot'     => is_array( $snapshot ) && isset( $snapshot['v'] ) ? $snapshot : null,
				];
			}
		} while ( count( (array) $rows ) === self::BATCH );
	}

	/**
	 * State of a row: fresh, stale, missing or protected.
	 *
	 * @param array  $row     Row.
	 * @param string $version Current analysis version.
	 * @return string
	 */
	public static function state( array $row, $version ) {
		if ( $row['protected'] ) {
			return 'protected';
		}
		if ( null === $row['snapshot'] ) {
			return 'missing';
		}

		return $version === ( $row['snapshot']['v'] ?? '' ) && $row['modified_gmt'] === ( $row['snapshot']['modified_gmt'] ?? '' ) ? 'fresh' : 'stale';
	}

	/**
	 * Score of a channel in a snapshot, or null (no score: module off, not
	 * analysed, or Free's schema validation only).
	 *
	 * @param array|null $snapshot Snapshot.
	 * @param string     $channel  Channel.
	 * @return int|null
	 */
	public static function score( $snapshot, $channel ) {
		$entry = is_array( $snapshot ) ? ( $snapshot[ $channel ] ?? null ) : null;
		if ( 'schema' === $channel && ! function_exists( 'rtrsp' ) ) {
			return null; // Free: schema validation status only.
		}

		return is_array( $entry ) && isset( $entry['score'] ) && is_numeric( $entry['score'] ) ? (int) $entry['score'] : null;
	}

	/**
	 * Average of a row's channel scores (the channels shown), or null.
	 *
	 * @param array    $row      Row.
	 * @param string[] $channels Channels.
	 * @return float|null
	 */
	public static function overall( array $row, array $channels ) {
		$scores = [];
		foreach ( $channels as $channel ) {
			$score = self::score( $row['snapshot'], $channel );
			if ( null !== $score ) {
				$scores[] = $score;
			}
		}

		return $scores ? array_sum( $scores ) / count( $scores ) : null;
	}

	/**
	 * Whether a row passes the list filters (channel / max_score /
	 * stale_only), and its sort value, or null when it does not.
	 *
	 * @param array    $row      Row.
	 * @param string   $state    Row state.
	 * @param array    $filters  { channel, max_score, stale_only, sort }.
	 * @param string[] $channels Channels shown.
	 * @return float|null
	 */
	public static function match( array $row, $state, array $filters, array $channels ) {
		if ( ! in_array( $state, [ 'fresh', 'stale' ], true ) || ( ! empty( $filters['stale_only'] ) && 'stale' !== $state ) ) {
			return null;
		}
		$channel = (string) ( $filters['channel'] ?? '' );
		$key     = '' !== $channel ? $channel : (string) ( $filters['sort'] ?? 'overall' );
		$value   = 'overall' === $key ? self::overall( $row, $channels ) : self::score( $row['snapshot'], $key );
		if ( null === $value || ( isset( $filters['max_score'] ) && null !== $filters['max_score'] && $value > (int) $filters['max_score'] ) ) {
			return null;
		}

		return (float) $value;
	}

	/**
	 * Summary of the included posts: per channel and per post type (averages,
	 * grade counts, bands; Free's schema: valid / issues counts), post counts
	 * by state and excluded, the excluded posts with their reason, and the lowest rows (filters applied; ids with
	 * scores — titles are added by the caller).
	 *
	 * @param array      $scope    Scope.
	 * @param array|null $exclude  exclusions(), or null.
	 * @param array      $filters  { channel, max_score, stale_only, sort }.
	 * @param string[]   $channels Channels shown.
	 * @return array{channels:array,counts:array,by_type:array,excluded:array,lowest:array}
	 */
	public static function summary( array $scope, $exclude, array $filters, array $channels ) {
		$version = ReportSnapshot::version();
		$all     = self::accumulator( $channels );
		$types   = [];
		$lowest  = [];
		foreach ( self::rows( $scope, $exclude ) as $row ) {
			$state = self::state( $row, $version );
			if ( ! isset( $types[ $row['type'] ] ) ) {
				$types[ $row['type'] ] = self::accumulator( $channels );
			}
			self::add( $all, $row, $state, $channels );
			self::add( $types[ $row['type'] ], $row, $state, $channels );

			$value = self::match( $row, $state, $filters, $channels );
			if ( null !== $value ) {
				// Keep a few more than shown (Pro-free teaser; ties by ID).
				$lowest[] = [ $value, $row ];
				usort(
					$lowest,
					static function ( $a, $b ) {
						return $a[0] <=> $b[0] ?: $a[1]['id'] <=> $b[1]['id'];
					}
				);
				$lowest = array_slice( $lowest, 0, self::TEASER );
			}
		}
		$counts             = $all['counts'];
		$counts['excluded'] = self::excluded();
		$excluded_posts     = self::excluded_posts();
		$by_type            = [];
		ksort( $types );
		foreach ( $types as $type => $acc ) {
			$by_type[ $type ] = [
				'channels' => self::channel_summary( $acc, $channels ),
				'counts'   => $acc['counts'],
			];
		}

		return [
			'channels' => self::channel_summary( $all, $channels ),
			'counts'   => $counts,
			'by_type'  => $by_type,
			'excluded' => $excluded_posts,
			'lowest'   => array_map(
				static function ( $item ) {
					return $item[1];
				},
				$lowest
			),
		];
	}

	/**
	 * Empty accumulator.
	 *
	 * @param string[] $channels Channels.
	 * @return array
	 */
	private static function accumulator( array $channels ) {
		$acc = [
			'counts'   => [
				'total'     => 0,
				'fresh'     => 0,
				'stale'     => 0,
				'missing'   => 0,
				'protected' => 0,
			],
			'channels' => [],
		];
		foreach ( $channels as $channel ) {
			$acc['channels'][ $channel ] = [
				'sum'    => 0,
				'scored' => 0,
				'grades' => [],
				'bands'  => [
					'below_50' => 0,
					'50_79'    => 0,
					'80_plus'  => 0,
				],
				'valid'  => 0,
				'issues' => 0,
				'none'   => 0,
				'ai'     => 0,
			];
		}

		return $acc;
	}

	/**
	 * Add a row to an accumulator.
	 *
	 * @param array    $acc      Accumulator (by reference).
	 * @param array    $row      Row.
	 * @param string   $state    State.
	 * @param string[] $channels Channels.
	 * @return void
	 */
	private static function add( array &$acc, array $row, $state, array $channels ) {
		$acc['counts']['total']++;
		$acc['counts'][ $state ]++;
		if ( ! in_array( $state, [ 'fresh', 'stale' ], true ) ) {
			return;
		}
		foreach ( $channels as $channel ) {
			$entry = $row['snapshot'][ $channel ] ?? null;
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$c = &$acc['channels'][ $channel ];
			if ( 'schema' === $channel ) {
				if ( empty( $entry['present'] ) ) {
					$c['none']++;
				} elseif ( ! empty( $entry['valid'] ) ) {
					$c['valid']++;
				} else {
					$c['issues']++;
				}
			}
			$score = self::score( $row['snapshot'], $channel );
			if ( null !== $score ) {
				$grade                = (string) self::grade( $score );
				$c['sum']            += $score;
				$c['scored']++;
				$c['grades'][ $grade ] = ( $c['grades'][ $grade ] ?? 0 ) + 1;
				$c['bands'][ $score < 50 ? 'below_50' : ( $score < 80 ? '50_79' : '80_plus' ) ]++;
				if ( 'ai' === ( $entry['scored_by'] ?? '' ) ) {
					$c['ai']++; // D30: the headline is a fresh AI review.
				}
			}
			unset( $c );
		}
	}

	/**
	 * Channel summary of an accumulator.
	 *
	 * @param array    $acc      Accumulator.
	 * @param string[] $channels Channels.
	 * @return array
	 */
	private static function channel_summary( array $acc, array $channels ) {
		$pro = function_exists( 'rtrsp' );
		$out = [];
		foreach ( $channels as $channel ) {
			$a     = $acc['channels'][ $channel ];
			$entry = [];
			if ( 'schema' === $channel ) {
				$entry = [
					'valid'     => $a['valid'],
					'issues'    => $a['issues'],
					'no_schema' => $a['none'],
				];
			}
			if ( 'schema' !== $channel || $pro ) {
				ksort( $a['grades'] );
				$average = $a['scored'] ? (int) round( $a['sum'] / $a['scored'] ) : null;
				$entry   = array_merge(
					$entry,
					[
						'average'       => $average,
						'average_grade' => self::grade( $average ),
						'scored'        => $a['scored'],
						'grades'        => (object) $a['grades'],
						'bands'         => $a['bands'],
					]
				);
				if ( 'schema' !== $channel ) {
					// D30: how many of the scored posts show a fresh AI review's score.
					$entry['ai_reviewed'] = $a['ai'];
				}
			}
			$out[ $channel ] = $entry;
		}

		return $out;
	}
}
