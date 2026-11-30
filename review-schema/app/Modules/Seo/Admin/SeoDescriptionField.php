<?php
/**
 * Meta description field in the post editors (block editor panel, classic
 * metabox and the Elementor SchemaEngine AI panel).
 *
 * The field edits `_rtrs_seo_desc` only while SEO Metadata Management is ON and
 * SchemaEngine AI is the effective description owner. When an SEO plugin (or
 * the theme) owns the description, a read-only note names the owner instead.
 *
 * A user edit releases the H1 sync marker (SeoMetaMigration::release()), so it
 * never starts following the SEO plugin. A submitted value equal to the value
 * stored before the request began (or to the value the page loaded with) is
 * not a user edit: it neither overwrites a newer synchronized copy nor
 * releases the marker.
 *
 * @package Rtrs\Modules\Seo\Admin
 */

namespace Rtrs\Modules\Seo\Admin;

use Rtrs\AI\AIInit;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Seo\Helpers\SeoMeta;
use Rtrs\Modules\Seo\Helpers\SeoMetaMigration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SeoDescriptionField
 */
class SeoDescriptionField {

	/**
	 * Description meta key.
	 */
	const META_KEY = '_rtrs_seo_desc';

	/**
	 * Classic form field: the description.
	 */
	const FIELD = 'rtrs_seo_desc';

	/**
	 * Classic form field: the description the page loaded with.
	 */
	const LOADED_FIELD = 'rtrs_seo_desc_loaded';

	/**
	 * Block editor (REST) companion attribute: the description the editor
	 * loaded, sent by the panel together with a user edit.
	 */
	const REST_LOADED = 'rtrs_seo_desc_loaded';

	/**
	 * Classic form field: nonce (action rtrs()->getNonceId()).
	 */
	const NONCE_FIELD = 'rtrs_seo_desc_nonce';

	/**
	 * Recommended length range shown by the counter.
	 */
	const MIN_LENGTH = 120;
	const MAX_LENGTH = 160;

	/**
	 * Product name emphasised in the owner line.
	 */
	const BRAND = 'SchemaEngine AI';

	/**
	 * Stored description per post, captured before this request wrote anything.
	 *
	 * @var array<int,string>
	 */
	private static $snapshot = [];

	/**
	 * Description submitted through the block editor (REST meta) per post:
	 * [ 'value' => submitted, 'user' => whether it is a user edit ].
	 *
	 * @var array<int,array{value:string,user:bool}>
	 */
	private static $rest_edit = [];

