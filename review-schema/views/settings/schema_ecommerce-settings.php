<?php
/**
 * E-Commerce settings tab (Pro feature).
 *
 * The fields and everything that uses them ship with SchemaEngine AI Pro, which
 * adds them through `rtrs_woocommerce_settings_options`. Without Pro the tab
 * shows the "Pro Feature" notice; the `rtrs_schema_ecommerce_settings` option
 * keeps any saved values.
 *
 * @package Rtrs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$rtrs_options = [];

// An outdated Pro does not add the fields yet: say so instead of an empty page.
if ( function_exists( 'rtrsp' ) && \Rtrs\Controllers\Admin\ProCompatibilityNotice::is_pro_outdated() ) {
	$rtrs_options['pro_update_notice'] = [
		'type'         => 'html',
		'html_content' => '<div class="rtrs-field-notice" style="padding:12px 16px;border-left:4px solid #dba617;background:#fcf9e8;">' . esc_html__( 'Update SchemaEngine AI Pro to edit the E-Commerce settings. Your saved values are kept and still used.', 'review-schema' ) . '</div>',
	];
}

return apply_filters( 'rtrs_woocommerce_settings_options', $rtrs_options );
