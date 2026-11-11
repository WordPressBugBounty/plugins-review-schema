<?php
/**
 * Black Friday promotional admin notice.
 *
 * @package Rtrs\Controllers\Marketing
 */

namespace Rtrs\Controllers\Marketing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows a dismissible SchemaEngine AI Pro Black Friday notice across the WordPress admin.
 *
 * All campaign settings live in the constants below. Dismissal is stored per user in
 * the CAMPAIGN user meta key, so a new campaign key shows the notice again.
 */
class BlackFriday {

	/**
	 * Campaign key; also the user meta key that records dismissal.
	 */
	const CAMPAIGN = 'rtrs_dismissed_black_friday_2026';

	/**
	 * Campaign start, site timezone.
	 */
	const START = '2026-11-10 00:00:00';

	/**
	 * Campaign end, site timezone.
	 */
	const END = '2027-01-05 23:59:59';

	/**
	 * Offer page.
	 */
	const OFFER_URL = 'https://www.radiustheme.com/downloads/wordpress-review-structure-data-schema-plugin/?utm_source=WordPress&utm_medium=reviewschema&utm_campaign=pro_click';

	/**
	 * admin-post.php action that dismisses the notice.
	 */
	const DISMISS_ACTION = 'rtrs_dismiss_black_friday';

	/**
	 * Capability required to see and dismiss the notice.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Admin screens ($pagenow) where the notice never appears: the post editors.
	 *
	 * The plugin Settings page shows no notices either: AdminSettings strips them there.
	 */
	const EXCLUDED_SCREENS = [ 'post.php', 'post-new.php' ];

	/**
	 * Register hooks while the campaign is running.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! self::is_active() || self::has_licensed_pro() ) {
			return;
		}

		add_action( 'admin_notices', [ __CLASS__, 'display_notice' ] );
		add_action( 'admin_post_' . self::DISMISS_ACTION, [ __CLASS__, 'dismiss' ] );

		// The review request notice waits while this one is pending, so the two never stack.
		if ( self::is_pending_for_user() ) {
			$GLOBALS['rtrs_notice'] = 'rtrs_black_friday';
		}
	}

	/**
	 * Whether Pro is active with a valid, activated licence: the only case that hides the notice.
	 *
	 * Install and activation dates play no part.
	 *
	 * @return bool
	 */
	public static function has_licensed_pro() {
		return defined( 'RTRSP_VERSION' ) && self::has_valid_pro_licence();
	}

	/**
	 * Whether a SchemaEngine AI Pro licence is activated on this site.
	 *
	 * Reads the licence status Pro stores in `rtrs_tools_settings` ("valid" once activated).
	 *
	 * @return bool
	 */
	public static function has_valid_pro_licence() {
		$settings = get_option( 'rtrs_tools_settings', [] );

		return is_array( $settings ) && isset( $settings['license_status'] ) && 'valid' === $settings['license_status'];
	}

	/**
	 * Whether the current user may see the notice and has not dismissed it.
	 *
	 * @return bool
	 */
	private static function is_pending_for_user() {
		return current_user_can( self::CAPABILITY ) && ! get_user_meta( get_current_user_id(), self::CAMPAIGN, true );
	}

	/**
	 * Whether a moment (default: now) is inside the campaign window.
	 *
	 * @param \DateTimeInterface|null $now Moment to check; null for the current time.
	 *
	 * @return bool
	 */
	public static function is_active( $now = null ) {
		$timezone = wp_timezone();
		$now      = $now instanceof \DateTimeInterface ? $now : current_datetime();
		$start    = new \DateTimeImmutable( self::START, $timezone );
		$end      = new \DateTimeImmutable( self::END, $timezone );

		return $start <= $now && $now <= $end;
	}

	/**
	 * Whether the notice should render on the current request.
	 *
	 * @return bool
	 */
	private static function should_display() {
		global $pagenow;

		if ( is_string( $pagenow ) && in_array( $pagenow, self::EXCLUDED_SCREENS, true ) ) {
			return false;
		}

		return self::is_pending_for_user();
	}

