<?php
/**
 * Saved video reviews without Pro: display only.
 *
 * Video upload, recording and the video settings are SchemaEngine AI Pro.
 * Videos already saved with a review keep displaying in the free plugin
 * (Developer decision, 2026-11-11): a hosted video plays in a plain HTML5
 * player, an external YouTube link opens in the lightbox. With Pro active,
 * Pro renders the videos itself and this class prints nothing.
 *
 * @package Rtrs\Modules\Review\Hooks
 */

namespace Rtrs\Modules\Review\Hooks;

use Rtrs\Modules\Review\Helpers\ReviewFns;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ReviewVideoDisplay
 */
class ReviewVideoDisplay {

	use SingletonTrait;

	/**
	 * YouTube URL pattern (video ID in group 1).
	 */
	const YOUTUBE_PATTERN = '#^(?:https?://)?(?:www\.)?(?:youtu\.be/|youtube\.com(?:/embed/|/v/|/watch\?v=|/watch\?.+&v=))([\w-]{11})(?:.+)?$#x';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	private function __construct() {
		// After Pro's renderer (priority 10), which takes over when present.
		add_action( 'rtrs_review_attachment_media', [ __CLASS__, 'render' ], 20, 3 );
	}

	/**
	 * Print the saved videos of one review when no other renderer (Pro) does.
	 *
	 * Hosted videos are printed only when the attachment is a video uploaded
	 * through a review and bound to this exact review (the binding rule of the
	 * upload / delete paths); anything else is skipped.
	 *
	 * @param mixed $attachment Stored `rt_attachment` meta.
	 * @param mixed $p_meta     Review config of the post type.
	 * @param int   $comment_id Review ID.
	 * @return void
	 */
	public static function render( $attachment, $p_meta, $comment_id = 0 ) {
		if ( self::other_renderer() ) {
			return;
		}
		$enabled = is_array( $p_meta ) && isset( $p_meta['video_review'][0] ) && '1' === (string) $p_meta['video_review'][0];
		if ( ! $enabled || ! is_array( $attachment ) || empty( $attachment['videos'] ) || ! is_array( $attachment['videos'] ) ) {
			return;
		}
		$comment_id = absint( $comment_id );
		$self       = isset( $attachment['video_source'] ) && 'self' === $attachment['video_source'];

		foreach ( $attachment['videos'] as $video ) {
			$item = $self ? self::hosted_item( $video, $comment_id ) : self::external_item( $video );
			if ( '' !== $item ) {
				echo $item; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_url() / esc_attr() / absint() below.
			}
		}
	}

	/**
	 * A hosted video bound to the review, as an HTML5 player.
	 *
	 * @param mixed $video      Attachment ID.
	 * @param int   $comment_id Review ID.
	 * @return string
	 */
	private static function hosted_item( $video, $comment_id ) {
		$id = is_scalar( $video ) && ctype_digit( (string) $video ) ? absint( $video ) : 0;
		if ( ! $id || ! $comment_id || ! ReviewFns::isReviewUpload( $id ) || ReviewFns::getReviewAttachmentBinding( $id ) !== $comment_id ) {
			return '';
		}
		if ( 0 !== strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			return '';
		}
		$url = wp_get_attachment_url( $id );
		if ( ! $url ) {
			return '';
		}

		return '<div class="rtrs-media-item rtrs-media-video"><video class="rtrs-review-video" src="' . esc_url( $url ) . '" data-attachment-id="' . absint( $id ) . '" controls preload="none" width="160" aria-label="' . esc_attr__( 'Review video', 'review-schema' ) . '"></video></div>';
	}

	/**
	 * An external YouTube video, opened in the lightbox.
	 *
	 * Only the video id is handed to the script, which builds the player itself
	 * with a fixed host and fixed iframe permissions. The id is printed as a
	 * data attribute instead of an iframe configuration, so review markup copied
	 * into post content cannot describe a frame of its own; `data-rtrs-lb` is the
	 * per-request trust marker the script checks before acting at all.
	 *
	 * @param mixed $video Video URL.
	 * @return string
	 */
	private static function external_item( $video ) {
		if ( ! is_string( $video ) || ! preg_match( self::YOUTUBE_PATTERN, $video, $m ) ) {
			return '';
		}
		$embed = 'https://www.youtube.com/embed/' . $m[1];

		return '<div class="rtrs-media-item rtrs-media-video"><img src="' . esc_url( 'https://img.youtube.com/vi/' . $m[1] . '/default.jpg' ) . '" style="width: 80px;" alt="' . esc_attr__( 'Review video', 'review-schema' ) . '"><a href="' . esc_url( $embed . '?rel=0&autoplay=1' ) . '" data-rtrs-lightbox="youtube" data-rtrs-video-id="' . esc_attr( $m[1] ) . '"' . ReviewFns::lightboxAttr() . ' class="rtrs-video-icon"><i class="rtrs-play"></i></a></div>';
	}

	/**
	 * Whether another callback (Pro's video renderer) handles the hook.
	 *
	 * @return bool
	 */
	private static function other_renderer() {
		global $wp_filter;
		$hook = isset( $wp_filter['rtrs_review_attachment_media'] ) ? $wp_filter['rtrs_review_attachment_media'] : null;
		if ( ! $hook instanceof \WP_Hook ) {
			return false;
		}
		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( [ __CLASS__, 'render' ] !== $callback['function'] && __CLASS__ . '::render' !== $callback['function'] ) {
					return true;
				}
			}
		}

		return false;
	}
}
