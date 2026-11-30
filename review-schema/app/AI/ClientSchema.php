<?php
/**
 * MCP-first schema: the MCP client (e.g. Claude) writes the JSON-LD, the
 * plugin gives the context and validates, protects and saves the result.
 *
 * @package Rtrs\AI
 */

namespace Rtrs\AI;

use Rtrs\Helpers\ProtectedPost;
use Rtrs\Modules\Schema\Helpers\PrintedSchema;
use Rtrs\Modules\Schema\Helpers\SchemaEvaluation;
use Rtrs\Modules\Schema\Helpers\SchemaFns;
use Rtrs\Modules\Schema\Hooks\FaqPageFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Context for the client and the cleaning of client-written schema. No AI
 * provider is involved. Saved client schema goes into the same AI schema
 * storage (RestApi::persist_content_schemas()), so the generated-schema
 * priority, View / Edit / Delete and update-saved-schema work unchanged.
 */
class ClientSchema {

	/**
	 * Audit marker: who wrote the saved AI schema ("client" = an MCP client).
	 */
	const SOURCE_META_KEY = '_aise_schema_source';

	/**
	 * Most characters of post content in the context.
	 */
	const MAX_CONTENT_CHARS = 20000;

	/**
	 * Most schema nodes a client may save.
	 */
	const MAX_NODES = 20;

	/**
	 * Most bytes (JSON) a client may save.
	 */
	const MAX_BYTES = 102400;

	/**
	 * Deepest nesting a client may save.
	 */
	const MAX_DEPTH = 8;

	/**
	 * Longest string value.
	 */
	const MAX_STRING = 5000;

	/**
	 * Properties whose values must be URLs.
	 */
	const URL_KEYS = [ 'url', 'contentUrl', 'embedUrl', 'thumbnailUrl', 'sameAs', 'logo', 'image', 'downloadUrl', 'installUrl', 'applicationUrl', 'item' ];

	/**
	 * Most schema types per post (one primary plus secondary types).
	 */
	const MAX_TYPES = 5;

	/**
	 * Article-family types: two of them together get a (non-blocking) warning.
	 */
	const ARTICLE_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle' ];

	/**
	 * How the types were chosen (save-client-schema classification.source).
	 */
	const CLASSIFICATION_SOURCES = [ 'settings', 'suggested', 'combined' ];

	/**
	 * Longest reason per type (plain text).
	 */
	const MAX_REASON = 200;

	/**
	 * Root types never written by the client: FAQ has its own tool (save-faq),
	 * site-wide nodes are built from settings.
	 */
	const EXCLUDED_TYPES = [ 'FAQPage', 'Person', 'WebPage', 'WebSite', 'BreadcrumbList', 'Organization', 'LocalBusiness' ];

	/**
	 * Root @types a client may save: the AI panel's types, without the excluded
	 * ones, and without Pro types while Pro is not active.
	 *
	 * @return string[]
	 */
	public static function allowed_types() {
		$types = array_values( array_unique( array_column( AIInit::getSchemaTypeOptions(), 'value' ) ) );
		if ( ! function_exists( 'rtrsp' ) ) {
			$types = array_diff( $types, (array) apply_filters( 'rtrs_ai_pro_gated_types', AIInit::getProSchemaTypes() ) );
		}

		return array_values( array_diff( $types, self::EXCLUDED_TYPES, [ 'auto_detect' ] ) );
	}

