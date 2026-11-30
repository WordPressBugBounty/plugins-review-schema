<?php
/**
 * Validated upload pipeline for review media.
 *
 * Shared by the Free image upload endpoint and the Pro video upload endpoint
 * so both enforce one rule set:
 *
 *  1. Authorization — nonce (CSRF only), upload permission, an explicit,
 *     publicly viewable target post, and the post type's per-media switch.
 *  2. Validation    — size and the REAL file content against an explicit
 *     allowlist; the browser-supplied `$_FILES[...]['type']` is never trusted.
 *  3. Storage       — wp_handle_upload() restricted to the same allowlist,
 *     attachment creation, and removal of the stored file on any later failure.
 *
 * @package Rtrs\Modules\Review\Helpers
 */

namespace Rtrs\Modules\Review\Helpers;

use Rtrs\Helpers\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ReviewMediaUpload
 */
class ReviewMediaUpload {

	/**
	 * Image media type.
	 */
	const TYPE_IMAGE = 'image';

	/**
	 * Video media type.
	 */
	const TYPE_VIDEO = 'video';

	/**
	 * Sniffed MIME types accepted as video content outside the `video/` family.
	 * libmagic commonly reports Ogg video as `application/ogg`.
	 *
	 * @var string[]
	 */
	const VIDEO_EXTRA_REAL_MIMES = [ 'application/ogg' ];

	/**
	 * Media type: self::TYPE_IMAGE or self::TYPE_VIDEO.
	 *
	 * @var string
	 */
	protected $type;

	/**
	 * `$_FILES` field name.
	 *
	 * @var string
	 */
	protected $field;

	/**
	 * Configured type allowlist as stored in the media settings ("image/png").
	 *
	 * @var string[]
	 */
	protected $configured_types;

	/**
	 * Maximum file size in bytes.
	 *
	 * @var int
	 */
	protected $max_bytes;

	/**
	 * Constructor.
	 *
	 * @param string $type             Media type: self::TYPE_IMAGE or self::TYPE_VIDEO.
	 * @param string $field            `$_FILES` field name.
	 * @param mixed  $configured_types Allowlist from the media settings.
	 * @param mixed  $max_kb           Maximum size in KB from the media settings.
	 */
	public function __construct( $type, $field, $configured_types, $max_kb ) {
		$this->type             = self::TYPE_VIDEO === $type ? self::TYPE_VIDEO : self::TYPE_IMAGE;
		$this->field            = (string) $field;
		$this->configured_types = is_array( $configured_types ) ? array_values( array_filter( $configured_types, 'is_string' ) ) : [];
		$this->max_bytes        = absint( $max_kb ) * KB_IN_BYTES;
	}

	/**
	 * Run the full pipeline for the current request.
	 *
	 * @return array|\WP_Error { id: int, name: string, url: string } on success.
	 */
	public function handle() {
		$post_id = $this->authorize();
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$file = $this->request_file();
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$mimes = $this->allowed_mimes();
		if ( empty( $mimes ) ) {
			return new \WP_Error( 'rtrs_upload_type', esc_html__( 'No supported file types are configured for this upload.', 'review-schema' ) );
		}

		$valid = $this->validate( $file, $mimes );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return $this->store( $file, $mimes );
	}

