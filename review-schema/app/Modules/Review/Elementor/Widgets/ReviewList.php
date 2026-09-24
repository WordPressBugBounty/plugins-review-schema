<?php

namespace Rtrs\Modules\Review\Elementor\Widgets;

use Rtrs\Modules\Review\Elementor\WidgetBase;
use Rtrs\Modules\Review\Elementor\Controls\ReviewListControls;
use Rtrs\Modules\Review\Shortcodes\ShortcodesInit;
use Elementor\Controls_Manager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Review List Elementor widget.
 *
 * Displays the review list for the current post, or for another post set via
 * the Review Source Post ID control.
 */
class ReviewList extends WidgetBase {

	use ReviewListControls;

	/**
	 * Get widget name.
	 *
	 * @return string Widget name.
	 */
	public function get_name() {
		return 'rtrs-review-list';
	}

	/**
	 * Get widget title.
	 *
	 * @return string Widget title.
	 */
	public function get_title() {
		return esc_html__( 'Review List', 'review-schema' );
	}

	/**
	 * Get widget icon.
	 *
	 * @return string Widget icon CSS class.
	 */
	public function get_icon() {
		return 'eicon-post-list';
	}

	/**
	 * Register widget controls.
	 *
	 * @return void
	 */
	protected function register_controls() {
		$this->register_content_controls( true );
		$this->register_style_controls();
	}

	/**
	 * Register style controls for the widget.
	 *
	 * @return void
	 */
	private function register_style_controls() {
		$wrapper = '{{WRAPPER}}';

		$this->register_heading_style_section( $wrapper );
		$this->register_review_item_style_section( $wrapper );

		$this->register_wrapper_style_section(
			'wrapper',
			esc_html__( 'Wrapper Style', 'review-schema' ),
			'{{WRAPPER}} .rtrs-review-box'
		);

		do_action( 'rtrs_elementor_review_list_style_controls', $this, $wrapper );
	}

	/**
	 * Render the widget output on the frontend.
	 *
	 * @return void
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		$atts     = [];

		// Empty → current post. Set → that post's reviews. Validation of the
		// target (must be publicly viewable) happens inside the shortcode via
		// ReviewFns::resolveSourcePostId().
		if ( ! empty( $settings['post_id'] ) ) {
			$atts['post_id'] = absint( $settings['post_id'] );
		}

		// Review support is checked against the SOURCE post, so a widget on a
		// page that does not itself have reviews enabled can still show them.
		if ( ! $this->check_review_support( $atts['post_id'] ?? 0 ) ) {
			return;
		}

		$this->enqueue_review_assets();

		$output = ShortcodesInit::review_list( $atts );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- self::kses_shortcode_output() runs wp_kses() with an allow-list before returning the markup.
		echo self::kses_shortcode_output( $output );
	}
}