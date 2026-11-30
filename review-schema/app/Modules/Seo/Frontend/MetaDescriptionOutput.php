<?php
/**
 * Frontend `<meta name="description">` for SchemaEngine AI's own description.
 *
 * Prints the `_rtrs_seo_desc` description only when SchemaEngine AI owns the
 * meta description AND prints it itself (SeoMeta::description_output_via() ===
 * 'self'): no supported SEO plugin (Yoast, Rank Math, AIOSEO, SEOPress, Genesis)
 * and no recognized other SEO plugin is running. With an integrated SEO plugin
 * the description goes into that plugin's own tag instead. Whenever another
 * plugin owns it, nothing is printed, so this never adds a competing tag. The value printed is the one
 * the SEO Report scores (SeoMeta::resolve_description()).
 *
 * @package Rtrs\Modules\Seo\Frontend
 */

namespace Rtrs\Modules\Seo\Frontend;

use Rtrs\AI\AIInit;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MetaDescriptionOutput
 */
class MetaDescriptionOutput {

	/**
	 * Print the tag for the current singular post. Runs on `wp_head`.
	 *
	 * @return void
	 */
	public static function render() {
		if ( is_admin() || is_feed() || ! is_singular() ) {
			return;
		}

		// Password-protected posts too: tag() prints only the description the
		// owner typed in the Meta Description field, never the excerpt or content.
		$post_id = (int) get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}

		echo self::tag( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in tag().
	}

	/**
	 * The tag for a post, or '' when SchemaEngine AI does not own a non-empty description.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function tag( $post_id ) {
		// Only when SchemaEngine AI prints the tag itself; with an integrated SEO
		// plugin its own tag carries the description (MetaDescriptionIntegrations).
		if ( 'self' !== SeoMeta::description_output_via( $post_id ) || ! self::supports_post( $post_id ) ) {
			return '';
		}

		$resolved = SeoMeta::resolve_description( $post_id );
		$value    = 'plugin' === $resolved['source'] ? trim( wp_strip_all_tags( (string) $resolved['value'], true ) ) : '';
		if ( '' === $value ) {
			return '';
		}

		return '<meta name="description" content="' . esc_attr( $value ) . '" />' . "\n";
	}

	/**
	 * Whether SchemaEngine AI outputs a description for this post's type: a
	 * supported (public) type not excluded under "Ignore Content Types".
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function supports_post( $post_id ) {
		return in_array( get_post_type( $post_id ), AIInit::getSupportedPostTypes(), true );
	}
}
