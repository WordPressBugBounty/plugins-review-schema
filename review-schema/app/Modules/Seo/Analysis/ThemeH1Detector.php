<?php
/**
 * Theme H1 detector.
 *
 * The heading analyzer only sees the editor / page-builder content, never the
 * rendered front-end. Many themes output the page title as an <h1> in their
 * own template or hero markup, so a page whose content carries no H1 can still
 * render one — flagging it "missing" would be a false positive.
 *
 * This detector answers "does the rendered page actually show an H1 that the
 * content does not provide?" by probing the published permalink once and
 * caching the verdict per theme + post-type + template, so the HTTP request is
 * paid at most once per template (not per analysis / keystroke).
 *
 * D20: a page load never waits on the probe. Only code wrapped in with_probe()
 * (MCP get-seo-details / get-schema-report, the explicit report refresh, the
 * background WP-Cron check) may fetch inline, with a 3 s timeout and a short
 * lock; everywhere else (editor assets, live analysis, site report) the cached
 * verdict is used, and without one the verdict is "unknown" and a single
 * background check is queued. A failed fetch is cached for an hour as
 * "unknown", so it is never retried on every load.
 *
 * @package Rtrs\Modules\Seo\Analysis
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Analysis;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ThemeH1Detector
 */
class ThemeH1Detector {

	/**
	 * How long a probe verdict is cached (per theme/post-type/template).
	 *
	 * Kept short so a direct theme-file edit (which fires no WordPress hook we
	 * can bust on) is re-detected within a few hours at most. Post saves, theme
	 * switches and Site-Editor template edits bust it immediately.
	 */
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * How long a failed probe (timeout, error, non-200, other host) is cached
	 * as "unknown" before it may be tried again.
	 */
	const FAIL_TTL = HOUR_IN_SECONDS;

	/**
	 * Timeout of an inline probe (with_probe()); the background check may wait
	 * a little longer.
	 */
	const INLINE_TIMEOUT = 3;

	/**
	 * Timeout of the background (WP-Cron) check.
	 */
	const BACKGROUND_TIMEOUT = 5;

	/**
	 * Lock while one probe for a template runs (seconds).
	 */
	const LOCK_TTL = 30;

	/**
	 * How long a queued background check is not queued again (seconds).
	 */
	const QUEUE_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Depth of with_probe() calls (0: no inline probe allowed).
	 *
	 * @var int
	 */
	private static $allow = 0;

	/**
	 * Timeout of the probe run by the current with_probe() call.
	 *
	 * @var int
	 */
	private static $timeout = self::INLINE_TIMEOUT;

	/**
	 * Cache keys already probed in this request (never retried in the same request).
	 *
	 * @var array<string,bool|null>
	 */
	private static $tried = [];

	/**
	 * Run a callback during which the analysis may probe the front-end inline
	 * (MCP get-seo-details / get-schema-report, the explicit report refresh,
	 * the background check). Never use it on a page load.
	 *
	 * @since 4.0.0
	 *
	 * @param callable $callback Callback.
	 * @param int      $timeout  Probe timeout (seconds).
	 * @return mixed The callback's result.
	 */
	public static function with_probe( callable $callback, $timeout = self::INLINE_TIMEOUT ) {
		$before          = self::$timeout;
		self::$timeout   = max( 1, (int) $timeout );
		++self::$allow;
		try {
			return $callback();
		} finally {
			--self::$allow;
			self::$timeout = $before;
		}
	}

	/**
	 * Whether the rendered page shows an H1 the content does not provide: true,
	 * false, or null when unknown (no cached verdict and no probe allowed here,
	 * or the page couldn't be fetched). Probes inline only inside with_probe();
	 * otherwise an unknown verdict queues one background check.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return bool|null
	 */
	public static function verdict( $post_id ) {
		$known = self::known_verdict( $post_id );
		if ( null !== $known ) {
			return $known;
		}
		$post = get_post( (int) $post_id );
		$key  = self::cache_key( $post );
		// A recent failure: unknown, no new request until it expires.
		if ( false !== get_transient( self::fail_key( $key ) ) ) {
			return null;
		}
		if ( array_key_exists( $key, self::$tried ) ) {
			return self::$tried[ $key ];
		}
		if ( 0 === self::$allow ) {
			self::queue( $post );
			return null;
		}

		return self::probe_now( $post, $key );
	}

