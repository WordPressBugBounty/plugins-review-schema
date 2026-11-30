<?php
/**
 * Multi-plugin readers for SEO meta title, description and focus keyword.
 *
 * The plugin already reads meta descriptions in
 * Rtrs\Modules\Schema\Models\Schema::get_page_description(), but that method
 * truncates and falls back to content. For length-based analysis we need the
 * raw SEO-plugin values, plus a meta-title and focus-keyword reader which do
 * not exist elsewhere.
 *
 * @package Rtrs\Modules\Seo\Helpers
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Helpers;

use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Helpers\ProtectedPost;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SeoMeta
 */
class SeoMeta {

	/**
	 * Supported SEO integrations, in precedence order: slug => [ title meta key,
	 * description meta key ]. The active one owns the title and description.
	 *
	 * @var array<string,string[]>
	 */
	const SUPPORTED = [
		'yoast'     => [ '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ],
		'rank_math' => [ 'rank_math_title', 'rank_math_description' ],
		'aioseo'    => [ '_aioseo_title', '_aioseo_description' ],
		'seopress'  => [ '_seopress_titles_title', '_seopress_titles_desc' ],
		'genesis'   => [ '_genesis_title', '_genesis_description' ],
	];

	/**
	 * Other SEO plugins that print their own meta description but whose fields
	 * SchemaEngine AI does not read: version constant => plugin name.
	 *
	 * @var array<string,string>
	 */
	const EXTERNAL = [
		'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
		'SLIM_SEO_VER'              => 'Slim SEO',
		'SQ_VERSION'                => 'Squirrly SEO',
		'SMARTCRAWL_VERSION'        => 'SmartCrawl',
		'AIOSEOP_VERSION'           => 'All in One SEO (legacy)',
	];

	/**
	 * Display names of the supported integrations.
	 *
	 * @var array<string,string>
	 */
	const SUPPORTED_NAMES = [
		'yoast'     => 'Yoast SEO',
		'rank_math' => 'Rank Math',
		'aioseo'    => 'All in One SEO',
		'seopress'  => 'SEOPress',
		'genesis'   => 'Genesis',
	];

	/**
	 * Supported integrations whose own meta description output SchemaEngine AI
	 * replaces through the plugin's description filter (see
	 * Rtrs\Modules\Seo\Frontend\MetaDescriptionIntegrations). Genesis is read
	 * but not replaced: its output filter could not be verified.
	 *
	 * @var string[]
	 */
	const INTEGRATED = [ 'yoast', 'rank_math', 'aioseo', 'seopress' ];

	/**
	 * Option and key of the "Meta Description Source" setting (SEO Report tab).
	 */
	const SETTINGS_OPTION = 'rtrs_seo_report_settings';
	const SOURCE_KEY      = 'meta_description_source';

	/**
	 * Accepted "Meta Description Source" values; the first is the default.
	 *
	 * @var string[]
	 */
	const SOURCES = [ 'auto', 'schemaengine', 'external' ];

	/**
	 * Meta description owner when no SEO plugin owns it: SchemaEngine AI
	 * outputs its own `_rtrs_seo_desc`.
	 */
	const OWNER_SELF = 'schemaengine';

	/**
	 * Meta description owner when an SEO plugin SchemaEngine AI cannot read
	 * (or a theme) manages it.
	 */
	const OWNER_EXTERNAL = 'external';

	/**
	 * Get the SEO meta title for a post.
	 *
	 * Reads known SEO-plugin meta keys (Yoast, Rank Math, AIOSEO, SEOPress,
	 * Genesis) and falls back to the post title. Template variables such as
	 * %%title%% are reduced to the post title for accurate length checks.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function get_meta_title( $post_id ) {
		$keys = array_keys( self::active_title_keys() );

		foreach ( $keys as $key ) {
			$val = get_post_meta( $post_id, $key, true );
			if ( ! empty( $val ) && is_string( $val ) ) {
				return self::expand_template_vars( trim( $val ), $post_id );
			}
		}

		$aioseo = self::get_aioseo_field( $post_id, 'title' );
		if ( '' !== $aioseo ) {
			return self::expand_template_vars( $aioseo, $post_id );
		}

		$sc_title = self::get_surecart_field( $post_id, 'page_title' );
		if ( '' !== $sc_title ) {
			return self::expand_template_vars( $sc_title, $post_id );
		}

		$template = self::plugin_template_title( $post_id );
		if ( '' !== $template ) {
			return $template;
		}

		return self::post_title( $post_id );
	}

	/**
	 * Get the effective SEO meta description for a post.
	 *
	 * Same value as resolve_description() — the description that actually
	 * renders for the current configuration — so every analyzer, the SEO Report
	 * and the frontend output agree. Empty when none is set.
	 *
	 * @param int $post_id Post ID.
	 * @return string Empty string when none is set.
	 */
	public static function get_meta_description( $post_id ) {
		return self::resolve_description( $post_id )['value'];
	}

	/**
	 * Read a SureCart product's "Search Engine Listing" SEO field.
	 *
	 * SureCart persists a product as the serialized `product` post meta (its API
	 * model's toArray()). The SEO title and meta description the merchant enters
	 * in the product's "Search Engine Listing" section live in that model's
	 * `metadata` object under `page_title` / `meta_description`, not as standalone
	 * post meta — so a post-meta-only read cannot see them. Returns '' for
	 * non-SureCart posts or when the requested field is empty.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key SureCart metadata key ('page_title'|'meta_description').
	 * @return string
	 */
	private static function get_surecart_field( $post_id, $meta_key ) {
		if ( 'sc_product' !== get_post_type( $post_id ) ) {
			return '';
		}

		$product = get_post_meta( $post_id, 'product', true );
		if ( ! is_array( $product ) || empty( $product['metadata'] ) ) {
			return '';
		}

		// `metadata` is stored as a stdClass in the model's array form.
		$metadata = (array) $product['metadata'];
		if ( empty( $metadata[ $meta_key ] ) || ! is_string( $metadata[ $meta_key ] ) ) {
			return '';
		}

		return trim( $metadata[ $meta_key ] );
	}

	/**
	 * Read a title/description value from AIOSEO's own storage.
	 *
	 * AIOSEO v4 persists these in the `aioseo_posts` table (via the Post model),
	 * not post meta — so a value set through the AIOSEO metabox is invisible to a
	 * post-meta-only read. Returns '' when AIOSEO is inactive or the field is empty.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   'title' | 'description'.
	 * @return string
	 */
	private static function get_aioseo_field( $post_id, $field ) {
		if ( ! defined( 'AIOSEO_VERSION' ) || ! class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
			return '';
		}

		try {
			$aioseo_post = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
			if ( $aioseo_post && isset( $aioseo_post->{$field} ) && is_string( $aioseo_post->{$field} ) ) {
				return trim( $aioseo_post->{$field} );
			}
		} catch ( \Throwable $e ) {
			return '';
		}

		return '';
	}

	/**
	 * Where get_focus_keyword() reads the focus keyword from (same precedence):
	 * yoast | rank_math | aioseo | seopress, or 'schemaengine' (`_rtrs_focus_keyword`).
	 *
	 * @return string
	 */
	public static function focus_keyword_source() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( class_exists( 'RankMath' ) ) {
			return 'rank_math';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}

		return 'schemaengine';
	}

