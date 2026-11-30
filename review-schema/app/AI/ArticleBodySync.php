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
	 * Post meta holding an Elementor page's article text, rendered at save time
	 * (21, item 1): [ 'hash' => content hash, 'text' => plain text ]. The page's
	 * own schema reads it, so wp_head never renders the layout.
	 */
	const BODY_META_KEY = '_rtrs_body_text';

	/**
	 * FAQ containers left out of the article body (19.3, finding #8): the FAQ
	 * has its own FAQPage, so articleBody and wordCount count the article only.
	 */
	const FAQ_CLASSES = [ 'wp-block-rtrs-faq', 'wp-block-yoast-faq-block', 'wp-block-rank-math-faq-block', 'elementor-widget-accordion', 'elementor-widget-nested-accordion', 'elementor-widget-n-accordion', 'et_pb_accordion' ];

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
		// Before sync_post, so the AI sync reads the text stored for this save.
		add_action( 'save_post', [ $this, 'store_body_text' ], 15, 2 );
		// After SchemaRenderer::clear_schema_cache (priority 10).
		add_action( 'save_post', [ $this, 'sync_post' ], 20, 2 );
		// Elementor saves its layout meta after wp_update_post() on some paths.
		add_action( 'elementor/document/after_save', [ $this, 'store_elementor_body_text' ], 20 );
	}

	/**
	 * Store an Elementor page's article text at save time (21, item 1).
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 * @return void
	 */
	public function store_body_text( $post_id, $post = null ) {
		$post_id = absint( $post_id );
		if ( ! $post_id || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( self::is_protected( $post ) || ! self::is_elementor_built( $post_id ) ) {
			delete_post_meta( $post_id, self::BODY_META_KEY );
			return;
		}
		$html = \Rtrs\Helpers\ElementorContent::render( $post_id, true );
		if ( null === $html ) {
			return;
		}
		$text = \Rtrs\Helpers\Functions::html_to_text( self::strip_faq_html( (string) $html ), true );
		// wp_slash() counteracts the wp_unslash() inside update_post_meta().
		update_post_meta( $post_id, self::BODY_META_KEY, wp_slash( [ 'hash' => self::body_hash( $post ), 'text' => $text ] ) );
		unset( self::$text_cache[ $post_id . ':b' ] );
	}

	/**
	 * Whether Elementor is loaded and the post is built with it (no admin
	 * include needed, so front end and standalone tests stay light).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_elementor_built( $post_id ) {
		return class_exists( '\Elementor\Plugin' ) && 'builder' === get_post_meta( (int) $post_id, '_elementor_edit_mode', true );
	}

	/**
	 * Elementor's after-save hook: store the article text again.
	 *
	 * @param object $document Elementor document.
	 * @return void
	 */
	public function store_elementor_body_text( $document ) {
		if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) ) {
			$post_id = (int) $document->get_main_id();
			$post    = get_post( $post_id );
			$stored  = $post ? get_post_meta( $post_id, self::BODY_META_KEY, true ) : null;
			// Already stored by save_post for this content: render once per save.
			if ( $post && ! ( is_array( $stored ) && isset( $stored['hash'] ) && self::body_hash( $post ) === $stored['hash'] ) ) {
				$this->store_body_text( $post_id, $post );
			}
		}
	}

	/**
	 * Whether the post's stored article text (BODY_META_KEY) matches its current
	 * content and layout (ElementorBodyBackfill skips those).
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function has_current_body_text( \WP_Post $post ) {
		$stored = get_post_meta( (int) $post->ID, self::BODY_META_KEY, true );

		return is_array( $stored ) && isset( $stored['hash'], $stored['text'] ) && is_string( $stored['text'] ) && self::body_hash( $post ) === $stored['hash'];
	}

	/**
	 * The hash body_text() stores and compares: the saved content and layout.
	 *
	 * @param \WP_Post|object $post Post.
	 * @return string
	 */
	private static function body_hash( $post ) {
		return md5( (string) $post->post_content . '|' . (string) get_post_meta( (int) $post->ID, '_elementor_data', true ) );
	}

	/**
	 * Whether this request may render an Elementor layout for the article text:
	 * never a front-end page load (wp_head prints the schema), only saves,
	 * admin, AJAX, REST (MCP), cron and WP-CLI.
	 *
	 * @return bool
	 */
	private static function may_render() {
		if ( doing_action( 'wp_head' ) ) {
			return false;
		}
		return is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Current post content as plain text (blocks rendered).
	 *
	 * Same steps ContentExtractor has always used for the AI body (before its
	 * word cap), plus a space after block-level closing tags so stripping
	 * does not glue words from adjacent blocks together. With
	 * $strip_shortcodes, shortcodes are removed before rendering, so their
	 * output (which may depend on the saving user) never reaches articleBody;
	 * without it they run as a logged-out visitor (21, item 2).
	 * An Elementor-built post reads its rendered layout
	 * (ElementorContent::render(), shortcodes and review widgets left out with
	 * $strip_shortcodes), not post_content. Cached for the latest post and
	 * mode; returns '' when re-entered from inside the_content.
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
		$hash = md5( (string) $post->post_content . '|' . (string) get_post_meta( (int) $post->ID, '_elementor_data', true ) );
		if ( isset( self::$text_cache[ $key ] ) && self::$text_cache[ $key ][0] === $hash ) {
			return self::$text_cache[ $key ][1];
		}

		if ( self::$rendering ) {
			return '';
		}

		self::$rendering = true;
		// Rendered mode (the AI prompt body): shortcodes run, but as a logged-out
		// visitor, so the text holds what a visitor sees and never the current
		// user's data (21, item 2). Stripped mode never runs them.
		$user_id = get_current_user_id();
		if ( ! $strip_shortcodes && $user_id ) {
			wp_set_current_user( 0 );
		}
		try {
			// Elementor posts: the rendered layout, as on the page. post_content
			// is Elementor's plain-text copy, which repeats a Nested Accordion's
			// answers after the accordion (the FAQ read twice or more).
			// A body-less copy of a password-protected post (Functions::schema_safe_post())
			// never renders the saved layout.
			$safe_copy = '' === (string) $post->post_content && ! empty( $post->post_password );
			$content   = $safe_copy ? null : \Rtrs\Helpers\ElementorContent::render( (int) $post->ID, $strip_shortcodes );
			if ( null === $content ) {
				$source = $strip_shortcodes ? strip_shortcodes( self::divi_source( (string) $post->post_content ) ) : $post->post_content;
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- "the_content" is a WP core filter; we apply it to render post content.
				$content = apply_filters( 'the_content', $source );
			}
		} finally {
			self::$rendering = false;
			if ( get_current_user_id() !== $user_id ) {
				wp_set_current_user( $user_id );
			}
		}

		// Block-aware strip, entity decode and whitespace collapse (shared helper).
		$content = \Rtrs\Helpers\Functions::html_to_text( $content );

		// Keep only the latest post (both modes): bounded memory during batch generation.
		self::$text_cache         = array_intersect_key( self::$text_cache, array_flip( [ $post->ID . ':s', $post->ID . ':r' ] ) );
		self::$text_cache[ $key ] = [ $hash, $content ];

		return $content;
	}

	/**
	 * The article body as plain text: the one text source of articleBody and
	 * wordCount, for the automatic schema and the AI schema sync alike (19.3,
	 * finding #8). Elementor pages: the layout rendered as a visitor, stored at
	 * save time (BODY_META_KEY; 21, item 1) — a front-end page load never
	 * renders it: without a stored text for the current content it reads the
	 * saved content like any other post until the next save. Else the saved
	 * content without shortcodes (never run: their output can depend on the
	 * current user). FAQ blocks and accordions are left out (FAQ_CLASSES). A
	 * body-less copy of a password-protected post gives ''.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function body_text( $post ) {
		if ( ! $post instanceof \WP_Post && ! ( is_object( $post ) && isset( $post->ID, $post->post_content ) ) ) {
			return '';
		}
		$key  = $post->ID . ':b';
		$hash = self::body_hash( $post );
		if ( isset( self::$text_cache[ $key ] ) && self::$text_cache[ $key ][0] === $hash ) {
			return self::$text_cache[ $key ][1];
		}
		$text      = null;
		$safe_copy = '' === (string) $post->post_content && ! empty( $post->post_password );
		if ( ! $safe_copy && self::is_elementor_built( (int) $post->ID ) ) {
			$stored = get_post_meta( (int) $post->ID, self::BODY_META_KEY, true );
			if ( is_array( $stored ) && isset( $stored['hash'], $stored['text'] ) && $hash === $stored['hash'] && is_string( $stored['text'] ) ) {
				$text = $stored['text'];
			} elseif ( self::may_render() ) {
				$html = \Rtrs\Helpers\ElementorContent::render( (int) $post->ID, true );
				$text = null === $html ? null : \Rtrs\Helpers\Functions::html_to_text( self::strip_faq_html( (string) $html ), true );
			}
		}
		if ( null === $text ) {
			// Shortcodes stripped, never run: their output can depend on the current user (19.3 review).
			$text = \Rtrs\Helpers\Functions::html_to_text( self::strip_faq_html( strip_shortcodes( self::divi_source( (string) $post->post_content ) ) ), true );
		}

		self::$text_cache[ $key ] = [ $hash, $text ];

		return $text;
	}

	/**
	 * Divi (4) content as its own text, without running a shortcode (21,
	 * item 17): strip_shortcodes() would drop Divi's module content with the
	 * tags, and running them would render as the current user. Accordion
	 * modules (the FAQ, like FAQ_CLASSES) are left out whole; every other
	 * [et_pb_…] / [/et_pb_…] tag is removed and the text inside it kept.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	private static function divi_source( $content ) {
		if ( false === strpos( $content, '[et_pb_' ) ) {
			return $content;
		}
		$content = (string) preg_replace( '#\[et_pb_accordion\b.*?\[/et_pb_accordion\]#s', ' ', $content );

		return (string) preg_replace( '#\[/?et_pb_[a-z0-9_]+(?:\s[^\]]*)?\]#i', ' ', $content );
	}

	/**
	 * Remove FAQ containers (FAQ_CLASSES) from HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function strip_faq_html( $html ) {
		$found = false;
		foreach ( self::FAQ_CLASSES as $class ) {
			$found = $found || false !== strpos( $html, $class );
		}
		if ( ! $found || ! class_exists( '\DOMDocument' ) ) {
			return $html;
		}
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><div id="rtrs-body-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new \DOMXPath( $doc );
		foreach ( self::FAQ_CLASSES as $class ) {
			foreach ( iterator_to_array( $xpath->query( "//*[contains(concat(' ', normalize-space(@class), ' '), ' " . $class . " ')]" ) ) as $node ) {
				if ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}
		$root = $doc->getElementById( 'rtrs-body-root' );
		$out  = '';
		foreach ( $root ? iterator_to_array( $root->childNodes ) : [] as $child ) {
			$out .= $doc->saveHTML( $child );
		}

		return $out;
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
		// Same output as before the shared helper: word cut only within the final 20%, no punctuation trim.
		return \Rtrs\Helpers\Functions::schema_trim_text( $text, $limit, 0.8, false );
	}

	/**
	 * Count words, Unicode-aware (the shared Functions::count_words()).
	 *
	 * @param string $text Plain text.
	 *
	 * @return int
	 */
	public static function count_words( $text ) {
		return \Rtrs\Helpers\Functions::count_words( $text );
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
	 * Deliberately narrow, the one save-time exception to the AI Schema
	 * Preservation Invariant (CLAUDE.md; confirmed by the owner 2026-11-15):
	 * only plugin-generated articleBody / wordCount (hash provenance) change;
	 * the rest of the saved AI schema is never regenerated or rewritten on
	 * update. Password-protected posts: articleBody is removed from every
	 * article node whatever wrote it (clear_protected_body(); privacy), and
	 * nothing is refreshed.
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

		// The article body without the FAQ (19.3: the same text as the automatic schema).
		$text = self::body_text( $post );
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
	 * Any post with a password (ProtectedPost::is_protected()), whatever the
	 * output mode: the stored articleBody never holds protected text.
	 *
	 * @param \WP_Post|null $post Post.
	 *
	 * @return bool
	 */
	public static function is_protected( $post ) {
		// Stored articleBody: any post with a password, whatever the output mode.
		return is_object( $post ) && ! empty( $post->post_password );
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
