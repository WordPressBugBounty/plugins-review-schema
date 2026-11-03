<?php
/**
 * Review attachment (media) template
 *
 * @author      RadiusTheme
 * @package     review-schema/templates
 * @version     3.1.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<?php
if ( $rtrs_get_attachment = get_comment_meta( get_comment_ID(), 'rt_attachment', true ) ) {
	?>
<div class="rtrs-review-item-media">
	<?php
	if ( isset( $p_meta['image_review'] ) && $p_meta['image_review'][0] == '1' ) {
		if ( isset( $rtrs_get_attachment['imgs'] ) ) {
			$rtrs_is_external_image = ( isset( $rtrs_get_attachment['image_source'] ) && $rtrs_get_attachment['image_source'] == 'external' );
			foreach ( $rtrs_get_attachment['imgs'] as $rtrs_img ) {
				?>
				<div class="rtrs-media-item rtrs-media-image">
					<?php if ( $rtrs_is_external_image ) { ?>
						<a class="rtrs-attachment-img" data-featherlight="image" data-featherlight-variant="rtrs-lightbox" href="<?php echo esc_url( $rtrs_img ); ?>"><img src="<?php echo esc_url( $rtrs_img ); ?>" style="width:70px;height:70px;object-fit:cover;" alt="<?php esc_attr_e( 'Review Image', 'review-schema' ); ?>"></a>
					<?php } else { ?>
						<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() returns WP-core-built <img> HTML; href is wrapped in esc_url(). ?>
						<a class="rtrs-attachment-img" data-featherlight="image" data-featherlight-variant="rtrs-lightbox" href="<?php echo esc_url( wp_get_attachment_image_url( $rtrs_img, '' ) ); ?>"><?php echo wp_get_attachment_image( $rtrs_img, [ '70', '70' ], 'thumbnail' ); ?></a>
					<?php } ?>
				</div>
				<?php
			}
		}
	}
	?>

	<?php
	/**
	 * Render extra review media (Pro adds video reviews here).
	 *
	 * @param array $rtrs_get_attachment Stored `rt_attachment` meta.
	 * @param array $p_meta              Review config of the post type.
	 * @param int   $comment_id          Review ID.
	 */
	do_action( 'rtrs_review_attachment_media', $rtrs_get_attachment, isset( $p_meta ) ? $p_meta : [], (int) get_comment_ID() );
	?>
	</div>
<?php } ?>