	/**
	 * Everything the client needs to write the post's schema.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string[] $types Types to give rules for (default: what prints now, else Article).
	 * @return array
	 */
	public static function context( \WP_Post $post, array $types = [] ) {
		$permalink = (string) get_permalink( $post );
		$author    = SchemaFns::get_author_person( (int) $post->post_author );
		$image     = AiSchemaImage::featured_image( $post->ID );
		$text      = ArticleBodySync::get_plain_text( $post, true );
		$capped    = self::cap_text( $text );
		$printed   = SchemaEvaluation::for_post( $post->ID );
		$allowed   = self::allowed_types();

		if ( ! $types ) {
			foreach ( PrintedSchema::post_nodes( $printed['graph'] ) as $node ) {
				foreach ( (array) ( $node['@type'] ?? [] ) as $type ) {
					if ( in_array( $type, $allowed, true ) ) {
						$types[] = $type;
					}
				}
			}
		}
		$hints = self::type_hints( $post, $printed );
		if ( ! $types ) {
			$types = array_column( $hints, 'type' );
		}
		$types = array_slice( array_values( array_unique( $types ? $types : [ 'Article' ] ) ), 0, 5 );

		return [
			'post'           => [
				'title'          => wp_strip_all_tags( get_the_title( $post ) ),
				'url'            => $permalink,
				'post_type'      => (string) $post->post_type,
				'status'         => (string) $post->post_status,
				'date_published' => (string) get_post_time( 'c', true, $post ),
				'date_modified'  => (string) get_post_modified_time( 'c', true, $post ),
				'excerpt'        => ProtectedPost::is_protected( $post ) ? '' : wp_strip_all_tags( (string) $post->post_excerpt ),
				'language'       => SchemaFns::sanitize_bcp47_language( get_locale() ),
			],
			'author'         => $author ? $author : null,
			'featured_image' => $image,
			'content'        => [
				'text'      => $capped['text'],
				'truncated' => $capped['truncated'],
				'note'      => __( 'Plain text of the post content (shortcodes and HTML removed). Reviews and reviewer names are never included.', 'review-schema' ),
			],
			'printed_source' => $printed['source'],
			'printed_schema' => PrintedSchema::post_nodes( $printed['graph'] ),
			'type_hints'     => $hints,
			'classification' => self::classification_context( $post ),
			'rules'          => self::rules( $types, $permalink ),
			'how_to'         => self::how_to(),
		];
	}

	/**
	 * What the client does with the context.
	 *
	 * @return string
	 */
	public static function how_to() {
		return __( 'You (the AI app) choose the schema type from the content and the type_hints, write the JSON-LD, show it to the user, then save it with schemaengine-save-client-schema. Follow the rules; the plugin sets author, dates, URL, @id, mainEntityOfPage and the featured image itself.', 'review-schema' );
	}

	/**
	 * "{Type} needs SchemaEngine AI Pro." for a Pro type while Pro is not
	 * active; '' otherwise.
	 *
	 * @param string $type Schema type.
	 * @return string
	 */
	public static function pro_note( $type ) {
		if ( function_exists( 'rtrsp' ) || ! is_string( $type ) ) {
			return '';
		}
		foreach ( (array) apply_filters( 'rtrs_ai_pro_gated_types', AIInit::getProSchemaTypes() ) as $pro ) {
			if ( is_string( $pro ) && 'auto_detect' !== $pro && 0 === strcasecmp( $pro, $type ) ) {
				/* translators: %s: schema type, e.g. Recipe. */
				return sprintf( __( '%s needs SchemaEngine AI Pro.', 'review-schema' ), $pro );
			}
		}

		return '';
	}

