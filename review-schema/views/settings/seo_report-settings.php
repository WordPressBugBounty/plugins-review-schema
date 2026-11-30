<?php
/**
 * SEO Report Settings
 *
 * Configuration for the SEO Report tools. The XML Sitemap URL is used as the
 * source of internal-link targets: when set, the internal-link generator pulls
 * candidate URLs from the sitemap instead of scanning the database. Leave empty
 * to use the built-in content scan.
 *
 * @package ReviewSchema
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Rtrs\Helpers\ContentIgnore;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

/**
 * Ownership notice for one "Meta Description Source" value.
 *
 * @param string $source Setting value.
 * @return string Safe HTML.
 */
$rtrs_meta_notice = static function ( $source ) {
	return '<div class="rtrs-field-notice" style="background:#f0f6fc;border-left:3px solid #2271b1;padding:8px 12px;border-radius:4px;font-size:13px;color:#1d2327;">'
		. esc_html( SeoMeta::description_owner_notice( $source ) )
		. '</div>';
};

/**
 * `depends` rule: shown only while a module switch is ON / OFF.
 *
 * @param string $key   Switch key in rtrs_general_settings.
 * @param string $value 'yes' (ON) or 'no' (OFF: any value but 'yes').
 * @return array
 */
$rtrs_switch_rule = static function ( $key, $value = 'yes' ) {
	return [
		'on' => [
			[
				'field'     => 'rtrs_general_settings.' . $key,
				'value'     => 'yes',
				'condition' => 'yes' === $value ? '=' : '!=',
			],
		],
	];
};

/**
 * Inactive-module note shown in place of that module's settings (stored values are kept).
 *
 * @param string $text Note.
 * @return string Safe HTML.
 */
$rtrs_module_off_notice = static function ( $text ) {
	return '<div class="rtrs-field-notice" style="background:#fcf9e8;border-left:3px solid #dba617;padding:8px 12px;border-radius:4px;font-size:13px;color:#1d2327;">'
		. esc_html( $text )
		. ' <a href="' . esc_url( admin_url( 'admin.php?page=review-schema#/general' ) ) . '">' . esc_html__( 'General settings', 'review-schema' ) . '</a></div>';
};

$rtrs_options = [
	'text_section'      => [
		// Plain __(): section titles are rendered as React text (escaped there).
		'title' => __( 'SEO & Reports', 'review-schema' ),
		'type'  => 'title',
	],
	'xml_sitemap_url'   => [
		'title'       => esc_html__( 'XML Sitemap URL', 'review-schema' ),
		'type'        => 'text',
		'default'     => '',
		'description' => sprintf(
			/* translators: %s: example sitemap URL. */
			esc_html__( 'Enter your site\'s XML sitemap URL (e.g. %s). Internal-link suggestions will use the URLs from this sitemap as link targets. Sitemap indexes are supported. Leave empty to use the built-in content scan.', 'review-schema' ),
			'<code>' . esc_html( home_url( '/sitemap.xml' ) ) . '</code>'
		),
	],

	'meta_section'            => [
		'title' => esc_html__( 'Meta Description', 'review-schema' ),
		'type'  => 'title',
	],
	'meta_description_off'    => [
		'title'        => esc_html__( 'Meta Description Source', 'review-schema' ),
		'type'         => 'html',
		'html_content' => $rtrs_module_off_notice( __( 'Inactive: SEO Metadata Management is off, so an active SEO plugin or your theme controls the meta description. Your saved choice is kept. Turn it on in', 'review-schema' ) ),
		'depends'      => $rtrs_switch_rule( 'seo_features_enabled', 'no' ),
	],
	'meta_description_source' => [
		'title'       => esc_html__( 'Meta Description Source', 'review-schema' ),
		'type'        => 'select',
		'default'     => 'auto',
		'options'     => [
			'auto'         => esc_html__( 'Automatic (recommended)', 'review-schema' ),
			'schemaengine' => esc_html__( 'SchemaEngine AI', 'review-schema' ),
			'external'     => esc_html__( 'Another plugin or my theme', 'review-schema' ),
		],
		'depends'     => $rtrs_switch_rule( 'seo_features_enabled' ),
		'description' => esc_html__( 'Which meta description is used in the <meta name="description"> tag. Automatic and SchemaEngine AI (currently the same): SchemaEngine AI\'s description is used. With Yoast SEO, Rank Math, All in One SEO or SEOPress active, it replaces that plugin\'s description inside the plugin\'s own tag, and the plugin\'s descriptions are copied into SchemaEngine AI where it has none and kept in sync until edited in SchemaEngine AI (the plugin\'s data is not changed). With no SEO plugin, SchemaEngine AI prints the tag, unless another recognized SEO plugin is active. Genesis keeps its own description. Another plugin or my theme: SchemaEngine AI never outputs or replaces the description.', 'review-schema' ),
	],
	'meta_description_notice_auto' => [
		'title'        => esc_html__( 'Meta Description Owner', 'review-schema' ),
		'type'         => 'html',
		'html_content' => $rtrs_meta_notice( 'auto' ),
		'depends'      => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.seo_features_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_seo_report_settings.meta_description_source',
					// Never saved yet (existing installs) reads as '' and means auto.
					'value'     => [ 'auto', '' ],
					'condition' => 'includes',
				],
			],
		],
	],
	'meta_description_notice_schemaengine' => [
		'title'        => esc_html__( 'Meta Description Owner', 'review-schema' ),
		'type'         => 'html',
		'html_content' => $rtrs_meta_notice( 'schemaengine' ),
		'depends'      => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.seo_features_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_seo_report_settings.meta_description_source',
					'value'     => 'schemaengine',
					'condition' => '=',
				],
			],
		],
	],
	'meta_description_notice_external' => [
		'title'        => esc_html__( 'Meta Description Owner', 'review-schema' ),
		'type'         => 'html',
		'html_content' => $rtrs_meta_notice( 'external' ),
		'depends'      => [
			'relation' => 'and',
			'on'       => [
				[
					'field'     => 'rtrs_general_settings.seo_features_enabled',
					'value'     => 'yes',
					'condition' => '=',
				],
				[
					'field'     => 'rtrs_seo_report_settings.meta_description_source',
					'value'     => 'external',
					'condition' => '=',
				],
			],
		],
	],
	'ignore_section'    => [
		'title' => esc_html__( 'Ignore Content', 'review-schema' ),
		'type'  => 'title',
	],
	'ignore_post_types' => [
		'title'       => esc_html__( 'Ignore Content Types', 'review-schema' ),
		'type'        => 'multi_checkbox',
		'default'     => [],
		'options'     => ContentIgnore::selectable_post_types(),
		// Used by the analysis (editor scores and MCP) and by meta description output.

		'description' => esc_html__( 'Select the content types that should be excluded from SEO analysis and internal-link recommendations. Ignored content will not appear in SEO reports and will not be considered as a target when generating internal-link suggestions. This is useful for excluding internal, utility, system, or other content that is not intended to be optimized for search engines or used as an internal-link destination. Note: content types that are not public are already excluded automatically.', 'review-schema' ),
	],

];

return apply_filters( 'rtrs_seo_report_settings_options', $rtrs_options );
