<?php
namespace Rtrs\Modules\Review\Shortcodes;

use Rtrs\Helpers\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ReviewSchema {
	public static function output( $atts ) {
		wp_enqueue_style( 'rtrs-sc' );    // Already ( 'rtrs-app' ) Depandancy added here.
		$sc_meta = shortcode_atts(
			[
				'id'    => '',
				'title' => '',
			],
			$atts
		);

		// Only the plugin's own affiliate posts: published, or private for users who may read them.
		$sc_meta['id'] = absint( $sc_meta['id'] );
		$affiliate     = $sc_meta['id'] ? get_post( $sc_meta['id'] ) : null;
		if ( ! $affiliate instanceof \WP_Post || rtrs()->getPostTypeAffiliate() !== $affiliate->post_type ) {
			return '';
		}
		$readable = 'publish' === $affiliate->post_status
			|| ( 'private' === $affiliate->post_status && current_user_can( 'read_post', $affiliate->ID ) );
		if ( ! $readable || post_password_required( $affiliate ) ) {
			return '';
		}

		$layout = get_post_meta( $sc_meta['id'], 'layout', true );
		if ( ! $layout ) {
			$layout = 'one';
		}
		// Layouts one, three and four are Pro templates. When none resolves (Pro
		// inactive), use the free layout instead of printing an empty wrapper.
		$layout = sanitize_key( $layout );
		if ( ! Functions::get_template_part( 'affiliate/layout-' . $layout, null, false ) ) {
			$layout = 'two';
		}

		$p_meta = [
			'parent_class'    => '',
			'total_rating'    => null,
			'avg_rating'      => null,
			'recommendation'  => null,
			'title'           => null,
			'summary'         => null,
			'featured_image'  => null,
			'criteria'        => [],
			'pros'            => [],
			'cons'            => [],
			'regular_price'   => null,
			'offer_price'     => null,
			'btn_txt'         => null,
			'btn_url'         => null,
			'open_in_new_tab' => false,
		];

		if ( $parent_class = get_post_meta( $sc_meta['id'], 'parent_class', true ) ) {
			$p_meta['parent_class'] = $parent_class;
		}

		if ( $total_rating = get_post_meta( $sc_meta['id'], 'total_rating', true ) ) {
			$p_meta['total_rating'] = $total_rating;
		}

		if ( $avg_rating = get_post_meta( $sc_meta['id'], 'avg_rating', true ) ) {
			$p_meta['avg_rating'] = $avg_rating;
		}

		if ( $recommendation = get_post_meta( $sc_meta['id'], 'recommendation', true ) ) {
			$p_meta['recommendation'] = $recommendation;
		}

		if ( $title = get_post_meta( $sc_meta['id'], 'title', true ) ) {
			$p_meta['title'] = $title;
		}

		if ( $short_desc = get_post_meta( $sc_meta['id'], 'short_desc', true ) ) {
			$p_meta['summary'] = $short_desc;
		}

		if ( $featured_image = get_post_meta( $sc_meta['id'], 'featured_image', true ) ) {
			$img = wp_get_attachment_image_src( $featured_image, 'full' );
			if ( $img ) {
				$p_meta['featured_image'] = $img[0];
			}
		}

		if ( $criteria = get_post_meta( $sc_meta['id'], 'rating_criteria', true ) ) {
			$p_meta['criteria'] = $criteria;
		}

		if ( $pros = get_post_meta( $sc_meta['id'], 'pros', true ) ) {
			$p_meta['pros'] = $pros;
		}

		if ( $cons = get_post_meta( $sc_meta['id'], 'cons', true ) ) {
			$p_meta['cons'] = $cons;
		}

		if ( $offer_price = get_post_meta( $sc_meta['id'], 'offer_price', true ) ) {
			$p_meta['offer_price'] = $offer_price;
		}

		if ( $regular_price = get_post_meta( $sc_meta['id'], 'regular_price', true ) ) {
			$p_meta['regular_price'] = $regular_price;
		}

		if ( $btn_txt = get_post_meta( $sc_meta['id'], 'btn_txt', true ) ) {
			$p_meta['btn_txt'] = $btn_txt;
		}

		if ( $btn_url = get_post_meta( $sc_meta['id'], 'btn_url', true ) ) {
			$p_meta['btn_url'] = $btn_url;
		}

		if ( $new_tab = get_post_meta( $sc_meta['id'], 'open_in_new_tab', true ) ) {
			$p_meta['open_in_new_tab'] = $new_tab;
		}

		$no_stroke = ! function_exists( 'rtrsp' ) ? 'rtrs-affiliate-no-stroke' : '';

		echo '<div class="rtrs-review-wrap ' . esc_attr( $p_meta['parent_class'] ) . ' ' . esc_attr( $no_stroke ) . ' rtrs-affiliate-wrap rtrs-affiliate-sc-' . esc_attr( $sc_meta['id'] ) . '">';
		Functions::get_template_part(
			'affiliate/layout-' . $layout,
			[
				'p_meta' => $p_meta,
			]
		);
		echo '</div>';
	}
}
