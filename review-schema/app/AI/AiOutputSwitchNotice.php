<?php
/**
 * One-time admin notice after updating from 3.1.3: saved AI schema now always
 * prints (2c5b810c). On 3.1.3 with AI off it did not — the manual schema (or
 * nothing) printed instead — so on such sites posts with saved AI schema
 * switch to it. Admins are told once which posts switched.
 *
 * The decision is made once per site, before anything on that request creates
 * the plugin's options (an existing install has them, a fresh one doesn't),
 * and the posts are counted once, on the first admin page load by an admin.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

use Rtrs\Helpers\Functions;

defined( 'ABSPATH' ) || exit;

/**
 * Class AiOutputSwitchNotice
 */
class AiOutputSwitchNotice {

	/**
	 * Option (autoloaded, read on every request): { state: none | pending | show | dismissed }.
	 */
	const OPTION = 'rtrs_ai_output_switch';

	/**
	 * Option (not autoloaded): { count: int, ids: int[] } of the switched posts.
	 */
	const POSTS_OPTION = 'rtrs_ai_output_switch_posts';

	/**
	 * Hidden admin page listing the switched posts.
	 */
	const PAGE = 'rtrs-ai-output-switched';

	/**
	 * Dismiss action (query arg and nonce action).
	 */
	const DISMISS = 'rtrs_dismiss_ai_output_switch';

	/**
	 * Most post IDs kept for the list (the count stays exact).
	 */
	const MAX_IDS = 1000;

	/**
	 * Decide once (call before MigrationV3 creates the options): 'pending'
	 * only for an existing install where saved AI schema did not print, i.e.
	 * the provider was off and the pre-release "print when AI is off" option
	 * was not on.
	 *
	 * @return void
	 */
	public static function detect() {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$existing = false !== get_option( 'rtrs_general_settings', false ) || false !== get_option( 'rtrs_migrations_3_completed', false );
		$ai       = get_option( AIInit::OPTION_NAME, [] );
		$ai       = is_array( $ai ) ? $ai : [];
		$hidden   = 'yes' !== ( $ai['ai_enabled'] ?? 'no' ) && 'yes' !== ( $ai[ AiSchemaOutput::GUARD_KEY ] ?? '' );

		add_option( self::OPTION, [ 'state' => $existing && $hidden ? 'pending' : 'none' ], '', true );
	}

	/**
	 * Admin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', [ __CLASS__, 'admin_init' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
		add_action( 'admin_menu', [ __CLASS__, 'register_page' ] );
	}

	/**
	 * Count the switched posts once, and handle a dismiss (admins only).
	 *
	 * @return void
	 */
	public static function admin_init() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$data = self::data();
		if ( 'pending' === $data['state'] ) {
			$ids = self::switched_ids();
			if ( $ids ) {
				update_option(
					self::POSTS_OPTION,
					[
						'count' => count( $ids ),
						'ids'   => array_slice( $ids, 0, self::MAX_IDS ),
					],
					false
				);
			}
			$data = [ 'state' => $ids ? 'show' : 'none' ];
			update_option( self::OPTION, $data, true );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		if ( 'show' === $data['state'] && isset( $_GET[ self::DISMISS ] ) ) {
			check_admin_referer( self::DISMISS );
			update_option( self::OPTION, [ 'state' => 'dismissed' ], true );
			delete_option( self::POSTS_OPTION );
			wp_safe_redirect( remove_query_arg( [ self::DISMISS, '_wpnonce' ] ) );
			exit;
		}
	}

	/**
	 * Published posts whose saved AI schema prints now (with AI off on 3.1.3
	 * they printed the manual schema or nothing).
	 *
	 * @return int[]
	 */
	public static function switched_ids() {
		if ( ! Functions::schema_enabled() ) {
			return [];
		}
		$ids = get_posts(
			[
				'post_type'        => AIInit::getSupportedPostTypes(),
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time count after an update.
				'meta_key'         => AIInit::META_KEY,
			]
		);
		$out = [];
		foreach ( array_chunk( array_map( 'intval', $ids ), 200 ) as $chunk ) {
			update_meta_cache( 'post', $chunk );
			foreach ( $chunk as $id ) {
				if ( AiSchemaOutput::is_live( $id ) ) {
					$out[] = $id;
				}
			}
		}

		return $out;
	}

	/**
	 * The notice (admins, until dismissed).
	 *
	 * @return void
	 */
	public static function render_notice() {
		$data = self::data();
		if ( 'show' !== $data['state'] || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$count   = (int) ( self::posts()['count'] ?? 0 );
		$list    = admin_url( 'admin.php?page=' . self::PAGE );
		$dismiss = wp_nonce_url( add_query_arg( self::DISMISS, '1' ), self::DISMISS );

		echo '<div class="notice notice-warning rtrs-ai-output-switch"><p>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of posts. */
				_n( 'SchemaEngine AI: %d post now prints its saved AI schema instead of manual schema. Review it, or delete the AI schema to use manual schema again.', 'SchemaEngine AI: %d posts now print their saved AI schema instead of manual schema. Review them, or delete the AI schema to use manual schema again.', $count, 'review-schema' ),
				$count
			)
		);
		echo ' <a href="' . esc_url( $list ) . '">' . esc_html__( 'Show posts', 'review-schema' ) . '</a>';
		echo ' &middot; <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'review-schema' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Hidden admin page (no menu item) with the switched posts.
	 *
	 * @return void
	 */
	public static function register_page() {
		add_submenu_page( '', __( 'Posts that now print saved AI schema', 'review-schema' ), '', 'manage_options', self::PAGE, [ __CLASS__, 'render_page' ] );
	}

	/**
	 * The list of switched posts.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$data = self::posts();
		$ids  = array_map( 'intval', (array) ( $data['ids'] ?? [] ) );

		echo '<div class="wrap"><h1>' . esc_html__( 'Posts that now print saved AI schema', 'review-schema' ) . '</h1>';
		echo '<p>' . esc_html__( 'These posts printed the manual schema (or none) before the update. They now print their saved AI schema. Review each one, or delete its AI schema in the SchemaEngine AI panel to use the manual schema again.', 'review-schema' ) . '</p>';
		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No posts to review.', 'review-schema' ) . '</p></div>';
			return;
		}
		echo '<ul class="rtrs-ai-output-switch-list">';
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$edit = get_edit_post_link( $id );
			echo '<li>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' : esc_html( get_the_title( $post ) ) ) . ' <span class="description">(' . esc_html( (string) $post->post_type ) . ')</span></li>';
		}
		echo '</ul>';
		if ( (int) ( $data['count'] ?? 0 ) > count( $ids ) ) {
			/* translators: %d: number of posts listed. */
			echo '<p class="description">' . esc_html( sprintf( __( 'The first %d posts are listed.', 'review-schema' ), count( $ids ) ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The switched posts: { count, ids }.
	 *
	 * @return array
	 */
	public static function posts() {
		$posts = get_option( self::POSTS_OPTION, [] );

		return is_array( $posts ) ? $posts : [];
	}

	/**
	 * Stored state.
	 *
	 * @return array
	 */
	public static function data() {
		$data = get_option( self::OPTION, [] );

		return is_array( $data ) && isset( $data['state'] ) ? $data : [ 'state' => 'none' ];
	}
}