	/**
	 * Get the focus keyword for a post.
	 *
	 * Prefers an active SEO plugin's focus keyword, then the plugin's own
	 * `_rtrs_focus_keyword` meta (used by the Pro Keyword Coverage step).
	 *
	 * @param int $post_id Post ID.
	 * @return string Empty string when none is set.
	 */
	public static function get_focus_keyword( $post_id ) {
		// When an SEO plugin is active it is the single source of truth: read
		// only its keyword. An empty field there yields '' (so Keyword Coverage
		// warns to set one) rather than falling back to a stale own-meta value.
		if ( defined( 'WPSEO_VERSION' ) ) {
			$val = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
			return is_string( $val ) ? trim( $val ) : '';
		}

		if ( class_exists( 'RankMath' ) ) {
			$val = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
			if ( is_string( $val ) && '' !== trim( $val ) ) {
				$parts = explode( ',', $val );
				return trim( $parts[0] );
			}
			return '';
		}

		if ( defined( 'AIOSEO_VERSION' ) ) {
			// AIOSEO v4's source of truth is its `aioseo_posts` table (the Focus
			// Keyword metabox field), not the legacy `_aioseo_keyphrases` post meta
			// — read the table via the model and fall back to the meta only if the
			// model is unavailable, so the analyzer matches what AIOSEO shows.
			if ( class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
				try {
					$aioseo_post = \AIOSEO\Plugin\Common\Models\Post::getPost( $post_id );
					// AIOSEO 5 keeps the focus keyword in its own column, which its editor
					// shows; its helper falls back to keyphrases when that column is empty.
					if ( $aioseo_post && method_exists( '\AIOSEO\Plugin\Common\Models\Post', 'getKeywordColumnsWithLegacyFallback' ) ) {
						$columns = \AIOSEO\Plugin\Common\Models\Post::getKeywordColumnsWithLegacyFallback( $aioseo_post );
						$focus   = is_array( $columns ) && isset( $columns['focus_keyword'] ) && is_string( $columns['focus_keyword'] ) ? trim( $columns['focus_keyword'] ) : '';
						if ( '' !== $focus ) {
							return $focus;
						}
					}
					$keyphrases = $aioseo_post ? $aioseo_post->keyphrases : null;
					if ( is_string( $keyphrases ) ) {
						$keyphrases = json_decode( $keyphrases );
					}
					if ( is_object( $keyphrases ) && isset( $keyphrases->focus->keyphrase ) && is_string( $keyphrases->focus->keyphrase ) ) {
						return trim( $keyphrases->focus->keyphrase );
					}
					return '';
				} catch ( \Throwable $e ) {
					return '';
				}
			}

			$val = get_post_meta( $post_id, '_aioseo_keyphrases', true );
			if ( ! empty( $val ) ) {
				$data = is_string( $val ) ? json_decode( $val, true ) : $val;
				if ( is_array( $data ) && ! empty( $data['focus']['keyphrase'] ) ) {
					return trim( $data['focus']['keyphrase'] );
				}
			}
			return '';
		}

		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$val = get_post_meta( $post_id, '_seopress_analysis_target_kw', true );
			if ( is_string( $val ) && '' !== trim( $val ) ) {
				$parts = explode( ',', $val );
				return trim( $parts[0] );
			}
			return '';
		}

