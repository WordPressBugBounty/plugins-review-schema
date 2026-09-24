<?php

namespace Rtrs\Controllers\Admin;

use Rtrs\Helpers\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ScriptLoader {

	private $suffix;
	private $version;
	private $ajaxurl;

	function __construct() {
		$this->suffix  = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';
		$this->version = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? time() : RTRS_VERSION;
		$this->ajaxurl = admin_url( 'admin-ajax.php' );
		add_action( 'admin_init', [ $this, 'register_admin_script' ], 1 );
		add_action( 'admin_enqueue_scripts', [ $this, 'load_admin_script_setting_page' ] );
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

	function register_admin_script() {
		$this->register_script_both_end();

		wp_register_style( 'select2', rtrs()->get_assets_uri( 'vendor/select2/select2.min.css' ), [], $this->version );
		wp_register_style( 'rtrs-admin', rtrs()->get_assets_uri( 'css/admin.css' ), [], $this->version );
		wp_register_style( 'rtrs-settings', rtrs()->get_assets_uri( 'css/settings.css' ), [], $this->version );

		wp_register_script( 'select2', rtrs()->get_assets_uri( 'vendor/select2/select2.min.js' ), [ 'jquery' ], $this->version, true );
		wp_register_script( 'rtrs-admin', rtrs()->get_assets_uri( 'js/admin.js' ), [ 'jquery', 'wp-color-picker', 'jquery-ui-sortable', 'wp-api-fetch', 'wp-data' ], rtrs()->get_assets_version( 'js/admin.js' ), true );
		wp_register_script( 'rtrs-settings', rtrs()->get_assets_uri( 'js/settings.js' ), [], $this->version, true );

		// SERP preview.
		wp_register_style( 'rtrs-serp-preview', rtrs()->get_assets_uri( 'css/serp-preview.css' ), [], $this->version );
		wp_register_script( 'rtrs-serp-preview', rtrs()->get_assets_uri( 'js/serp-preview.js' ), [], $this->version, true );
	}

	function load_admin_script_setting_page() {
		global $pagenow, $post_type;

		$editor_context = self::get_editor_context();

		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'select2' );
		wp_enqueue_style( 'rtrs-admin' );

		wp_enqueue_script( 'select2' );
		wp_enqueue_script( 'rtrs-admin' );
		wp_enqueue_media();

		wp_localize_script(
			'rtrs-admin',
			'rtrs',
			[
				'pro'              => function_exists( 'rtrsp' ),
				'hasApiKey'        => \Rtrs\AI\AIInit::hasApiKey(),
				'aiEnabled'        => 'yes' === \Rtrs\AI\AIInit::getSetting( 'ai_enabled', 'no' ),
				'aiSettingsUrl'    => admin_url( 'admin.php?page=review-schema#/ai' ),
				'proUrl'           => 'https://www.radiustheme.com/downloads/wordpress-review-structure-data-schema-plugin/#pricing',
				'seoActivePlugin'  => self::get_active_seo_plugin(),
				'lbCondTypes'      => \Rtrs\Helpers\Functions::getLocalBusinessCondTypes(),
				'aiIcon'           => \Rtrs\Helpers\Functions::aiIconSvg(),
				'i18n_apply_ai'    => esc_html__( 'Generate with AI', 'review-schema' ),
				'i18n_verify_ai'       => esc_html__( 'Review with AI', 'review-schema' ),
				'i18n_reverify_ai'     => esc_html__( 'Refresh AI review', 'review-schema' ),
				'i18n_remove_ai'       => esc_html__( 'Remove AI review', 'review-schema' ),
				'i18n_verifying'       => esc_html__( 'Reviewing…', 'review-schema' ),
				'i18n_ai_verified'     => esc_html__( 'AI reviewed', 'review-schema' ),
				'i18n_ai_notes_title'  => esc_html__( 'AI review notes', 'review-schema' ),
				'i18n_ai_review_failed' => esc_html__( 'AI review failed', 'review-schema' ),
				'i18n_close'           => esc_html__( 'Close', 'review-schema' ),
				'i18n_cancel'          => esc_html__( 'Cancel', 'review-schema' ),
				'i18n_ai_error'               => esc_html__( 'Something went wrong. Please try again.', 'review-schema' ),
				/* translators: %s: qualitative impact level (High, Medium, or Low). */
				'i18n_est_impact'             => esc_html__( 'Estimated impact: %s', 'review-schema' ),
				'i18n_impact_high'            => esc_html__( 'High', 'review-schema' ),
				'i18n_impact_medium'          => esc_html__( 'Medium', 'review-schema' ),
				'i18n_impact_low'             => esc_html__( 'Low', 'review-schema' ),
				'nonceID'          => rtrs()->getNonceId(),
				'nonce'            => rtrs()->getNonceText(),
				'admin_nonce'      => wp_create_nonce( rtrs()->getNonceId() ),
				'ajaxurl'          => admin_url( 'admin-ajax.php' ),
				'sure_txt'         => esc_html__( 'Are you sure to delete?', 'review-schema' ),
				'criteria_alt_txt' => esc_html__( '3 criteria field are allowed for free version.', 'review-schema' ),
				'pros_alt_txt'     => esc_html__( '3 pros field are allowed for free version.', 'review-schema' ),
				'cons_alt_txt'     => esc_html__( '3 cons field are allowed for free version.', 'review-schema' ),
				'multiple_txt'     => esc_html__( 'Multiple schema are not allowed in free version.', 'review-schema' ),
				'write_txt'        => esc_html__( 'Write here!', 'review-schema' ),
				'at_least_txt'     => esc_html__( 'At least one field require', 'review-schema' ),
				'criteria_rating'  => esc_html__( '3 criteria rating field are allowed for free version.', 'review-schema' ),
				'remove_img'       => esc_html__( 'Remove Image', 'review-schema' ),
				'i18n_schema_report_loading' => esc_html__( 'Analyzing schema…', 'review-schema' ),
				'i18n_ai_notice'     => esc_html__( 'Schema is generated by AI. Please check the AI panel to view or edit.', 'review-schema' ),
				'i18n_ai_notice_sub' => esc_html__( 'After deleting AI data, manual generation fields will be visible.', 'review-schema' ),

				/*
				 * Editor context for the SEO report's AI actions. The report metabox
				 * renders alongside the AI panel (block editor sidebar / classic AI
				 * metabox) and on Elementor-built pages, each of which owns its own
				 * AI generation UI. These flags let the metabox point at the right
				 * surface instead of offering a duplicate Generate button.
				 */
				'isElementorPost'    => $editor_context['is_elementor'],
				'elementorEditUrl'   => $editor_context['elementor_edit_url'],
				'hasAiPanel'         => $editor_context['has_ai_panel'],
				'i18n_ai_in_panel'        => esc_html__( 'AI improvements are available in the AI Panel.', 'review-schema' ),
				'i18n_ai_in_elementor'    => esc_html__( 'AI improvements are available in Elementor.', 'review-schema' ),
				'i18n_ai_no_surface'      => esc_html__( 'This report is read-only. AI improvements are not available for this content type.', 'review-schema' ),
				'i18n_open_ai_panel'      => esc_html__( 'Open AI Panel', 'review-schema' ),
				'i18n_open_elementor'     => esc_html__( 'Open Elementor Editor', 'review-schema' ),
			]
		);
	}

	/**
	 * Resolve the editing context of the post currently open in the admin.
	 *
	 * `has_ai_panel` mirrors the real enqueue conditions of the two AI panel
	 * surfaces rather than guessing, because they are gated differently from the
	 * SEO report metabox: the block-editor sidebar needs a supported post type
	 * (AIInit::enqueueEditorAssets) while the classic metabox needs the AI
	 * setting enabled (AIInit::addClassicEditorMetabox). A screen can therefore
	 * show the report with no AI panel at all, and the metabox must keep its own
	 * Generate action there.
	 *
	 * @return array{is_elementor:bool,elementor_edit_url:string,has_ai_panel:bool}
	 */
	private static function get_editor_context() {
		$context = [
			'is_elementor'       => false,
			'elementor_edit_url' => '',
			'has_ai_panel'       => false,
		];

		if ( ! Functions::is_edit_page() ) {
			return $context;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post || ! $post->ID ) {
			return $context;
		}

		$context['is_elementor'] = \Rtrs\Modules\Schema\Hooks\ElementorFaq::is_elementor_post( $post->ID );

		if ( $context['is_elementor'] ) {
			$context['elementor_edit_url'] = self::get_elementor_edit_url( $post->ID );
		}

		if ( use_block_editor_for_post( $post ) ) {
			// Block editor sidebar — registered for supported post types only.
			$context['has_ai_panel'] = in_array( $post->post_type, \Rtrs\AI\AIInit::getSupportedPostTypes(), true );
		} else {
			// Classic editor AI metabox — requires the AI setting and skips the
			// plugin's own post types.
			$context['has_ai_panel'] = 'yes' === \Rtrs\AI\AIInit::getSetting( 'ai_enabled', 'no' )
				&& rtrs()->getPostType() !== $post->post_type
				&& 'rtrs_affiliate' !== $post->post_type;
		}

		return $context;
	}

	/**
	 * Build the "Edit with Elementor" URL for a post.
	 *
	 * Prefers Elementor's own document API so the URL carries whatever params
	 * the installed version expects; falls back to the documented
	 * `post.php?...&action=elementor` form when the document manager is not
	 * available this early in the request.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function get_elementor_edit_url( $post_id ) {
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
			try {
				$document = \Elementor\Plugin::$instance->documents->get( $post_id );
				if ( $document && method_exists( $document, 'get_edit_url' ) ) {
					$url = $document->get_edit_url();
					if ( ! empty( $url ) ) {
						return $url;
					}
				}
			} catch ( \Exception $e ) {
				// Fall through to the static URL below.
			}
		}

		return admin_url( 'post.php?post=' . absint( $post_id ) . '&action=elementor' );
	}

	/**
	 * Detect the active SEO plugin for the "Apply with AI" confirm/notice UI.
	 *
	 * @return string 'yoast' | 'rank_math' | 'none'.
	 */
	private static function get_active_seo_plugin() {
		if ( \Rtrs\Modules\Schema\Hooks\SeoHooks::isYoastActive() ) {
			return 'yoast';
		}
		if ( \Rtrs\Modules\Schema\Hooks\SeoHooks::isRankMathActive() ) {
			return 'rank_math';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		if ( function_exists( 'genesis' ) || defined( 'PARENT_THEME_VERSION' ) ) {
			return 'genesis';
		}
		return 'none';
	}
}