	/**
	 * Whether the rendered front-end shows an H1 that the editor content does
	 * not provide (i.e. the theme template/hero/builder chrome renders it).
	 *
	 * Only call this when the analyzed content itself has zero H1s — the probe
	 * then attributes any rendered H1 to the theme. Kept for older callers:
	 * verdict() gives the same answer with "unknown" (null) kept apart, and the
	 * analysis uses that (D20). Here a page that cannot be probed (draft,
	 * private, non-public type) or an unknown verdict returns true, the common
	 * case that the theme outputs the title H1.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function renders_h1( $post_id ) {
		// Kept for older callers: unknown is read as "the theme prints it".
		$verdict = self::verdict( $post_id );

		return null === $verdict ? true : $verdict;
	}

	/**
	 * Probe once (lock per template), cache the result: a verdict for
	 * CACHE_TTL, a failure as "unknown" for FAIL_TTL.
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $key  Cache key.
	 * @return bool|null
	 */
	private static function probe_now( \WP_Post $post, $key ) {
		$lock = self::lock_key( $key );
		if ( false !== get_transient( $lock ) ) {
			// Another request is probing this template right now: unknown for this one.
			return null;
		}
		set_transient( $lock, '1', self::LOCK_TTL );
		try {
			$verdict = self::probe( $post, self::$timeout );
		} finally {
			delete_transient( $lock );
		}
		self::$tried[ $key ] = $verdict;
		if ( null === $verdict ) {
			set_transient( self::fail_key( $key ), '1', self::FAIL_TTL );
			return null;
		}
		delete_transient( self::fail_key( $key ) );
		set_transient( $key, $verdict ? '1' : '0', self::CACHE_TTL );

		return $verdict;
	}

	/**
	 * Queue one background check for this template (WP-Cron), not again while
	 * one is queued.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	private static function queue( \WP_Post $post ) {
		$queued = self::queue_key( self::cache_key( $post ) );
		if ( false !== get_transient( $queued ) ) {
			return;
		}
		set_transient( $queued, '1', self::QUEUE_TTL );
		$args = [ (int) $post->ID ];
		if ( ! wp_next_scheduled( 'rtrs_seo_theme_h1_probe', $args ) ) {
			wp_schedule_single_event( time(), 'rtrs_seo_theme_h1_probe', $args );
		}
	}

	/**
	 * The verdict renders_h1() would give without probing: the filter, the
	 * not-probeable rule or the cached probe result; null when only a probe
	 * could tell. Read-only, never makes an HTTP request.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return bool|null
	 */
	public static function known_verdict( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return false;
		}

		/**
		 * Short-circuit the HTTP probe. Return a boolean to answer directly
		 * (e.g. a theme that knows it renders the title H1), or null to let the
		 * detector probe the front-end.
		 *
		 * @param bool|null $pre     Pre-computed verdict, or null to probe.
		 * @param int       $post_id Post ID.
		 */
		$pre = apply_filters( 'rtrs_seo_theme_renders_h1', null, $post_id );
		if ( null !== $pre ) {
			return (bool) $pre;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		// Only a publicly viewable, published entry can be fetched on the
		// front-end. Otherwise we cannot see the rendered page — assume the
		// theme outputs the title H1 instead of a false "missing H1".
		if ( 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return true;
		}

		$cached = get_transient( self::cache_key( $post ) );

		return false !== $cached ? '1' === $cached : null;
	}

