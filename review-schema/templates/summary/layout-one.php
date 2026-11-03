<?php
/**
 * Review summary summary layout one template
 *
 * @author      RadiusTheme
 * @package     review-schema/templates/review
 * @version     1.0.0
 *
 * @var use Rtrs\Helpers\Functions
 */

use Rtrs\Modules\Review\Helpers\ReviewFns;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Cross-page display: ShortcodesInit::review_summary() passes the post whose
// reviews are being summarised. A theme override predating this key simply does
// not receive it and falls back to the current post — the original behaviour.
$rtrs_summary_post_id = ! empty( $post_id ) ? absint( $post_id ) : get_the_ID();

?>
<div class="rtrs-summary"> 
	<?php if ( $rtrs_avg_rating = ReviewFns::getAvgRatings( $rtrs_summary_post_id, true ) ) { ?>
	<div class="rtrs-summary-box">
		<div class="rtrs-rating-box">
			<div class="rtrs-rating-number">
				<span class="rtrs-rating"><?php echo esc_html( $rtrs_avg_rating ); ?></span>
				<span class="rtrs-rating-out">/5</span>
			</div>
			<div class="rtrs-rating-icon">
				<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ReviewFns::review_stars() returns plugin-controlled <i> star icon HTML. ?>
				<?php echo ReviewFns::review_stars( $rtrs_avg_rating ); ?>
				<div class="rtrs-rating-text"> 
					<?php
						printf(
							/* translators: %d: total number of ratings */
							esc_html( _n( 'Based on %d rating', 'Based on %d ratings', $total_rating, 'review-schema' ) ),
							esc_html( $total_rating )
						);
					?>
									</div>
			</div>
		</div>
	</div>
		<?php
	}

	/**
	 * Recommendation summary box (Pro).
	 *
	 * @param array $p_meta  Review config of the post type.
	 * @param int   $post_id Post whose reviews are summarised.
	 */
	do_action( 'rtrs_review_summary_recommendation', $p_meta, (int) $rtrs_summary_post_id );

	if ( isset( $p_meta['criteria'] ) && $p_meta['criteria'][0] == 'multi' ) {
		?>
		<div class="rtrs-summary-box">
		<div class="rtrs-progress-wrap">
			<?php
			foreach ( ReviewFns::getCriteriaAvgRatings( $rtrs_summary_post_id ) as $rtrs_value ) {
				if ( ! $rtrs_value['avg'] ) {
					continue;
				}
				?>
								<div class="rtrs-progress">
					<label><?php echo esc_html( $rtrs_value['title'] ); ?></label>
					<progress class="rtrs-progress-bar service-preogress" value="<?php echo esc_html( $rtrs_value['avg'] * 20 ); ?>" max="100"></progress>
					<span class="progress-percent"><?php echo esc_html( $rtrs_value['avg'] * 20 ); ?>%</span>
				</div> 
			<?php } ?>  
		</div>
	</div> 
	<?php } ?>
</div>