<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * General Settings
 *
 * Defines the general settings options for the Review Schema plugin.
 *
 * @package ReviewSchema
 * @since 1.0.0
 */

use Rtrs\Helpers\Functions;

$rtrs_post_types = Functions::getPostTypes();
array_shift( $rtrs_post_types );

$rtrs_options = [
	'text_section'         => [
		// Plain __(): React renders the title as text (it escapes it); esc_html__ would show "&amp;".
		'title' => __( 'Schema & SEO', 'review-schema' ),
		'type'  => 'title',
	],
	'schema_enabled'       => [
		'title'       => esc_html__( 'Enable Schema', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => 'yes',
		'description' => esc_html__( 'Enable structured data (JSON-LD) markup to help search engines understand your content better and display rich snippets in search results.', 'review-schema' ),
	],
	// FaqSources::AUTO_DISPLAY_KEY: only 'no' turns it off (task 4b.2).
	'faq_auto_display'     => [
		'title'       => esc_html__( 'Show saved FAQ on the page', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => 'yes',
		'description' => esc_html__( 'Shows a post\'s saved FAQ (from the FAQ metabox, Generate FAQ or an MCP app) after the post content (on WooCommerce products in their own FAQ tab), unless the page already shows a FAQ (the [rtrs_faqpage] shortcode, the FAQ block, the WooCommerce FAQ tab, an Elementor or Divi accordion with FAQ schema, a Yoast or Rank Math FAQ block, or a FAQ section written as headings): one FAQ per page. Google requires FAQ content to be visible on the page, so the FAQPage schema of a saved FAQ prints only while the FAQ is shown.', 'review-schema' ),
	],
	// Defaults come from the switch resolver (shown while the key is not stored).
	'seo_features_enabled' => [
		'title'       => esc_html__( 'Enable SEO Metadata Management', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => \Rtrs\Helpers\ModuleSwitch::default_value( \Rtrs\Helpers\ModuleSwitch::FEATURES ),
		'description' => esc_html__( 'Controls the meta description only. On: SchemaEngine AI adds the meta description to your pages, keeps a copy of your SEO plugin\'s description in sync, and saves SEO suggestions you apply. Off: your SEO plugin keeps full control, SchemaEngine AI adds no meta description, and applying AI suggestions needs an active SEO plugin. Schema and SEO/AEO/GEO analysis are separate switches. Off by default when an SEO plugin is detected.', 'review-schema' ),
	],
	'seo_analysis_enabled' => [
		'title'       => esc_html__( 'Show SEO/AEO/GEO scores in the editor', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => \Rtrs\Helpers\ModuleSwitch::default_value( \Rtrs\Helpers\ModuleSwitch::ANALYSIS ),
		'description' => esc_html__( 'Turning this off only hides the scores. Schema and SEO settings keep working.', 'review-schema' ),
	],
	'review_section'       => [
		'title' => esc_html__( 'Reviews', 'review-schema' ),
		'type'  => 'title',
	],
	'review_enabled'       => [
		'title'       => esc_html__( 'Enable Review', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => '',
		'description' => esc_html__( 'Enable the review system to allow visitors to submit reviews and ratings on your site. This also enables WooCommerce reviews, media settings, and other review-related features.', 'review-schema' ),
	],
	'affiliate_enabled'    => [
		'title'       => esc_html__( 'Enable Affiliates', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => '',
		'description' => esc_html__( 'Enable reviews for the affiliate.', 'review-schema' ),
		'depends'     => [
			'on' => [
				[
					'field'     => 'rtrs_general_settings.review_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
			],
		],
	],
	'editor_section'       => [
		'title' => esc_html__( 'Editor', 'review-schema' ),
		'type'  => 'title',
	],
	'ai_sidebar_auto_open' => [
		'title'       => esc_html__( 'Open SchemaEngine AI sidebar by default', 'review-schema' ),
		'label'       => esc_html__( 'Allow', 'review-schema' ),
		'type'        => 'checkbox',
		'default'     => 'yes',
		'description' => esc_html__( 'Open the SchemaEngine AI sidebar when a post or page is opened in the block editor (desktop only). A user who closes it is not shown it automatically again until they reopen it.', 'review-schema' ),
	],
];

return apply_filters( 'rtrs_general_settings_options', $rtrs_options );