	/**
	 * Render the notice.
	 *
	 * @return void
	 */
	public static function display_notice() {
		if ( ! self::should_display() ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg( 'action', self::DISMISS_ACTION, admin_url( 'admin-post.php' ) ),
			rtrs()->getNonceText(),
			rtrs()->getNonceId()
		);
		?>
		<div class="notice rtrs-bf-notice">
			<a href="<?php echo esc_url( $dismiss_url ); ?>" class="rtrs-bf-notice__dismiss" aria-label="<?php esc_attr_e( 'Dismiss this notice', 'review-schema' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></a>
			<img class="rtrs-bf-notice__icon" src="<?php echo esc_url( rtrs()->get_assets_uri( 'imgs/icon-128x128.gif' ) ); ?>" width="74" height="74" alt="<?php esc_attr_e( 'SchemaEngine AI', 'review-schema' ); ?>" />
			<div class="rtrs-bf-notice__content">
				<h3><?php esc_html_e( 'SchemaEngine AI Pro Lifetime Deal!!', 'review-schema' ); ?></h3>
				<p>
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Format and both arguments are escaped with esc_html__().
					printf(
						/* translators: 1: plan name, 2: discount. */
						esc_html__( "Don't miss out on our biggest sale of the year! Get your %1\$s with %2\$s.", 'review-schema' ),
						'<strong>' . esc_html__( 'SchemaEngine AI Pro plan', 'review-schema' ) . '</strong>',
						'<strong>' . esc_html__( 'UP TO 60% OFF', 'review-schema' ) . '</strong>'
					);
					?>
				</p>
				<p class="rtrs-bf-notice__actions">
					<a href="<?php echo esc_url( self::OFFER_URL ); ?>" class="rtrs-bf-notice__cta" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get the Deal', 'review-schema' ); ?><span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span></a>
					<a href="<?php echo esc_url( $dismiss_url ); ?>" class="rtrs-bf-notice__later"><?php esc_html_e( 'Dismiss', 'review-schema' ); ?></a>
				</p>
			</div>
		</div>
		<style>
			.rtrs-bf-notice.notice { position: relative; display: flex; align-items: center; gap: 16px; padding: 16px 40px 16px 16px; border-inline-start-color: #5d3dfd; }
			.rtrs-bf-notice__icon { flex: 0 0 auto; width: 74px; height: 74px; border-radius: 4px; }
			.rtrs-bf-notice__content h3 { margin: 0 0 6px; font-size: 15px; }
			.rtrs-bf-notice__content p { margin: 0; padding: 0; }
			.rtrs-bf-notice__content .rtrs-bf-notice__actions { display: flex; align-items: center; gap: 16px; margin-top: 12px; }
			.rtrs-bf-notice__cta { display: inline-flex; align-items: center; gap: 6px; padding: 7px 16px; border-radius: 6px; background: linear-gradient(90deg, #c13fe6 0%, #5b4cf0 100%); box-shadow: 0 2px 6px rgba(91, 76, 240, .3); color: #fff; font-size: 13px; font-weight: 600; line-height: 1.4; text-decoration: none; transition: box-shadow .15s ease, transform .15s ease; }
			.rtrs-bf-notice__cta:hover, .rtrs-bf-notice__cta:focus { color: #fff; box-shadow: 0 4px 12px rgba(91, 76, 240, .45); transform: translateY(-1px); }
			.rtrs-bf-notice__cta:focus { outline: 2px solid #5b4cf0; outline-offset: 2px; }
			.rtrs-bf-notice__cta .dashicons { width: 16px; height: 16px; font-size: 16px; }
			.rtrs-bf-notice__later { color: #646970; font-size: 13px; text-decoration: underline; }
			.rtrs-bf-notice__later:hover, .rtrs-bf-notice__later:focus { color: #1d2327; }
			/* Admin link colours and underlines override plain class rules; force the notice's own. */
			.rtrs-bf-notice.notice a.rtrs-bf-notice__cta, .rtrs-bf-notice.notice a.rtrs-bf-notice__cta:hover, .rtrs-bf-notice.notice a.rtrs-bf-notice__cta:focus, .rtrs-bf-notice.notice a.rtrs-bf-notice__cta:visited { color: #fff !important; text-decoration: none !important; }
			.rtrs-bf-notice.notice a.rtrs-bf-notice__later, .rtrs-bf-notice.notice a.rtrs-bf-notice__later:visited { color: #646970 !important; }
			.rtrs-bf-notice.notice a.rtrs-bf-notice__later:hover, .rtrs-bf-notice.notice a.rtrs-bf-notice__later:focus { color: #1d2327 !important; }
			.rtrs-bf-notice.notice a.rtrs-bf-notice__dismiss { color: #787c82 !important; text-decoration: none !important; }
			.rtrs-bf-notice.notice a.rtrs-bf-notice__dismiss:hover, .rtrs-bf-notice.notice a.rtrs-bf-notice__dismiss:focus { color: #d63638 !important; }
			.rtrs-bf-notice__dismiss { position: absolute; top: 8px; right: 8px; color: #787c82; text-decoration: none; }
			.rtrs-bf-notice__dismiss:hover, .rtrs-bf-notice__dismiss:focus { color: #d63638; }
			@media (max-width: 600px) { .rtrs-bf-notice.notice { flex-direction: column; align-items: flex-start; } }
		</style>
		<?php
	}

	/**
	 * Save the dismissal for the current user and return to the previous admin page.
	 *
	 * @return void
	 */
	public static function dismiss() {
		$nonce = isset( $_GET[ rtrs()->getNonceId() ] ) ? sanitize_text_field( wp_unslash( $_GET[ rtrs()->getNonceId() ] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, rtrs()->getNonceText() ) || ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'review-schema' ), '', [ 'response' => 403 ] );
		}

		update_user_meta( get_current_user_id(), self::CAMPAIGN, 1 );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=rtrs-reviews-get-help' ) );
		exit;
	}
}
