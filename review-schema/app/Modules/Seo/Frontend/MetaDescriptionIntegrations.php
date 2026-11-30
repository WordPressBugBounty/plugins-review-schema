<?php
/**
 * SchemaEngine AI's meta description inside an integrated SEO plugin's own tag.
 *
 * When SchemaEngine AI is authoritative for the meta description and an
 * integrated SEO plugin is running (SeoMeta::description_output_via() returns
 * its slug), the plugin keeps printing its `<meta name="description">` tag and
 * SchemaEngine AI replaces only the content, through each plugin's own
 * documented filter (verified in the plugin source):
 *
 * - Yoast SEO       `wpseo_metadesc` (Meta_Description_Presenter::get()), and
 *                   `wpseo_opengraph_desc` for its og:description
 *                   (Open_Graph\Description_Presenter::get()); the other
 *                   plugins already derive their social descriptions from
 *                   the filtered description
 * - Rank Math       `rank_math/frontend/description` (Paper::get_description())
 * - All in One SEO  `aioseo_description` (Meta\Helpers::prepare())
 * - SEOPress        `seopress_titles_desc` (DescriptionMeta / options-titles-metas)
 *
 * On password-protected posts every description, including the social ones
 * (SOCIAL_FILTERS), prints only the typed meta description, or nothing.
 *
 * SchemaEngine AI prints no tag of its own in that case
 * (MetaDescriptionOutput), so there is one tag. When SchemaEngine AI has no
 * description for the post, the plugin's own value is left untouched.
 *
 * @package Rtrs\Modules\Seo\Frontend
 */

namespace Rtrs\Modules\Seo\Frontend;

use Rtrs\Helpers\ProtectedPost;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MetaDescriptionIntegrations
 */
class MetaDescriptionIntegrations {

	/**
	 * Integration slug => description filter.
	 *
	 * @var array<string,string>
	 */
	const FILTERS = [
		'yoast'     => 'wpseo_metadesc',
		'rank_math' => 'rank_math/frontend/description',
		'aioseo'    => 'aioseo_description',
		'seopress'  => 'seopress_titles_desc',
	];

	/**
	 * Extra description filters per integration: filter => callback suffix.
	 *
	 * @var array<string,array<string,string>>
	 */
	const EXTRA_FILTERS = [
		'yoast' => [
			'wpseo_opengraph_desc'      => 'yoast_opengraph',
			'wpseo_twitter_description' => 'yoast_twitter',
		],
	];

	/**
	 * Social description filters per integration (filter => callback suffix),
	 * acting on password-protected posts only: og:description and
	 * twitter:description print only the typed meta description, or nothing
	 * (the plugins otherwise fall back to the excerpt or content). Yoast's are
	 * in EXTRA_FILTERS.
	 *
	 * - Rank Math: OpenGraph::tag() `rank_math/opengraph/{network}/{property}` (value)
	 * - AIOSEO: Social\Output `aioseo_facebook_tags` / `aioseo_twitter_tags` (tag arrays)
	 * - SEOPress: `seopress_social_og_desc` / `seopress_social_twitter_card_desc`
	 *   (the whole meta tag in its legacy output, the value in its newer one)
	 *
	 * @var array<string,array<string,string>>
	 */
	const SOCIAL_FILTERS = [
		'rank_math' => [
			'rank_math/opengraph/facebook/og_description'      => 'social_value',
			'rank_math/opengraph/twitter/twitter_description' => 'social_value',
		],
		'aioseo'    => [
			'aioseo_facebook_tags' => 'social_tags',
			'aioseo_twitter_tags'  => 'social_tags',
		],
		'seopress'  => [
			'seopress_social_og_desc'           => 'social_value',
			'seopress_social_twitter_card_desc' => 'social_value',
		],
	];

	/**
	 * Hook the filter of the running integrated SEO plugin. Runs on `wp`, and
	 * on `rest_api_init` for REST output that points the main query at a post:
	 * AIOSEO's aioseo_head_json field and Rank Math's headless getHead.
	 *
	 * @return void
	 */
	public static function register() {
		if ( is_admin() ) {
			return;
		}

		$plugin = SeoMeta::active_seo_plugin();
		if ( ! isset( self::FILTERS[ $plugin ] ) ) {
			return;
		}

		add_filter( self::FILTERS[ $plugin ], [ __CLASS__, 'filter_' . $plugin ], 20 );
		foreach ( self::EXTRA_FILTERS[ $plugin ] ?? [] as $filter => $suffix ) {
			add_filter( $filter, [ __CLASS__, 'filter_' . $suffix ], 20 );
		}
		foreach ( self::SOCIAL_FILTERS[ $plugin ] ?? [] as $filter => $method ) {
			add_filter( $filter, [ __CLASS__, $method ], 20 );
		}
	}

	/**
	 * Rank Math / SEOPress social description (a value, or SEOPress's whole
	 * meta tag) on a password-protected post: the typed description or ''.
	 *
	 * @param mixed $value Plugin's value.
	 * @return mixed
	 */
	public static function social_value( $value ) {
		$plugin  = SeoMeta::active_seo_plugin();
		$post_id = self::queried_post_id();
		if ( ! $post_id || ! is_string( $value ) || ! ProtectedPost::is_protected( $post_id ) ) {
			return $value;
		}

		$typed = self::protected_value( $plugin, $post_id, $value );
		if ( '' === $typed || false === stripos( $value, '<meta' ) ) {
			return $typed;
		}

		// SEOPress legacy output: the whole tag; replace only its content (a
		// callback, so "$1" or "\1" in the typed text is never a backreference).
		$content = ' content="' . esc_attr( $typed ) . '"';

		$tag = (string) preg_replace_callback(
			'/\scontent=("[^"]*"|\'[^\']*\')/i',
			static function () use ( $content ) {
				return $content;
			},
			$value,
			1,
			$count
		);

		return $count ? $tag : ''; // Unknown markup: print nothing rather than the plugin's value.
	}

