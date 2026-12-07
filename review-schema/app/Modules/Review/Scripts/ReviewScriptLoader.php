<?php
namespace Rtrs\Modules\Review\Scripts;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Review\Helpers\ReviewFns;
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
		add_filter( 'comment_post_redirect', [ $this, 'redirect_after_review' ], 10, 2 );
	}

	/**
	 * Send the reviewer back to the first review page, carrying the state.
	 *
	 * The referer is still the landing page — that is what puts the reviewer on
	 * page one of the reviews instead of the last paginated page. What changed is
	 * that the query string is no longer thrown away with it: core's moderation
	 * hand-off args are copied across, and the approved/pending state is added so
	 * the destination page can print the right notice without depending on a
	 * cookie (which a full-page cache would swallow).
	 *
	 * @since 1.0.0
	 *
	 * @param string           $location Redirect target built by core.
	 * @param \WP_Comment|null $comment  Comment just created.
	 * @return string Redirect target.
	 */
	public function redirect_after_review( $location, $comment = null ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server HTTP_REFERER; wp_safe_redirect() applies the host allow-list.
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
		$base    = $referer ? $referer : $location;

		// Never stack our own one-shot args from a previous submission.
		$base = remove_query_arg( [ ReviewFns::SUBMITTED_ARG, 'rtrs_error' ], $base );

		$hash_pos = strpos( $base, '#' );
		if ( false !== $hash_pos ) {
			$base = substr( $base, 0, $hash_pos );
		}

		$carry = [];

		// Preserve the args core added to $location: without these an unapproved
		// comment can never be shown back to the person who wrote it.
		$query = wp_parse_url( $location, PHP_URL_QUERY );
		if ( $query ) {
			$location_args = [];
			wp_parse_str( $query, $location_args );
			foreach ( [ 'unapproved', 'moderation-hash' ] as $key ) {
				if ( isset( $location_args[ $key ] ) ) {
					$carry[ $key ] = $location_args[ $key ];
				}
			}
		}

		if (
			$comment instanceof \WP_Comment
			&& Functions::isEnableReviewByPostType( get_post_type( (int) $comment->comment_post_ID ) )
		) {
			$carry[ ReviewFns::SUBMITTED_ARG ] = ReviewFns::submissionStateForComment( $comment );
		}

		if ( $carry ) {
			$base = add_query_arg( $carry, $base );
		}

		// esc_url_raw, not esc_url: this value goes to wp_safe_redirect(), which
		// needs a real "&" separator, and which applies its own host allow-list.
		return esc_url_raw( $base . '#comments' );
	}
	/**
	 * Register the assets shared by the frontend and the admin.
	 *
	 * The review media lightbox lives in `rtrs-app` itself. The bundled
	 * Featherlight library is deliberately NOT registered or depended on: it
	 * binds itself to every `[data-featherlight]` element in the document and
	 * compiles `data-featherlight-*` attributes into configuration — including
	 * callbacks through `new Function()` — which made any element in ordinary
	 * post content able to configure and execute script. Do not reintroduce it.
	 *
	 * @return void
	 */
	function register_script_both_end() {
		wp_register_style( 'rtrs-app', rtrs()->get_assets_uri( 'css/app.css' ), [], $this->version );
		wp_register_script( 'rtrs-app', rtrs()->get_assets_uri( 'js/app.js' ), [ 'jquery' ], $this->version, true );
		self::localize_lightbox();

		// Dynamic Css.
		$upload_dir = wp_upload_dir();
		$cssFile    = $upload_dir['basedir'] . '/review-schema/sc.css';
		if ( file_exists( $cssFile ) ) {
			$version = filemtime( $cssFile );
			wp_register_style( 'rtrs-sc', set_url_scheme( $upload_dir['baseurl'] ) . '/review-schema/sc.css', [ 'rtrs-app' ], $version );
		}
	}
	/**
	 * Attach the review media lightbox data to the `rtrs-app` handle.
	 *
	 * Bound at registration, not at enqueue: review markup is also printed on
	 * pages that enqueue `rtrs-app` without going through
	 * {@see self::enqueue_frontend_assets()} — the LMS bridges and the Elementor
	 * widgets do — and the lightbox refuses to act on a link whose trust marker
	 * it cannot verify. Binding it to the handle means the data travels with the
	 * script down every one of those paths.
	 *
	 * @since 4.0.1
	 *
	 * @return void
	 */
	public static function localize_lightbox() {
		wp_localize_script(
			'rtrs-app',
			'rtrsLightbox',
			[
				// Trust marker: the lightbox opens a media link only when the link
				// carries this request's marker, so review markup copied into post
				// content stays an ordinary link.
				'token'      => ReviewFns::lightboxToken(),
				'param'      => ReviewFns::LIGHTBOX_PARAM,
				// Plain text: these become aria-label / alt / title DOM
				// properties, and wp_localize_script() already JSON-encodes.
				'closeTxt'   => __( 'Close', 'review-schema' ),
				'videoTxt'   => __( 'Review video', 'review-schema' ),
				'imageTxt'   => __( 'Review image', 'review-schema' ),
			]
		);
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

		// Review-form pros/cons limit per list (default 3, changed via `rtrs_pros_cons_limit`).
		$pro_cons_limit = ReviewFns::getProsConsLimit( (int) get_the_ID(), 'review', is_array( $p_meta ) ? $p_meta : null );

		wp_localize_script(
			'rtrs-app',
			'rtrs',
			[
				'pro'               => function_exists( 'rtrsp' ),
				'recaptcha'         => $recaptcha,
				'recaptcha_sitekey' => $recaptcha_sitekey,
				'loading'           => esc_html__( 'Loading...', 'review-schema' ),
				'edit'              => esc_html__( 'Edit', 'review-schema' ),
				'upload_img'        => esc_html__( 'Upload Image', 'review-schema' ),
				// Plain text: inserted with jQuery .text(), never as HTML.
				'upload_failed'     => __( 'The file could not be uploaded.', 'review-schema' ),
				'sure_txt'          => esc_html__( 'Are you sure to delete?', 'review-schema' ),
				'pro_label'         => esc_html__( '[PRO]', 'review-schema' ),
				'pro_cons_limit'    => $pro_cons_limit,
				'write_txt'         => esc_html__( 'Write here!', 'review-schema' ),
				'nonce'             => wp_create_nonce( rtrs()->getNonceId() ),
				'ajaxurl'           => admin_url( 'admin-ajax.php' ),
				'post_id'           => get_the_ID(),
				'current_page'      => get_query_var( 'cpage' ) ? get_query_var( 'cpage' ) : 1,
				'invalid_url_msg'       => esc_html__( 'Please enter a valid image URL.', 'review-schema' ),
			]
		);
	}
}
