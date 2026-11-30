<?php
/**
 * Building schema must never break the page (D28).
 *
 * @package Rtrs\Helpers
 */

namespace Rtrs\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a schema build so that an error inside it (ours, an add-on's or a
 * filter's) costs only that schema: on any Throwable the build's output
 * buffers are closed, the fallback is returned and the page renders
 * normally. One line per request goes to the PHP error log, only while
 * WP_DEBUG_LOG is on.
 */
class SchemaGuard {

	/** Prefix of the log line. */
	const LOG_PREFIX = '[SchemaEngine AI]';

	/** Longest error message kept in the log line. */
	const MESSAGE_MAX = 300;

	/**
	 * Whether this request has logged already.
	 *
	 * @var bool
	 */
	private static $logged = false;

	/**
	 * Run a schema build.
	 *
	 * @param callable $build    The build.
	 * @param mixed    $fallback Returned when the build throws.
	 * @param string   $what     What was skipped, for the log (e.g. "automatic product schema").
	 * @param int      $post_id  Post ID, for the log.
	 * @return mixed The build's result, or $fallback.
	 */
	public static function run( callable $build, $fallback, $what, $post_id = 0 ) {
		$level = ob_get_level();
		try {
			return $build();
		} catch ( \Throwable $e ) {
			// A half-built output buffer must not end up in the page.
			while ( ob_get_level() > $level && ob_end_clean() ) {
				continue;
			}
			self::log( $what, $post_id, $e );

			return $fallback;
		}
	}

	/**
	 * Log a skipped build: once per request, only while WP_DEBUG_LOG is on.
	 * Site paths are left out.
	 *
	 * @param string     $what    What was skipped.
	 * @param int        $post_id Post ID.
	 * @param \Throwable $e       The error.
	 * @return void
	 */
	public static function log( $what, $post_id, \Throwable $e ) {
		if ( self::$logged || ! ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) ) {
			return;
		}
		self::$logged = true;
		$message      = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( self::relative( $e->getMessage() ) ) ) );
		if ( strlen( $message ) > self::MESSAGE_MAX ) {
			$message = ( function_exists( 'mb_substr' ) ? mb_substr( $message, 0, self::MESSAGE_MAX ) : substr( $message, 0, self::MESSAGE_MAX ) ) . '…';
		}

		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only while WP_DEBUG_LOG is on, once per request.
			sprintf(
				'%s %s skipped for post %d: %s: %s in %s:%d',
				self::LOG_PREFIX,
				sanitize_text_field( (string) $what ),
				(int) $post_id,
				get_class( $e ),
				$message,
				self::relative( wp_normalize_path( $e->getFile() ) ),
				(int) $e->getLine()
			)
		);
	}

	/**
	 * A text without the site's absolute paths (ABSPATH, and WP_CONTENT_DIR
	 * when it lives elsewhere).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function relative( $text ) {
		$text = (string) $text;
		foreach ( array_unique( [ untrailingslashit( WP_CONTENT_DIR ), untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) ] ) as $root ) {
			$text = str_replace( $root, 'wp-content', $text );
		}

		return str_replace( array_unique( [ ABSPATH, wp_normalize_path( ABSPATH ) ] ), '', $text );
	}
}
