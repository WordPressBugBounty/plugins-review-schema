<?php
/**
 * Rendered Elementor builder HTML for a post.
 *
 * @package Rtrs\Helpers
 */

namespace Rtrs\Helpers;

use Rtrs\Modules\Review\Elementor\WidgetBase;
use Rtrs\Modules\Schema\Hooks\ElementorFaq;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One place that renders an Elementor-built post's layout for text analysis.
 *
 * Elementor stores its layout in the `_elementor_data` meta. `post_content`
 * only holds a plain-text copy Elementor writes on save, and that copy is not
 * what the page shows: a Nested Accordion prints every answer a second time
 * after the accordion (its child containers are printed again), so text read
 * from it repeats the FAQ. Every text path (SEO / AEO / GEO analysis through
 * AnalysisContext, and ArticleBodySync::get_plain_text() used by MCP
 * generate-schema, generate-faq, the AI prompt and articleBody) renders the
 * builder output here instead.
 */
class ElementorContent {

	/**
	 * Whether the render in progress is the post text (see render()).
	 *
	 * @var bool
	 */
	private static $text_only = false;

	/**
	 * Rendered builder HTML, or null when not applicable.
	 *
	 * Null when Elementor is inactive, the post is not built with Elementor,
	 * or the renderer returns nothing: callers then fall back to post_content.
	 *
	 * The render is wrapped in an output buffer: Elementor's renderer RETURNS
	 * its markup but does not contain every side effect of producing it, and
	 * this method is reached from JSON endpoints where stray output corrupts
	 * the response. See the inline note on the buffer below.
	 *
	 * With $text_only the render is the post's own text, the same rules as
	 * ArticleBodySync::get_plain_text( $post, true ): it renders as a visitor
	 * (no current user), shortcodes other than Elementor's run as empty (their
	 * output may depend on the saving user) and the Shortcode widget
	 * and the plugin's review widgets print nothing, so reviews and reviewer
	 * names never reach MCP content.text or a public articleBody.
	 *
	 * @param int  $post_id   Post ID.
	 * @param bool $text_only Leave out shortcode and review widget output.
	 * @return string|null
	 */
	public static function render( $post_id, $text_only = false ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->frontend ) ) {
			return null;
		}

		if ( ! ElementorFaq::is_elementor_post( $post_id ) ) {
			return null;
		}

		// Elementor's get_builder_content_for_display() has an anti-recursion
		// guard that returns an empty string when get_the_ID() equals the post
		// being rendered (frontend.php: "Avoid recursion"). The SEO report sets
		// the global post to the analyzed post before this runs, so that guard
		// trips and the builder HTML comes back empty — making every content
		// check (first paragraph, headings, links, subheadings) false-fire.
		// Neutralize the global post around the render so the guard is skipped,
		// then restore it so nothing downstream inherits the change.
		$previous_post = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary; restored in finally.
		$GLOBALS['post'] = null;

		// Contain Elementor's incidental direct output.
		//
		// get_builder_content_for_display() RETURNS its markup, but producing
		// that markup also prints. Elementor\Frontend::get_builder_content()
		// calls `$css_file->enqueue()` three lines BEFORE opening its own
		// ob_start(), and Core\Files\CSS\Base::enqueue() falls back to
		// `printf( '<style id="elementor-post-{ID}">…</style>' )` whenever its
		// inline dependency ('elementor-frontend') is not registered — which is
		// the case on every admin-ajax.php and REST request, because that handle
		// is only registered on wp_enqueue_scripts.
		//
		// The echoed CSS therefore lands on the raw output stream, outside the
		// returned value. On an HTML page load it is invisible; on the JSON
		// endpoints that reach this code (the Schema Report metabox via
		// admin-ajax, rtrs-ai/v1/report and the MCP tools via REST) it prefixes
		// the body and the client's JSON.parse() fails with HTTP 200 still
		// reported.
		//
		// The buffer is discarded, never parsed — the content is the RETURN
		// value, which is unaffected. Nothing legitimate is lost: anything
		// printed here was never part of the markup we asked for.
		$buffer_level = ob_get_level();
		ob_start();

		// Elementor's internal Data API (run_server() / kill_server(), used e.g.
		// for global styles while rendering) removes every 'rest_api_init'
		// action and drops the global REST server: any REST request later in
		// this PHP process (an MCP tool dispatching to its route) would find no
		// routes. Keep both as they were.
		global $wp_filter, $wp_rest_server;
		$rest_hooks  = isset( $wp_filter['rest_api_init'] ) && is_object( $wp_filter['rest_api_init'] ) ? clone $wp_filter['rest_api_init'] : null;
		$rest_server = $wp_rest_server;

		$was_text_only = self::$text_only;
		$user_id       = 0;
		if ( $text_only ) {
			$user_id = get_current_user_id();
			// Render as a visitor: widgets and dynamic tags that print the current
			// user's data (Elementor Pro User Info, Login) must never put the
			// saving user's name, email or meta into articleBody or content.text.
			wp_set_current_user( 0 );
			self::$text_only = true;
			add_filter( 'pre_do_shortcode_tag', [ self::class, 'skip_shortcode' ], PHP_INT_MAX, 2 );
			add_filter( 'elementor/widget/render_content', [ self::class, 'skip_widget' ], PHP_INT_MAX, 2 );
			// Elementor's element cache off for this render: it would serve
			// widgets rendered with shortcodes (without these filters), and
			// must never store a render made with shortcodes left out.
			add_filter( 'pre_option_elementor_element_cache_ttl', [ self::class, 'no_element_cache' ], PHP_INT_MAX );
		}

		try {
			$html = \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $post_id, false );
		} finally {
			if ( $text_only && ! $was_text_only ) {
				remove_filter( 'pre_do_shortcode_tag', [ self::class, 'skip_shortcode' ], PHP_INT_MAX );
				remove_filter( 'elementor/widget/render_content', [ self::class, 'skip_widget' ], PHP_INT_MAX );
				remove_filter( 'pre_option_elementor_element_cache_ttl', [ self::class, 'no_element_cache' ], PHP_INT_MAX );
			}
			self::$text_only = $was_text_only;
			if ( $text_only && get_current_user_id() !== $user_id ) {
				wp_set_current_user( $user_id );
			}

			if ( null !== $rest_hooks ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring core's hook table entry Elementor emptied.
				$wp_filter['rest_api_init'] = $rest_hooks;
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring core's REST server that Elementor dropped.
			$wp_rest_server = $rest_server;

			// Unwind only the buffers opened above, so a renderer that leaves
			// one of its own open cannot make us swallow WordPress's output
			// later in the request — and an ob_end_clean() refusal (a buffer
			// flagged non-deletable) breaks the loop instead of spinning.
			while ( ob_get_level() > $buffer_level ) {
				if ( ! ob_end_clean() ) {
					break;
				}
			}

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the original global.
			$GLOBALS['post'] = $previous_post;
		}

		return '' !== trim( (string) $html ) ? (string) $html : null;
	}

	/**
	 * Elementor's element cache is off during a text-only render.
	 *
	 * @return string
	 */
	public static function no_element_cache() {
		return 'disable';
	}

	/**
	 * Shortcodes run as empty during a text-only render, except Elementor's
	 * own ([elementor-template] is the page's own layout; [elementor-element]
	 * prints a widget when the element cache is on).
	 *
	 * Hooked to pre_do_shortcode_tag only for the render: a non-false value
	 * short-circuits the shortcode.
	 *
	 * @param false|string $output Short-circuit value.
	 * @param string       $tag    Shortcode name.
	 * @return false|string
	 */
	public static function skip_shortcode( $output, $tag = '' ) {
		return self::$text_only && 0 !== strpos( (string) $tag, 'elementor-' ) ? '' : $output;
	}

	/**
	 * The Shortcode widget and the plugin's review widgets print nothing
	 * during a text-only render.
	 *
	 * @param string $content Widget HTML.
	 * @param object $widget  Elementor widget.
	 * @return string
	 */
	public static function skip_widget( $content, $widget = null ) {
		if ( ! self::$text_only || ! is_object( $widget ) ) {
			return $content;
		}
		$name = method_exists( $widget, 'get_name' ) ? (string) $widget->get_name() : '';

		return 'shortcode' === $name || $widget instanceof WidgetBase ? '' : $content;
	}
}