		// No SEO plugin active — default behavior: the plugin's own meta.
		$val = get_post_meta( $post_id, '_rtrs_focus_keyword', true );
		if ( is_string( $val ) && '' !== trim( $val ) ) {
			return trim( $val );
		}

		return '';
	}

	/**
	 * Whether a recognized SEO plugin is active and owns the title/description.
	 *
	 * When true, that plugin's field is the single source of truth: the plugin's
	 * own `_rtrs_seo_*` meta is not consulted as a fallback, so an empty field is
	 * reported as missing rather than masked by a stale own-meta value.
	 *
	 * @return bool
	 */
	private static function has_active_seo_plugin() {
		return '' !== self::active_seo_plugin();
	}

	/**
	 * Supported SEO integrations that are running, in precedence order.
	 *
	 * Detected from the plugin's own runtime constant/class rather than the
	 * `active_plugins` option, so network-activated and must-use installs count.
	 * This is the one detection used for reading, saving and frontend output.
	 *
	 * @return string[] Slugs from self::SUPPORTED.
	 */
	public static function active_seo_plugins() {
		$detected = [
			'yoast'     => defined( 'WPSEO_VERSION' ),
			'rank_math' => class_exists( 'RankMath' ),
			'aioseo'    => defined( 'AIOSEO_VERSION' ),
			'seopress'  => defined( 'SEOPRESS_VERSION' ),
			'genesis'   => function_exists( 'genesis' ) || defined( 'PARENT_THEME_VERSION' ),
		];

		return array_keys( array_filter( $detected ) );
	}

	/**
	 * The supported SEO integration that owns the title/description, or ''.
	 *
	 * @return string
	 */
	public static function active_seo_plugin() {
		$active = self::active_seo_plugins();

		return $active ? $active[0] : '';
	}

	/**
	 * The post's title as the page prints it inside its title tag: get_the_title()
	 * without WordPress's "Protected: " / "Private: " prefixes (those are added
	 * for lists and headings, not for the document title).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function post_title( $post_id ) {
		$plain = static function () {
			return '%s';
		};
		add_filter( 'protected_title_format', $plain, PHP_INT_MAX );
		add_filter( 'private_title_format', $plain, PHP_INT_MAX );
		try {
			return (string) get_the_title( (int) $post_id );
		} finally {
			remove_filter( 'protected_title_format', $plain, PHP_INT_MAX );
			remove_filter( 'private_title_format', $plain, PHP_INT_MAX );
		}
	}

	/**
	 * What the page prints after an SEO title the user saves: with no SEO
	 * plugin, WordPress prints the post title with the separator and site name
	 * (e.g. " – Site"); an SEO plugin prints a per-post SEO title as it is ('').
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function printed_title_suffix( $post_id ) {
		if ( '' !== self::active_seo_plugin() ) {
			return '';
		}
		$mark    = 'RTRSTITLEMARK';
		$printed = self::document_title( (int) $post_id, $mark );

		return 0 === strpos( $printed, $mark ) ? substr( $printed, strlen( $mark ) ) : '';
	}

	/**
	 * Notes about the meta description for the report tools: the SEO plugin's
	 * description box is empty while SchemaEngine AI's description is printed
	 * (D11.12, 4c.6).
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public static function description_notes( $post_id ) {
		$plugin = self::active_seo_plugin();
		if ( ! in_array( $plugin, self::INTEGRATED, true ) || self::OWNER_SELF !== self::description_owner( $post_id ) ) {
			return [];
		}
		$own = get_post_meta( (int) $post_id, '_rtrs_seo_desc', true );
		if ( ! is_string( $own ) || '' === trim( $own ) || '' !== self::plugin_description( (int) $post_id, $plugin ) ) {
			return [];
		}

		/* translators: %s: SEO plugin name. */
		return [ sprintf( __( '%s\'s description box is empty; SchemaEngine AI\'s description is printed.', 'review-schema' ), self::SUPPORTED_NAMES[ $plugin ] ?? $plugin ) ];
	}

	/**
	 * Why a running SEO plugin prints no title or description at all right now,
	 * or '' when it prints them (or the slug is not a running SEO plugin):
	 * Rank Math before the site is connected or registration is skipped (it
	 * loads no front end), SEOPress with its "Titles & Metas" module off.
	 *
	 * @param string $plugin SEO plugin slug (self::SUPPORTED).
	 * @return string Plain-text reason.
	 */
	public static function plugin_output_off( $plugin ) {
		if ( 'rank_math' === $plugin && method_exists( '\RankMath\Helper', 'is_invalid_registration' ) && \RankMath\Helper::is_invalid_registration() ) {
			return __( 'Rank Math isn\'t set up, so it prints no title or description. Connect the site to Rank Math (or skip its registration) to print them.', 'review-schema' );
		}
		if ( 'seopress' === $plugin && function_exists( 'seopress_get_toggle_option' ) && '1' !== (string) seopress_get_toggle_option( 'titles' ) ) {
			return __( 'The SEOPress "Titles & Metas" module is off, so SEOPress prints no title or description.', 'review-schema' );
		}

		return '';
	}

	/**
	 * Name of a running SEO plugin SchemaEngine AI cannot read, or ''.
	 *
	 * @return string
	 */
	public static function external_seo_plugin() {
		foreach ( self::EXTERNAL as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * The saved "Meta Description Source" setting: auto|schemaengine|external.
	 *
	 * @return string
	 */
	public static function description_source() {
		$settings = get_option( self::SETTINGS_OPTION, [] );

		return self::sanitize_source( is_array( $settings ) && isset( $settings[ self::SOURCE_KEY ] ) ? $settings[ self::SOURCE_KEY ] : '' );
	}

	/**
	 * Normalize a "Meta Description Source" value; anything unknown is 'auto'.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_source( $value ) {
		return is_string( $value ) && in_array( $value, self::SOURCES, true ) ? $value : self::SOURCES[0];
	}

	/**
	 * Sanitize the "Meta Description Source" setting when the SEO Report
	 * settings are saved (other keys are left as they are).
	 *
	 * @param array $settings Settings being saved.
	 * @return array
	 */
	public static function sanitize_settings( $settings ) {
		if ( is_array( $settings ) && array_key_exists( self::SOURCE_KEY, $settings ) ) {
			$settings[ self::SOURCE_KEY ] = self::sanitize_source( $settings[ self::SOURCE_KEY ] );
		}

		return $settings;
	}

	/**
	 * Who owns the meta description (whose value is authoritative).
	 *
	 * - self::OWNER_SELF: SchemaEngine AI's `_rtrs_seo_desc` is authoritative. It is
	 *   printed by SchemaEngine AI when no SEO plugin is active, or through the
	 *   active integrated SEO plugin's own description filter (see
	 *   description_output_via());
	 * - a slug from self::SUPPORTED: that plugin's own field is authoritative and
	 *   it prints it (Genesis, or "Another plugin or my theme" selected);
	 * - self::OWNER_EXTERNAL: another SEO plugin (or a theme) owns it and its
	 *   value cannot be read; SchemaEngine AI prints nothing.
	 *
	 * Precedence, highest first:
	 * 1. An integrated SEO plugin (self::INTEGRATED) is running: SchemaEngine AI
	 *    is authoritative unless "Another plugin or my theme" is selected, in
	 *    which case the plugin is. The developer filter does not apply here.
	 * 2. Genesis is running: Genesis (no verified output filter to replace).
	 * 3. The `rtrs_meta_description_owner` filter ('schemaengine'|'external').
	 * 4. The setting: external → external; auto / schemaengine → a recognized
	 *    other SEO plugin (self::EXTERNAL) owns it if running — SchemaEngine AI
	 *    never adds a second tag — otherwise SchemaEngine AI.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function description_owner( $post_id = 0 ) {
		$owner = self::default_description_owner();

		// SEO Metadata Management off: SchemaEngine AI never owns the description, and the
		// developer filter cannot hand it ownership either.
		if ( '' !== self::active_seo_plugin() || ! ModuleSwitch::features_enabled() ) {
			return $owner;
		}

		/**
		 * Filter the meta description owner. Return 'external' when a theme or an
		 * unrecognized SEO plugin prints its own description, so SchemaEngine AI
		 * neither outputs a second one nor scores a value that does not render.
		 * Receives the owner chosen by the "Meta Description Source" setting.
		 * Only 'external' and 'schemaengine' are accepted, and only when no
		 * supported SEO plugin is active.
		 *
		 * @param string $owner   Owner from the setting and detection.
		 * @param int    $post_id Post ID.
		 */
		$filtered = apply_filters( 'rtrs_meta_description_owner', $owner, (int) $post_id );

		return in_array( $filtered, [ self::OWNER_SELF, self::OWNER_EXTERNAL ], true ) ? $filtered : $owner;
	}

	/**
	 * Owner from detection and the setting, before the developer filter.
	 *
	 * @return string
	 */
	public static function default_description_owner() {
		// SEO Metadata Management off: the effective source is "external" (the stored
		// setting is left unchanged).
		$source    = ModuleSwitch::features_enabled() ? self::description_source() : 'external';
		$supported = self::active_seo_plugin();
		if ( '' !== $supported ) {
			return in_array( $supported, self::INTEGRATED, true ) && 'external' !== $source ? self::OWNER_SELF : $supported;
		}

		if ( 'external' === $source || '' !== self::external_seo_plugin() ) {
			return self::OWNER_EXTERNAL;
		}

		return self::OWNER_SELF;
	}

	/**
	 * Which mechanism prints SchemaEngine AI's authoritative description.
	 *
	 * @param int $post_id Post ID.
	 * @return string 'self' (SchemaEngine AI's own tag), an integrated plugin slug
	 *                (that plugin's tag, with its description filtered), or ''
	 *                when SchemaEngine AI's description is not authoritative.
	 */
	public static function description_output_via( $post_id = 0 ) {
		if ( self::OWNER_SELF !== self::description_owner( $post_id ) ) {
			return '';
		}

		$supported = self::active_seo_plugin();

		return '' !== $supported ? $supported : 'self';
	}

	/**
	 * A supported SEO plugin's own saved description for a post (raw), or ''.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $slug    Slug from self::SUPPORTED.
	 * @return string
	 */
	public static function plugin_description( $post_id, $slug ) {
		if ( ! isset( self::SUPPORTED[ $slug ] ) ) {
			return '';
		}

		$value = get_post_meta( $post_id, self::SUPPORTED[ $slug ][1], true );
		if ( 'aioseo' === $slug && ( ! is_string( $value ) || '' === trim( $value ) ) ) {
			$value = self::get_aioseo_field( $post_id, 'description' );
		}

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Plain-text status of meta description ownership for the settings page.
	 *
	 * Describes only what detection establishes: a running supported or
	 * recognized SEO plugin, the saved setting, and a developer-filter override.
	 *
	 * @param string $source Setting value to describe (defaults to the saved one).
	 * @return string
	 */
	public static function description_owner_notice( $source = null ) {
		$source    = null === $source ? self::description_source() : self::sanitize_source( $source );
		$supported = self::active_seo_plugin();
		$external  = self::external_seo_plugin();

		if ( '' !== $supported ) {
			$name = self::SUPPORTED_NAMES[ $supported ];
			if ( ! in_array( $supported, self::INTEGRATED, true ) ) {
				/* translators: %s: SEO plugin name. */
				return sprintf( __( '%s is active and keeps ownership of the meta description; SchemaEngine AI cannot replace its description and does not output one.', 'review-schema' ), $name );
			}
			if ( 'external' === $source ) {
				/* translators: %s: SEO plugin name. */
				return sprintf( __( '%s is active and its own meta description is used, because "Another plugin or my theme" is selected. SchemaEngine AI does not output one.', 'review-schema' ), $name );
			}
			$text = sprintf(
				/* translators: 1: SEO plugin name. */
				__( '%1$s is active. SchemaEngine AI\'s meta description is used in the description tag %1$s prints; for posts without one, %1$s\'s own description is kept. %1$s descriptions are copied into SchemaEngine AI where it has none, and a copy follows later %1$s changes until it is edited in SchemaEngine AI; %1$s\'s data is not changed.', 'review-schema' ),
				$name
			);

			return 'auto' === $source ? __( 'Automatic selection is enabled.', 'review-schema' ) . ' ' . $text : $text;
		}

		if ( 'external' === $source ) {
			$text = __( 'SchemaEngine AI does not output a meta description. Another plugin or your theme is responsible for it. Descriptions saved in SchemaEngine AI are kept.', 'review-schema' );
		} elseif ( '' !== $external ) {
			$text = sprintf(
				/* translators: %s: SEO plugin name. */
				__( '%s was detected and manages the meta description, so SchemaEngine AI does not output one, to avoid a duplicate tag.', 'review-schema' ),
				$external
			);
			if ( 'auto' === $source ) {
				$text = __( 'Automatic selection is enabled.', 'review-schema' ) . ' ' . $text;
			}
		} elseif ( 'schemaengine' === $source ) {
			$text = __( 'SchemaEngine AI is the preferred owner and outputs the meta description set in the SEO Report. A theme or an SEO plugin SchemaEngine AI does not recognize may still print its own tag; if so, choose "Another plugin or my theme".', 'review-schema' );
		} else {
			$text = __( 'Automatic selection is enabled. No supported SEO plugin was detected, so SchemaEngine AI outputs the meta description set in the SEO Report. If your theme or another plugin also prints one, choose "Another plugin or my theme".', 'review-schema' );
		}

		$effective = self::description_owner();
		if ( $effective !== self::default_description_owner() ) {
			$text .= ' ' . ( self::OWNER_SELF === $effective
				? __( 'A developer filter (rtrs_meta_description_owner) currently gives ownership to SchemaEngine AI.', 'review-schema' )
				: __( 'A developer filter (rtrs_meta_description_owner) currently gives ownership to another plugin or the theme.', 'review-schema' ) );
		}

		return $text;
	}

	/**
	 * Ordered [ meta_key => source ] map of SEO title keys for ACTIVE plugins only.
	 *
	 * Reading an inactive plugin's leftover meta (e.g. a stale _aioseo_title from a
	 * removed plugin) would mask the active plugin's field, so only active plugins
	 * contribute. Order sets precedence when several are active.
	 *
	 * @return array<string,string>
	 */
	private static function active_title_keys() {
		$keys = [];
		foreach ( self::active_seo_plugins() as $slug ) {
			$keys[ self::SUPPORTED[ $slug ][0] ] = $slug;
		}
		return $keys;
	}

	/**
	 * Ordered [ meta_key => source ] map of meta-description keys for ACTIVE plugins only.
	 *
	 * @return array<string,string>
	 */
	private static function active_description_keys() {
		$keys = [];
		foreach ( self::active_seo_plugins() as $slug ) {
			$keys[ self::SUPPORTED[ $slug ][1] ] = $slug;
		}
		return $keys;
	}

	/**
	 * Resolve the SEO title to a rendered string plus its winning source.
	 *
	 * Source-resolution chain (first non-empty wins): Yoast → Rank Math →
	 * AIOSEO → SEOPress → Genesis → the active plugin's post-type title
	 * template (`template` => true) → with no SEO plugin, WordPress's document
	 * title (`wordpress`, `template` => true) → post title. Template variables are
	 * resolved before returning so the value reflects what actually renders.
	 *
	 * @param int $post_id Post ID.
	 * @return array{ value:string, source:string } Source is one of
	 *               yoast|rank_math|aioseo|seopress|genesis|surecart|wordpress|post_title.
	 */
	public static function resolve_title( $post_id ) {
		// SEO plugins render their title tags through get_the_title() too: no
		// "Protected: " / "Private: " prefix anywhere in it (the page prints none).
		$plain = static function () {
			return '%s';
		};
		add_filter( 'protected_title_format', $plain, PHP_INT_MAX );
		add_filter( 'private_title_format', $plain, PHP_INT_MAX );
		try {
			return self::resolve_title_raw( $post_id );
		} finally {
			remove_filter( 'protected_title_format', $plain, PHP_INT_MAX );
			remove_filter( 'private_title_format', $plain, PHP_INT_MAX );
		}
	}

	/**
	 * resolve_title() itself.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private static function resolve_title_raw( $post_id ) {
		// SchemaEngine AI prints no <title> of its own, so `_rtrs_seo_title` (hidden
		// data, kept untouched for a future title field) is never scored.
		$map = self::active_title_keys();

		foreach ( $map as $key => $source ) {
			$val = get_post_meta( $post_id, $key, true );
			if ( ! empty( $val ) && is_string( $val ) ) {
				$resolved = self::expand_template_vars( trim( $val ), $post_id );
				if ( '' !== $resolved ) {
					return [
						'value'  => $resolved,
						'source' => $source,
					];
				}
			}
		}

		$aioseo = self::get_aioseo_field( $post_id, 'title' );
		if ( '' !== $aioseo ) {
			$resolved = self::expand_template_vars( $aioseo, $post_id );
			if ( '' !== $resolved ) {
				return [
					'value'  => $resolved,
					'source' => 'aioseo',
				];
			}
		}

		// SureCart products carry their own "Search Engine Listing" title. An active
		// SEO plugin's own field (checked above) still wins when set, but SureCart's
		// native value takes precedence over the bare post-title fallback.
		$sc_title = self::get_surecart_field( $post_id, 'page_title' );
		if ( '' !== $sc_title ) {
			return [
				'value'  => self::expand_template_vars( $sc_title, $post_id ),
				'source' => 'surecart',
			];
		}

		// No own SEO title: the active SEO plugin prints its post-type template.
		// `template` marks it: the title still follows the post title.
		$template = self::plugin_template_title( $post_id );
		if ( '' !== $template ) {
			return [
				'value'    => $template,
				'source'   => self::active_seo_plugin(),
				'template' => true,
			];
		}

		// No SEO plugin: the page prints WordPress's document title, which follows
		// the post title (`template` marks that, as for a plugin template).
		if ( ! self::has_active_seo_plugin() ) {
			return [
				'value'    => self::document_title( $post_id ),
				'source'   => 'wordpress',
				'template' => true,
			];
		}

		return [
			'value'  => self::post_title( $post_id ),
			'source' => 'post_title',
		];
	}

	/**
	 * The document title WordPress prints for a post with no SEO plugin: the
	 * post title and the site name joined by the separator, as
	 * wp_get_document_title() builds it for a singular page (its
	 * `document_title_separator` and `document_title_parts` filters apply).
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $title   Post title to use instead of the saved one (a
	 *                             live or candidate value), or null.
	 * @return string Plain text; '' when the post title is empty.
	 */
	public static function document_title( $post_id, $title = null ) {
		$title = null === $title ? self::post_title( $post_id ) : (string) $title;
		$title = trim( wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $title ) {
			return '';
		}

		$parts = [
			'title' => $title,
			'site'  => get_bloginfo( 'name', 'display' ),
		];
		// The static front page prints the site name and tagline instead.
		if ( (int) get_option( 'page_on_front' ) === (int) $post_id && 'page' === get_option( 'show_on_front' ) ) {
			$parts = [
				'title'   => get_bloginfo( 'name', 'display' ),
				'tagline' => get_bloginfo( 'description', 'display' ),
			];
		}

		/** This filter is documented in wp-includes/general-template.php */
		$sep = apply_filters( 'document_title_separator', '-' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, applied as core does.
		/** This filter is documented in wp-includes/general-template.php */
		$parts = apply_filters( 'document_title_parts', $parts ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, applied as core does.
		$out   = implode( " $sep ", array_filter( is_array( $parts ) ? array_filter( $parts, 'is_scalar' ) : [] ) );

		return trim( html_entity_decode( wp_strip_all_tags( wptexturize( $out ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Resolve the SEO meta description to a rendered string plus its source.
	 *
	 * Strict chain (first non-empty wins): Yoast → Rank Math → AIOSEO →
	 * SEOPress → Genesis. There is intentionally NO excerpt fallback — an empty
	 * result means "missing" for analysis purposes.
	 *
	 * @param int $post_id Post ID.
	 * @return array{ value:string, source:string } Source is one of
	 *               yoast|rank_math|aioseo|seopress|genesis|plugin|surecart|none,
	 *               or external (plus `name`) when another plugin owns it.
	 */
	public static function resolve_description( $post_id ) {
		$owner = self::description_owner( $post_id );

		// Another SEO plugin or the theme prints the description and its value
		// cannot be read: report that instead of scoring a value that may not render.
		if ( self::OWNER_EXTERNAL === $owner ) {
			$external = [
				'value'  => '',
				'source' => 'external',
				'name'   => self::external_seo_plugin(),
			];
			if ( ! ModuleSwitch::features_enabled() ) {
				$external['reason'] = 'seo_features_off';
			}

			return $external;
		}

		$map = self::active_description_keys();

		// Own meta is read only when SchemaEngine AI owns (and outputs) the
		// description. When an SEO plugin is active it is the single source of
		// truth, so an empty field there reads as "missing" instead of being masked
		// by a stale own-meta value.
		if ( self::OWNER_SELF === $owner ) {
			// SchemaEngine AI is authoritative. With an integrated SEO plugin its
			// filter passes the plugin's own value through when ours is empty, so
			// that value is what renders and is scored.
			$map = [ '_rtrs_seo_desc' => 'plugin' ];
			// A synced copy the plugin has changed since (e.g. while SEO Metadata Management
			// was off) is stale until re-synced: use the plugin's current value.
			if ( SeoMetaMigration::is_stale_copy( $post_id ) ) {
				$map = [];
			}
			$via = self::active_seo_plugin();
			if ( '' !== $via ) {
				$map[ self::SUPPORTED[ $via ][1] ] = $via;
			}
		}

		foreach ( $map as $key => $source ) {
			$val = get_post_meta( $post_id, $key, true );
			if ( ! empty( $val ) && is_string( $val ) ) {
				$resolved = self::expand_template_vars( trim( $val ), $post_id );
				if ( '' !== $resolved ) {
					return [
						'value'  => $resolved,
						'source' => $source,
					];
				}
			}
		}

		$aioseo = self::get_aioseo_field( $post_id, 'description' );
		if ( '' !== $aioseo ) {
			$resolved = self::expand_template_vars( $aioseo, $post_id );
			if ( '' !== $resolved ) {
				return [
					'value'  => $resolved,
					'source' => 'aioseo',
				];
			}
		}

		// SureCart's "Search Engine Listing" meta description is authoritative for
		// its products when no active SEO plugin owns a value for the post.
		$sc_desc = self::get_surecart_field( $post_id, 'meta_description' );
		if ( '' !== $sc_desc ) {
			return [
				'value'  => self::expand_template_vars( $sc_desc, $post_id ),
				'source' => 'surecart',
			];
		}

		return [
			'value'  => '',
			'source' => 'none',
		];
	}

	/**
	 * Public wrapper to render a raw title/meta template string.
	 *
	 * Used by the live "on change" path so unsaved editor values (which may be
	 * Yoast/Rank Math templates) are normalized exactly like saved values before
	 * being measured.
	 *
	 * @param string $text    Raw template value.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function render_template( $text, $post_id ) {
		return self::expand_template_vars( (string) $text, (int) $post_id );
	}

	/**
	 * Reduce SEO title/description template variables to a rendered string.
	 *
	 * SEO plugins store values like "%%title%% %%sep%% %%sitename%%" (Yoast,
	 * double percent) or "%title% %sep% %sitename%" (Rank Math, single percent).
	 * We resolve the common variables to real values before measuring length, so
	 * the character count reflects what actually renders, then strip any
	 * remaining unknown tokens.
	 *
	 * @param string $text    Raw template value.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function expand_template_vars( $text, $post_id ) {
		// %var% (Yoast, Rank Math, SEOPress) or AIOSEO's #smart_tags.
		$aioseo_tags = false !== strpos( $text, '#' ) && 'aioseo' === self::active_seo_plugin();
		if ( false === strpos( $text, '%' ) && ! $aioseo_tags ) {
			return $text;
		}

		// Password-protected post: no variable may expand to its excerpt or
		// content, so the plugin's own engine is skipped and %excerpt% is empty
		// (unknown tokens are stripped below).
		$protected = ProtectedPost::is_protected( $post_id );

		// The active plugin's own replacement first (its separator and variables);
		// the generic replacements below handle what is left.
		if ( ! $protected ) {
			$text = self::plugin_expand( $text, $post_id );
		}

		$title    = self::post_title( $post_id );
		$sitename = (string) get_bloginfo( 'name' );
		$sep      = self::get_separator();
		$excerpt  = $protected ? '' : self::get_excerpt_text( $post_id );

		$replacements = [
			'%%title%%'    => $title,
			'%title%'      => $title,
			'%%sitename%%' => $sitename,
			'%sitename%'   => $sitename,
			'%%sep%%'      => $sep,
			'%sep%'        => $sep,
			'%%page%%'     => '',
			'%page%'       => '',
			'%%excerpt%%'  => $excerpt,
			'%excerpt%'    => $excerpt,
		];

		$text = str_ireplace( array_keys( $replacements ), array_values( $replacements ), $text );

		// Strip any remaining %%var%% or %var% tokens (best-effort resolution).
		$text = preg_replace( '/%%[^%]+%%/', '', $text );
		$text = preg_replace( '/%[^%\s]+%/', '', $text );
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );

		return '' !== $text ? $text : $title;
	}

	/**
	 * The active SEO plugin's title for a post that has no own SEO title: its
	 * post-type title template, expanded. '' when the plugin has none (Genesis
	 * uses the WordPress document title, not a template) or no plugin is active.
	 *
	 * - Yoast: `wpseo_titles[ title-{post_type} ]`
	 * - Rank Math: `rank-math-options-titles[ pt_{post_type}_title ]`
	 * - AIOSEO: its post type title (Title::getPostTypeTitle())
	 * - SEOPress: its single post type title (TitleOption::getTitleFromSingle())
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function plugin_template_title( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		$template = '';
		try {
			switch ( self::active_seo_plugin() ) {
				case 'yoast':
					$titles   = get_option( 'wpseo_titles' );
					$template = is_array( $titles ) && isset( $titles[ 'title-' . $post->post_type ] ) ? $titles[ 'title-' . $post->post_type ] : '';
					break;
				case 'rank_math':
					$titles   = get_option( 'rank-math-options-titles' );
					$template = is_array( $titles ) && isset( $titles[ 'pt_' . $post->post_type . '_title' ] ) ? $titles[ 'pt_' . $post->post_type . '_title' ] : '';
					break;
				case 'aioseo':
					if ( function_exists( 'aioseo' ) && isset( aioseo()->meta->title ) && method_exists( aioseo()->meta->title, 'getPostTypeTitle' ) ) {
						$template = aioseo()->meta->title->getPostTypeTitle( $post->post_type );
					}
					break;
				case 'seopress':
					if ( function_exists( 'seopress_get_service' ) ) {
						$template = seopress_get_service( 'TitleOption' )->getTitleFromSingle( $post->post_type );
					}
					break;
			}
		} catch ( \Throwable $e ) {
			return '';
		}

		$template = is_string( $template ) ? trim( $template ) : '';

		return '' !== $template ? self::expand_template_vars( $template, $post->ID ) : '';
	}

	/**
	 * Expand template variables with the active SEO plugin's own replacement
	 * function, when it has one: Yoast wpseo_replace_vars(), Rank Math
	 * Helper::replace_vars(), SEOPress TagsToString, AIOSEO Tags::replaceTags()
	 * (#smart_tags). Returns the text unchanged otherwise, or when the plugin
	 * returns nothing.
	 *
	 * @param string $text    Template text.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function plugin_expand( $text, $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return $text;
		}

		$out = $text;
		try {
			switch ( self::active_seo_plugin() ) {
				case 'yoast':
					if ( function_exists( 'wpseo_replace_vars' ) ) {
						$out = wpseo_replace_vars( $text, $post );
					}
					break;
				case 'rank_math':
					// Rank Math registers its variables on `wp` / `admin_enqueue_scripts`;
					// before that (REST, WP-CLI) it strips every variable.
					if ( method_exists( '\RankMath\Helper', 'replace_vars' ) && ( did_action( 'wp' ) || did_action( 'admin_enqueue_scripts' ) ) ) {
						$out = \RankMath\Helper::replace_vars( $text, $post );
					}
					break;
				case 'seopress':
					if ( function_exists( 'seopress_get_service' ) ) {
						$context = seopress_get_service( 'ContextPage' )->buildContextWithCurrentId( $post->ID )->getContext();
						$out     = seopress_get_service( 'TagsToString' )->replace( $text, $context );
					}
					break;
				case 'aioseo':
					if ( function_exists( 'aioseo' ) && isset( aioseo()->tags ) && method_exists( aioseo()->tags, 'replaceTags' ) ) {
						$out = aioseo()->tags->replaceTags( $text, $post->ID );
					}
					break;
			}
		} catch ( \Throwable $e ) {
			return $text;
		}

		return is_string( $out ) && '' !== trim( $out ) ? $out : $text;
	}

	/**
	 * Best-effort title separator used to render %%sep%% template tokens.
	 *
	 * Reads Rank Math's (when active) or Yoast's configured separator when
	 * available, otherwise a dash.
	 *
	 * @return string
	 */
	private static function get_separator() {
		if ( 'rank_math' === self::active_seo_plugin() ) {
			$rank_math = get_option( 'rank-math-options-titles' );
			if ( is_array( $rank_math ) && ! empty( $rank_math['title_separator'] ) && is_string( $rank_math['title_separator'] ) ) {
				return html_entity_decode( $rank_math['title_separator'], ENT_QUOTES, 'UTF-8' );
			}
		}

		$titles = get_option( 'wpseo_titles' );
		if ( is_array( $titles ) && ! empty( $titles['separator'] ) ) {
			$known = [
				'sc-dash'   => '-',
				'sc-ndash'  => '–',
				'sc-mdash'  => '—',
				'sc-middot' => '·',
				'sc-bull'   => '•',
				'sc-star'   => '*',
				'sc-pipe'   => '|',
				'sc-tilde'  => '~',
				'sc-laquo'  => '«',
				'sc-raquo'  => '»',
				'sc-lt'     => '<',
				'sc-gt'     => '>',
			];
			if ( isset( $known[ $titles['separator'] ] ) ) {
				return $known[ $titles['separator'] ];
			}
		}

		return '-';
	}

	/**
	 * Plain-text excerpt used to render %%excerpt%% template tokens.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function get_excerpt_text( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		if ( ! empty( $post->post_excerpt ) ) {
			return trim( wp_strip_all_tags( $post->post_excerpt ) );
		}
		$body = wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) );
		return trim( wp_trim_words( $body, 30, '' ) );
	}
}
