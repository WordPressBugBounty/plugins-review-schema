<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


$rtrs_options = [
	'text_section'              => [
		'title' => esc_html__( 'Misc Settings', 'review-schema' ),
		'type'  => 'title',
	],
	'title_reply'               => [
		'title'       => esc_html__( 'Review Form Heading', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'cancel_reply_link'         => [
		'title'       => esc_html__( 'Cancel Reply Link Text', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'label_submit'              => [
		'title'       => esc_html__( 'Submit Button Label', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'name_field_placeholder'    => [
		'title'       => esc_html__( 'Name field placeholder', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'title_field_placeholder'   => [
		'title'       => esc_html__( 'Title field placeholder', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'email_field_placeholder'   => [
		'title'       => esc_html__( 'Email field placeholder', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'website_field_placeholder' => [
		'title'       => esc_html__( 'Website field placeholder', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'comment_field_placeholder' => [
		'title'       => esc_html__( 'Comment field placeholder', 'review-schema' ),
		'type'        => 'text',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Leave Empty For default Text.', 'review-schema' ),
	],
	'notice_section'            => [
		'title' => esc_html__( 'Review Notices', 'review-schema' ),
		'type'  => 'title',
	],
	'review_submitted_notice'   => [
		'title'       => esc_html__( 'Review Published Message', 'review-schema' ),
		'type'        => 'textarea',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Shown after a review is submitted and published immediately. Leave Empty For default Text.', 'review-schema' ),
	],
	'review_pending_notice'     => [
		'title'       => esc_html__( 'Review Awaiting Approval Message', 'review-schema' ),
		'type'        => 'textarea',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Shown after a review is submitted and held for moderation. Leave Empty For default Text.', 'review-schema' ),
	],
	'already_reviewed_notice'   => [
		'title'       => esc_html__( 'Already Reviewed Message', 'review-schema' ),
		'type'        => 'textarea',
		'class'       => 'regular-text',
		'description' => esc_html__( 'Shown in place of the review form when multiple reviews are disabled and the user has already reviewed this item. Leave Empty For default Text.', 'review-schema' ),
	],

];

return apply_filters( 'rtrs_misc_settings_options', $rtrs_options );
