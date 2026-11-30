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
 * Shows a dismissible SchemaEngine AI Pro Black Friday banner across the WordPress admin.
 *
 * The campaign repeats every year from November 10 to January 5 of the next year.
 * Dismissal is stored per user and per season (CAMPAIGN prefix + season start year),
 * so each new season shows the banner again.
 */
class BlackFriday {

	/**
	 * User meta key prefix that records dismissal; the season start year is appended.
	 */
	const CAMPAIGN = 'rtrs_dismissed_black_friday_';

	/**
	 * Season start (month-day time), site timezone; the season begins in this year.
	 */
	const START = '11-10 00:00:00';

	/**
	 * Season end (month-day time), site timezone; the season ends in the following year.
	 */
	const END = '01-05 23:59:59';

	/**
	 * Banner image under assets/.
	 */
	const BANNER = 'imgs/all-offer-banner.svg';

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
	 * Global shared by RadiusTheme plugins: the first plugin that claims it shows its
	 * Black Friday banner, the others skip theirs.
	 */
	const SHARED_GLOBAL = 'woobundle_notice';

	/**
	 * Value this plugin stores in the shared global when it claims the banner slot.
	 */
	const CLAIM = 'rtrs_black_friday';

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

			// Claim the shared banner slot unless another RadiusTheme plugin already did.
			if ( ! isset( $GLOBALS[ self::SHARED_GLOBAL ] ) ) {
				$GLOBALS[ self::SHARED_GLOBAL ] = self::CLAIM; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- 'woobundle_notice' is the banner slot shared by RadiusTheme plugins; its name is fixed.
			}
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
		return current_user_can( self::CAPABILITY ) && ! get_user_meta( get_current_user_id(), self::meta_key(), true );
	}

	/**
	 * User meta key recording dismissal for the running season.
	 *
	 * @return string
	 */
	public static function meta_key() {
		return self::CAMPAIGN . self::season_year();
	}

	/**
	 * Start year of the season containing a moment (default: now), or 0 when outside every season.
	 *
	 * @param \DateTimeInterface|null $now Moment to check; null for the current time.
	 *
	 * @return int
	 */
	public static function season_year( $now = null ) {
		$timezone = wp_timezone();
		$now      = $now instanceof \DateTimeInterface ? $now : current_datetime();
		$year     = (int) $now->setTimezone( $timezone )->format( 'Y' );

		// A season spans New Year, so the moment may belong to this year's or last year's season.
		foreach ( [ $year, $year - 1 ] as $start_year ) {
			$start = new \DateTimeImmutable( $start_year . '-' . self::START, $timezone );
			$end   = new \DateTimeImmutable( ( $start_year + 1 ) . '-' . self::END, $timezone );

			if ( $start <= $now && $now <= $end ) {
				return $start_year;
			}
		}

		return 0;
	}

	/**
	 * Whether a moment (default: now) is inside a campaign season.
	 *
	 * @param \DateTimeInterface|null $now Moment to check; null for the current time.
	 *
	 * @return bool
	 */
	public static function is_active( $now = null ) {
		return 0 !== self::season_year( $now );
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

		// Another RadiusTheme plugin's Black Friday banner is showing; only one banner appears.
		if ( isset( $GLOBALS[ self::SHARED_GLOBAL ] ) && self::CLAIM !== $GLOBALS[ self::SHARED_GLOBAL ] ) {
			return false;
		}

		return self::is_pending_for_user();
	}

	/**
	 * Render the banner notice.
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
		<div class="notice rtrs-bf-notice rtrs-black-friday-notice">
			<a href="<?php echo esc_url( self::OFFER_URL ); ?>" class="rtrs-bf-notice__banner" target="_blank" rel="noopener noreferrer">
				<img src="<?php echo esc_url( rtrs()->get_assets_uri( self::BANNER ) ); ?>" width="1920" height="100" alt="<?php esc_attr_e( 'SchemaEngine AI Pro Black Friday deal: up to 60% off. Get the deal.', 'review-schema' ); ?>" />
			</a>
			<a href="<?php echo esc_url( $dismiss_url ); ?>" class="rtrs-bf-notice__dismiss" aria-label="<?php esc_attr_e( 'Dismiss this notice', 'review-schema' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></a>
		</div>
		<style>
			/* Several plugins' Black Friday banners on one screen: keep only the first. */
			div[class*="black-friday-notice"] ~ div[class*="black-friday-notice"] { display: none !important; }
			.rtrs-bf-notice.notice { position: relative; padding: 0; border: 0; background: #00002e; overflow: hidden; }
			.rtrs-bf-notice__banner { display: block; }
			.rtrs-bf-notice__banner:focus { outline: 2px solid #5b4cf0; outline-offset: -2px; box-shadow: none; }
			.rtrs-bf-notice__banner img { display: block; width: 100%; height: auto; min-height: 40px; object-fit: cover; }
			.rtrs-bf-notice__dismiss { position: absolute; top: 50%; right: 8px; display: flex; align-items: center; justify-content: center; width: 24px; height: 24px; margin-top: -12px; border-radius: 50%; background: rgba(255, 255, 255, .15); }
			/* Admin link colours and underlines override plain class rules; force the notice's own. */
			.rtrs-bf-notice.notice a.rtrs-bf-notice__dismiss { color: #fff !important; text-decoration: none !important; }
			.rtrs-bf-notice.notice a.rtrs-bf-notice__dismiss:hover, .rtrs-bf-notice.notice a.rtrs-bf-notice__dismiss:focus { background: #d63638; color: #fff !important; }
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

		update_user_meta( get_current_user_id(), self::meta_key(), 1 );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=rtrs-reviews-get-help' ) );
		exit;
	}
}
