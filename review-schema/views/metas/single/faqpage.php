<?php

use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$rtrs_helper       = new Rtrs\Helpers\Functions();
$rtrs_meta_options = FaqPageMeta::getInstance();
?>
<div class="rtrs-faqpage-shortcode-hint" style="font-size:13px;">
	<div class="rtrs-field-wrapper  " id="_rtrs_faqpage_data_holder">
		<div class="rtrs-label">
			<label for=""> ShortCode </label>
		</div>
		<div class="rtrs-field ">
			<?php
			printf(
			/* translators: %s: shortcode */
				esc_html__( 'Use the shortcode %s to display FAQ data on the frontend.', 'review-schema' ),
				'<code style="background:#e7e7e7;padding:2px 6px;border-radius:3px;">[rtrs_faqpage]</code>'
			);
			?>
		 </div>
	</div>
</div>
<?php
// F1 D4: the saved FAQ is a copy of the FAQ block or accordion (never shown on its own).
$rtrs_faq_mirror = isset( $post ) && $post instanceof \WP_Post ? \Rtrs\Modules\Schema\Helpers\FaqSources::mirror_label( $post->ID, 'classic' ) : null;
if ( $rtrs_faq_mirror ) :
	?>
<div class="rtrs-field-notice rtrs-faq-mirror-notice" role="note" style="margin:10px 0;padding:8px 12px;border-left:4px solid #4285f4;background:#e8f0fe;font-size:13px;">
	<strong><?php echo esc_html( $rtrs_faq_mirror['label'] ); ?></strong>
	<?php echo esc_html( $rtrs_faq_mirror['text'] ); ?>
</div>
	<?php
endif;
// F1c: sent only with this tab, so a save without it (block editor) leaves the saved FAQ as it is.
?>
<input type="hidden" name="<?php echo esc_attr( \Rtrs\Controllers\Admin\Meta\AddMetaBox::FAQ_PRESENT_FIELD ); ?>" value="1" />
<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fieldGenerator() returns plugin-built HTML form fields with internal esc_attr/esc_html on dynamic values.
echo $rtrs_helper->fieldGenerator( $rtrs_meta_options->faqPageFields(), true );