	/**
	 * AIOSEO social tags on a password-protected post: og:description /
	 * twitter:description set to the typed description, or removed.
	 *
	 * @param mixed $tags Meta tags (property => content).
	 * @return mixed
	 */
	public static function social_tags( $tags ) {
		$post_id = self::queried_post_id();
		if ( ! $post_id || ! is_array( $tags ) || ! ProtectedPost::is_protected( $post_id ) ) {
			return $tags;
		}

		$typed = self::protected_value( 'aioseo', $post_id, '' );
		foreach ( [ 'og:description', 'twitter:description' ] as $key ) {
			if ( ! array_key_exists( $key, $tags ) ) {
				continue;
			}
			if ( '' === $typed ) {
				unset( $tags[ $key ] );
			} else {
				$tags[ $key ] = $typed;
			}
		}

		return $tags;
	}

	/**
	 * Yoast SEO `wpseo_opengraph_desc` (og:description).
	 *
	 * @param string $description Yoast's Open Graph description.
	 * @return string
	 */
	public static function filter_yoast_opengraph( $description ) {
		return self::replace( 'yoast', $description );
	}

	/**
	 * Yoast SEO `wpseo_twitter_description`: changed for password-protected
	 * posts only (see protected_value()).
	 *
	 * @param string $description Yoast's Twitter description.
	 * @return string
	 */
	public static function filter_yoast_twitter( $description ) {
		$post_id = self::queried_post_id();

		return $post_id && ProtectedPost::is_protected( $post_id ) ? self::protected_value( 'yoast', $post_id, $description ) : $description;
	}

	/**
	 * Yoast SEO `wpseo_metadesc`.
	 *
	 * @param string $description Yoast's description.
	 * @return string
	 */
	public static function filter_yoast( $description ) {
		return self::replace( 'yoast', $description );
	}

	/**
	 * Rank Math `rank_math/frontend/description`.
	 *
	 * @param string $description Rank Math's description.
	 * @return string
	 */
	public static function filter_rank_math( $description ) {
		return self::replace( 'rank_math', $description );
	}

	/**
	 * All in One SEO `aioseo_description`.
	 *
	 * @param string $description AIOSEO's description.
	 * @return string
	 */
	public static function filter_aioseo( $description ) {
		return self::replace( 'aioseo', $description );
	}

	/**
	 * SEOPress `seopress_titles_desc`.
	 *
	 * @param string $description SEOPress's description.
	 * @return string
	 */
	public static function filter_seopress( $description ) {
		return self::replace( 'seopress', $description );
	}

	/**
	 * SchemaEngine AI's description for the queried post, or the plugin's value.
	 *
	 * @param string $plugin      Integration slug.
	 * @param mixed  $description Plugin's description.
	 * @return mixed
	 */
	public static function replace( $plugin, $description ) {
		$post_id = self::queried_post_id();
		if ( ! $post_id ) {
			return $description;
		}
		if ( ProtectedPost::is_protected( $post_id ) ) {
			return self::protected_value( $plugin, $post_id, $description );
		}
		if ( SeoMeta::description_output_via( $post_id ) !== $plugin || ! MetaDescriptionOutput::supports_post( $post_id ) ) {
			return $description;
		}

		$resolved = SeoMeta::resolve_description( $post_id );
		if ( 'plugin' !== $resolved['source'] ) {
			return $description; // No SchemaEngine AI description: keep the plugin's own.
		}

		// No shortcodes: some plugins (AIOSEO) run shortcodes on the filtered value.
		$value = trim( wp_strip_all_tags( strip_shortcodes( (string) $resolved['value'] ), true ) );

		return '' !== $value ? $value : $description;
	}

	/**
	 * The queried post on a singular request (the front end, or a REST field
	 * that points the main query at its post), else 0 — never a term or user
	 * ID queried with the same number.
	 *
	 * @return int
	 */
	private static function queried_post_id() {
		$post = is_singular() ? get_queried_object() : null;

		return $post instanceof \WP_Post ? (int) $post->ID : 0;
	}

	/**
	 * Description for a password-protected post: only one the owner typed —
	 * SchemaEngine AI's field (when it is authoritative) or the SEO plugin's
	 * own field — rendered by SchemaEngine AI, whose template expansion never
	 * fills in the excerpt or content of a protected post. Otherwise '' so
	 * the plugin cannot fall back to the excerpt or content (or render its
	 * own excerpt variables).
	 *
	 * @param string $plugin      Integration slug.
	 * @param int    $post_id     Post ID.
	 * @param mixed  $description Plugin's description (unused: never passed through).
	 * @return string
	 */
	private static function protected_value( $plugin, $post_id, $description ) {
		unset( $description );
		$resolved = SeoMeta::resolve_description( $post_id );
		$typed    = 'plugin' === $resolved['source']
			? SeoMeta::description_output_via( $post_id ) === $plugin && MetaDescriptionOutput::supports_post( $post_id )
			: $plugin === $resolved['source'];

		return $typed ? trim( wp_strip_all_tags( strip_shortcodes( (string) $resolved['value'] ), true ) ) : '';
	}
}
