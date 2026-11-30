<?php


namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\Helpers\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SchemaFns {

	/**
	 * Known ecommerce post types that default to product schema.
	 *
	 * @var array<string, bool>
	 */
	private static $ecommerce_post_types = [
		'product'         => true,
		'download'        => true,
		'fluent-products' => true,
		'sc_product'      => true,
		'wpdmpro'         => true,
	];

	/**
	 * Cached post type settings option.
	 *
	 * @var array|null
	 */
	private static $post_type_settings_cache = null;

	/**
	 * Get cached post type settings.
	 *
	 * @return array
	 */
	public static function getPostTypeSettings() {
		if ( null === self::$post_type_settings_cache ) {
			self::$post_type_settings_cache = get_option( 'rtrs_schema_post_types_settings', [] );
		}

		return self::$post_type_settings_cache;
	}

	/**
	 * Check if a post type is supported for auto schema generation.
	 *
	 * Returns the post type settings array when auto-generate is enabled.
	 * Falls back to product schema for known ecommerce post types.
	 *
	 * @param string|null $post_type The post type to check.
	 *
	 * @return array|false Post type settings or false if not supported.
	 */
	public static function getPostTypeAutoSchemaConfig( $post_type = null ) {
		if ( ! $post_type ) {
			return false;
		}

		$settings = self::getPostTypeSettings();

		$auto_generate = $settings[ $post_type . '_auto_generate' ] ?? '';
		$schema_type   = $settings[ $post_type . '_schema_type' ] ?? '';

		if ( ! empty( $schema_type ) ) {
			return [
				'schema_type'   => $schema_type,
				'auto_generate' => $auto_generate,
			];
		}

		// Fallback: auto-generate product schema for known ecommerce post types without explicit settings.
		// Defect 7 (deferred, see Task 2b-2c Part 3): 'auto_generate' => '1' never
		// matches the 'yes' that AiSchemaOutput::fallback() requires, so this fallback
		// does not output schema on its own. The settings note no longer promises it;
		// fix the value (and decide the intended behaviour) in the defect 7 task.
		if ( isset( self::$ecommerce_post_types[ $post_type ] ) && empty( $schema_type ) ) {
			return [
				'schema_type'   => 'product',
				'auto_generate' => '1',
			];
		}

		return false;
	}

	/**
	 * Get schema types that support the subjectOf property.
	 *
	 * @return array List of schema keys that should link to the FAQ.
	 */
	public static function get_subject_of_eligible_types() {
		return [
			'Article',
			'TechArticle',
			'NewsArticle',
			'BlogPosting',
			'Product',
			'Service',
			'Recipe',
			'Course',
			'Book',
			'SoftwareApplication',
			'HowTo',
			'Event',
			'VacationRental',
			'Restaurant',
		];
	}
	/**
	 * Deprecated: the implementation has moved to SchemaEngine AI Pro.
	 *
	 * Retained only so SchemaEngine AI Pro versions older than 3.0.0-rc-1,
	 * which still call it, do not fatal. Does nothing and returns nothing.
	 *
	 * @deprecated 4.0.0 Use FnsPro::find_schema_index_by_type() in SchemaEngine AI Pro.
	 *
	 * @param array  $schemaOutput Unused.
	 * @param string $type         Unused.
	 * @return void
	 */
	public static function find_schema_index_by_type( array $schemaOutput, string $type ) {
		_deprecated_function( __METHOD__, '4.0.0', 'FnsPro::find_schema_index_by_type() in SchemaEngine AI Pro' );

		// Intentionally empty for backward compatibility with older extension.
	}

	/**
	 * Link FAQ schema to the graph — adds subjectOf to main content schema
	 * and mainEntity to WebPage.
	 *
	 * @param array  $schema_graph_list The schema graph list.
	 * @param string $faq_schema_id     The FAQ schema @id.
	 * @return array Modified schema graph list.
	 */
	public static function link_faq_to_graph( $schema_graph_list, $faq_schema_id ) {
		// Auto-detect FAQ @id from the graph when not provided.
		if ( empty( $faq_schema_id ) ) {
			foreach ( $schema_graph_list as $s ) {
				if ( 'FAQPage' === ( $s['@type'] ?? '' ) && ! empty( $s['@id'] ) ) {
					$faq_schema_id = $s['@id'];
					break;
				}
			}
		}

		if ( empty( $faq_schema_id ) ) {
			return $schema_graph_list;
		}

		$faq_ref       = [ '@id' => $faq_schema_id ];
		$content_types = self::get_subject_of_eligible_types();
		foreach ( $schema_graph_list as &$schema ) {
			$type = $schema['@type'] ?? '';

			if ( ! $type ) {
				continue;
			}
			// Add subjectOf to main content schema (Article, BlogPosting, etc.).
			if ( in_array( $type, $content_types, true ) ) {
				if ( ! self::has_ref_id( $schema, 'subjectOf', $faq_schema_id ) ) {
					if ( ! empty( $schema['subjectOf'] ) ) {
						if ( isset( $schema['subjectOf']['@id'] ) ) {
							$schema['subjectOf'] = [ $schema['subjectOf'], $faq_ref ];
						} else {
							$schema['subjectOf'][] = $faq_ref;
						}
					} else {
						$schema['subjectOf'] = $faq_ref;
					}
				}
			}
		}
		return $schema_graph_list;
	}

	/**
	 * Node types whose whole payload is page content (questions and answers).
	 *
	 * Dropped from the public graph of a password-protected post.
	 *
	 * @since 3.1.4
	 *
	 * @var string[]
	 */
	const PROTECTED_DROP_TYPES = [ 'FAQPage', 'QAPage' ];

	/**
	 * Properties that carry body text at any depth (steps, answers, ingredients).
	 *
	 * Removed recursively from the public graph of a password-protected post.
	 *
	 * @since 3.1.4
	 *
	 * @var string[]
	 */
	const PROTECTED_BODY_KEYS = [ 'articleBody', 'wordCount', 'text', 'abstract', 'recipeInstructions', 'recipeIngredient', 'step', 'acceptedAnswer', 'suggestedAnswer', 'transcript', 'lyrics' ];

	/**
	 * Properties a saved AI content node keeps for a password-protected post.
	 *
	 * Allowlist, not denylist: anything else in AI output may be derived from
	 * the protected body. description is replaced separately.
	 *
	 * @since 3.1.4
	 *
	 * @var string[]
	 */
	const PROTECTED_AI_KEEP_KEYS = [ '@type', '@id', 'name', 'headline', 'url', 'mainEntityOfPage', 'datePublished', 'dateModified', 'dateCreated', 'author', 'publisher', 'image', 'thumbnailUrl', 'inLanguage', 'isPartOf', 'sku' ];

	/**
	 * Allowed properties inside kept object values (an object or a list of objects).
	 *
	 * Object values are copied only through this allowlist, so free text nested
	 * in them (description, caption, ...) never survives for a protected post.
	 * Plain string values (e.g. an image URL) are kept as they are.
	 *
	 * @since 3.1.4
	 *
	 * @var array<string, string[]>
	 */
	const PROTECTED_AI_KEEP_NESTED = [
		'mainEntityOfPage' => [ '@type', '@id', 'url' ],
		'isPartOf'         => [ '@type', '@id', 'url' ],
		'image'            => [ '@type', '@id', 'url', 'contentUrl', 'width', 'height' ],
		'logo'             => [ '@type', '@id', 'url', 'contentUrl', 'width', 'height' ],
		'author'           => [ '@type', '@id', 'name', 'url' ],
		'publisher'        => [ '@type', '@id', 'name', 'url', 'logo' ],
	];

	/**
	 * Keep a password-protected post's content out of a finished public graph.
	 *
	 * Last gate before encoding, for both the traditional and the AI renderer:
	 * every builder already skips content for protected posts, but third-party
	 * filters and saved data may not. Drops FAQPage / QAPage nodes (their
	 * questions and answers are page content) together with subjectOf /
	 * hasPart / mainEntity references to them, and removes body-text
	 * properties (PROTECTED_BODY_KEYS) at any depth. Headline, URL, dates,
	 * author, image and organisation stay.
	 *
	 * @since 3.1.4
	 *
	 * @param array $graph   Schema node list.
	 * @param int   $post_id Post the graph belongs to.
	 *
	 * @return array
	 */
	public static function omit_protected_content( $graph, $post_id ) {
		if ( ! is_array( $graph ) || ! $post_id || ! Functions::is_schema_protected( $post_id ) ) {
			return $graph;
		}

		$removed_ids = [];
		foreach ( $graph as $index => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( array_intersect( self::PROTECTED_DROP_TYPES, (array) ( $node['@type'] ?? '' ) ) ) {
				if ( ! empty( $node['@id'] ) && is_string( $node['@id'] ) ) {
					$removed_ids[] = $node['@id'];
				}
				unset( $graph[ $index ] );
				continue;
			}
			$graph[ $index ] = self::remove_body_keys( $node );
		}

		$graph = array_values( $graph );
		if ( empty( $removed_ids ) ) {
			return $graph;
		}

		foreach ( $graph as $index => $node ) {
			foreach ( [ 'subjectOf', 'hasPart', 'mainEntity' ] as $prop ) {
				if ( ! isset( $node[ $prop ] ) || ! is_array( $node[ $prop ] ) ) {
					continue;
				}
				$refs = isset( $node[ $prop ]['@id'] ) ? [ $node[ $prop ] ] : $node[ $prop ];
				$kept = [];
				foreach ( $refs as $ref ) {
					if ( ! ( is_array( $ref ) && isset( $ref['@id'] ) && in_array( $ref['@id'], $removed_ids, true ) ) ) {
						$kept[] = $ref;
					}
				}
				if ( empty( $kept ) ) {
					unset( $graph[ $index ][ $prop ] );
				} elseif ( count( $kept ) !== count( $refs ) ) {
					$graph[ $index ][ $prop ] = 1 === count( $kept ) ? $kept[0] : $kept;
				}
			}
		}

		return $graph;
	}

	/**
	 * Remove body-text properties (PROTECTED_BODY_KEYS) at any depth.
	 *
	 * @since 3.1.4
	 *
	 * @param array $value Node or nested value.
	 *
	 * @return array
	 */
	private static function remove_body_keys( array $value ) {
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && in_array( $key, self::PROTECTED_BODY_KEYS, true ) ) {
				unset( $value[ $key ] );
			} elseif ( is_array( $item ) ) {
				$value[ $key ] = self::remove_body_keys( $item );
			}
		}

		return $value;
	}

	/**
	 * Filter a kept value through PROTECTED_AI_KEEP_NESTED.
	 *
	 * Scalars are returned unchanged; objects (and lists of objects) keep only
	 * the allowed properties for that key, recursively (e.g. publisher.logo).
	 * Keys without a nested allowlist keep a plain list of scalars (e.g. a
	 * multi-type @type) and lose any object value entirely.
	 *
	 * @since 3.1.4
	 *
	 * @param string|int $key   Property name.
	 * @param mixed      $value Property value.
	 *
	 * @return mixed
	 */
	private static function keep_nested( $key, $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! isset( self::PROTECTED_AI_KEEP_NESTED[ $key ] ) ) {
			return $is_list && count( $value ) === count( array_filter( $value, 'is_scalar' ) ) ? $value : null;
		}
		if ( $is_list ) {
			return array_values( array_filter( array_map( function ( $item ) use ( $key ) { return self::keep_nested( $key, $item ); }, $value ), function ( $item ) { return null !== $item; } ) );
		}
		$kept = array_intersect_key( $value, array_flip( self::PROTECTED_AI_KEEP_NESTED[ $key ] ) );
		foreach ( $kept as $child_key => $child ) {
			$kept[ $child_key ] = self::keep_nested( $child_key, $child );
		}

		return array_filter( $kept, function ( $item ) { return null !== $item; } );
	}

	/**
	 * Reduce saved AI content schemas of a protected post to page metadata.
	 *
	 * Render-time only — the stored _aise_schema_data is never rewritten.
	 * AI output is derived from the post body, so each node keeps only the
	 * PROTECTED_AI_KEEP_KEYS allowlist (body-text keys removed at any depth),
	 * FAQPage / QAPage nodes are dropped, and description becomes the explicit
	 * SEO meta description (or is removed).
	 *
	 * @since 3.1.4
	 *
	 * @param array $schemas Content schema node list.
	 * @param int   $post_id Post ID.
	 *
	 * @return array
	 */
	public static function redact_protected_content_schemas( $schemas, $post_id ) {
		if ( ! is_array( $schemas ) || ! Functions::is_schema_protected( $post_id ) ) {
			return $schemas;
		}

		$seo_description = Functions::schema_plain_text( Functions::get_seo_meta_description( $post_id ) );
		$keep            = array_flip( self::PROTECTED_AI_KEEP_KEYS );
		$kept            = [];
		foreach ( $schemas as $schema ) {
			if ( ! is_array( $schema ) || array_intersect( self::PROTECTED_DROP_TYPES, (array) ( $schema['@type'] ?? '' ) ) ) {
				continue;
			}
			$node = array_intersect_key( $schema, $keep );
			foreach ( $node as $key => $value ) {
				$node[ $key ] = self::keep_nested( $key, $value );
			}
			$node = self::remove_body_keys( array_filter( $node, function ( $item ) { return null !== $item; } ) );
			if ( '' !== $seo_description && array_key_exists( 'description', $schema ) ) {
				$node['description'] = $seo_description;
			}
			$kept[] = $node;
		}

		return $kept;
	}

	/**
	 * Link media schemas (VideoObject/AudioObject) to Product and SoftwareApplication
	 * entries in the graph via the subjectOf property.
	 *
	 * @param array $schema_graph_list The schema graph list.
	 *
	 * @return array Modified schema graph list.
	 */
	public static function link_media_to_graph( $schema_graph_list ) {
		$media_types  = [ 'VideoObject', 'AudioObject' ];
		$target_types = [ 'Product', 'SoftwareApplication' ];

		// Collect @id from all media entries.
		$media_ids = [];
		foreach ( $schema_graph_list as $schema ) {
			$type = $schema['@type'] ?? '';
			if ( in_array( $type, $media_types, true ) && ! empty( $schema['@id'] ) ) {
				$media_ids[] = $schema['@id'];
			}
		}

		if ( empty( $media_ids ) ) {
			return $schema_graph_list;
		}

		foreach ( $schema_graph_list as &$schema ) {
			$type = $schema['@type'] ?? '';

			// Support both string and array @type (e.g. ['Product', 'SoftwareApplication']).
			$types = (array) $type;
			if ( ! array_intersect( $types, $target_types ) ) {
				continue;
			}

			foreach ( $media_ids as $media_id ) {
				if ( self::has_ref_id( $schema, 'subjectOf', $media_id ) ) {
					continue;
				}

				$ref = [ '@id' => $media_id ];

				if ( ! empty( $schema['subjectOf'] ) ) {
					if ( isset( $schema['subjectOf']['@id'] ) ) {
						$schema['subjectOf'] = [ $schema['subjectOf'], $ref ];
					} else {
						$schema['subjectOf'][] = $ref;
					}
				} else {
					$schema['subjectOf'] = $ref;
				}
			}
		}

		return $schema_graph_list;
	}

	/**
	 * Check if a schema property already contains a reference to a given @id.
	 *
	 * @param array  $schema  Schema node.
	 * @param string $prop    Property name (e.g. 'subjectOf', 'mainEntity').
	 * @param string $ref_id  The @id to check for.
	 *
	 * @return bool True if the @id is already referenced.
	 */
	private static function has_ref_id( $schema, $prop, $ref_id ) {
		if ( empty( $schema[ $prop ] ) ) {
			return false;
		}

		$value = $schema[ $prop ];

		// Single reference: { "@id": "..." }
		if ( isset( $value['@id'] ) ) {
			return $value['@id'] === $ref_id;
		}

		// Array of references: [ { "@id": "..." }, ... ]
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( is_array( $item ) && ( $item['@id'] ?? '' ) === $ref_id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Rating bound/count properties that must never be negative.
	 *
	 * @var string[]
	 */
	private static $rating_bound_props = [ 'bestRating', 'worstRating', 'ratingCount', 'reviewCount' ];

	/**
	 * Strip negative rating values from a schema graph.
	 *
	 * Google rejects negative ratings outright ("Negative values for the rating
	 * are not acceptable"), so emitting one costs the whole rich result. Rather
	 * than guard ~90 individual builders — and still miss AI output, legacy meta
	 * saved before the admin fields clamped at 0, and third-party sources such as
	 * WooCommerce averages or imported comment meta — this runs once over the
	 * finished graph, immediately before it is encoded.
	 *
	 * A ratingValue inside a node that states bestRating is limited to that
	 * node's worstRating … bestRating range (clamp_rating_to_range()).
	 *
	 * A negative (or zero) `ratingValue` drops the entire rating object: no rating at all
	 * is valid markup, a clamped one would invent a score the site never earned.
	 * A negative bound/count drops only that property, since schema.org defaults
	 * cover the absence (worstRating 1, bestRating 5).
	 *
	 * @since 3.1.0
	 *
	 * @param  mixed $data Graph node, list of nodes, or any nested value.
	 * @return mixed       The same structure with negative ratings removed.
	 */
	public static function normalize_rating_values( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$is_list  = array_keys( $data ) === range( 0, count( $data ) - 1 );
		$dropped  = false;

		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = self::normalize_rating_values( $value );

				if ( self::has_negative_rating_value( $value ) ) {
					unset( $data[ $key ] );
					$dropped = true;
					continue;
				}

				$data[ $key ] = self::clamp_rating_to_range( $value );
				continue;
			}

			if ( in_array( $key, self::$rating_bound_props, true )
				&& is_numeric( $value ) && (float) $value < 0
			) {
				unset( $data[ $key ] );
			}
		}

		// Unsetting from a list leaves a gap, which json_encode would turn into an
		// object instead of an array. Re-index so @graph stays a JSON array.
		return ( $is_list && $dropped ) ? array_values( $data ) : $data;
	}

	/**
	 * Format a language tag as BCP 47 (schema.org inLanguage).
	 *
	 * WordPress locales use underscores (de_DE, en_US); BCP 47 uses hyphens
	 * (de-DE, en-US). An empty value falls back to the site locale.
	 *
	 * @since 3.1.4
	 *
	 * @param  mixed $locale Locale or language tag.
	 * @return string        BCP 47 language tag.
	 */
	public static function sanitize_bcp47_language( $locale = '' ) {
		$locale = is_scalar( $locale ) ? trim( (string) $locale ) : '';
		if ( '' === $locale ) {
			$locale = (string) get_locale();
		}

		return str_replace( '_', '-', trim( $locale ) );
	}

	/**
	 * Normalize every inLanguage value in a schema graph to BCP 47.
	 *
	 * Runs once over the finished graph, immediately before it is encoded, so
	 * builders, saved meta, imported data and AI output are all covered. Only
	 * non-empty strings (or lists of strings) are rewritten; Language objects
	 * and empty values are left as they are — nothing is invented.
	 *
	 * @since 3.1.4
	 *
	 * @param  mixed $data Graph node, list of nodes, or any nested value.
	 * @return mixed       The same structure with hyphenated language tags.
	 */
	public static function normalize_in_language( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $data as $key => $value ) {
			if ( 'inLanguage' === $key ) {
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$data[ $key ] = self::sanitize_bcp47_language( $value );
					continue;
				}
				if ( is_array( $value ) && isset( $value[0] ) ) {
					foreach ( $value as $i => $tag ) {
						if ( is_string( $tag ) && '' !== trim( $tag ) ) {
							$data[ $key ][ $i ] = self::sanitize_bcp47_language( $tag );
						}
					}
					continue;
				}
			}

			if ( is_array( $value ) ) {
				$data[ $key ] = self::normalize_in_language( $value );
			}
		}

		return $data;
	}

	/**
	 * Whether a node is a rating carrying a negative ratingValue.
	 *
	 * @since 3.1.0
	 *
	 * @param  mixed $node Candidate rating object.
	 * @return bool
	 */
	private static function has_negative_rating_value( $node ) {
		// Zero is not a rating either (SEC-2c2): drop it like a negative value.
		return is_array( $node )
			&& isset( $node['ratingValue'] )
			&& is_numeric( $node['ratingValue'] )
			&& (float) $node['ratingValue'] <= 0;
	}

	/**
	 * Keep a rating node's ratingValue inside its own declared range.
	 *
	 * Only when the node states a numeric bestRating: the value is limited to
	 * worstRating (default 1) … bestRating, so "9 of 5" prints as 5 while a
	 * hand-typed "8 out of 10" is untouched. Nodes without bestRating are left
	 * alone. An in-range value is returned exactly as it was.
	 *
	 * @since 3.1.4
	 *
	 * @param mixed $node Graph node.
	 * @return mixed
	 */
	private static function clamp_rating_to_range( $node ) {
		if ( ! is_array( $node ) || ! isset( $node['ratingValue'], $node['bestRating'] )
			|| ! is_numeric( $node['ratingValue'] ) || ! is_numeric( $node['bestRating'] ) ) {
			return $node;
		}
		$best  = (float) $node['bestRating'];
		$worst = isset( $node['worstRating'] ) && is_numeric( $node['worstRating'] ) ? (float) $node['worstRating'] : 1.0;
		if ( $best <= 0 || $worst > $best ) {
			return $node;
		}
		$value = (float) $node['ratingValue'];
		if ( $value > $best ) {
			$node['ratingValue'] = $node['bestRating'];
		} elseif ( $value < $worst ) {
			$node['ratingValue'] = isset( $node['worstRating'] ) ? $node['worstRating'] : 1;
		}

		return $node;
	}

	/*
	|--------------------------------------------------------------------------
	| Author (Person) schema — privacy-safe url, @id and name.
	|--------------------------------------------------------------------------
	|
	| WordPress author archives live at /author/{user_nicename}/, and the
	| nicename is derived from the login, so the archive URL usually reveals
	| the username — and many sites redirect author archives to the homepage.
	| These helpers decide what an auto-generated author Person may publish.
	*/

	/**
	 * Per-request cache of resolved author URLs, keyed by user ID.
	 *
	 * @var array<int, string>
	 */
	private static $author_url_cache = [];

	/**
	 * Per-request cache of slug → WP_User|false lookups.
	 *
	 * @var array<string, \WP_User|false>
	 */
	private static $author_slug_cache = [];

	/**
	 * Privacy-safe URL for an auto-generated author Person.
	 *
	 * Resolution order (C1.1: the author's page on this site first):
	 *  1. The author archive (get_author_posts_url()), only when archives are
	 *     allowed (see author_archives_enabled()) and the author has a
	 *     published public post; a slug that is the login is accepted too
	 *     (C1.2, filter rtrs_schema_author_archive_allow_login_slug). The Website then goes to sameAs
	 *     (get_author_same_as()).
	 *  2. Otherwise the author's profile website (user_url), when it is a valid
	 *     http(s) URL other than the site homepage.
	 *  3. Otherwise '' — callers omit `url`. The homepage is never used.
	 *
	 * Filter `rtrs_schema_author_url` runs last:
	 *   apply_filters( 'rtrs_schema_author_url', string $url, int $user_id, array $context )
	 *   $context = [ 'profile_url' => string, 'archive_url' => string ] (the
	 *   candidates that passed the checks above, '' when rejected).
	 * Return '' to omit the url, or a replacement URL. A changed value is
	 * re-validated: it must be http(s), must not be the homepage, must not
	 * be an author archive URL that exposes a login-equivalent slug, and an
	 * on-site URL must not contain this author's login-equivalent slug in
	 * its path or author_name query — otherwise the url is omitted.
	 *
	 * @since 3.1.4
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return string Safe URL, or '' when none.
	 */
	public static function get_author_schema_url( $user_id ) {
		$user_id = absint( $user_id );
		if ( isset( self::$author_url_cache[ $user_id ] ) ) {
			return self::$author_url_cache[ $user_id ];
		}

		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return '';
		}

		$profile = self::validate_author_url( $user->user_url );
		if ( '' !== $profile && self::is_home_url( $profile ) ) {
			$profile = '';
		}

		// C1.1: the author's archive (their page on this site) first; the Website then goes to sameAs.
		$archive = '';
		if ( self::author_archives_enabled( $user_id ) && self::author_has_public_posts( $user_id ) ) {
			$candidate = self::validate_author_url( get_author_posts_url( $user_id ) );
			// C1.2: an archive whose slug is the login is used too (the archive page already shows that slug);
			// filter rtrs_schema_author_archive_allow_login_slug returning false keeps the old refusal.
			if ( '' !== $candidate && ! self::is_home_url( $candidate ) && ( self::author_archive_url_is_safe( $candidate, $user ) || self::allow_login_slug_archive( $user_id ) ) ) {
				$archive = $candidate;
			}
		}

		$url      = '' !== $archive ? $archive : $profile;
		$filtered = apply_filters(
			'rtrs_schema_author_url',
			$url,
			$user_id,
			[
				'profile_url' => $profile,
				'archive_url' => $archive,
			]
		);

		if ( $filtered !== $url ) {
			$url = self::validate_author_url( $filtered );
			if ( '' !== $url ) {
				$owner     = self::find_author_by_archive_url( $url );
				$same_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
				if ( self::is_home_url( $url )
					|| ( $owner && ! self::author_archive_url_is_safe( $url, $owner ) )
					// Any on-site URL (author feed, ?author_name=…) must not reveal this author's login.
					|| ( $same_host && ! self::author_archive_url_is_safe( $url, $user ) )
				) {
					$url = '';
				}
			}
		}

		self::$author_url_cache[ $user_id ] = $url;

		return $url;
	}

	/**
	 * Option key (in rtrs_schema_post_types_settings) of the "Use author
	 * archive URLs in schema" setting; on by default (C1).
	 */
	const AUTHOR_ARCHIVE_SETTING = 'author_archive_urls';

	/**
	 * Whether author archive URLs may be used in author schema (post authors
	 * and registered review authors).
	 *
	 * On unless the site owner turned "Use author archive URLs in schema"
	 * (Schema → Post Types) off: on only for '' or no value (never saved, the
	 * default) or 'yes'; its switch stores 'no' when turned off, and any other
	 * stored value counts as off too. get_author_schema_url() also needs the
	 * author to have published posts of a public post type. The SEO plugins
	 * that disable (redirect) author archives, and an author's own opt-out,
	 * still win (C1.1: a site-wide noindex no longer blocks it), verified
	 * against their source:
	 *  - Yoast SEO: wpseo_titles['disable-author'], and the author's own
	 *    wpseo_noindex_author user meta ('on').
	 *  - Rank Math: rank-math-options-titles['disable_author_archives'] ('on'),
	 *    and noindex in the author's own rank_math_robots user meta.
	 *  - All in One SEO: searchAppearance.archives.author.show.
	 *  - SEOPress: seopress_titles_option_name['seopress_titles_archives_author_disable'].
	 * An archive whose slug is the login is used too (C1.2; filter
	 * rtrs_schema_author_archive_allow_login_slug, see get_author_schema_url()).
	 *
	 * Filter `rtrs_author_archives_enabled`:
	 *   apply_filters( 'rtrs_author_archives_enabled', bool $enabled, int $user_id )
	 *   $enabled: the setting, combined with the SEO plugins above. Only a
	 *   strict true return enables the archive URL.
	 *
	 * @since 3.1.4
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return bool
	 */
	public static function author_archives_enabled( $user_id = 0 ) {
		$settings = get_option( 'rtrs_schema_post_types_settings', [] );
		$stored   = is_array( $settings ) && isset( $settings[ self::AUTHOR_ARCHIVE_SETTING ] ) ? $settings[ self::AUTHOR_ARCHIVE_SETTING ] : '';
		// On only for the default (never saved: '' or no value) or 'yes'; any other stored value is off.
		$enabled = in_array( $stored, [ '', 'yes' ], true ) && self::seo_plugin_author_archives_public( absint( $user_id ) );

		return true === apply_filters( 'rtrs_author_archives_enabled', $enabled, absint( $user_id ) );
	}

	/**
	 * Whether the active SEO plugins leave author archives on and indexable
	 * (see author_archives_enabled() for the settings read).
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return bool
	 */
	private static function seo_plugin_author_archives_public( $user_id ) {
		$on = static function ( $value ) {
			return in_array( $value, [ 'on', 'true', '1', 1, true ], true );
		};
		$meta = static function ( $key ) use ( $user_id ) {
			return $user_id && function_exists( 'get_user_meta' ) ? get_user_meta( $user_id, $key, true ) : '';
		};

		// C1.1: a site-wide noindex of author archives no longer blocks the archive; a disabled
		// archive and the author's own opt-out still do.
		if ( defined( 'WPSEO_VERSION' ) ) {
			$titles = get_option( 'wpseo_titles' );
			if ( is_array( $titles ) && ! empty( $titles['disable-author'] ) ) {
				return false;
			}
			// The author's own "do not show my archive in search results" (Yoast user profile).
			if ( 'on' === $meta( 'wpseo_noindex_author' ) ) {
				return false;
			}
		}

		if ( class_exists( 'RankMath' ) ) {
			$titles = get_option( 'rank-math-options-titles' );
			if ( is_array( $titles ) && $on( $titles['disable_author_archives'] ?? 'off' ) ) {
				return false;
			}
			// The author's own robots setting (Rank Math user profile).
			if ( in_array( 'noindex', (array) $meta( 'rank_math_robots' ), true ) ) {
				return false;
			}
		}

		if ( function_exists( 'aioseo' ) && defined( 'AIOSEO_VERSION' ) ) {
			try {
				// AIOSEO's options object tracks the path being read: read through the full chain.
				if ( ! aioseo()->options->searchAppearance->archives->author->show ) {
					return false;
				}
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$titles = get_option( 'seopress_titles_option_name' );
			if ( is_array( $titles ) && ! empty( $titles['seopress_titles_archives_author_disable'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Stable, opaque @id for an author Person.
	 *
	 * A keyed hash (wp_hash, site salts) of the user ID under the site home
	 * URL: deterministic for the site, unique per author, and it reveals
	 * neither the login, the nicename, the archive URL nor the numeric ID.
	 *
	 * @since 3.1.4
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return string
	 */
	public static function get_author_schema_id( $user_id ) {
		return trailingslashit( home_url() ) . '#person-' . wp_hash( 'rtrs-author-' . absint( $user_id ) );
	}

	/**
	 * Privacy-safe display name for an auto-generated author Person.
	 *
	 * display_name is used unless it is login-equivalent (the login — the
	 * WordPress default — a slug of it, or the nicename) or an email address
	 * (D14). Then: "first last" if set and safe, else nickname if safe, else ''
	 * (callers omit the author Person).
	 *
	 * @since 3.1.4
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return string
	 */
	public static function get_author_schema_name( $user_id ) {
		$user = get_userdata( absint( $user_id ) );
		if ( ! $user ) {
			return '';
		}

		foreach ( [ $user->display_name, trim( (string) $user->first_name ) . ' ' . trim( (string) $user->last_name ), $user->nickname ] as $candidate ) {
			$name = trim( wp_strip_all_tags( (string) $candidate ) );
			if ( '' !== $name && ! self::is_user_login_like( $name, $user ) ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * Whether a name reveals the user's login or an email address:
	 * login-equivalent to the login or to the nicename (the author-archive
	 * slug), or email-like (D14).
	 *
	 * @param string   $name Name.
	 * @param \WP_User $user User.
	 * @return bool
	 */
	private static function is_user_login_like( $name, $user ) {
		return self::is_email_like( $name )
			|| self::is_login_equivalent( $name, (string) $user->user_login )
			|| self::is_login_equivalent( $name, (string) $user->user_nicename );
	}

	/**
	 * Whether a name is (or contains) an email address: a valid address, or
	 * any "@" followed by a domain (D14, Developer 2026-11-17: never printed as
	 * an author name; it falls back like a login).
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function is_email_like( $name ) {
		$name = trim( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) );

		return '' !== $name && ( ( function_exists( 'is_email' ) && false !== is_email( $name ) ) || 1 === preg_match( '/@\s*[^\s@]+\.[^\s@]+/u', $name ) );
	}

	/**
	 * Auto-generated author Person node, or [] when no safe name exists.
	 *
	 * Key order matches the previous builders: @type, @id, url, name.
	 *
	 * @since 3.1.4
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return array
	 */
	public static function get_author_person( $user_id ) {
		$name = self::get_author_schema_name( $user_id );
		if ( '' === $name ) {
			return [];
		}

		$person = [
			'@type' => 'Person',
			'@id'   => self::get_author_schema_id( $user_id ),
		];

		$url = self::get_author_schema_url( $user_id );
		if ( '' !== $url ) {
			$person['url'] = $url;
		}
		$person['name'] = $name;
		$same_as        = self::get_author_same_as( $user_id );
		if ( $same_as ) {
			$person['sameAs'] = $same_as;
		}

		return $person;
	}

	/**
	 * The author's Website (profile field) for sameAs, when the schema url is
	 * another page (e.g. the author archive chosen by rtrs_schema_author_url):
	 * the same validation as the url, never the home URL, never a copy of the
	 * url.
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return string[]
	 */
	public static function get_author_same_as( $user_id ) {
		$user = $user_id ? get_userdata( absint( $user_id ) ) : false;
		if ( ! $user ) {
			return [];
		}
		$profile = self::validate_author_url( $user->user_url );
		$url     = self::get_author_schema_url( $user_id );
		$archive = self::validate_author_url( get_author_posts_url( $user->ID ) );
		// Only when the url is this author's own archive: a url the rtrs_schema_author_url filter set to another page (e.g. to hide the Website) never brings the Website back.
		$same_as = ( '' === $profile || '' === $url || '' === $archive || self::is_home_url( $profile ) || untrailingslashit( $url ) !== untrailingslashit( $archive ) || untrailingslashit( $profile ) === untrailingslashit( $url ) ) ? [] : [ $profile ];

		/**
		 * The sameAs list of an auto-generated author Person.
		 *
		 * @param string[] $same_as The Website, when the url is the author archive; else [].
		 * @param int      $user_id Author user ID.
		 */
		$filtered = apply_filters( 'rtrs_schema_author_same_as', $same_as, (int) $user->ID );
		$out      = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $item ) {
			$item = is_string( $item ) ? self::validate_author_url( $item ) : '';
			if ( '' !== $item && ! self::is_home_url( $item ) && untrailingslashit( $item ) !== untrailingslashit( $url ) && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * Whether the user has published posts of a public post type (an author
	 * archive of a user without any is not a public author page: WordPress
	 * hides such users, WooCommerce redirects customers' archives, Yoast
	 * noindexes them by default).
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	private static function author_has_public_posts( $user_id ) {
		if ( ! function_exists( 'count_user_posts' ) || ! function_exists( 'get_post_types' ) ) {
			return false;
		}
		$types = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );

		return $types && (int) count_user_posts( absint( $user_id ), $types, true ) > 0;
	}

	/**
	 * Privacy-safe author name for a review / comment in schema.
	 *
	 *  - A review marked anonymous (rt_anonymous) is "Anonymous", as on the site.
	 *  - A registered reviewer whose comment name is their login (or a
	 *    login-equivalent slug) or an email address gets
	 *    get_author_schema_name(), else "Anonymous"; a review whose account was
	 *    deleted is "Anonymous".
	 *  - A guest whose name is an email address is "Anonymous" (D14).
	 *  - Otherwise the comment's name, as plain text ("Anonymous" when empty).
	 * A commenter's (guest) URL is never part of review schema; a registered
	 * reviewer's URL comes from get_review_author_url().
	 *
	 * @since 3.1.4
	 *
	 * @param \WP_Comment|int $comment Review comment or its ID.
	 *
	 * @return string
	 */
	public static function get_review_author_name( $comment ) {
		$comment   = get_comment( $comment );
		$anonymous = __( 'Anonymous', 'review-schema' );
		if ( ! $comment instanceof \WP_Comment ) {
			return $anonymous;
		}
		if ( get_comment_meta( (int) $comment->comment_ID, 'rt_anonymous', true ) ) {
			return $anonymous;
		}

		$name = trim( wp_strip_all_tags( (string) $comment->comment_author ) );
		if ( (int) $comment->user_id > 0 ) {
			$user = get_userdata( (int) $comment->user_id );
			if ( ! $user ) {
				return $anonymous; // Deleted account: the stored name may be its old login.
			}
			// Compared decoded too: an entity-encoded login ("logi&#110;") is still the login.
			if ( self::is_email_like( $name ) || self::is_login_equivalent( $name, $user->user_login ) || self::is_login_equivalent( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ), $user->user_login ) ) {
				$name = self::get_author_schema_name( $user->ID );
			}
		} elseif ( self::is_email_like( $name ) ) {
			$name = ''; // A guest who typed an email address as the name (D14).
		}

		return '' !== $name ? $name : $anonymous;
	}

	/**
	 * Privacy-safe URL for a review / comment author in schema, or ''.
	 *
	 * Only for a registered reviewer whose account exists, whose review is not
	 * anonymous and who has a safe name (get_review_author_name() is not
	 * "Anonymous"): get_author_schema_url() — the author archive first (when
	 * allowed and with a published public post; a login slug too, unless
	 * rtrs_schema_author_archive_allow_login_slug returns false), else the
	 * profile website. Guests (their comment URL is
	 * never used), anonymous reviews and deleted accounts get ''.
	 *
	 * @param \WP_Comment|int $comment Review comment or its ID.
	 *
	 * @return string
	 */
	public static function get_review_author_url( $comment ) {
		$comment = get_comment( $comment );
		if ( ! $comment instanceof \WP_Comment || (int) $comment->user_id < 1 ) {
			return '';
		}
		if ( get_comment_meta( (int) $comment->comment_ID, 'rt_anonymous', true ) || ! get_userdata( (int) $comment->user_id ) ) {
			return '';
		}
		if ( __( 'Anonymous', 'review-schema' ) === self::get_review_author_name( $comment ) ) {
			return '';
		}

		return self::get_author_schema_url( (int) $comment->user_id );
	}

	/**
	 * Review author Person for schema: the privacy-safe name and, when one is
	 * eligible, the url (get_review_author_url()); no url property otherwise.
	 *
	 * @param \WP_Comment|int $comment Review comment or its ID.
	 *
	 * @return array
	 */
	public static function get_review_author_person( $comment ) {
		$person = [
			'@type' => 'Person',
			'name'  => self::get_review_author_name( $comment ),
		];
		$url    = self::get_review_author_url( $comment );
		if ( '' !== $url ) {
			$person['url'] = $url;
		}

		return $person;
	}

	/**
	 * Make previously generated author Persons in a graph privacy-safe.
	 *
	 * Only nodes carrying the plugin's own generated signature are touched:
	 * a `url` that is exactly some user's author archive URL, and/or an `@id`
	 * of the form "{that archive URL}#person" or "#person-{slug}". For those,
	 * the archive url is re-resolved with get_author_schema_url() (or
	 * removed), the @id becomes get_author_schema_id(), and a name equal to
	 * the login is replaced with get_author_schema_name() — the node is
	 * dropped when no safe name exists. Everything else (custom URLs, other
	 * @ids, other properties) is left as is. Returns a new structure; it
	 * never writes storage.
	 *
	 * @since 3.1.4
	 *
	 * With a post ID (a flat list of AI graph nodes), the post's own author
	 * and review authors are also made safe from WordPress data
	 * (Rtrs\AI\AiSchemaAuthor::apply()).
	 *
	 * @param mixed $data    Graph node, list of nodes, or any nested value.
	 * @param int   $post_id Post ID of an AI graph, or 0.
	 *
	 * @return mixed
	 */
	public static function sanitize_author_nodes( $data, $post_id = 0 ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		if ( $post_id > 0 ) {
			$data = \Rtrs\AI\AiSchemaAuthor::apply( self::sanitize_author_nodes( $data ), $post_id );
			return $data;
		}

		$is_list = array_keys( $data ) === range( 0, count( $data ) - 1 );
		$dropped = false;

		foreach ( $data as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			$value = self::sanitize_author_nodes( $value );

			if ( in_array( 'Person', (array) ( $value['@type'] ?? [] ), true ) ) {
				$value = self::sanitize_generated_person( $value );
				if ( null === $value ) {
					unset( $data[ $key ] );
					$dropped = true;
					continue;
				}
			}

			$data[ $key ] = $value;
		}

		return ( $is_list && $dropped ) ? array_values( $data ) : $data;
	}

	/**
	 * Sanitize one Person node if it carries the generated signature.
	 *
	 * @param array $person Person node.
	 *
	 * @return array|null Sanitized node, unchanged node, or null to drop it.
	 */
	private static function sanitize_generated_person( array $person ) {
		$owner          = null;
		$url_generated  = false;
		$id_generated   = false;

		if ( isset( $person['url'] ) && is_string( $person['url'] ) ) {
			$owner         = self::find_author_by_archive_url( $person['url'] );
			$url_generated = (bool) $owner;
		}

		if ( isset( $person['@id'] ) && is_string( $person['@id'] ) && false !== strpos( $person['@id'], '#' ) ) {
			list( $base, $fragment ) = explode( '#', $person['@id'], 2 );
			if ( preg_match( '/^person(-[a-z0-9_%-]*)?$/', $fragment ) ) {
				$id_owner = self::find_author_by_archive_url( $base );
				if ( $id_owner && ( ! $owner || (int) $owner->ID === (int) $id_owner->ID ) ) {
					$owner        = $id_owner;
					$id_generated = true;
				}
			}
		}

		if ( ! $owner ) {
			return $person;
		}

		if ( $id_generated ) {
			$person['@id'] = self::get_author_schema_id( $owner->ID );
		}

		if ( $url_generated ) {
			$url = self::get_author_schema_url( $owner->ID );
			if ( '' !== $url ) {
				$person['url'] = $url;
			} else {
				unset( $person['url'] );
			}
		}

		if ( isset( $person['name'] ) && is_string( $person['name'] )
			&& ( strtolower( trim( $person['name'] ) ) === strtolower( trim( (string) $owner->user_login ) ) || self::is_email_like( $person['name'] ) )
		) {
			$name = self::get_author_schema_name( $owner->ID );
			if ( '' === $name ) {
				return null;
			}
			$person['name'] = $name;
		}

		return $person;
	}

	/**
	 * The user whose author archive URL this is, or null.
	 *
	 * Matches only when the URL (ignoring query, fragment, trailing slash and
	 * case) equals get_author_posts_url() of the user its last path segment
	 * names — so arbitrary URLs never match.
	 *
	 * @param string $url URL.
	 *
	 * @return \WP_User|null
	 */
	private static function find_author_by_archive_url( $url ) {
		$base = preg_replace( '/[?#].*$/s', '', trim( (string) $url ) );
		$path = trim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return null;
		}

		$segments = explode( '/', $path );
		$slug     = strtolower( rawurldecode( (string) end( $segments ) ) );
		if ( '' === $slug ) {
			return null;
		}

		if ( ! array_key_exists( $slug, self::$author_slug_cache ) ) {
			$found                            = get_user_by( 'slug', $slug );
			self::$author_slug_cache[ $slug ] = $found ? $found : false;
		}

		$user = self::$author_slug_cache[ $slug ];
		if ( ! $user ) {
			return null;
		}

		$archive = strtolower( untrailingslashit( (string) get_author_posts_url( $user->ID ) ) );

		return strtolower( untrailingslashit( $base ) ) === $archive ? $user : null;
	}

	/**
	 * Whether the author's own archive may be the schema url although its slug
	 * is the login or a login-equivalent (C1.2): the archive page already
	 * shows that slug publicly, so the schema reveals nothing new.
	 *
	 * Filter `rtrs_schema_author_archive_allow_login_slug`:
	 *   apply_filters( 'rtrs_schema_author_archive_allow_login_slug', bool $allow, int $user_id )
	 *   Default true. Only a strict true allows it; return false for the
	 *   earlier behaviour (no url from such an archive).
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return bool
	 */
	private static function allow_login_slug_archive( $user_id ) {
		return true === apply_filters( 'rtrs_schema_author_archive_allow_login_slug', true, absint( $user_id ) );
	}

	/**
	 * Whether an archive URL avoids exposing the login.
	 *
	 * Unsafe when any path segment, or an author_name query value, is the
	 * login or a login-equivalent slug (see is_login_equivalent()).
	 *
	 * @param string   $url  Archive URL.
	 * @param \WP_User $user Author.
	 *
	 * @return bool
	 */
	private static function author_archive_url_is_safe( $url, $user ) {
		$login = (string) $user->user_login;
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );

		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( '' !== $segment && self::is_login_equivalent( rawurldecode( $segment ), $login ) ) {
				return false;
			}
		}

		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $args );
			if ( isset( $args['author_name'] ) && is_string( $args['author_name'] ) && self::is_login_equivalent( $args['author_name'], $login ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a value is the login or a login-equivalent normalized form.
	 *
	 * Compares case-insensitively against the login, sanitize_title() and
	 * sanitize_user( strict ) forms and the 50-char nicename WordPress
	 * derives, including WordPress's "-2" style collision suffixes. Word
	 * separators (space, "_", ".", "-") are treated as equal, so
	 * "john-smith" matches the login "john_smith".
	 *
	 * @param string $value Value to test.
	 * @param string $login User login.
	 *
	 * @return bool
	 */
	private static function is_login_equivalent( $value, $login ) {
		$value = strtolower( trim( (string) $value ) );
		$login = strtolower( trim( (string) $login ) );
		if ( '' === $value || '' === $login ) {
			return false;
		}

		$sep   = static fn( $s ) => trim( (string) preg_replace( '/[\s._\-]+/u', '-', $s ), '-' );
		$forms = [
			$login,
			strtolower( sanitize_title( $login ) ),
			strtolower( sanitize_user( $login, true ) ),
			strtolower( sanitize_title( sanitize_user( $login, true ) ) ),
			strtolower( mb_substr( sanitize_title( $login ), 0, 50 ) ),
		];
		$forms = array_unique( array_filter( array_merge( $forms, array_map( $sep, $forms ) ) ) );

		foreach ( array_unique( array_filter( [ $value, strtolower( sanitize_title( $value ) ), $sep( $value ), $sep( strtolower( sanitize_title( $value ) ) ) ] ) ) as $candidate ) {
			foreach ( $forms as $form ) {
				if ( $candidate === $form || preg_match( '/^' . preg_quote( $form, '/' ) . '-\d+$/', $candidate ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Validate an author URL: http(s) with a host, no whitespace or control
	 * characters; returned via esc_url_raw(). No network access.
	 *
	 * @param mixed $url Candidate URL.
	 *
	 * @return string Clean URL, or ''.
	 */
	private static function validate_author_url( $url ) {
		if ( ! is_string( $url ) ) {
			return '';
		}

		$url = trim( $url );
		if ( '' === $url || preg_match( '/[\s\x00-\x1F\x7F<>"\\\\]/', $url ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
			return '';
		}

		return (string) esc_url_raw( $url, [ 'http', 'https' ] );
	}

	/**
	 * Whether a URL is the site homepage (home or site URL).
	 *
	 * @param string $url URL.
	 *
	 * @return bool
	 */
	private static function is_home_url( $url ) {
		$normalize = static function ( $value ) {
			return strtolower( untrailingslashit( preg_replace( '/[?#].*$/s', '', (string) $value ) ) );
		};

		$url = $normalize( $url );

		return $url === $normalize( home_url( '/' ) ) || $url === $normalize( site_url( '/' ) );
	}
}