	/**
	 * Description submitted with an Elementor document save per post:
	 * [ 'value' => submitted, 'loaded' => value the editor loaded with ].
	 *
	 * @var array<int,array{value:string,loaded:?string}>
	 */
	private static $elementor_edit = [];

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_action( 'add_meta_boxes', [ __CLASS__, 'add_metabox' ], 10, 2 );
		add_action( 'load-post.php', [ __CLASS__, 'snapshot_classic' ] );
		add_action( 'save_post', [ __CLASS__, 'save_classic' ], 5, 2 );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'snapshot_rest' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'forget_rest' ] );
		add_filter( 'update_post_metadata', [ __CLASS__, 'filter_rest_write' ], 10, 4 );
		add_action( 'added_post_meta', [ __CLASS__, 'after_rest_write' ], 10, 4 );
		add_action( 'updated_post_meta', [ __CLASS__, 'after_rest_write' ], 10, 4 );
		add_action( 'enqueue_block_editor_assets', [ __CLASS__, 'enqueue_block_editor' ] );
		add_filter( 'elementor/document/save/data', [ __CLASS__, 'take_elementor' ], 10, 2 );
		add_action( 'elementor/document/after_save', [ __CLASS__, 'save_elementor' ], 10, 1 );
	}

	/**
	 * Whether the field is shown and saved for a post: SEO Metadata Management
	 * ON and SchemaEngine AI the effective description owner.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function editable( $post_id ) {
		return ModuleSwitch::features_enabled()
			&& self::supports( get_post_type( $post_id ) )
			&& SeoMeta::OWNER_SELF === SeoMeta::description_owner( (int) $post_id );
	}

	/**
	 * Whether a post type gets the field (the analysed post types).
	 *
	 * @param string|false $post_type Post type.
	 * @return bool
	 */
	public static function supports( $post_type ) {
		return is_string( $post_type ) && in_array( $post_type, AIInit::getSupportedPostTypes(), true );
	}

	/**
	 * Read-only note naming the owner when the field is not editable.
	 *
	 * @param int $post_id Post ID.
	 * @return string Plain text.
	 */
	public static function owner_note( $post_id ) {
		if ( ! ModuleSwitch::features_enabled() ) {
			$plugin = SeoMeta::active_seo_plugin();
			if ( '' !== $plugin && isset( SeoMeta::SUPPORTED_NAMES[ $plugin ] ) ) {
				/* translators: %s: SEO plugin name. */
				return sprintf( __( 'The meta description is managed by %s (SEO Metadata Management is off).', 'review-schema' ), SeoMeta::SUPPORTED_NAMES[ $plugin ] );
			}
			return __( 'SEO Metadata Management is off, so SchemaEngine AI does not manage the meta description.', 'review-schema' );
		}

		$owner = SeoMeta::description_owner( (int) $post_id );
		if ( isset( SeoMeta::SUPPORTED_NAMES[ $owner ] ) ) {
			$name = SeoMeta::SUPPORTED_NAMES[ $owner ];
		} else {
			$name = SeoMeta::external_seo_plugin();
		}
		if ( '' === $name ) {
			return __( 'The meta description is managed by another plugin or your theme.', 'review-schema' );
		}

		/* translators: %s: plugin name. */
		return sprintf( __( 'The meta description is managed by %s.', 'review-schema' ), $name );
	}

	/**
	 * Owner line shown with the editable field.
	 *
	 * @return string Plain text.
	 */
	public static function owner_line() {
		$plugin = SeoMeta::active_seo_plugin();
		if ( '' !== $plugin && isset( SeoMeta::SUPPORTED_NAMES[ $plugin ] ) ) {
			/* translators: %s: SEO plugin name. */
			return sprintf( __( 'Used by SchemaEngine AI in place of %s\'s description.', 'review-schema' ), SeoMeta::SUPPORTED_NAMES[ $plugin ] );
		}

		return __( 'Used by SchemaEngine AI for the meta description tag.', 'review-schema' );
	}

	/**
	 * Owner line as escaped HTML with the product name in bold.
	 *
	 * @return string HTML.
	 */
	public static function owner_line_html() {
		$brand = esc_html( self::BRAND );

		return str_replace( $brand, '<strong>' . $brand . '</strong>', esc_html( self::owner_line() ) );
	}

	/**
	 * Register the meta for the block editor (REST, edit context only).
	 *
	 * @return void
	 */
	public static function register_meta() {
		if ( ! ModuleSwitch::features_enabled() ) {
			return;
		}

		foreach ( AIInit::getSupportedPostTypes() as $post_type ) {
			register_post_meta(
				$post_type,
				self::META_KEY,
				[
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => [
						'schema' => [
							'type'    => 'string',
							'context' => [ 'edit' ],
						],
					],
					'sanitize_callback' => [ __CLASS__, 'sanitize' ],
					'auth_callback'     => [ __CLASS__, 'can_edit' ],
				]
			);
		}
	}

	/**
	 * Sanitize a description.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function sanitize( $value ) {
		return is_string( $value ) ? sanitize_textarea_field( $value ) : '';
	}

	/**
	 * REST meta auth: the user can edit the post and the field is editable.
	 *
	 * @param bool   $allowed  Whether the user can add the meta.
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post ID.
	 * @return bool
	 */
	public static function can_edit( $allowed, $meta_key, $post_id ) {
		return current_user_can( 'edit_post', (int) $post_id ) && self::editable( (int) $post_id );
	}

	/**
	 * Classic editor metabox (the block editor uses the document panel).
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Post.
	 * @return void
	 */
	public static function add_metabox( $post_type, $post ) {
		if ( ! $post instanceof \WP_Post || ! self::supports( $post_type ) || use_block_editor_for_post( $post ) ) {
			return;
		}
		// SEO Metadata Management off: no field anywhere.
		if ( ! ModuleSwitch::features_enabled() ) {
			return;
		}
		// The classic SchemaEngine AI panel carries the field (its own section).
		if ( AIInit::classic_panel_applies( $post ) ) {
			return;
		}

		add_meta_box(
			'rtrs-seo-description',
			__( 'Meta Description', 'review-schema' ),
			[ __CLASS__, 'render_metabox' ],
			$post_type,
			'side',
			'default'
		);
	}

	/**
	 * Classic SchemaEngine AI panel: the "Meta Description" section (between the
	 * panel and its Content Analysis report). Inside the post form, so the field
	 * saves on Update exactly as the metabox did (save_classic()).
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function render_panel_section( $post ) {
		if ( ! $post instanceof \WP_Post || ! ModuleSwitch::features_enabled() || ! self::supports( $post->post_type ) ) {
			return;
		}
		echo '<div id="rtrs-meta-desc-section" class="rtrs-seo-desc-section"><div class="aise-divider"></div>';
		echo '<h3 class="aise-d5-toolbar__title rtrs-seo-desc-section__title">' . esc_html__( 'Meta Description', 'review-schema' ) . '</h3>';
		self::render_metabox( $post );
		echo '</div>';
	}

	/**
	 * Render the field (classic metabox, or the classic AI panel's section).
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function render_metabox( $post ) {
		if ( ! self::editable( $post->ID ) ) {
			echo '<p class="rtrs-seo-desc__note">' . esc_html( self::owner_note( $post->ID ) ) . '</p>';
			return;
		}

		$value = (string) get_post_meta( $post->ID, self::META_KEY, true );
		wp_nonce_field( rtrs()->getNonceId(), self::NONCE_FIELD );
		printf(
			'<textarea id="rtrs-seo-desc-field" class="widefat" rows="4" name="%1$s" data-min="%3$d" data-max="%4$d">%2$s</textarea>',
			esc_attr( self::FIELD ),
			esc_textarea( $value ),
			(int) self::MIN_LENGTH,
			(int) self::MAX_LENGTH
		);
		printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( self::LOADED_FIELD ), esc_attr( $value ) );
		printf(
			'<p class="rtrs-seo-desc__count"><span id="rtrs-seo-desc-count">%1$d</span> %2$s</p>',
			(int) mb_strlen( $value ),
			/* translators: 1: minimum, 2: maximum recommended characters. */
			esc_html( sprintf( __( 'characters (aim for %1$d–%2$d)', 'review-schema' ), self::MIN_LENGTH, self::MAX_LENGTH ) )
		);
		echo '<p class="rtrs-seo-desc__owner description">' . wp_kses( self::owner_line_html(), [ 'strong' => [] ] ) . '</p>';
	}

	/**
	 * Classic save request: remember the stored description before anything
	 * in this request (e.g. an SEO plugin save and its sync) changes it.
	 *
	 * @return void
	 */
	public static function snapshot_classic() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Read-only snapshot; the save verifies the nonce.
		if ( ! isset( $_POST['action'], $_POST['post_ID'] ) || 'editpost' !== $_POST['action'] ) {
			return;
		}
		$post_id = absint( wp_unslash( $_POST['post_ID'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $post_id ) {
			self::$snapshot[ $post_id ] = (string) get_post_meta( $post_id, self::META_KEY, true );
		}
	}

	/**
	 * Save the classic field.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function save_classic( $post_id, $post ) {
		if ( ! isset( $_POST[ self::FIELD ], $_POST[ self::NONCE_FIELD ], $_POST['post_ID'] ) || absint( wp_unslash( $_POST['post_ID'] ) ) !== (int) $post_id ) {
			return; // Only the post the form edits.
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), rtrs()->getNonceId() ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! self::editable( $post_id ) ) {
			return;
		}

		$new    = self::sanitize( wp_unslash( $_POST[ self::FIELD ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by self::sanitize().
		$loaded = isset( $_POST[ self::LOADED_FIELD ] ) ? self::sanitize( wp_unslash( $_POST[ self::LOADED_FIELD ] ) ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by self::sanitize().

		self::save_submitted( $post_id, $new, $loaded );
	}

	/**
	 * Save a submitted description when it is a user edit (classic form or
	 * Elementor document save), and release the sync marker.
	 *
	 * @param int         $post_id Post ID.
	 * @param string      $new     Sanitized submitted description.
	 * @param string|null $loaded  Sanitized description the editor loaded with, if sent.
	 * @return void
	 */
	private static function save_submitted( $post_id, $new, $loaded ) {
		$before = isset( self::$snapshot[ $post_id ] ) ? self::$snapshot[ $post_id ] : (string) get_post_meta( $post_id, self::META_KEY, true );

		// Unchanged since the page loaded or since the request began: not a user edit.
		if ( self::same( $new, $before ) || ( null !== $loaded && self::same( $new, $loaded ) ) ) {
			return;
		}

		if ( '' === trim( $new ) ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			update_post_meta( $post_id, self::META_KEY, wp_slash( $new ) );
		}
		SeoMetaMigration::release( $post_id );
	}

	/**
	 * Elementor document save: take the description out of the page settings
	 * (so Elementor does not store it in `_elementor_page_settings`) and keep it
	 * for save_elementor(). Autosaves and drafts of a published post (Elementor
	 * saves those to an autosave revision) are dropped: the description is only
	 * written with a save of the post itself.
	 *
	 * @param array $data     Document save data (elements, settings).
	 * @param mixed $document Elementor document.
	 * @return array
	 */
	public static function take_elementor( $data, $document ) {
		if ( ! is_array( $data ) || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) || ! array_key_exists( self::FIELD, $data['settings'] ) ) {
			return $data;
		}
		$value  = $data['settings'][ self::FIELD ];
		$loaded = isset( $data['settings'][ self::LOADED_FIELD ] ) ? $data['settings'][ self::LOADED_FIELD ] : null;
		unset( $data['settings'][ self::FIELD ], $data['settings'][ self::LOADED_FIELD ] );

		if ( ! is_object( $document ) || ! method_exists( $document, 'get_main_id' ) || ! method_exists( $document, 'is_autosave' ) || ! is_string( $value ) ) {
			return $data;
		}
		$is_autosave = $document->is_autosave() || ( isset( $data['settings']['post_status'] ) && 'autosave' === $data['settings']['post_status'] );
		$post_id     = (int) $document->get_main_id();
		if ( $is_autosave || ! $post_id ) {
			return $data;
		}

		self::$snapshot[ $post_id ]       = (string) get_post_meta( $post_id, self::META_KEY, true );
		self::$elementor_edit[ $post_id ] = [
			'value'  => self::sanitize( $value ),
			'loaded' => is_string( $loaded ) ? self::sanitize( $loaded ) : null,
		];

		return $data;
	}

	/**
	 * After an Elementor document save: save the description taken by
	 * take_elementor() when it is a user edit.
	 *
	 * @param mixed $document Elementor document.
	 * @return void
	 */
	public static function save_elementor( $document ) {
		if ( ! is_object( $document ) || ! method_exists( $document, 'get_main_id' ) ) {
			return;
		}
		$post_id = (int) $document->get_main_id();
		if ( ! isset( self::$elementor_edit[ $post_id ] ) ) {
			return;
		}
		$edit = self::$elementor_edit[ $post_id ];
		unset( self::$elementor_edit[ $post_id ] );

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) || ! self::editable( $post_id ) ) {
			return;
		}

		self::save_submitted( $post_id, $edit['value'], $edit['loaded'] );
		unset( self::$snapshot[ $post_id ] );
	}

	/**
	 * Field settings for the Elementor SchemaEngine AI panel (same rules as the
	 * block editor panel).
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Null when the panel shows nothing (SEO Metadata off and
	 *                    no SEO plugin to name, or an unsupported post type).
	 */
	public static function elementor_config( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || ! self::supports( get_post_type( $post_id ) ) || ( ! ModuleSwitch::features_enabled() && '' === SeoMeta::active_seo_plugin() ) ) {
			return null;
		}
		$editable = self::editable( $post_id );

		return [
			'field'       => self::FIELD,
			'loadedField' => self::LOADED_FIELD,
			'editable'    => $editable,
			'value'       => $editable ? (string) get_post_meta( $post_id, self::META_KEY, true ) : '',
			'note'        => $editable ? '' : self::owner_note( $post_id ),
			'owner'       => $editable ? self::owner_line() : '',
			'brand'       => self::BRAND,
			'min'         => self::MIN_LENGTH,
			'max'         => self::MAX_LENGTH,
			'i18n'        => self::field_i18n(),
		];
	}

	/**
	 * Field strings shared by the block editor and Elementor panels.
	 *
	 * @return array<string,string>
	 */
	private static function field_i18n() {
		return [
			'title'       => __( 'Meta Description', 'review-schema' ),
			/* translators: 1: minimum, 2: maximum recommended characters. */
			'count'       => sprintf( __( 'characters (aim for %1$d–%2$d)', 'review-schema' ), self::MIN_LENGTH, self::MAX_LENGTH ),
			'placeholder' => __( 'Summarise the page in one or two sentences for search results…', 'review-schema' ),
		];
	}

	/**
	 * Block editor save (REST): remember the submitted description and the
	 * stored one before the request writes anything.
	 *
	 * @param mixed            $response Response (passed through).
	 * @param array            $handler  Route handler (unused).
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function snapshot_rest( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), [ 'POST', 'PUT', 'PATCH' ], true ) ) {
			return $response;
		}
		if ( ! preg_match( '#^/wp/v2/[\w-]+/(\d+)/?$#', $request->get_route(), $m ) ) {
			return $response;
		}
		$meta = $request->get_param( 'meta' );
		if ( ! is_array( $meta ) || ! array_key_exists( self::META_KEY, $meta ) || ! is_string( $meta[ self::META_KEY ] ) ) {
			return $response;
		}

		// The editor sends every registered meta value whenever any meta is
		// edited, so the description alone does not show a user edit. The
		// panel sends the value it loaded with an edit; without it, or equal
		// to it or to the stored value, the description is not written.
		$post_id = (int) $m[1];
		if ( ! self::supports( get_post_type( $post_id ) ) ) {
			return $response; // Not a post of a supported type (e.g. /wp/v2/users/1).
		}
		$submitted = self::sanitize( $meta[ self::META_KEY ] );
		$loaded    = $request->get_param( self::REST_LOADED );
		$stored    = (string) get_post_meta( $post_id, self::META_KEY, true );

		self::$snapshot[ $post_id ]  = $stored;
		self::$rest_edit[ $post_id ] = [
			'value' => $submitted,
			'user'  => is_string( $loaded ) && ! self::same( $submitted, $loaded ) && ! self::same( $submitted, $stored ),
		];

		return $response;
	}

	/**
	 * End of a REST request: forget its submitted descriptions.
	 *
	 * @param mixed $response Response (passed through).
	 * @return mixed
	 */
	public static function forget_rest( $response ) {
		self::$rest_edit = [];
		self::$snapshot  = [];

		return $response;
	}

	/**
	 * Skip a REST write of the submitted description that is not a user edit,
	 * so a newer synchronized copy is kept.
	 *
	 * @param null|bool $check      Short-circuit value.
	 * @param int       $post_id    Post ID.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value New value.
	 * @return null|bool
	 */
	public static function filter_rest_write( $check, $post_id, $meta_key, $meta_value ) {
		if ( self::META_KEY !== $meta_key || ! isset( self::$rest_edit[ $post_id ] ) ) {
			return $check;
		}
		$edit = self::$rest_edit[ $post_id ];
		if ( ! $edit['user'] && self::same( $meta_value, $edit['value'] ) ) {
			unset( self::$rest_edit[ $post_id ] );
			return true;
		}

		return $check;
	}

	/**
	 * After the REST write of a user edit: release the sync marker.
	 *
	 * @param int    $meta_id    Meta ID (unused).
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Stored value.
	 * @return void
	 */
	public static function after_rest_write( $meta_id, $post_id, $meta_key, $meta_value ) {
		if ( self::META_KEY !== $meta_key || ! isset( self::$rest_edit[ $post_id ] ) ) {
			return;
		}
		$edit = self::$rest_edit[ $post_id ];
		if ( ! $edit['user'] || ! self::same( $meta_value, $edit['value'] ) ) {
			return; // Another writer (e.g. the sync) in the same request.
		}
		unset( self::$rest_edit[ $post_id ] );
		SeoMetaMigration::release( $post_id );
	}

	/**
	 * Block editor document panel.
	 *
	 * @return void
	 */
	public static function enqueue_block_editor() {
		$screen = get_current_screen();
		if ( ! $screen || ! $screen->is_block_editor() || ! self::supports( $screen->post_type ) ) {
			return;
		}
		$post_id = (int) get_the_ID();
		// SEO Metadata Management off: no field anywhere.
		if ( ! $post_id || ! ModuleSwitch::features_enabled() ) {
			return;
		}

		wp_enqueue_script(
			'rtrs-seo-description-panel',
			rtrs()->get_assets_uri( 'js/seo-description-panel.js' ),
			[ 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n' ],
			rtrs()->get_assets_version( 'js/seo-description-panel.js' ),
			true
		);
		$editable = self::editable( $post_id );
		wp_localize_script(
			'rtrs-seo-description-panel',
			'rtrsSeoDesc',
			[
				'metaKey'  => self::META_KEY,
				'loadedKey' => self::REST_LOADED,
				'editable' => $editable,
				'note'     => $editable ? '' : self::owner_note( $post_id ),
				'owner'    => $editable ? self::owner_line() : '',
				'brand'    => self::BRAND,
				'min'      => self::MIN_LENGTH,
				'max'      => self::MAX_LENGTH,
				'i18n'     => self::field_i18n(),
			]
		);
	}

	/**
	 * Whether two descriptions are the same after sanitization.
	 *
	 * @param mixed $a Value.
	 * @param mixed $b Value.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		return trim( self::sanitize( $a ) ) === trim( self::sanitize( $b ) );
	}
}