	/**
	 * Schema type hints from the plugin's own data (no AI): the post type's
	 * schema setting, supported plugins (shop, course, event), the page's
	 * purpose (about / contact) and what prints now. Hints never force a type.
	 *
	 * @param \WP_Post $post    Post.
	 * @param array    $printed SchemaEvaluation::for_post() result.
	 * @return array[] Each { type, reason[, note] }.
	 */
	public static function type_hints( \WP_Post $post, array $printed ) {
		$hints = [];
		$add   = static function ( $type, $reason ) use ( &$hints ) {
			if ( ! is_string( $type ) || '' === $type || in_array( $type, self::EXCLUDED_TYPES, true ) ) {
				return;
			}
			if ( isset( $hints[ $type ] ) ) {
				// Several sources agree: one hint, every reason.
				$hints[ $type ]['reason'] .= ' ' . $reason;
				return;
			}
			$hints[ $type ] = [
				'type'   => $type,
				'reason' => $reason,
			];
			$note = self::pro_note( $type );
			if ( '' !== $note ) {
				$hints[ $type ]['note'] = $note;
			}
		};

		$config = SchemaFns::getPostTypeAutoSchemaConfig( $post->post_type );
		$key    = is_array( $config ) && isset( $config['schema_type'] ) && is_string( $config['schema_type'] ) ? $config['schema_type'] : '';
		if ( '' !== $key ) {
			/* translators: %s: post type label. */
			$add( AIInit::SNIPPET_TO_SCHEMA_TYPE[ $key ] ?? $key, sprintf( __( 'The schema settings set this type for %s.', 'review-schema' ), self::post_type_label( $post->post_type ) ) );
		}

		$sources = [
			'product'        => [ 'Product', __( 'WooCommerce product.', 'review-schema' ) ],
			'download'       => [ 'Product', __( 'Easy Digital Downloads product.', 'review-schema' ) ],
			'sc_product'     => [ 'Product', __( 'SureCart product.', 'review-schema' ) ],
			'courses'        => [ 'Course', __( 'Tutor LMS course.', 'review-schema' ) ],
			'lp_course'      => [ 'Course', __( 'LearnPress course.', 'review-schema' ) ],
			'course'         => [ 'Course', __( 'LifterLMS course.', 'review-schema' ) ],
			'academy_courses' => [ 'Course', __( 'Academy LMS course.', 'review-schema' ) ],
			'tribe_events'   => [ 'Event', __( 'The Events Calendar event.', 'review-schema' ) ],
		];
		if ( isset( $sources[ $post->post_type ] ) ) {
			$add( $sources[ $post->post_type ][0], $sources[ $post->post_type ][1] );
		}

		if ( 'page' === $post->post_type ) {
			$slug = strtolower( $post->post_name . ' ' . wp_strip_all_tags( $post->post_title ) );
			if ( preg_match( '/\babout\b/', $slug ) ) {
				$add( 'AboutPage', __( 'The page title or slug says "about".', 'review-schema' ) );
			} elseif ( preg_match( '/\bcontact\b/', $slug ) ) {
				$add( 'ContactPage', __( 'The page title or slug says "contact".', 'review-schema' ) );
			}
		}

		foreach ( PrintedSchema::post_nodes( $printed['graph'] ?? [] ) as $node ) {
			foreach ( (array) ( $node['@type'] ?? [] ) as $type ) {
				if ( is_string( $type ) && ! in_array( $type, [ 'WebPage', 'BreadcrumbList' ], true ) ) {
					/* translators: %s: printed source (ai, manual, automatic). */
					$add( $type, sprintf( __( 'The page prints this type now (%s schema).', 'review-schema' ), (string) ( $printed['source'] ?? '' ) ) );
				}
			}
		}

		if ( 'post' === $post->post_type && ! $hints ) {
			$add( 'Article', __( 'Blog posts are usually an Article (or BlogPosting / NewsArticle).', 'review-schema' ) );
		}

		return array_values( $hints );
	}

	/**
	 * The schema types set in the settings for the post: the post type's
	 * default type and, with Override on, the post's own "Rich snippet type"
	 * list (both may name Pro types; see pro_note()).
	 *
	 * @param \WP_Post $post Post.
	 * @return array[] Each { type, source: post_type_default | post_rich_snippet }.
	 */
	public static function settings_types( \WP_Post $post ) {
		$out  = [];
		$add  = static function ( $key, $source ) use ( &$out ) {
			$type = is_string( $key ) && '' !== $key ? ( AIInit::SNIPPET_TO_SCHEMA_TYPE[ $key ] ?? $key ) : '';
			if ( '' !== $type && ! in_array( $type, array_column( $out, 'type' ), true ) ) {
				$out[] = [
					'type'   => $type,
					'source' => $source,
				];
			}
		};
		$config = SchemaFns::getPostTypeAutoSchemaConfig( $post->post_type );
		$add( is_array( $config ) ? ( $config['schema_type'] ?? '' ) : '', 'post_type_default' );
		if ( AiSchemaOutput::override_on( $post->ID ) ) {
			foreach ( (array) get_post_meta( $post->ID, '_rtrs_rich_snippet_cat', false ) as $key ) {
				$add( $key, 'post_rich_snippet' );
			}
		}

		return $out;
	}

