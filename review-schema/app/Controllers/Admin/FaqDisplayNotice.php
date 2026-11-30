<?php
/**
 * One-time notice: saved FAQs are now shown on the page (task 4b.2).
 *
 * Saved FAQs (_rtrs_faqpage_data) used to print FAQPage schema without being
 * shown. Google requires FAQ content to be visible, so a saved FAQ is now
 * shown after the content ("Show saved FAQ on the page", on by default) and
 * its schema prints only while it is shown. Administrators (manage_options)
 * see this notice once, until they dismiss it (per user), when the site has
 * a saved FAQ (checked once, on the first admin page load) and the setting
 * is on. Dismiss: a nonce-checked link.
 *
 * @package Rtrs\Controllers\Admin
 */

namespace Rtrs\Controllers\Admin;

use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;
use Rtrs\Modules\Schema\Helpers\FaqSources;

defined( 'ABSPATH' ) || exit;

/**
 * Class FaqDisplayNotice
 */
class FaqDisplayNotice {

	/** Site state: "show" (a saved FAQ existed when checked) or "none". */
	const OPTION = 'rtrs_faq_display_notice';

	/** User meta: dismissed. */
	const USER_META = 'rtrs_faq_display_notice_dismissed';

	/** Dismiss query argument and nonce action. */
	const DISMISS = 'rtrs_dismiss_faq_display';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', [ __CLASS__, 'admin_init' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
	}

	/**
	 * Check the site once; handle the dismiss link.
	 *
	 * @return void
	 */
	public static function admin_init() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, self::site_has_saved_faq() ? 'show' : 'none', '', false );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
		if ( isset( $_GET[ self::DISMISS ] ) ) {
			check_admin_referer( self::DISMISS );
			update_user_meta( get_current_user_id(), self::USER_META, 1 );
			wp_safe_redirect( remove_query_arg( [ self::DISMISS, '_wpnonce' ] ) );
			exit;
		}
	}

	/**
	 * Whether the notice shows for the current user.
	 *
	 * @return bool
	 */
	public static function should_show() {
		return current_user_can( 'manage_options' )
			&& 'show' === get_option( self::OPTION, 'none' )
			&& FaqSources::auto_display_on()
			&& ! get_user_meta( get_current_user_id(), self::USER_META, true );
	}

	/**
	 * The notice.
	 *
	 * @return void
	 */
	public static function render_notice() {
		if ( ! self::should_show() ) {
			return;
		}
		$settings = admin_url( 'admin.php?page=review-schema' );
		$dismiss  = wp_nonce_url( add_query_arg( self::DISMISS, '1' ), self::DISMISS );

		echo '<div class="notice notice-info rtrs-faq-display-notice"><p>';
		echo esc_html__( 'SchemaEngine AI: saved FAQs are now shown on the page, after the post content (unless the page already shows a FAQ: the shortcode, the FAQ block, the WooCommerce FAQ tab, an accordion with FAQ schema, or a Yoast or Rank Math FAQ block). Google requires FAQ content to be visible, so FAQPage schema prints only for a FAQ that is shown.', 'review-schema' );
		echo ' <a href="' . esc_url( $settings ) . '">' . esc_html__( 'Show saved FAQ on the page (setting)', 'review-schema' ) . '</a>';
		echo ' &middot; <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'review-schema' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Whether a published post has a saved FAQ (one ID looked up).
	 *
	 * @return bool
	 */
	public static function site_has_saved_faq() {
		$ids = get_posts(
			[
				'post_type'        => 'any',
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup, once per site.
				'meta_key'         => FaqPageMeta::META_KEY,
			]
		);

		return ! empty( $ids );
	}
}
