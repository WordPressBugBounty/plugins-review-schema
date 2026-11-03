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
	 * Find the index of a schema entry by its @type value.
	 * Supports both string and array @type values.
	 *
	 * @param  array  $schemaOutput Schema output to search.
	 * @param  string $type         The @type value to find.
	 *
	 * @return int|false Index if found, false otherwise.
	 */
	public static function find_schema_index_by_type( array $schemaOutput, string $type ) {
		foreach ( $schemaOutput as $index => $schema ) {
			if ( in_array( $type, (array) ( $schema['@type'] ?? [] ), true ) ) {
				return $index;
			}
		}
		return false;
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
	 * Resolution order:
	 *  1. The author's profile website (user_url), when it is a valid http(s)
	 *     URL other than the site homepage.
	 *  2. The author archive (get_author_posts_url()), only when archives are
	 *     known to be enabled (see author_archives_enabled()) AND no path
	 *     segment of the URL is the login or a login-equivalent slug.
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

		$archive = '';
		if ( '' === $profile && self::author_archives_enabled( $user_id ) ) {
			$candidate = self::validate_author_url( get_author_posts_url( $user_id ) );
			if ( '' !== $candidate && ! self::is_home_url( $candidate ) && self::author_archive_url_is_safe( $candidate, $user ) ) {
				$archive = $candidate;
			}
		}

		$url      = '' !== $profile ? $profile : $archive;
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
	 * Whether author archives are known to be enabled on this site.
	 *
	 * WordPress core has no such setting, so this reads the SEO plugins that
	 * can disable (redirect) author archives, verified against their source:
	 *  - Yoast SEO: wpseo_titles['disable-author'] (bool, default false).
	 *  - Rank Math: rank-math-options-titles['disable_author_archives']
	 *    ('on' / 'off', default 'off').
	 * Any of them disabling archives wins. With neither active the state is
	 * unknown (null), which counts as not enabled.
	 *
	 * Filter `rtrs_author_archives_enabled`:
	 *   apply_filters( 'rtrs_author_archives_enabled', bool|null $enabled, int $user_id )
	 *   $enabled is true / false when detected, null when unknown. Only a
	 *   strict true return enables the archive URL.
	 *
	 * @since 3.1.4
	 *
	 * @param int $user_id Author user ID.
	 *
	 * @return bool
	 */
	public static function author_archives_enabled( $user_id = 0 ) {
		$enabled = null;

		if ( defined( 'WPSEO_VERSION' ) ) {
			$titles  = get_option( 'wpseo_titles' );
			$enabled = ! ( is_array( $titles ) && ! empty( $titles['disable-author'] ) );
		}

		if ( class_exists( 'RankMath' ) ) {
			$titles      = get_option( 'rank-math-options-titles' );
			$value       = is_array( $titles ) && isset( $titles['disable_author_archives'] ) ? $titles['disable_author_archives'] : 'off';
			$rm_disabled = in_array( $value, [ 'on', 'true', '1', 1, true ], true );
			$enabled     = ( false === $enabled || $rm_disabled ) ? false : true;
		}

		return true === apply_filters( 'rtrs_author_archives_enabled', $enabled, absint( $user_id ) );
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
	 * display_name is used unless it equals the login (WordPress's default).
	 * Then: "first last" if set and not login-equivalent, else nickname if
	 * not login-equivalent, else '' (callers omit the author Person).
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

		$login   = (string) $user->user_login;
		$display = trim( wp_strip_all_tags( (string) $user->display_name ) );
		if ( '' !== $display && strtolower( $display ) !== strtolower( trim( $login ) ) ) {
			return $display;
		}

		$full = trim( wp_strip_all_tags( trim( (string) $user->first_name ) . ' ' . trim( (string) $user->last_name ) ) );
		if ( '' !== $full && ! self::is_login_equivalent( $full, $login ) ) {
			return $full;
		}

		$nickname = trim( wp_strip_all_tags( (string) $user->nickname ) );
		if ( '' !== $nickname && ! self::is_login_equivalent( $nickname, $login ) ) {
			return $nickname;
		}

		return '';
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
	 * @param mixed $data Graph node, list of nodes, or any nested value.
	 *
	 * @return mixed
	 */
	public static function sanitize_author_nodes( $data ) {
		if ( ! is_array( $data ) ) {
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
			&& strtolower( trim( $person['name'] ) ) === strtolower( trim( (string) $owner->user_login ) )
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
	 * derives, including WordPress's "-2" style collision suffixes.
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

		$forms = array_unique(
			array_filter(
				[
					$login,
					strtolower( sanitize_title( $login ) ),
					strtolower( sanitize_user( $login, true ) ),
					strtolower( sanitize_title( sanitize_user( $login, true ) ) ),
					strtolower( mb_substr( sanitize_title( $login ), 0, 50 ) ),
				]
			)
		);

		foreach ( array_unique( [ $value, strtolower( sanitize_title( $value ) ) ] ) as $candidate ) {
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
