<?php
/**
 * @wordpress-plugin
 * Plugin Name: SchemaEngine AI – AI Schema Markup, Reviews & Rich Snippets for SEO
 * Plugin URI: https://wordpress.org/plugins/review-schema/
 * Description: AI-Powered schema markup plugin for WordPress. Generate JSON-LD schema and FAQs, validate Rich Results, and audit your structured data.
 * Version: 4.0.1
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Author: RadiusTheme
 * Author URI: https://radiustheme.com
 * Text Domain: review-schema
 * Domain Path: /languages
 * License: GPLv3
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define PLUGIN_FILE.
if ( ! defined( 'RTRS_PLUGIN_FILE' ) ) {
	define( 'RTRS_PLUGIN_FILE', __FILE__ );
}

// Define VERSION.
if ( ! defined( 'RTRS_VERSION' ) ) {
	define( 'RTRS_VERSION', '4.0.1' );
}

if ( ! defined( 'RTRS_PATH' ) ) {
	define( 'RTRS_PATH', plugin_dir_path( __FILE__ ) );
}

// Define URL.
if ( ! defined( 'RTRS_URL' ) ) {
	define( 'RTRS_URL', plugins_url( '', __FILE__ ) );
}

// Define SLUG.
if ( ! defined( 'RTRS_SLUG' ) ) {
	define( 'RTRS_SLUG', basename( dirname( __FILE__ ) ) );
}

// Define TEMPLATE_DEBUG_MODE.
if ( ! defined( 'RTRS_TEMPLATE_DEBUG_MODE' ) ) {
	define( 'RTRS_TEMPLATE_DEBUG_MODE', false );
}

require_once RTRS_PATH . 'vendor/autoload.php';

// Let add-ons (Pro's AI batch) clean up their own state on deactivation.
register_deactivation_hook(
	__FILE__,
	function () {
		// SEO meta description sync batch and theme-H1 probes (any arguments).
		wp_unschedule_hook( 'rtrs_seo_meta_migration_batch' );
		wp_unschedule_hook( 'rtrs_seo_theme_h1_probe' );
		wp_unschedule_hook( 'rtrs_elementor_body_backfill_batch' );
		do_action( 'rtrs_deactivating' );
	}
);
use Rtrs\Rtrs;
/**
 * Rivew Schema
 *
 * @return bool|SingletonTrait|Rtrs
 */
function rtrs() {
	return Rtrs::getInstance();
}
rtrs(); // Run Rtrs Plugin.