	/**
	 * What the client may do about the schema types (context.classification).
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	private static function classification_context( \WP_Post $post ) {
		$pro      = function_exists( 'rtrsp' );
		$settings = self::settings_types( $post );
		$notice   = $pro ? '' : self::free_type_error( $settings, [] );

		return array_filter(
			[
				'settings_types' => $settings,
				'can_suggest'    => $pro,
				'max_types'      => self::MAX_TYPES,
				'how_to'         => $pro
					? __( 'Always tell the user the settings_types. You may suggest one primary type plus secondary types (at most max_types in total, each with a one-line reason). If your suggestion differs from the settings (another primary type, or extra or missing secondary types), show both and let the user choose: your suggestion, the settings, or a combination. Save the choice with schemaengine-save-client-schema as classification { primary_type, secondary_types, source: settings | suggested | combined, reasons: { Type: reason } }, with a node of each type in the schema. Not allowed: duplicate types, more than max_types, site-wide types and FAQPage (FAQs: schemaengine-save-faq). Two article types (Article, BlogPosting, NewsArticle, TechArticle) are allowed but usually one is enough.', 'review-schema' )
					: __( 'Without SchemaEngine AI Pro the schema types come from the settings (settings_types): use them, and tell the user. Suggesting other types needs SchemaEngine AI Pro.', 'review-schema' ),
				'notice'         => $notice,
			],
			static function ( $value ) {
				return '' !== $value;
			}
		);
	}

	/**
	 * Without Pro the schema types come from the settings: '' when every root
	 * type of the client's schema is a settings type, else the message why not
	 * (no settings type at all, or a type the settings don't name). Pass no
	 * root types to only check that the post has a settings type.
	 *
	 * @param array[]  $settings   settings_types().
	 * @param string[] $root_types Root @types of the client's schema.
	 * @return string
	 */
	public static function free_type_error( array $settings, array $root_types ) {
		$types = array_column( $settings, 'type' );
		if ( ! $types ) {
			return __( 'No schema type is set for this post. Choose one in the post\'s Schema settings or in SchemaEngine AI → Settings, or use Pro for automatic detection.', 'review-schema' );
		}
		if ( array_diff( $root_types, $types ) ) {
			/* translators: %s: the post's schema type(s) from the settings, e.g. BlogPosting. */
			return sprintf( __( 'Automatic type detection needs SchemaEngine AI Pro. This post uses %s from your settings.', 'review-schema' ), implode( ', ', $types ) );
		}

		return '';
	}

