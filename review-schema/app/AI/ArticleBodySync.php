<?php
/**
 * Article Body Sync - keeps generated articleBody / wordCount in step with the post.
 *
 * articleBody is the current post content as plain text, capped at
 * MAX_CHARS; wordCount is the word count of the full post. Both are set when
 * schema is generated and refreshed on save_post — but only for fields the
 * plugin itself wrote. Provenance lives in a per-post marker
 * (MARKER_META_KEY): a hash of each generated field value. A field whose
 * saved value no longer matches its hash was edited by the user and is never
 * overwritten; records without a marker (saved before this class existed)
 * are left untouched. Password-protected posts never get articleBody: it is
 * omitted at generation and save, and removed on save_post when a post
 * becomes protected (regardless of provenance). Nothing here runs at
 * render time.
 *
 * @package Rtrs\AI
 * @since   3.1.4
 */

namespace Rtrs\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Generates and synchronizes article-family articleBody / wordCount values.
 */
class ArticleBodySync {

	/**
	 * Maximum articleBody length, in characters.
	 *
	 * @var int
	 */
	const MAX_CHARS = 2000;

	/**
	 * Post meta holding the generated-value provenance marker.
	 *
	 * Shape: [ 'content' => md5( post_content ), 'nodes' => [ node_key => [ field => hash ] ] ].
	 *
	 * @var string
	 */
	const MARKER_META_KEY = '_aise_article_sync';

	/**
	 * Schema types whose articleBody / wordCount are managed.
	 *
	 * @var string[]
	 */
	const ARTICLE_TYPES = [ 'Article', 'BlogPosting', 'NewsArticle', 'TechArticle' ];

	/**
	 * Fields managed per article node.
	 *
	 * @var string[]
	 */
	const FIELDS = [ 'articleBody', 'wordCount' ];

	/**
	 * Plain-text cache for the latest post: post ID => [ content hash, text ].
	 *
	 * @var array
	 */
	private static $text_cache = [];