	/**
	 * Re-detect from the rendered source and warm the cache — run in the
	 * background shortly after a post is saved (see SeoInit::clear_cache), or
	 * when a page load found no cached verdict (queue(), D20), so the next
	 * report load reads a fresh verdict without paying the HTTP probe.
	 *
	 * Only probes when the post's own content has no H1: otherwise the rendered
	 * page would contain the content's H1 and the probe would wrongly credit it
	 * to the theme. When the content already has an H1 the theme-H1 verdict is
	 * irrelevant (the analyzer never asks), so there is nothing to warm.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function prime( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}

		$content_h1 = 0;
		foreach ( ( new AnalysisContext( $post_id ) )->headings() as $heading ) {
			if ( empty( $heading['is_faq'] ) && 1 === (int) $heading['level'] ) {
				$content_h1++;
			}
		}
		if ( $content_h1 > 0 ) {
			return;
		}

		// Fresh source check (WP-Cron, never a page load): clear any prior verdict, then re-probe & cache.
		self::flush( $post_id );
		self::with_probe(
			static function () use ( $post_id ) {
				return self::verdict( $post_id );
			},
			self::BACKGROUND_TIMEOUT
		);
		delete_transient( self::queue_key( self::cache_key( $post ) ) );
	}

	/**
	 * Flush the cached verdict for a single post's template (called on save).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function flush( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post ) {
			$key = self::cache_key( $post );
			delete_transient( $key );
			delete_transient( self::fail_key( $key ) );
			unset( self::$tried[ $key ] );
		}
	}

	/**
	 * Flush every cached verdict (called on theme switch — the H1 rendering is
	 * theme-dependent, so all verdicts must be re-probed).
	 *
	 * @return void
	 */
	public static function flush_all() {
		global $wpdb;

		$like    = $wpdb->esc_like( '_transient_rtrs_theme_h1_' ) . '%';
		$timeout = $wpdb->esc_like( '_transient_timeout_rtrs_theme_h1_' ) . '%';

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$like,
				$timeout
			)
		);
	}

	/**
	 * Build the cache key: shared across posts using the same theme, post type
	 * and template, so identical layouts are probed only once. Switching themes
	 * changes the stylesheet and naturally invalidates the verdict.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string
	 */
	private static function cache_key( \WP_Post $post ) {
		$is_front = (string) get_option( 'page_on_front' ) === (string) $post->ID ? 'front' : 'single';
		$parts    = [
			get_stylesheet(),
			$post->post_type,
			(string) get_page_template_slug( $post ),
			$is_front,
		];

		return 'rtrs_theme_h1_' . md5( implode( '|', $parts ) );
	}

	/**
	 * Whether a URL is on this site's own host (home_url()).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function own_host( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );

		return is_string( $host ) && '' !== $host && strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * The failure cache key of a template ("unknown" for FAIL_TTL).
	 *
	 * @param string $key Cache key.
	 * @return string
	 */
	private static function fail_key( $key ) {
		return str_replace( 'rtrs_theme_h1_', 'rtrs_theme_h1_fail_', $key );
	}

	/**
	 * The probe lock key of a template.
	 *
	 * @param string $key Cache key.
	 * @return string
	 */
	private static function lock_key( $key ) {
		return str_replace( 'rtrs_theme_h1_', 'rtrs_theme_h1_lock_', $key );
	}

	/**
	 * The "background check queued" key of a template.
	 *
	 * @param string $key Cache key.
	 * @return string
	 */
	private static function queue_key( $key ) {
		return str_replace( 'rtrs_theme_h1_', 'rtrs_theme_h1_queue_', $key );
	}

	/**
	 * Fetch the permalink and report whether the rendered HTML contains an H1.
	 *
	 * Returns true when the rendered page has an H1, false when it definitively
	 * has none, and null when the page could not be fetched (so the caller can
	 * avoid caching an inconclusive result).
	 *
	 * @param \WP_Post $post    Post object.
	 * @param int      $timeout Timeout (seconds).
	 * @return bool|null
	 */
	private static function probe( \WP_Post $post, $timeout = self::INLINE_TIMEOUT ) {
		$url = get_permalink( $post );
		if ( ! $url ) {
			return null;
		}
		// Own site only: the permalink is filterable, so a URL on another host is never fetched.
		if ( ! self::own_host( $url ) ) {
			return null;
		}

		// wp_safe_remote_get(): the permalink is filterable, so the request (and
		// every redirect) is held to the safe-URL rules; TLS is verified. A probe
		// that fails (e.g. a self-signed local certificate, a timeout) returns
		// null below: the verdict is "unknown", cached for FAIL_TTL (D20).
		$response = wp_safe_remote_get(
			$url,
			[
				'timeout'     => max( 1, (int) $timeout ),
				'redirection' => 2,
				'sslverify'   => true,
				'user-agent'  => 'ReviewSchema-SEO-Analyzer/1.0 (+' . home_url() . ')',
				'headers'     => [ 'X-Rtrs-Seo-Probe' => '1' ],
			]
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		// Redirects are followed (at most 2, safe-URL rules): the page that answered must still be on this site.
		if ( isset( $response['http_response'] ) && $response['http_response'] instanceof \WP_HTTP_Requests_Response ) {
			$final = (string) $response['http_response']->get_response_object()->url;
			if ( '' !== $final && ! self::own_host( $final ) ) {
				return null;
			}
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return null;
		}

		// Strip <head> so a <h1> that only appears in inline SVG sprites or
		// meta is ignored — we want the visible document heading. We only reach
		// here when the editor/builder content has no H1, so any non-empty
		// <h1> in the body comes from the theme template, hero, or chrome.
		$body = preg_replace( '/<head\b[^>]*>.*?<\/head>/is', '', $body );

		return (bool) preg_match( '/<h1\b[^>]*>\s*\S.*?<\/h1>/is', (string) $body );
	}
}