	/**
	 * Check a client's classification (save-client-schema, Pro): one primary
	 * plus secondary types, the same rules as the editor (allowed types, Pro
	 * types only with Pro, no site-wide types, no FAQPage, first = primary) and
	 * the MCP cap of MAX_TYPES; each type needs a root node in the schema.
	 *
	 * @param mixed    $classification Input.
	 * @param string[] $root_types     Root @types of the cleaned schema.
	 * @return array{errors: string[], warnings: string[], value: array|null}
	 */
	public static function check_classification( $classification, array $root_types ) {
		$out = [
			'errors'   => [],
			'warnings' => [],
			'value'    => null,
		];
		if ( ! is_array( $classification ) || ! isset( $classification['primary_type'] ) || ! is_string( $classification['primary_type'] ) || '' === $classification['primary_type'] ) {
			$out['errors'][] = __( 'classification needs primary_type (one schema type).', 'review-schema' );
			return $out;
		}
		$secondary = isset( $classification['secondary_types'] ) ? $classification['secondary_types'] : [];
		if ( ! is_array( $secondary ) || array_filter( $secondary, static fn( $t ) => ! is_string( $t ) || '' === $t ) ) {
			$out['errors'][] = __( 'classification.secondary_types must be a list of schema types.', 'review-schema' );
			return $out;
		}
		$source = isset( $classification['source'] ) && is_string( $classification['source'] ) ? $classification['source'] : '';
		if ( ! in_array( $source, self::CLASSIFICATION_SOURCES, true ) ) {
			$out['errors'][] = __( 'classification.source must be settings, suggested or combined.', 'review-schema' );
		}

		$types   = array_merge( [ $classification['primary_type'] ], array_values( $secondary ) );
		$allowed = self::allowed_types();
		$seen    = [];
		foreach ( $types as $type ) {
			if ( in_array( strtolower( $type ), $seen, true ) ) {
				/* translators: %s: schema type. */
				$out['errors'][] = sprintf( __( '"%s" is listed twice; list each type once.', 'review-schema' ), $type );
				continue;
			}
			$seen[] = strtolower( $type );
			if ( FaqPageFilter::is_faq_type( $type ) ) {
				$out['errors'][] = FaqPageFilter::message();
			} elseif ( in_array( $type, self::EXCLUDED_TYPES, true ) ) {
				/* translators: %s: schema type. */
				$out['errors'][] = sprintf( __( '"%s" is a site-wide type the plugin builds from the settings; leave it out.', 'review-schema' ), $type );
			} elseif ( '' !== self::pro_note( $type ) ) {
				$out['errors'][] = self::pro_note( $type );
			} elseif ( ! in_array( $type, $allowed, true ) ) {
				/* translators: %s: schema type. */
				$out['errors'][] = sprintf( __( '"%s" is not an allowed schema type (see rules.allowed_types).', 'review-schema' ), $type );
			} elseif ( ! in_array( $type, $root_types, true ) ) {
				/* translators: %s: schema type. */
				$out['errors'][] = sprintf( __( '"%1$s" has no node in the schema: add a %1$s node or leave the type out.', 'review-schema' ), $type );
			}
		}
		if ( count( $types ) > self::MAX_TYPES ) {
			/* translators: %d: maximum number of types. */
			$out['errors'][] = sprintf( __( 'At most %d schema types (one primary plus secondary types).', 'review-schema' ), self::MAX_TYPES );
		}

		$reasons = [];
		$given   = isset( $classification['reasons'] ) && is_array( $classification['reasons'] ) ? $classification['reasons'] : [];
		foreach ( $given as $type => $reason ) {
			if ( ! is_string( $type ) || ! in_array( $type, $types, true ) || ! is_string( $reason ) ) {
				/* translators: %s: reasons key. */
				$out['errors'][] = sprintf( __( 'classification.reasons: "%s" is not one of the classified types (or its reason is not text).', 'review-schema' ), is_string( $type ) ? substr( $type, 0, 64 ) : (string) $type );
				continue;
			}
			$plain = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $reason ) ) );
			if ( mb_strlen( $plain ) > self::MAX_REASON ) {
				/* translators: 1: schema type, 2: maximum characters. */
				$out['errors'][] = sprintf( __( 'classification.reasons: the reason for %1$s is too long (at most %2$d characters, one line).', 'review-schema' ), $type, self::MAX_REASON );
				continue;
			}
			if ( '' !== $plain ) {
				$reasons[ $type ] = $plain;
			}
		}

		$articles = array_values( array_intersect( $types, self::ARTICLE_TYPES ) );
		if ( count( $articles ) > 1 ) {
			/* translators: 1: first article type, 2: second article type. */
			$out['warnings'][] = sprintf( __( '%1$s and %2$s are both article types; usually one is enough.', 'review-schema' ), $articles[0], $articles[1] );
		}

		if ( ! $out['errors'] ) {
			$out['value'] = [
				'primary_type'    => $types[0],
				'secondary_types' => array_slice( $types, 1 ),
				'source'          => $source,
				'reasons'         => $reasons,
			];
		}

		return $out;
	}

	/**
	 * A post type's singular label.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function post_type_label( $post_type ) {
		$object = get_post_type_object( $post_type );

		return $object && isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : (string) $post_type;
	}

	/**
	 * The rules the saved schema must follow.
	 *
	 * @param string[] $types     Types to give field guidance for.
	 * @param string   $permalink Post URL.
	 * @return array
	 */
	private static function rules( array $types, $permalink ) {
		$guidance = [];
		foreach ( $types as $type ) {
			$note = self::pro_note( $type );
			$text = '' !== $note ? $note : SchemaExtractor::type_guidance( $type );
			if ( '' !== $text ) {
				$guidance[ $type ] = $text;
			}
		}

		return [
			'allowed_types'    => self::allowed_types(),
			'type_guidance'    => (object) $guidance,
			'protected_fields' => [ '@id', 'url', 'mainEntityOfPage', 'author', 'datePublished', 'dateModified', 'image (while the post has a featured image)' ],
			'format'           => [
				__( 'Send one JSON object with "@graph": [ ...nodes ] (or a single node, or a list of nodes). Only the post\'s own nodes: no WebPage, WebSite, BreadcrumbList or site Organization / Person, and no FAQPage (save FAQs with schemaengine-save-faq).', 'review-schema' ),
				__( 'Use only facts from the content. Omit a field you cannot determine; never use placeholders.', 'review-schema' ),
				__( 'Plain text only in every value: no HTML, no scripts. Absolute URLs. ISO 8601 dates and durations.', 'review-schema' ),
				/* translators: 1: max nodes, 2: max KB. */
				sprintf( __( 'At most %1$d nodes and %2$d KB.', 'review-schema' ), self::MAX_NODES, (int) ( self::MAX_BYTES / 1024 ) ),
			],
			'ids'              => [
				'node'      => trailingslashit( $permalink ) . '#{type_lowercase}',
				'webpage'   => trailingslashit( $permalink ) . '#webpage',
				'publisher' => AIInit::getEntityData()['entity_id'],
			],
		];
	}

	/**
	 * Clean client-written schema: checks every rule and returns the nodes to
	 * store with the plugin's own values for the protected fields, or the
	 * errors (nothing is stored then).
	 *
	 * @param mixed    $schema Client JSON-LD (object with @graph, node, list of nodes, or a JSON string).
	 * @param \WP_Post $post   Post.
	 * @return array{schemas: array, changes: string[], errors: string[]}
	 */
	public static function clean( $schema, \WP_Post $post ) {
		$out = [
			'schemas' => [],
			'changes' => [],
			'errors'  => [],
		];

		if ( is_string( $schema ) ) {
			if ( strlen( $schema ) > self::MAX_BYTES ) {
				/* translators: %d: maximum KB. */
				$out['errors'][] = sprintf( __( 'The schema is too large (at most %d KB).', 'review-schema' ), (int) ( self::MAX_BYTES / 1024 ) );
				return $out;
			}
			$decoded = json_decode( $schema, true, self::MAX_DEPTH + 2 );
			if ( ! is_array( $decoded ) ) {
				$out['errors'][] = __( 'The schema is not valid JSON.', 'review-schema' );
				return $out;
			}
			$schema = $decoded;
		}
		if ( ! is_array( $schema ) ) {
			$out['errors'][] = __( 'The schema must be a JSON-LD object, a list of nodes or an object with @graph.', 'review-schema' );
			return $out;
		}

		$encoded = wp_json_encode( $schema, 0, self::MAX_DEPTH + 2 );
		if ( false === $encoded ) {
			/* translators: %d: maximum depth. */
			$out['errors'][] = sprintf( __( 'The schema is nested too deeply (at most %d levels).', 'review-schema' ), self::MAX_DEPTH );
			return $out;
		}
		if ( strlen( $encoded ) > self::MAX_BYTES ) {
			/* translators: %d: maximum KB. */
			$out['errors'][] = sprintf( __( 'The schema is too large (at most %d KB).', 'review-schema' ), (int) ( self::MAX_BYTES / 1024 ) );
			return $out;
		}

		$nodes = AIInit::normalizeSchemaData( $schema );
		if ( ! $nodes || array_values( $nodes ) !== $nodes ) {
			$out['errors'][] = __( 'No schema nodes found. Send an object with "@graph": [ ...nodes ].', 'review-schema' );
			return $out;
		}
		if ( count( $nodes ) > self::MAX_NODES ) {
			/* translators: %d: maximum nodes. */
			$out['errors'][] = sprintf( __( 'Too many nodes (at most %d).', 'review-schema' ), self::MAX_NODES );
			return $out;
		}

		$allowed = array_map( 'strtolower', self::allowed_types() );
		foreach ( $nodes as $i => $node ) {
			$type  = is_array( $node ) ? ( $node['@type'] ?? null ) : null;
			$types = is_array( $type ) && array_values( $type ) !== $type ? [] : array_filter( (array) $type, 'is_string' );
			$label = sprintf( 'Node %d', $i + 1 );
			if ( ! $types || count( $types ) !== count( (array) $type ) ) {
				$out['errors'][] = "{$label}: " . __( 'missing or invalid @type.', 'review-schema' );
				continue;
			}
			$bad_type = current( array_filter( $types, static fn( $t ) => ! in_array( strtolower( $t ), $allowed, true ) ) );
			if ( false !== $bad_type && FaqPageFilter::is_faq_type( $bad_type ) ) {
				$out['errors'][] = "{$label}: " . FaqPageFilter::message();
				continue;
			}
			if ( false !== $bad_type ) {
				$pro_note         = self::pro_note( $bad_type );
				$out['errors'][] = "{$label}: " . ( '' !== $pro_note
					? $pro_note
					/* translators: %s: schema type. */
					: sprintf( __( '@type "%s" is not allowed here (see rules.allowed_types; FAQs: schemaengine-save-faq).', 'review-schema' ), $bad_type ) );
				continue;
			}
			self::check_value( $node, $label, $out['errors'], 0 );
		}
		if ( $out['errors'] ) {
			return $out;
		}

		$out['schemas'] = self::protect( $nodes, $post, $out['changes'] );

		return $out;
	}

	/**
	 * Check keys and values recursively: safe keys, plain-text strings within
	 * the length limit, URLs where URLs belong.
	 *
	 * @param mixed    $value  Value.
	 * @param string   $path   Path for messages.
	 * @param string[] $errors Errors (by reference).
	 * @param int      $depth  Current depth.
	 * @param string   $key    Property name of the value.
	 * @return void
	 */
	private static function check_value( $value, $path, array &$errors, $depth, $key = '' ) {
		if ( count( $errors ) >= 20 ) {
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			$errors[] = "{$path}: " . __( 'nested too deeply.', 'review-schema' );
			return;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				// Keywords: an allowlist (@type, @id; @context on the root only) —
				// others (@graph, @included, @nest, @reverse …) add nodes or
				// properties past the type allowlist and the protected fields.
				if ( is_string( $k ) && ( ! preg_match( '/^@?[A-Za-z][A-Za-z0-9_]{0,63}$/', $k ) || ( '@' === $k[0] && ! in_array( $k, [ '@type', '@id' ], true ) && ! ( '@context' === $k && 0 === $depth ) ) ) ) {
					/* translators: %s: property name. */
					$errors[] = "{$path}: " . sprintf( __( 'invalid property name "%s".', 'review-schema' ), substr( $k, 0, 64 ) );
					continue;
				}
				// Nested @id: on this site; the site entity only as a bare reference
				// ({"@id": …}) — its properties come from the settings.
				if ( '@id' === $k && $depth > 0 && ! ( is_string( $v ) && self::nested_id_ok( $v, count( $value ) ) ) ) {
					/* translators: %s: @id value. */
					$errors[] = "{$path}.@id: " . sprintf( __( '"%s" is not allowed: use an @id on this site; reference the site entity only as {"@id": …} without other properties.', 'review-schema' ), is_string( $v ) ? substr( $v, 0, 120 ) : gettype( $v ) );
					continue;
				}
				self::check_value( $v, is_string( $k ) ? "{$path}.{$k}" : "{$path}[{$k}]", $errors, $depth + 1, is_string( $k ) ? $k : $key );
			}
			return;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return;
		}
		if ( ! is_string( $value ) ) {
			$errors[] = "{$path}: " . __( 'unsupported value.', 'review-schema' );
			return;
		}
		// FAQPage in any form (nested, in a type list): FAQs are saved with save-faq.
		if ( '@type' === $key && FaqPageFilter::is_faq_type( $value ) ) {
			$errors[] = "{$path}: " . FaqPageFilter::message();
			return;
		}
		if ( strlen( $value ) > self::MAX_STRING ) {
			/* translators: %d: maximum characters. */
			$errors[] = "{$path}: " . sprintf( __( 'text too long (at most %d characters).', 'review-schema' ), self::MAX_STRING );
		}
		// wp_strip_all_tags() also trims: compare trimmed, so edge spaces are not "HTML".
		if ( wp_strip_all_tags( $value ) !== trim( $value ) || preg_match( '/<\s*\/?\s*[a-z!]|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/i', $value ) ) {
			$errors[] = "{$path}: " . __( 'HTML, scripts and control characters are not allowed; send plain text.', 'review-schema' );
		}
		if ( in_array( $key, self::URL_KEYS, true ) && '' !== $value && ! self::is_http_url( $value ) ) {
			$errors[] = "{$path}: " . __( 'must be an absolute http(s) URL.', 'review-schema' );
		}
		if ( preg_match( '/^(javascript|data|vbscript):/i', (string) preg_replace( '/[\s\x00-\x1F]+/', '', $value ) ) ) {
			$errors[] = "{$path}: " . __( 'script and data URLs are not allowed.', 'review-schema' );
		}
	}

	/**
	 * Whether a value is an absolute http(s) URL with a host.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_http_url( $value ) {
		$parts = wp_parse_url( $value );

		return is_array( $parts ) && ! empty( $parts['host'] ) && in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) && esc_url_raw( $value, [ 'http', 'https' ] ) === $value;
	}

	/**
	 * Whether a nested @id may be used: on this site's host; a site-level
	 * node (site entity, WebSite) only as a bare reference.
	 *
	 * @param string $id   Nested @id.
	 * @param int    $keys Number of properties on the object carrying it.
	 * @return bool
	 */
	private static function nested_id_ok( $id, $keys ) {
		$norm   = static fn( $v ) => rtrim( str_replace( '/#', '#', strtolower( (string) $v ) ), '/' );
		$entity = AIInit::getEntityData()['entity_id'];
		if ( ( $norm( $id ) === $norm( $entity ) || preg_match( '/#(organization|person|localbusiness|website)$/i', $id ) ) && $keys > 1 ) {
			return false;
		}

		return self::is_http_url( $id ) && strtolower( (string) wp_parse_url( $id, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Set the protected fields on the root nodes and record what changed.
	 *
	 * @param array    $nodes   Checked root nodes.
	 * @param \WP_Post $post    Post.
	 * @param string[] $changes Changes made (by reference).
	 * @return array
	 */
	private static function protect( array $nodes, \WP_Post $post, array &$changes ) {
		$permalink = trailingslashit( (string) get_permalink( $post ) );
		$image     = AiSchemaImage::featured_image( $post->ID );
		$used      = [];

		foreach ( $nodes as $i => &$node ) {
			unset( $node['@context'] );
			$type = (string) ( is_array( $node['@type'] ) ? $node['@type'][0] : $node['@type'] );
			$slug = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', $type ) );
			$id   = $permalink . '#' . $slug . ( isset( $used[ $slug ] ) ? '-' . ( $used[ $slug ] + 1 ) : '' );
			$used[ $slug ] = isset( $used[ $slug ] ) ? $used[ $slug ] + 1 : 1;

			$set = [
				'@id'              => $id,
				'mainEntityOfPage' => [ '@id' => $permalink . '#webpage' ],
			];
			if ( array_key_exists( 'url', $node ) ) {
				$set['url'] = (string) get_permalink( $post );
			}
			if ( $image && ( array_key_exists( 'image', $node ) || in_array( $slug, [ 'article', 'blogposting', 'newsarticle', 'techarticle' ], true ) ) ) {
				$set['image'] = $image;
			}
			foreach ( $set as $key => $value ) {
				if ( ! array_key_exists( $key, $node ) || $node[ $key ] !== $value ) {
					/* translators: 1: node position, 2: property. */
					$changes[] = sprintf( __( 'Node %1$d: %2$s set by the plugin.', 'review-schema' ), $i + 1, $key );
				}
				$node[ $key ] = $value;
			}
			// D14: an article without an author gets the post's author. The author
			// step below fills this in with the privacy-safe author, or drops it.
			// Exact schema.org names only (17.8), as that step matches them.
			if ( ! array_key_exists( 'author', $node ) && array_intersect( (array) $node['@type'], AiSchemaAuthor::FILL_TYPES ) ) {
				$node['author'] = [ '@type' => 'Person' ];
			}
		}
		unset( $node );

		// The same author and live-date / URL steps the page applies.
		$before = wp_json_encode( $nodes );
		$nodes  = AiSchemaLiveFacts::apply( AiSchemaAuthor::apply( $nodes, $post->ID ), $post->ID );
		foreach ( $nodes as $i => $node ) {
			$old = json_decode( (string) $before, true )[ $i ] ?? [];
			foreach ( [ 'author', 'datePublished', 'dateModified', 'url' ] as $key ) {
				if ( isset( $node[ $key ] ) && ( $old[ $key ] ?? null ) !== $node[ $key ] ) {
					/* translators: 1: node position, 2: property. */
					$changes[] = sprintf( __( 'Node %1$d: %2$s set by the plugin.', 'review-schema' ), $i + 1, $key );
				}
			}
		}

		return array_values( $nodes );
	}

	/**
	 * Cap text to MAX_CONTENT_CHARS on a word boundary.
	 *
	 * @param string $text Text.
	 * @return array{text: string, truncated: bool}
	 */
	private static function cap_text( $text ) {
		$text = trim( (string) $text );
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) <= self::MAX_CONTENT_CHARS : strlen( $text ) <= self::MAX_CONTENT_CHARS ) {
			return [
				'text'      => $text,
				'truncated' => false,
			];
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_CONTENT_CHARS ) : substr( $text, 0, self::MAX_CONTENT_CHARS );
		$sp  = strrpos( $cut, ' ' );

		return [
			'text'      => false !== $sp ? substr( $cut, 0, $sp ) : $cut,
			'truncated' => true,
		];
	}
}