	/**
	 * Authorize the request against an explicit review target.
	 *
	 * @return int|\WP_Error Target post ID.
	 */
	public function authorize() {
		// CSRF protection only — this nonce is rendered to every visitor.
		if ( ! wp_verify_nonce( Functions::get_nonce(), rtrs()->getNonceId() ) ) {
			return new \WP_Error( 'rtrs_upload_nonce', esc_html__( 'Not allowed', 'review-schema' ), [ 'status' => 403 ] );
		}

		if ( ! ReviewFns::canUploadMedia() ) {
			return new \WP_Error( 'rtrs_upload_login', esc_html__( 'You must be logged in to upload files.', 'review-schema' ), [ 'status' => 403 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$raw     = isset( $_POST['post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['post_id'] ) ) : '';
		$post_id = is_scalar( $raw ) && ctype_digit( (string) $raw ) ? absint( $raw ) : 0;

		if ( ! $post_id || ! ReviewFns::isPublicReviewTarget( $post_id ) ) {
			return new \WP_Error( 'rtrs_upload_target', esc_html__( 'Invalid review target.', 'review-schema' ), [ 'status' => 403 ] );
		}

		// Same rule the review save path applies before binding an attachment.
		if ( ! ReviewFns::canAttachReviewMedia( $post_id, $this->type ) ) {
			return new \WP_Error( 'rtrs_upload_disabled', esc_html__( 'Uploads of this type are not enabled for this review.', 'review-schema' ), [ 'status' => 403 ] );
		}

		return $post_id;
	}

	/**
	 * Read the single uploaded file for this endpoint.
	 *
	 * @return array|\WP_Error
	 */
	protected function request_file() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in authorize(); the file is validated by validate() and wp_handle_upload().
		$file = isset( $_FILES[ $this->field ] ) ? $_FILES[ $this->field ] : null;

		if ( ! is_array( $file ) ) {
			return new \WP_Error( 'rtrs_upload_missing', esc_html__( 'No file was uploaded.', 'review-schema' ) );
		}

		foreach ( [ 'name', 'tmp_name', 'size', 'error' ] as $key ) {
			// Multi-file arrays (name[]=…) are not accepted.
			if ( ! isset( $file[ $key ] ) || ! is_scalar( $file[ $key ] ) ) {
				return new \WP_Error( 'rtrs_upload_missing', esc_html__( 'No file was uploaded.', 'review-schema' ) );
			}
		}

		return $file;
	}

	/**
	 * Map the configured allowlist onto WordPress's allowed MIME types.
	 *
	 * Settings store "{type}/{ext}" labels (e.g. "video/mov"), not real MIME
	 * types. Each label's extension must belong to this media type's extension
	 * family and to get_allowed_mime_types() for the current user, so the result
	 * can only narrow — never broaden — what WordPress itself permits.
	 *
	 * @return array<string,string> Extension => real MIME type.
	 */
	public function allowed_mimes() {
		$ext_types = wp_get_ext_types();
		$family    = isset( $ext_types[ $this->type ] ) ? $ext_types[ $this->type ] : [];
		$wp_mimes  = get_allowed_mime_types();
		$mimes     = [];

		foreach ( $this->configured_types as $label ) {
			if ( ! preg_match( '#^' . $this->type . '/([a-z0-9]+)$#', strtolower( $label ), $match ) ) {
				continue;
			}

			$ext = $match[1];
			if ( ! in_array( $ext, $family, true ) ) {
				continue;
			}

			foreach ( $wp_mimes as $exts => $mime ) {
				if ( in_array( $ext, explode( '|', $exts ), true ) && 0 === strpos( $mime, $this->type . '/' ) ) {
					$mimes[ $ext ] = $mime;
					break;
				}
			}
		}

		return $mimes;
	}

	/**
	 * Validate size and real content before anything is written.
	 *
	 * @param array                $file  Uploaded file.
	 * @param array<string,string> $mimes Allowed extension => MIME map.
	 *
	 * @return true|\WP_Error
	 */
	public function validate( array $file, array $mimes ) {
		$error = (int) $file['error'];
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return $this->too_large_error();
		}
		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return new \WP_Error( 'rtrs_upload_missing', esc_html__( 'No file was uploaded.', 'review-schema' ) );
		}
		if ( UPLOAD_ERR_OK !== $error || '' === (string) $file['tmp_name'] || ! is_readable( $file['tmp_name'] ) ) {
			return new \WP_Error( 'rtrs_upload_failed', esc_html__( 'The file could not be uploaded.', 'review-schema' ) );
		}

		$size = max( (int) $file['size'], (int) filesize( $file['tmp_name'] ) );
		if ( $size <= 0 ) {
			return new \WP_Error( 'rtrs_upload_failed', esc_html__( 'The file could not be uploaded.', 'review-schema' ) );
		}
		if ( $this->max_bytes <= 0 || $size > $this->max_bytes ) {
			return $this->too_large_error();
		}

		$checked = wp_check_filetype_and_ext( $file['tmp_name'], (string) $file['name'], $mimes );
		$ext     = isset( $checked['ext'] ) && is_string( $checked['ext'] ) ? strtolower( $checked['ext'] ) : '';
		$type    = isset( $checked['type'] ) && is_string( $checked['type'] ) ? $checked['type'] : '';

		if ( '' === $ext || ! isset( $mimes[ $ext ] ) || ! in_array( $type, $mimes, true ) ) {
			return $this->type_error( $mimes );
		}

		if ( ! $this->has_allowed_content( $file['tmp_name'], $mimes ) ) {
			return $this->type_error( $mimes );
		}

		return true;
	}

	/**
	 * Whether the file's sniffed content belongs to the allowed media type.
	 *
	 * Independent of wp_check_filetype_and_ext(), which accepts generic binary
	 * (application/octet-stream) for video extensions and skips the content
	 * check entirely when the fileinfo extension is missing.
	 *
	 * @param string               $path  Temporary file path.
	 * @param array<string,string> $mimes Allowed extension => MIME map.
	 *
	 * @return bool
	 */
	protected function has_allowed_content( $path, array $mimes ) {
		if ( self::TYPE_IMAGE === $this->type ) {
			$real = wp_get_image_mime( $path );

			return is_string( $real ) && in_array( $real, $mimes, true );
		}

		// Fails closed: without fileinfo the content cannot be verified.
		if ( ! function_exists( 'finfo_open' ) ) {
			return false;
		}

		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		$real  = $finfo ? finfo_file( $finfo, $path ) : false;

		if ( ! is_string( $real ) ) {
			return false;
		}

		return 0 === strpos( $real, 'video/' ) || in_array( $real, self::VIDEO_EXTRA_REAL_MIMES, true );
	}

	/**
	 * Store the validated file and create the attachment.
	 *
	 * @param array                $file  Uploaded file.
	 * @param array<string,string> $mimes Allowed extension => MIME map.
	 *
	 * @return array|\WP_Error
	 */
	public function store( array $file, array $mimes ) {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// Frontend/guest requests do not load the helpers that
		// wp_generate_attachment_metadata() depends on.
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}

		// `mimes` re-applies the allowlist inside core's own filetype check.
		$uploaded = $this->move_file(
			$file,
			[
				'test_form' => false,
				'mimes'     => $mimes,
			]
		);

		if ( ! is_array( $uploaded ) || isset( $uploaded['error'] ) || empty( $uploaded['file'] ) ) {
			$message = is_array( $uploaded ) && isset( $uploaded['error'] ) && is_string( $uploaded['error'] )
				? $uploaded['error']
				: esc_html__( 'The file could not be uploaded.', 'review-schema' );

			return new \WP_Error( 'rtrs_upload_failed', $message );
		}

		$path = $uploaded['file'];
		$mime = isset( $uploaded['type'] ) ? (string) $uploaded['type'] : '';

		if ( ! in_array( $mime, $mimes, true ) ) {
			wp_delete_file( $path );

			return $this->type_error( $mimes );
		}

		$name      = preg_replace( '/\.[^.]+$/', '', wp_basename( $path ) );
		$attach_id = wp_insert_attachment(
			[
				'guid'           => $uploaded['url'],
				'post_title'     => sanitize_text_field( $name ),
				'post_excerpt'   => '',
				'post_content'   => '',
				'post_mime_type' => $mime,
				'post_status'    => 'inherit',
				'comment_status' => 'closed',
			],
			$path,
			0,
			true
		);

		if ( is_wp_error( $attach_id ) || ! $attach_id ) {
			wp_delete_file( $path );

			return new \WP_Error( 'rtrs_upload_failed', esc_html__( 'The file could not be uploaded.', 'review-schema' ) );
		}

		if ( self::TYPE_IMAGE === $this->type ) {
			wp_update_attachment_metadata( $attach_id, wp_generate_attachment_metadata( $attach_id, $path ) );
		}

		update_post_meta( $attach_id, 'attach_type', 'review' );

		// Stamp guest uploads with the uploader's token so only they can remove it.
		if ( ! is_user_logged_in() ) {
			update_post_meta( $attach_id, ReviewFns::GUEST_OWNER_META, ReviewFns::getGuestUploadToken( true ) );
		}

		return [
			'id'   => (int) $attach_id,
			'name' => sanitize_text_field( $name ),
			'url'  => self::TYPE_IMAGE === $this->type ? (string) wp_get_attachment_image_url( $attach_id, 'thumbnail' ) : '',
		];
	}

	/**
	 * Move the uploaded file into the uploads directory.
	 *
	 * @param array $file      Uploaded file.
	 * @param array $overrides wp_handle_upload() overrides.
	 *
	 * @return array
	 */
	protected function move_file( array $file, array $overrides ) {
		return wp_handle_upload( $file, $overrides );
	}

	/**
	 * Send a pipeline error as JSON and exit.
	 *
	 * The message is plain text (tags stripped, entities decoded); clients must
	 * insert it as text, never as HTML.
	 *
	 * @param \WP_Error $error Error.
	 *
	 * @return void
	 */
	public static function send_error( \WP_Error $error ) {
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : null;
		$message = html_entity_decode( wp_strip_all_tags( $error->get_error_message() ), ENT_QUOTES, 'UTF-8' );

		wp_send_json_error( [ 'msg' => $message ], $status );
	}

	/**
	 * File-too-large error.
	 *
	 * @return \WP_Error
	 */
	protected function too_large_error() {
		return new \WP_Error(
			'rtrs_upload_size',
			sprintf(
				/* translators: %s: maximum allowed upload file size */
				esc_html__( 'File is too large. Max. upload file size is %s', 'review-schema' ),
				Functions::format_bytes( $this->max_bytes )
			)
		);
	}

	/**
	 * Unsupported-type error. Never echoes the client-supplied type.
	 *
	 * @param array<string,string> $mimes Allowed extension => MIME map.
	 *
	 * @return \WP_Error
	 */
	protected function type_error( array $mimes ) {
		return new \WP_Error(
			'rtrs_upload_type',
			sprintf(
				/* translators: %s: comma separated list of allowed file extensions */
				esc_html__( 'Invalid file type. Supported file types: %s', 'review-schema' ),
				implode( ', ', array_keys( $mimes ) )
			)
		);
	}
}
