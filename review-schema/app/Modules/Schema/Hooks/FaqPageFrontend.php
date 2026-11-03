<?php
/**
 * FAQPage Frontend Shortcode.
 *
 * Registers [rtrs_faqpage] shortcode to render FAQ accordion HTML
 * from dedicated meta or AI schema data.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\AI\AIInit;
use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FaqPageFrontend {

	use SingletonTrait;

	/**
	 * Initialize hooks.
	 */
	private function __instance() {
		add_shortcode( 'rtrs_faqpage', [ $this, 'shortcode_output' ] );
		add_filter( 'woocommerce_product_tabs', [ $this, 'add_faq_product_tab' ] );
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
		// 1. Check dedicated FAQ meta first.
		$faq_meta = get_post_meta( $post_id, FaqPageMeta::META_KEY, true );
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
	 * Add FAQ tab to WooCommerce product tabs.
	 *
	 * @param array $tabs Product tabs.
	 * @return array
	 */
	public function add_faq_product_tab( $tabs ) {
		$post_id = get_the_ID();
		$enabled = get_post_meta( $post_id, FaqPageMeta::TAB_META_KEY, true );

		if ( empty( $enabled ) ) {
			return $tabs;
		}

		$faq_data = $this->get_faq_data( $post_id );

		if ( empty( $faq_data ) ) {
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
