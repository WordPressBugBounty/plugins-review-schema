<?php
namespace Rtrs\Modules\Review\Scripts;

use Rtrs\Helpers\Functions;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ReviewScriptLoader {
	/**
	 * SingleTon
	 */
	use SingletonTrait;

	private $suffix;
	private $version;
	private $ajaxurl;
	private static $wp_localize_scripts = [];

	private function __construct() {
		$this->suffix  = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';
		$this->version = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? time() : RTRS_VERSION;
		$this->ajaxurl = admin_url( 'admin-ajax.php' );
		$this->review_script_init();
	}
	/**
	 * @return void
	 */
	public function review_script_init() {
		add_action( 'wp_enqueue_scripts', [ $this, 'register_script' ] );
		add_filter( 'comment_post_redirect', [ $this, 'redirect_after_review' ] );
	}
	// Auto redirect to first review page instead of last.
	function redirect_after_review( $location ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server HTTP_REFERER; used only to skip loading when referer matches.
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : $location;
		return esc_url( $referer . '#comments' );
	}
	function register_script_both_end() {
		wp_register_style( 'rtrs-app', rtrs()->get_assets_uri( 'css/app.css' ), [], $this->version );
		wp_register_script( 'featherlight', rtrs()->get_assets_uri( 'vendor/featherlight/featherlight.min.js' ), [ 'jquery' ], $this->version, true );
		wp_register_script( 'rtrs-app', rtrs()->get_assets_uri( 'js/app.js' ), [ 'jquery', 'featherlight' ], $this->version, true );

		// Dynamic Css.
		$upload_dir = wp_upload_dir();
		$cssFile    = $upload_dir['basedir'] . '/review-schema/sc.css';
		if ( file_exists( $cssFile ) ) {
			$version = filemtime( $cssFile );
			wp_register_style( 'rtrs-sc', set_url_scheme( $upload_dir['baseurl'] ) . '/review-schema/sc.css', [ 'rtrs-app' ], $version );
		}
	}
	function register_script() {
		$this->register_script_both_end();

		if ( is_singular() ) {

			$p_meta = Functions::getMetaByPostType( get_post_type() );
			// Shopbuilder Support.
			if ( defined( 'RTSB_VERSION' ) && in_array( get_post_type(), [ 'rtsb_builder' ] ) ) {
				$p_meta = Functions::getMetaByPostType( 'product' );
			}
			// RTCL Listing Builder.
			if ( defined( 'RTCL_ELB_VERSION' ) && in_array( get_post_type(), [ 'rtcl_builder' ] ) ) {
				$p_meta = Functions::getMetaByPostType( 'rtcl_listing' );
			}

			if ( ! $p_meta ) {
				return;
			}

			if ( empty( $p_meta['rtrs_support'][0] ) ) {
				return;
			}

			self::enqueue_frontend_assets( $p_meta );
		}

		wp_enqueue_style( 'rtrs-sc' );
	}

	/**
	 * Enqueue and localise the review frontend assets.
	 *
	 * Extracted from {@see self::register_script()} so the display shortcodes can
	 * reuse it. register_script() only fires for a singular view whose OWN post
	 * type has reviews enabled; a host page displaying another post's reviews
	 * with [rtrs-review-list post_id="…"] is usually neither, so without this the
	 * markup rendered but its sort/filter/pagination controls had no script and
	 * no localised `rtrs` object behind them.
	 *
	 * Safe to call from inside the_content: `rtrs-app` is registered for the
	 * footer, which is printed after shortcodes run — the Elementor widgets
	 * already rely on the same timing.
	 *
	 * Localisation is emitted once per request; `rtrs.post_id` remains the
	 * current post and is only a fallback, because each review-list instance
	 * carries its own source id in a data attribute.
	 *
	 * @since 1.0.0
	 *
	 * @param array|null $p_meta Review config for the post type whose reviews are
	 *                           being rendered. Only recaptcha and the pros/cons
	 *                           limit are read from it.
	 * @return void
	 */
	public static function enqueue_frontend_assets( $p_meta = null ) {
		wp_enqueue_style( 'rtrs-app' );

		$recaptcha         = ( isset( $p_meta['recaptcha'] ) && $p_meta['recaptcha'][0] == '1' );
		$recaptcha_sitekey = rtrs()->get_options( 'rtrs_review_settings', [ 'recaptcha_sitekey', '' ] );
		if ( $recaptcha && $recaptcha_sitekey ) {
			wp_enqueue_script( 'google-recaptcha', 'https://www.google.com/recaptcha/api.js?render=' . esc_attr( $recaptcha_sitekey ), [], RTRS_VERSION, true );
		}
		wp_enqueue_script( 'rtrs-app' );

		if ( ! empty( self::$wp_localize_scripts['rtrs-app'] ) ) {
			return;
		}
		self::$wp_localize_scripts['rtrs-app'] = true;

		$pros_cons_limit   = isset( $p_meta['pros_cons_limit'] ) ? esc_attr( $p_meta['pros_cons_limit'][0] ) : 3;
		$pro_cons_limit    = ( ! function_exists( 'rtrsp' ) ) ? 3 : $pros_cons_limit;
		$free_version_text = ( ! function_exists( 'rtrsp' ) ) ? esc_html__( ' for free version.', 'review-schema' ) : '';

		wp_localize_script(
			'rtrs-app',
			'rtrs',
			[
				'pro'               => function_exists( 'rtrsp' ),
				'recaptcha'         => $recaptcha,
				'recaptcha_sitekey' => $recaptcha_sitekey,
				'highlight'         => esc_html__( 'Highlight?', 'review-schema' ),
				'remove_highlight'  => esc_html__( 'Remove Highlight?', 'review-schema' ),
				'loading'           => esc_html__( 'Loading...', 'review-schema' ),
				'edit'              => esc_html__( 'Edit', 'review-schema' ),
				'upload_img'        => esc_html__( 'Upload Image', 'review-schema' ),
				'upload_video'      => esc_html__( 'Upload Video', 'review-schema' ),
				'sure_txt'          => esc_html__( 'Are you sure to delete?', 'review-schema' ),
				'pro_label'         => esc_html__( '[PRO]', 'review-schema' ),
				'pro_cons_limit'    => $pro_cons_limit,
				'pros_alt_txt'      => $pro_cons_limit . esc_html__( ' pros field are allowed', 'review-schema' ) . $free_version_text,
				'cons_alt_txt'      => $pro_cons_limit . esc_html__( ' cons field are allowed', 'review-schema' ) . $free_version_text,
				'write_txt'         => esc_html__( 'Write here!', 'review-schema' ),
				'nonce'             => wp_create_nonce( rtrs()->getNonceId() ),
				'ajaxurl'           => admin_url( 'admin-ajax.php' ),
				'post_id'           => get_the_ID(),
				'current_page'      => get_query_var( 'cpage' ) ? get_query_var( 'cpage' ) : 1,
				'invalid_url_msg'       => esc_html__( 'Please enter a valid image URL.', 'review-schema' ),
				'invalid_video_url_msg' => esc_html__( 'Please enter a valid video URL.', 'review-schema' ),
			]
		);
	}
}
