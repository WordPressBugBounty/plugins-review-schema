<?php
/**
 * FAQPage Frontend Shortcode.
 *
 * Registers [rtrs_faqpage] shortcode to render FAQ accordion HTML
 * from dedicated meta or AI schema data, and shows the saved FAQ after the
 * content when the page shows no other FAQ ("Show saved FAQ on the
 * page", on by default; task 4b.2): Google requires FAQ content to be
 * visible, and FAQPage prints only for a visible FAQ. On WooCommerce
 * products the saved FAQ is shown in its own FAQ tab instead (F1 D1: the
 * description tab may be replaced or left out), at most one FAQ tab. A saved
 * FAQ marked as a mirror of the FAQ block or accordion is never shown (F1 D4).
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\AI\AIInit;
use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FaqPageFrontend {

	use SingletonTrait;

	/**
	 * the_content priority of the automatic display: after Elementor's builder
	 * content (9), wpautop (10) and shortcodes (11).
	 */
	const AUTO_PRIORITY = 20;

	/**
	 * Posts whose saved FAQ was shown automatically in this request.
	 *
	 * @var array<int,true>
	 */
	private $auto_shown = [];

	/**
	 * Initialize hooks.
	 */
	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
		add_shortcode( 'rtrs_faqpage', [ $this, 'shortcode_output' ] );
		add_filter( 'woocommerce_product_tabs', [ $this, 'add_faq_product_tab' ] );
		add_filter( 'the_content', [ $this, 'auto_display' ], self::AUTO_PRIORITY );
	}

	/**
	 * Show the saved FAQ after the content: only the main query's singular
	 * post, once per page, never in feeds, REST, excerpts or the admin, never
	 * on a password-protected post (the schema rule; and never while the
	 * password form shows), and only when the post does not show it already
	 * and no other FAQ is on the page (FaqSources::meta_display() is "auto").
	 * Never on WooCommerce products: they use the automatic FAQ tab
	 * ("auto_tab", add_faq_product_tab()).
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function auto_display( $content ) {
		if ( is_admin() || is_feed() || is_embed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || doing_filter( 'get_the_excerpt' ) || doing_filter( 'wp_trim_excerpt' ) ) {
			return $content;
		}
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		// Never under a password form: only once the visitor may read the post.
		if ( ! $post_id || get_queried_object_id() !== $post_id || isset( $this->auto_shown[ $post_id ] ) || post_password_required( $post_id ) ) {
			return $content;
		}
		// Shown only where FaqSources says so: the schema follows the same rule.
		if ( 'auto' !== FaqSources::meta_display( $post_id ) ) {
			return $content;
		}
		$faqs = FaqSources::meta_pairs( $post_id );
		if ( ! $faqs ) {
			return $content;
		}
		$this->auto_shown[ $post_id ] = true;

		return $content . $this->build_faq_html( $faqs );
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_output( $atts ) {
		// An explicit post_id may point at any post, so it is checked; without
		// one the shortcode shows the current post's FAQ exactly as before.
		$explicit = is_array( $atts ) && isset( $atts['post_id'] ) && '' !== $atts['post_id'];

		$atts = shortcode_atts( [
			'post_id' => get_the_ID(),
		], $atts, 'rtrs_faqpage' );

		$post_id = absint( $atts['post_id'] );
		if ( ! $post_id ) {
			return '';
		}

		// Same empty output as "no FAQ", so nothing reveals that the post exists.
		if ( $explicit && ! $this->is_viewable_source( $post_id ) ) {
			return '';
		}
		// The current post (e.g. the shortcode in a sidebar widget): a locked
		// password-protected post shows no FAQ until the password is entered.
		if ( ! $explicit && post_password_required( $post_id ) ) {
			return '';
		}

		$faq_data = $this->get_faq_data( $post_id );

		if ( empty( $faq_data ) ) {
			return '';
		}

		return $this->build_faq_html( $faq_data );
	}

	/**
	 * Whether the FAQ of another post may be shown here.
	 *
	 * A published, publicly viewable post, or one the current user may read
	 * (read_post covers private posts and drafts they can access). Never a
	 * password-protected post, whatever the visitor's cookie — the same rule
	 * as the public schema output (Functions::is_schema_protected()).
	 *
	 * @param int $post_id Source post ID.
	 * @return bool
	 */
	private function is_viewable_source( $post_id ) {
		if ( ! get_post( $post_id ) || Functions::is_schema_protected( $post_id ) ) {
			return false;
		}
		$public = function_exists( 'is_post_publicly_viewable' )
			? is_post_publicly_viewable( $post_id )
			: 'publish' === get_post_status( $post_id );

		return $public || current_user_can( 'read_post', $post_id );
	}

	/**
	 * Get FAQ data from dedicated meta or AI schema fallback.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private function get_faq_data( $post_id ) {
		// 1. Check dedicated FAQ meta first (never a mirror of the FAQ block or accordion, F1 D4).
		$faq_meta = FaqSources::is_mirror( $post_id ) ? [] : get_post_meta( $post_id, FaqPageMeta::META_KEY, true );
		if ( ! empty( $faq_meta ) && is_array( $faq_meta ) ) {
			$faqs = [];
			foreach ( $faq_meta as $item ) {
				if ( ! empty( $item['question'] ) && ! empty( $item['answer'] ) ) {
					$faqs[] = [
						'question' => $item['question'],
						'answer'   => $item['answer'],
					];
				}
			}
			if ( ! empty( $faqs ) ) {
				return $faqs;
			}
		}

		// 2. Fallback: extract from AI schema data.
		if ( ! class_exists( AIInit::class ) ) {
			return [];
		}

		$raw_data = get_post_meta( $post_id, AIInit::META_KEY, true );
		if ( empty( $raw_data ) ) {
			return [];
		}

		$ai_data = AIInit::normalizeSchemaData( $raw_data );
		if ( empty( $ai_data ) || ! is_array( $ai_data ) ) {
			return [];
		}

		foreach ( $ai_data as $schema ) {
			if ( ( $schema['@type'] ?? '' ) !== 'FAQPage' || empty( $schema['mainEntity'] ) ) {
				continue;
			}

			$entities = isset( $schema['mainEntity']['@type'] )
				? [ $schema['mainEntity'] ]
				: $schema['mainEntity'];

			$faqs = [];
			foreach ( $entities as $entity ) {
				if ( ( $entity['@type'] ?? '' ) === 'Question'
					&& ! empty( $entity['name'] )
					&& ! empty( $entity['acceptedAnswer']['text'] )
				) {
					$faqs[] = [
						'question' => $entity['name'],
						'answer'   => $entity['acceptedAnswer']['text'],
					];
				}
			}

			if ( ! empty( $faqs ) ) {
				return $faqs;
			}
		}

		return [];
	}

	/**
	 * Add the FAQ tab to WooCommerce product tabs (F1 D1), at most once: for
	 * the product's "Show FAQ in WooCommerce Product Tab" (FaqSources "tab")
	 * and for "Show saved FAQ on the page" (the automatic FAQ tab,
	 * "auto_tab"). Never when the FAQ shortcode is in the description, another
	 * FAQ is on the page or the saved FAQ is a mirror. With the tab setting
	 * and no saved FAQ, the AI-schema FAQ display fallback shows, as before.
	 *
	 * @param array $tabs Product tabs.
	 * @return array
	 */
	public function add_faq_product_tab( $tabs ) {
		$post_id = (int) get_the_ID();
		if ( ! $post_id || ! is_array( $tabs ) || isset( $tabs['rtrs_faq'] ) ) {
			return $tabs;
		}
		$display = FaqSources::meta_display( $post_id );
		$show    = in_array( $display, [ 'tab', 'auto_tab' ], true )
			|| ( '' === $display && get_post_meta( $post_id, FaqPageMeta::TAB_META_KEY, true ) && ! FaqSources::meta_pairs( $post_id ) && $this->get_faq_data( $post_id ) );
		if ( ! $show ) {
			return $tabs;
		}

		$tabs['rtrs_faq'] = [
			'title'    => esc_html__( 'FAQ', 'review-schema' ),
			'priority' => 25,
			'callback' => [ $this, 'render_faq_product_tab' ],
		];

		return $tabs;
	}

	/**
	 * Render the FAQ product tab content.
	 */
	public function render_faq_product_tab() {
		echo $this->shortcode_output( [ 'post_id' => get_the_ID() ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Build FAQ accordion HTML.
	 *
	 * @param array $faqs Array of ['question' => ..., 'answer' => ...].
	 * @return string
	 */
	private function build_faq_html( $faqs ) {
		ob_start();
		include RTRS_PATH . '/views/metas/single/faqpage-frontend.php';
		return ob_get_clean();
	}
}