	/**
	 * Re-entrancy guard for the_content rendering.
	 *
	 * @var bool
	 */
	private static $rendering = false;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		// After SchemaRenderer::clear_schema_cache (priority 10).
		add_action( 'save_post', [ $this, 'sync_post' ], 20, 2 );
	}

	/**
	 * Current post content as plain text (blocks rendered).
	 *
	 * Same steps ContentExtractor has always used for the AI body (before its
	 * word cap), plus a space after block-level closing tags so stripping
	 * does not glue words from adjacent blocks together. With
	 * $strip_shortcodes, shortcodes are removed before rendering, so their
	 * output (which may depend on the saving user) never reaches articleBody.
	 * Cached for the latest post and mode; returns '' when re-entered from
	 * inside the_content.
	 *
	 * @param \WP_Post $post             Post.
	 * @param bool     $strip_shortcodes Remove shortcodes instead of rendering them.
	 *
	 * @return string
	 */
	public static function get_plain_text( $post, $strip_shortcodes = false ) {
		if ( ! $post instanceof \WP_Post && ! ( is_object( $post ) && isset( $post->ID, $post->post_content ) ) ) {
			return '';
		}

		$key  = $post->ID . ( $strip_shortcodes ? ':s' : ':r' );
		$hash = md5( (string) $post->post_content );
		if ( isset( self::$text_cache[ $key ] ) && self::$text_cache[ $key ][0] === $hash ) {
			return self::$text_cache[ $key ][1];
		}

		if ( self::$rendering ) {
			return '';
		}

		$source = $strip_shortcodes ? strip_shortcodes( (string) $post->post_content ) : $post->post_content;

		self::$rendering = true;
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- "the_content" is a WP core filter; we apply it to render post content.
			$content = apply_filters( 'the_content', $source );
		} finally {
			self::$rendering = false;
		}

		// Block-aware strip, entity decode and whitespace collapse (shared helper).
		$content = \Rtrs\Helpers\Functions::html_to_text( $content );

		// Keep only the latest post: bounded memory during batch generation.
		self::$text_cache = [ $key => [ $hash, $content ] ];

		return $content;
	}

	/**
	 * Truncate text to a character limit, Unicode-safe.
	 *
	 * Cuts at the last whitespace when it falls within the final 20% of the
	 * limit; otherwise cuts hard, never separating a combining mark or
	 * zero-width joiner from the preceding character. Never exceeds $limit.
	 *
	 * @param string $text  Plain text.
	 * @param int    $limit Maximum characters.
	 *
	 * @return string
	 */
	public static function truncate( $text, $limit = self::MAX_CHARS ) {
		$text = (string) $text;
		if ( mb_strlen( $text, 'UTF-8' ) <= $limit ) {
			return $text;
		}

		$cut  = mb_substr( $text, 0, $limit, 'UTF-8' );
		$next = mb_substr( $text, $limit, 1, 'UTF-8' );

		if ( preg_match( '/^[\s\p{Z}]/u', $next ) ) {
			return rtrim( $cut );
		}

		if ( preg_match( '/^(.*)[\s\p{Z}]/su', $cut, $m ) && mb_strlen( $m[1], 'UTF-8' ) >= (int) floor( $limit * 0.8 ) ) {
			return rtrim( $m[1] );
		}

		while ( '' !== $cut && ( preg_match( '/^[\p{M}\x{200C}\x{200D}]/u', $next ) || preg_match( '/[\x{200C}\x{200D}]$/u', $cut ) ) ) {
			$next = mb_substr( $cut, -1, 1, 'UTF-8' );
			$cut  = mb_substr( $cut, 0, -1, 'UTF-8' );
		}

		return $cut;
	}

	/**
	 * Count words, Unicode-aware.
	 *
	 * Splits on Unicode whitespace and counts tokens holding at least one
	 * letter or number, so punctuation-only tokens (—, ।) are not words and
	 * Bengali combining marks stay inside their word. Scripts written without
	 * spaces (e.g. CJK) count one word per unbroken run.
	 *
	 * @param string $text Plain text.
	 *
	 * @return int
	 */
	public static function count_words( $text ) {
		$tokens = preg_split( '/[\s\p{Z}]+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $tokens ) ) {
			return 0;
		}

		$count = 0;
		foreach ( $tokens as $token ) {
			if ( preg_match( '/[\p{L}\p{N}]/u', $token ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Set articleBody / wordCount on article nodes from the current post.
	 *
	 * Used at generation time. Leaves the schemas unchanged when the post
	 * has no renderable text.
	 *
	 * @param array $schemas Schema node list.
	 * @param int   $post_id Post ID.
	 *
	 * @return array
	 */
	public static function apply_to_schemas( $schemas, $post_id ) {
		if ( ! is_array( $schemas ) ) {
			return $schemas;
		}

		$post = get_post( absint( $post_id ) );
		if ( self::is_protected( $post ) ) {
			return self::omit_protected_body( $schemas );
		}

		$values = null;
		foreach ( $schemas as $index => $schema ) {
			if ( ! self::is_article( $schema ) ) {
				continue;
			}

			$values = $values ?? self::build_values( $post );
			if ( null === $values ) {
				return $schemas;
			}

			$schemas[ $index ]['articleBody'] = $values['articleBody'];
			$schemas[ $index ]['wordCount']   = $values['wordCount'];
		}

		return $schemas;
	}

	/**
	 * Record the article fields of just-saved generated schemas as generated.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $schemas Content schemas exactly as saved.
	 *
	 * @return void
	 */
	public static function mark_generated( $post_id, $schemas ) {
		$post_id = absint( $post_id );
		$post    = get_post( $post_id );
		$nodes   = [];

		foreach ( (array) $schemas as $index => $schema ) {
			if ( ! self::is_article( $schema ) ) {
				continue;
			}

			$entry = [];
			foreach ( self::FIELDS as $field ) {
				if ( array_key_exists( $field, $schema ) ) {
					$entry[ $field ] = self::hash( $schema[ $field ] );
				}
			}
			if ( $entry ) {
				$nodes[ self::node_key( $schema, $index ) ] = $entry;
			}
		}

		self::save_marker( $post_id, $post ? md5( (string) $post->post_content ) : '', $nodes );
	}

	/**
	 * After an explicit edit, stop tracking every field the user changed.
	 *
	 * Fields still equal to their generated value stay tracked, so editing
	 * one property does not freeze the others.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $schemas Content schemas exactly as saved.
	 *
	 * @return void
	 */
	public static function reconcile_after_edit( $post_id, $schemas ) {
		$post_id = absint( $post_id );
		$marker  = self::get_marker( $post_id );
		if ( ! $marker ) {
			return;
		}

		$nodes = [];
		foreach ( (array) $schemas as $index => $schema ) {
			if ( ! self::is_article( $schema ) ) {
				continue;
			}

			$key   = self::node_key( $schema, $index );
			$entry = [];
			foreach ( $marker['nodes'][ $key ] ?? [] as $field => $hash ) {
				if ( array_key_exists( $field, $schema ) && self::hash( $schema[ $field ] ) === $hash ) {
					$entry[ $field ] = $hash;
				}
			}
			if ( $entry ) {
				$nodes[ $key ] = $entry;
			}
		}

		self::save_marker( $post_id, $marker['content'], $nodes );
	}

	/**
	 * Forget the provenance marker (schema deleted).
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public static function forget( $post_id ) {
		delete_post_meta( absint( $post_id ), self::MARKER_META_KEY );
	}

	/**
	 * save_post callback: refresh generated fields when the content changed.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 *
	 * @return void
	 */
	public function sync_post( $post_id, $post = null ) {
		$post_id = absint( $post_id );
		if ( ! $post_id || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( self::is_protected( $post ) ) {
			self::clear_protected_body( $post_id );
			return;
		}

		$marker = self::get_marker( $post_id );
		if ( ! $marker || empty( $marker['nodes'] ) ) {
			return; // Nothing generated to refresh, or unknown provenance.
		}

		if ( ! $post ) {
			return;
		}

		$content_hash = md5( (string) $post->post_content );
		if ( $content_hash === $marker['content'] ) {
			return;
		}

		$schemas = AIInit::normalizeSchemaData( get_post_meta( $post_id, AIInit::META_KEY, true ) );
		if ( empty( $schemas ) ) {
			self::forget( $post_id );
			return;
		}

		$values = self::build_values( $post );
		if ( null === $values ) {
			return; // No renderable text (or re-entered); retry on the next save.
		}

		$changed = false;
		$nodes   = [];
		foreach ( $schemas as $index => $schema ) {
			if ( ! self::is_article( $schema ) ) {
				continue;
			}

			$key   = self::node_key( $schema, $index );
			$entry = [];
			foreach ( $marker['nodes'][ $key ] ?? [] as $field => $hash ) {
				if ( ! array_key_exists( $field, $schema ) || self::hash( $schema[ $field ] ) !== $hash ) {
					continue; // Edited outside the tracked flows — the user's value now.
				}

				if ( $schema[ $field ] !== $values[ $field ] ) {
					$schemas[ $index ][ $field ] = $values[ $field ];
					$changed                     = true;
				}
				$entry[ $field ] = self::hash( $values[ $field ] );
			}
			if ( $entry ) {
				$nodes[ $key ] = $entry;
			}
		}

		if ( $changed ) {
			// wp_slash() counteracts the wp_unslash() inside update_post_meta().
			update_post_meta( $post_id, AIInit::META_KEY, wp_slash( wp_json_encode( $schemas, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
			wp_cache_delete( "rtrs_ai_schemas_{$post_id}", 'rtrs_ai' );
		}

		self::save_marker( $post_id, $content_hash, $nodes );
	}

	/**
	 * Build the articleBody / wordCount values for a post.
	 *
	 * @param \WP_Post|null $post Post.
	 *
	 * @return array|null [ 'articleBody' => string, 'wordCount' => int ], or null without
	 *                    text or for a password-protected post.
	 */
	private static function build_values( $post ) {
		// Never copy a password-protected post's text into public JSON-LD.
		if ( ! $post || self::is_protected( $post ) ) {
			return null;
		}

		// Shortcodes stripped: their output can depend on the saving user.
		$text = self::get_plain_text( $post, true );
		if ( '' === $text ) {
			return null;
		}

		return [
			'articleBody' => self::truncate( $text ),
			'wordCount'   => self::count_words( $text ),
		];
	}

	/**
	 * Whether a post is password-protected.
	 *
	 * Same rule as all public schema output: Functions::is_schema_protected().
	 *
	 * @param \WP_Post|null $post Post.
	 *
	 * @return bool
	 */
	public static function is_protected( $post ) {
		return is_object( $post ) && \Rtrs\Helpers\Functions::is_schema_protected( $post );
	}

	/**
	 * Drop articleBody from every article node.
	 *
	 * Applies regardless of provenance: a protected post's text — generated or
	 * hand-written — must not stay in public JSON-LD.
	 *
	 * @param array $schemas Schema node list.
	 *
	 * @return array
	 */
	public static function omit_protected_body( $schemas ) {
		if ( ! is_array( $schemas ) ) {
			return $schemas;
		}

		foreach ( $schemas as $index => $schema ) {
			if ( self::is_article( $schema ) && array_key_exists( 'articleBody', $schema ) ) {
				unset( $schemas[ $index ]['articleBody'] );
			}
		}

		return $schemas;
	}

	/**
	 * Remove articleBody from a password-protected post's saved AI schema.
	 *
	 * Runs whether or not a provenance marker exists, and stops tracking
	 * articleBody so a later unprotected save does not resurrect old text.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private static function clear_protected_body( $post_id ) {
		$schemas = AIInit::normalizeSchemaData( get_post_meta( $post_id, AIInit::META_KEY, true ) );
		if ( empty( $schemas ) ) {
			return;
		}

		$cleaned = self::omit_protected_body( $schemas );
		if ( $cleaned !== $schemas ) {
			// wp_slash() counteracts the wp_unslash() inside update_post_meta().
			update_post_meta( $post_id, AIInit::META_KEY, wp_slash( wp_json_encode( $cleaned, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
			wp_cache_delete( "rtrs_ai_schemas_{$post_id}", 'rtrs_ai' );
		}

		$marker = self::get_marker( $post_id );
		if ( $marker ) {
			$nodes = [];
			foreach ( $marker['nodes'] as $key => $entry ) {
				unset( $entry['articleBody'] );
				if ( $entry ) {
					$nodes[ $key ] = $entry;
				}
			}
			self::save_marker( $post_id, $marker['content'], $nodes );
		}
	}

	/**
	 * Whether a schema node is a managed article type.
	 *
	 * @param mixed $schema Schema node.
	 *
	 * @return bool
	 */
	private static function is_article( $schema ) {
		return is_array( $schema ) && (bool) array_intersect( (array) ( $schema['@type'] ?? [] ), self::ARTICLE_TYPES );
	}

	/**
	 * Stable key for a node: its @id, else its list position.
	 *
	 * @param array      $schema Schema node.
	 * @param int|string $index  List index.
	 *
	 * @return string
	 */
	private static function node_key( $schema, $index ) {
		return ( isset( $schema['@id'] ) && is_string( $schema['@id'] ) && '' !== $schema['@id'] ) ? 'id:' . $schema['@id'] : 'i:' . $index;
	}

	/**
	 * Type-sensitive value hash.
	 *
	 * @param mixed $value Field value.
	 *
	 * @return string
	 */
	private static function hash( $value ) {
		return md5( (string) wp_json_encode( $value ) );
	}

	/**
	 * Read a well-formed marker.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array|null
	 */
	private static function get_marker( $post_id ) {
		$marker = get_post_meta( $post_id, self::MARKER_META_KEY, true );
		if ( ! is_array( $marker ) || ! isset( $marker['content'] ) || ! is_string( $marker['content'] ) || ! isset( $marker['nodes'] ) || ! is_array( $marker['nodes'] ) ) {
			return null;
		}

		return $marker;
	}

	/**
	 * Store the marker, or delete it when nothing is tracked.
	 *
	 * @param int    $post_id      Post ID.
	 * @param string $content_hash md5 of the post content the values came from.
	 * @param array  $nodes        Tracked nodes.
	 *
	 * @return void
	 */
	private static function save_marker( $post_id, $content_hash, $nodes ) {
		if ( empty( $nodes ) ) {
			self::forget( $post_id );
			return;
		}

		update_post_meta(
			$post_id,
			self::MARKER_META_KEY,
			[
				'content' => (string) $content_hash,
				'nodes'   => $nodes,
			]
		);
	}
}
