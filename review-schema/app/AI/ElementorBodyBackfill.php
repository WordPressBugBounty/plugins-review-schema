<?php
/**
 * Elementor body text backfill (D17, task 22).
 *
 * Since 4.0.0 an Elementor page's article text is rendered once at save time
 * and stored in `_rtrs_body_text` (ArticleBodySync::store_body_text()); the
 * page's schema reads it and never renders in wp_head. Pages saved before the
 * upgrade have no stored text and print their saved-content copy (where a
 * Nested Accordion repeats every answer) until they are saved again. This
 * WP-Cron batch fills the stored text for them:
 *
 * - Elementor-built posts of the supported post types, published, without a
 *   password, whose stored text is missing or outdated;
 * - the same render as the save path (ElementorContent::render() in visitor
 *   text mode), only from WP-Cron (or WP-CLI), never during wp_head or a
 *   front-end request;
 * - BATCH_SIZE posts per run, re-scheduled until done; Elementor inactive →
 *   nothing happens and the batch resumes on a later admin visit;
 * - progress in one non-autoloaded option, once per plugin version;
 * - a post that fails is skipped (logged once with WP_DEBUG), never retried.
 *
 * It never reads or writes saved AI schema.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ElementorBodyBackfill
 */
class ElementorBodyBackfill {

	/**
	 * Progress option (not autoloaded): [ version, last_id, done, done_count ].
	 */
	const STATE_OPTION = 'rtrs_elementor_body_backfill';

	/**
	 * WP-Cron hook of one batch.
	 */
	const CRON_HOOK = 'rtrs_elementor_body_backfill_batch';

	/**
	 * Posts per run.
	 */
	const BATCH_SIZE = 20;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', [ __CLASS__, 'maybe_schedule' ] );
		add_action( self::CRON_HOOK, [ __CLASS__, 'run_batch' ] );
	}

	/**
	 * The plugin version the batch runs for.
	 *
	 * @return string
	 */
	private static function version() {
		return defined( 'RTRS_VERSION' ) ? (string) RTRS_VERSION : '';
	}

	/**
	 * Whether Elementor is loaded.
	 *
	 * @return bool
	 */
	private static function elementor_active() {
		return class_exists( '\Elementor\Plugin' );
	}

	/**
	 * The batch state for this version (a new version starts over).
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, [] );
		if ( ! is_array( $state ) || ( $state['version'] ?? null ) !== self::version() ) {
			$state = [
				'version' => self::version(),
				'last_id' => 0,
				'done'    => false,
				'filled'  => 0,
			];
		}

		return $state;
	}

	/**
	 * Save the batch state (not autoloaded).
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function save_state( array $state ) {
		if ( false === get_option( self::STATE_OPTION, false ) ) {
			add_option( self::STATE_OPTION, $state, '', false );
		} else {
			update_option( self::STATE_OPTION, $state, false );
		}
	}

	/**
	 * Queue the batch after an upgrade (admin requests by an administrator only).
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		// admin_init also runs for anonymous admin-ajax / admin-post requests.
		if ( ! current_user_can( 'manage_options' ) || ! self::elementor_active() ) {
			return;
		}
		$state = self::state();
		if ( ! empty( $state['done'] ) ) {
			return;
		}
		$stored = get_option( self::STATE_OPTION, false );
		if ( ! is_array( $stored ) || ( $stored['version'] ?? null ) !== self::version() ) {
			self::save_state( $state );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_HOOK );
		}
	}

	/**
	 * Fill the next posts; re-schedule until all are done.
	 *
	 * @return int Posts examined (0 when nothing ran).
	 */
	public static function run_batch() {
		// Only from WP-Cron or WP-CLI: never a page load, never wp_head.
		if ( doing_action( 'wp_head' ) || ! ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return 0;
		}
		// Elementor off: no work; maybe_schedule() queues it again once it is back.
		if ( ! self::elementor_active() ) {
			return 0;
		}
		$state = self::state();
		if ( ! empty( $state['done'] ) ) {
			return 0;
		}

		$types = array_values( array_filter( (array) AIInit::getSupportedPostTypes(), 'is_string' ) );
		$ids   = [];
		if ( $types ) {
			global $wpdb;
			$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list is a fixed run of %s placeholders built above; every value is passed to prepare().
					"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder' WHERE p.ID > %d AND p.post_type IN ($in) AND p.post_status = 'publish' AND p.post_password = '' ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list is a fixed run of %s placeholders built above; every value is passed to prepare().
					array_merge( [ (int) $state['last_id'] ], $types, [ self::BATCH_SIZE ] )
				)
			);
		}

		$sync = new ArticleBodySync();
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$post = get_post( $id );
			// Advance first: a post that fails is skipped, never retried in a loop.
			$state['last_id'] = $id;
			if ( ! $post instanceof \WP_Post || ArticleBodySync::has_current_body_text( $post ) ) {
				continue;
			}
			// Saved before the render: a fatal error in one layout (memory, time
			// limit) cannot make the next run render the same posts again.
			self::save_state( $state );
			try {
				$sync->store_body_text( $id, $post );
				if ( ArticleBodySync::has_current_body_text( $post ) ) {
					++$state['filled'];
				}
			} catch ( \Throwable $e ) {
				self::log_failure( $id, $e );
			}
		}

		if ( count( $ids ) < self::BATCH_SIZE ) {
			$state['done'] = true;
		}
		self::save_state( $state );

		if ( empty( $state['done'] ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		return count( $ids );
	}

	/**
	 * Note a post that could not be filled (WP_DEBUG only; once, as it is skipped).
	 *
	 * @param int        $post_id Post ID.
	 * @param \Throwable $e       Error.
	 * @return void
	 */
	private static function log_failure( $post_id, \Throwable $e ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf( 'SchemaEngine AI: Elementor body text backfill skipped post %d (%s).', (int) $post_id, get_class( $e ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug only, once per post.
		}
	}
}
