<?php
/**
 * SchemaEngine AI - Bootstrap and initialization.
 *
 * Consolidates all AI schema functionality: component wiring,
 * asset enqueuing, metabox registration, and helper methods.
 *
 * @package Rtrs\AI
 * @since   1.0.0
 */

namespace Rtrs\AI;

use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ProtectedPost;
use Rtrs\Modules\Schema\Hooks\ElementorFaq;
use Rtrs\Modules\Seo\Analyzers\SeoAnalyzer;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIInit {

	use SingletonTrait;

	/**
	 * Post meta key for stored schema data.
	 *
	 * @var string
	 */
	const META_KEY = '_aise_schema_data';

	/**
	 * Post meta key for detected schema type.
	 *
	 * @var string
	 */
	const TYPE_META_KEY = '_aise_schema_type';

	/**
	 * Post meta key for classification confidence score.
	 *
	 * @var string
	 */
	const CONFIDENCE_META_KEY = '_aise_confidence';

	/**
	 * Post meta key for how the schema types were chosen: { source, reasons }
	 * (source: settings | suggested | combined; reasons: one plain-text line per
	 * type). Written by save-client-schema; any new save or a delete clears it.
	 *
	 * @var string
	 */
	const CLASSIFICATION_META_KEY = '_aise_classification';

	/**
	 * Options key in wp_options table.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'rtrs_ai_settings';

	/**
	 * Request param the Elementor editor adds to its AI requests (see
	 * elementorEditorGuard() — a workflow marker, not a security boundary).
	 *
	 * @var string
	 */
	const EDITOR_CONTEXT_PARAM = 'rtrs_editor';

	/**
	 * Value of EDITOR_CONTEXT_PARAM sent from the Elementor editor.
	 *
	 * @var string
	 */
	const EDITOR_CONTEXT_ELEMENTOR = 'elementor';

	/**
	 * WP_Error code returned when an AI action on an Elementor-managed post is
	 * requested from outside the Elementor editor.
	 *
	 * @var string
	 */
	const ELEMENTOR_REQUIRED_CODE = 'rtrs_elementor_editor_required';

	/**
	 * Setting keys that hold a provider credential.
	 *
	 * These never live in OPTION_NAME (which is autoloaded on every request and
	 * is shipped to the browser as part of the settings payload). Each is stored
	 * in its own non-autoloaded option instead. `api_key` is the pre-provider
	 * unified key, kept so existing installs keep working.
	 *
	 * @var string[]
	 */
	const SECRET_KEYS = [ 'openai_api_key', 'anthropic_api_key', 'gemini_api_key', 'api_key' ];

	/**
	 * Option-name prefix for an individual stored credential.
	 *
	 * @var string
	 */
	const SECRET_OPTION_PREFIX = 'rtrs_ai_secret_';

	/**
	 * Flag option marking the one-time move of secrets out of OPTION_NAME.
	 *
	 * @var string
	 */
	const SECRET_MIGRATED_FLAG = 'rtrs_ai_secrets_migrated';

	/**
	 * Sentinel the settings UI submits to clear a stored credential.
	 *
	 * An empty submitted value means "unchanged" — the browser no longer holds
	 * the secret, so it cannot echo it back, and treating empty as "erase" would
	 * wipe the key every time an unrelated AI setting is saved.
	 *
	 * @var string
	 */
	const SECRET_REMOVE = '__rtrs_remove_secret__';

	/**
	 * wp-config.php constant that overrides each stored credential.
	 *
	 * @var array<string,string>
	 */
	const SECRET_CONSTANTS = [
		'openai_api_key'    => 'RTRS_OPENAI_API_KEY',
		'anthropic_api_key' => 'RTRS_ANTHROPIC_API_KEY',
		'gemini_api_key'    => 'RTRS_GEMINI_API_KEY',
		'api_key'           => 'RTRS_AI_API_KEY',
	];

	/**
	 * Whether a setting key holds a provider credential.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function isSecretKey( $key ) {
		return in_array( $key, self::SECRET_KEYS, true );
	}

	/**
	 * Option name holding a given credential.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function secretOptionName( $key ) {
		return self::SECRET_OPTION_PREFIX . $key;
	}

	/**
	 * Read a credential: wp-config.php constant first, then its own option.
	 *
	 * Falls back to the legacy location inside OPTION_NAME so a site whose
	 * migration has not run yet (or ran on a request that never reached
	 * admin_init) still authenticates instead of failing closed.
	 *
	 * @param string $key Setting key.
	 * @return string Credential, or '' when unset.
	 */
	public static function getSecret( $key ) {
		if ( ! self::isSecretKey( $key ) ) {
			return '';
		}

		$constant = self::SECRET_CONSTANTS[ $key ] ?? '';
		if ( $constant && defined( $constant ) ) {
			$value = constant( $constant );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}

		$stored = get_option( self::secretOptionName( $key ), '' );
		if ( is_string( $stored ) && '' !== $stored ) {
			return $stored;
		}

		// Pre-migration fallback — read only, never written back here.
		$legacy = get_option( self::OPTION_NAME, [] );

		return ( is_array( $legacy ) && ! empty( $legacy[ $key ] ) && is_string( $legacy[ $key ] ) )
			? $legacy[ $key ]
			: '';
	}

	/**
	 * Store a credential in its own non-autoloaded option.
	 *
	 * @param string $key   Setting key.
	 * @param string $value Credential.
	 * @return void
	 */
	public static function setSecret( $key, $value ) {
		if ( ! self::isSecretKey( $key ) ) {
			return;
		}
		update_option( self::secretOptionName( $key ), (string) $value, false );
	}

	/**
	 * Delete a stored credential.
	 *
	 * @param string $key Setting key.
	 * @return void
	 */
	public static function deleteSecret( $key ) {
		if ( ! self::isSecretKey( $key ) ) {
			return;
		}
		delete_option( self::secretOptionName( $key ) );
	}

	/**
	 * Where a credential comes from: 'constant' | 'db' | 'none'.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	public static function secretSource( $key ) {
		$constant = self::SECRET_CONSTANTS[ $key ] ?? '';
		if ( $constant && defined( $constant ) && is_string( constant( $constant ) ) && '' !== trim( constant( $constant ) ) ) {
			return 'constant';
		}

		return '' !== self::getSecret( $key ) ? 'db' : 'none';
	}

	/**
	 * Non-reversible display hint for a configured credential.
	 *
	 * Shows only the last four characters, and only when the credential is long
	 * enough that those four cannot meaningfully narrow it down.
	 *
	 * @param string $value Credential.
	 * @return string Masked hint, or '' when there is nothing to hint at.
	 */
	public static function secretHint( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		$tail = strlen( $value ) >= 12 ? substr( $value, -4 ) : '';

		return str_repeat( "\xE2\x80\xA2", 8 ) . $tail;
	}

	/**
	 * Replace credentials in a settings array with safe browser-facing state.
	 *
	 * The plaintext is dropped entirely and described instead by
	 * `<key>_set`, `<key>_hint` and `<key>_source`, so the settings UI can show
	 * "configured", offer Replace/Remove, and mark constant-backed providers as
	 * read-only — without the secret ever reaching the browser.
	 *
	 * @param array $settings Raw settings array.
	 * @return array Redacted copy.
	 */
	public static function redactSettings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		foreach ( self::SECRET_KEYS as $key ) {
			$secret = self::getSecret( $key );
			$source = self::secretSource( $key );

			$settings[ $key ]             = '';
			$settings[ $key . '_set' ]    = '' !== $secret;
			$settings[ $key . '_hint' ]   = self::secretHint( $secret );
			$settings[ $key . '_source' ] = $source;
		}

		return $settings;
	}

	/**
	 * Sanitize the AI settings before they are written.
	 *
	 * Credentials are pulled out of the array so they never re-enter the
	 * autoloaded option, and are applied with explicit keep / replace / remove
	 * semantics. Everything else is passed through untouched so unrelated AI
	 * settings keep their existing behaviour.
	 *
	 * @param array $settings Submitted settings.
	 * @return array Settings to store in OPTION_NAME.
	 */
	public static function sanitizeSettings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		foreach ( self::SECRET_KEYS as $key ) {
			// Browser-facing descriptors are never persisted.
			unset( $settings[ $key . '_set' ], $settings[ $key . '_hint' ], $settings[ $key . '_source' ] );

			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}

			$submitted = is_string( $settings[ $key ] ) ? trim( $settings[ $key ] ) : '';
			unset( $settings[ $key ] );

			// A constant-backed credential is not editable from the settings UI.
			if ( 'constant' === self::secretSource( $key ) ) {
				continue;
			}

			if ( self::SECRET_REMOVE === $submitted ) {
				self::deleteSecret( $key );
				continue;
			}

			if ( '' === $submitted ) {
				continue; // Unchanged — keep whatever is stored.
			}

			self::setSecret( $key, sanitize_text_field( $submitted ) );
		}

		return $settings;
	}

	/**
	 * Run the secret migration once, then stay out of the way.
	 *
	 * @return void
	 */
	public static function maybeMigrateSecrets() {
		if ( get_option( self::SECRET_MIGRATED_FLAG ) ) {
			return;
		}
		self::migrateSecrets();
	}

	/**
	 * Move any plaintext credentials out of the autoloaded settings option.
	 *
	 * Idempotent: it is safe to call on every request. Credentials are copied to
	 * their own non-autoloaded option first and only then stripped from
	 * OPTION_NAME, so an interrupted run cannot lose a key. Non-secret settings
	 * are preserved exactly.
	 *
	 * @return void
	 */
	public static function migrateSecrets() {
		$settings = get_option( self::OPTION_NAME, [] );
		if ( ! is_array( $settings ) ) {
			update_option( self::SECRET_MIGRATED_FLAG, 1, false );
			return;
		}

		$changed = false;
		foreach ( self::SECRET_KEYS as $key ) {
			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}

			$value = is_string( $settings[ $key ] ) ? trim( $settings[ $key ] ) : '';
			if ( '' !== $value && '' === (string) get_option( self::secretOptionName( $key ), '' ) ) {
				// Copy before removing, so a failure here never loses the key.
				self::setSecret( $key, $value );
			}

			unset( $settings[ $key ] );
			$changed = true;
		}

		if ( $changed ) {
			update_option( self::OPTION_NAME, $settings );
		}

		update_option( self::SECRET_MIGRATED_FLAG, 1, false );
	}

	/**
	 * Initialize AI module components and hooks.
	 *
	 * @return void
	 */
	private function __construct() {
		$this->initComponents();
		$this->initHooks();
	}

	/**
	 * Boot plugin components that register their own hooks.
	 *
	 * @return void
	 */
	private function initComponents() {
		( new RestApi() )->register_hooks();
		( new SchemaRenderer() )->register_hooks();
		( new ArticleBodySync() )->register_hooks();
		ElementorBodyBackfill::init();
		( new AiSchemaImage() )->register_hooks();
		( new AiSchemaAuthor() )->register_hooks();
		( new AiSchemaLiveFacts() )->register_hooks();
	}

	/**
	 * Register WordPress hooks for asset loading and metabox.
	 *
	 * @return void
	 */
	private function initHooks() {
		// Credentials are pulled out of the settings array before it is stored,
		// and any pre-existing plaintext is moved out of the autoloaded option.
		add_filter( 'rtrs_settings_api_sanitized_fields_' . self::OPTION_NAME, [ __CLASS__, 'sanitizeSettings' ] );
		add_filter( 'rtrs_settings_api_sanitized_fields_' . self::OPTION_NAME, [ AiSchemaOutput::class, 'sanitize_settings' ] );
		// Settings-page saves of "Render AI-generated Schema" are logged (D10).
		AiRenderSetting::register_hooks();
		add_action( 'admin_init', [ __CLASS__, 'maybeMigrateSecrets' ] );

		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueueEditorAssets' ] );
		add_action( 'add_meta_boxes', [ $this, 'addClassicEditorMetabox' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueueClassicEditorAssets' ] );

		// Tutor LMS course builder support.
		add_action( 'tutor_course_builder_footer', [ $this, 'renderTutorCourseBuilderPanel' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueueTutorCourseBuilderAssets' ] );

		// FluentCart product builder support.
		add_action( 'fluent_cart/admin_js_loaded', [ $this, 'renderFluentCartProductPanel' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueueFluentCartProductAssets' ] );

		// SureCart product builder support.
		add_action( 'admin_footer', [ $this, 'renderSureCartProductPanel' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueueSureCartProductAssets' ] );

		// Elementor editor SEO report panel.
		add_action( 'elementor/editor/after_enqueue_scripts', [ $this, 'enqueueElementorSeoAssets' ] );
		add_action( 'elementor/editor/footer', [ $this, 'renderElementorSeoPanel' ] );
	}

	// -------------------------------------------------------------------------
	// Static helpers (replace former global functions)
	// -------------------------------------------------------------------------

	/**
	 * Normalize schema data retrieved from post meta.
	 *
	 * Handles the case where data is stored as a JSON string
	 * instead of an array. Unwraps @graph wrapper if present.
	 *
	 * @param mixed $data Raw value from get_post_meta().
	 *
	 * @return array Normalized array of schema items, or empty array.
	 */
	public static function normalizeSchemaData( $data ) {
		if ( is_string( $data ) && '' !== $data ) {
			$decoded = json_decode( $data, true );

			if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
				$data = $decoded;
			} else {
				return [];
			}
		}

		if ( ! is_array( $data ) || empty( $data ) ) {
			return [];
		}

		// Unwrap @graph wrapper if present.
		if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) {
			$data = $data['@graph'];
		}

		// If it's a single schema object (has @type), wrap it in an array.
		if ( isset( $data['@type'] ) ) {
			$data = [ $data ];
		}

		return $data;
	}

	/**
	 * Get a specific plugin setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value if setting doesn't exist.
	 *
	 * @return mixed Setting value.
	 */
	public static function getSetting( $key, $default = '' ) {
		// Credentials live outside the settings option; resolve them through the
		// secret store so every existing caller keeps working unchanged.
		if ( self::isSecretKey( $key ) ) {
			$secret = self::getSecret( $key );

			return '' !== $secret ? $secret : $default;
		}

		$options = get_option( self::OPTION_NAME, [] );

		return $options[ $key ] ?? $default;
	}

	/**
	 * Whether the AI switch is on. AI off means no provider call of any kind;
	 * saved AI schema is ordinary post data (see AiSchemaOutput).
	 *
	 * @return bool
	 */
	public static function ai_enabled() {
		return 'yes' === self::getSetting( 'ai_enabled', 'no' );
	}

	/**
	 * The refusal for an AI action while the AI switch is off: the shared
	 * module-disabled error (code `rtrs_module_disabled`, status 403).
	 *
	 * @return \WP_Error
	 */
	public static function ai_disabled_error() {
		return \Rtrs\Helpers\ModuleSwitch::disabled_error( 'ai' );
	}

	/**
	 * Check if an AI API key has been configured for the selected provider.
	 *
	 * @return bool True if API key exists for the current provider.
	 */
	public static function hasApiKey() {
		$provider = self::getSetting( 'api_provider', 'openai' );

		// Check provider-specific API key.
		switch ( $provider ) {
			case 'anthropic':
				$api_key = self::getSetting( 'anthropic_api_key', '' );
				break;
			case 'gemini':
				$api_key = self::getSetting( 'gemini_api_key', '' );
				break;
			default:
				$api_key = self::getSetting( 'openai_api_key', '' );
				break;
		}

		// Backward compatibility: fall back to the old unified 'api_key' setting.
		if ( empty( $api_key ) ) {
			$api_key = self::getSetting( 'api_key', '' );
		}

		return ! empty( $api_key );
	}

	/**
	 * Whether a post is built with Elementor, so its AI tools belong in the
	 * Elementor editor rather than the normal WordPress editor.
	 *
	 * True only when Elementor is loaded, the post type supports Elementor and
	 * `_elementor_edit_mode` is exactly 'builder' (Elementor deletes the meta on
	 * "Back to WordPress Editor"). An empty Elementor layout still counts.
	 * Revision and autosave IDs resolve to their parent post first. Anything
	 * that cannot be determined falls back to "not Elementor-managed" so
	 * unrelated content is never blocked.
	 *
	 * @param int $post_id Post, revision or autosave ID.
	 * @return bool
	 */
	public static function isElementorManaged( $post_id ) {
		$post_id = absint( $post_id );
		$managed = false;

		if ( $post_id ) {
			// wp_is_post_revision() covers autosaves too and returns the parent ID.
			$parent = wp_is_post_revision( $post_id );
			if ( $parent ) {
				$post_id = (int) $parent;
			}

			$post_type = get_post_type( $post_id );

			$managed = class_exists( '\Elementor\Plugin' )
				&& $post_type
				&& post_type_supports( $post_type, 'elementor' )
				&& 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true );
		}

		/**
		 * Filter whether a post is treated as Elementor-managed for AI tools.
		 *
		 * @param bool $managed Whether the post is Elementor-managed.
		 * @param int  $post_id Resolved (parent) post ID.
		 */
		return (bool) apply_filters( 'rtrs_ai_is_elementor_managed', $managed, $post_id );
	}

	/**
	 * Build the "Edit with Elementor" URL for a post.
	 *
	 * Prefers Elementor's document API so the URL carries whatever params the
	 * installed version expects; falls back to the documented
	 * `post.php?...&action=elementor` form.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function getElementorEditUrl( $post_id ) {
		$post_id = absint( $post_id );

		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
			try {
				$document = \Elementor\Plugin::$instance->documents->get( $post_id );
				if ( $document && method_exists( $document, 'get_edit_url' ) ) {
					$url = $document->get_edit_url();
					if ( ! empty( $url ) ) {
						return $url;
					}
				}
			} catch ( \Exception $e ) {
				// Fall through to the static URL below.
			}
		}

		return admin_url( 'post.php?post=' . $post_id . '&action=elementor' );
	}

	/**
	 * Workflow guard for AI requests on Elementor-managed posts.
	 *
	 * Call it inside an AI route callback — i.e. after the route's own
	 * permission callback has already authorised the user. It only ever adds a
	 * rejection; it never grants access.
	 *
	 * The Elementor editor marks its requests with `rtrs_editor=elementor`.
	 * That marker is client-supplied and is NOT a security boundary: anyone
	 * allowed to call the route can already open the post in Elementor and run
	 * the same action there. It only keeps AI actions from running out of the
	 * normal WordPress editor (or any other entry point) on Elementor pages.
	 *
	 * @param \WP_REST_Request|null $request REST request.
	 * @param int                   $post_id Post ID.
	 * @return \WP_Error|null WP_Error to return from the route, or null to continue.
	 */
	public static function elementorEditorGuard( $request, $post_id ) {
		if ( ! self::isElementorManaged( $post_id ) ) {
			return null;
		}

		$editor = $request instanceof \WP_REST_Request ? $request->get_param( self::EDITOR_CONTEXT_PARAM ) : null;

		if ( is_string( $editor ) && self::EDITOR_CONTEXT_ELEMENTOR === $editor ) {
			return null;
		}

		return new \WP_Error(
			self::ELEMENTOR_REQUIRED_CODE,
			__( 'This page is built with Elementor. To use AI tools, open this page in Elementor and access the AI panel there.', 'review-schema' ),
			[
				'status'   => 409,
				'edit_url' => self::getElementorEditUrl( $post_id ),
			]
		);
	}

	/**
	 * Register the shared "edit with Elementor" notice/modal script for a
	 * normal-editor screen and localize its state for the given post.
	 *
	 * Handle: `rtrs-ai-elementor-required` → `window.rtrsElementorRequired`.
	 * Only loaded on normal-editor screens; the Elementor editor never loads it,
	 * so nothing is restricted there.
	 *
	 * @param int $post_id Post ID.
	 * @return string Script handle, for use as a dependency.
	 */
	public static function registerElementorRequiredScript( $post_id ) {
		$handle = 'rtrs-ai-elementor-required';

		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script(
				$handle,
				rtrs()->get_assets_uri( 'ai/js/elementor-required.js' ),
				[],
				rtrs()->get_assets_version( 'ai/js/elementor-required.js' ),
				true
			);
		}

		// Never restrict inside the Elementor editor itself (post.php?action=elementor),
		// which is where these AI tools are supposed to be used.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection; no state change.
		$in_elementor_editor = isset( $_GET['action'] ) && 'elementor' === sanitize_key( wp_unslash( $_GET['action'] ) );
		$restricted          = ! $in_elementor_editor && self::isElementorManaged( $post_id );

		wp_localize_script(
			$handle,
			'rtrsElementorRequiredData',
			[
				'restricted' => $restricted,
				'editUrl'    => $restricted ? self::getElementorEditUrl( $post_id ) : '',
				'errorCode'  => self::ELEMENTOR_REQUIRED_CODE,
				'i18n'       => [
					'bannerTitle' => __( 'This page is built with Elementor', 'review-schema' ),
					'bannerBody'  => __( 'To use the AI tools for this page, open it in Elementor.', 'review-schema' ),
					'modalTitle'  => __( 'Please Edit This Page with Elementor', 'review-schema' ),
					'modalBody'   => __( 'This page is built with Elementor. To use AI tools, open this page in Elementor and access the AI panel there.', 'review-schema' ),
					'open'        => __( 'Open in Elementor', 'review-schema' ),
					'cancel'      => __( 'Cancel', 'review-schema' ),
					'newTab'      => __( '(opens in a new tab)', 'review-schema' ),
				],
			]
		);

		return $handle;
	}

	/**
	 * Get supported post types for schema generation.
	 *
	 * @return array List of supported post type slugs.
	 */
	public static function getSupportedPostTypes() {
		// Public post types minus the globally-ignored ones (shared with the
		// internal-linking system so both exclude the same content).
		$defaults = \Rtrs\Helpers\ContentIgnore::allowed_post_types();

		/**
		 * Filter the list of post types that support AI schema generation.
		 *
		 * @param array $post_types List of post type slugs.
		 */
		return apply_filters( 'rtrs_ai_supported_post_types', array_values( $defaults ) );
	}

	/**
	 * Get entity/publisher data from the main schema settings (rtrs_schema_settings).
	 *
	 * Builds a complete entity structure from the Schema tab settings,
	 * including addresses, geo, opening hours, contact points, etc.
	 *
	 * @return array Complete entity data for AI schema generation.
	 */
	public static function getEntityData() {
		static $cached = null;

		if ( null !== $cached ) {
			return $cached;
		}

		$settings = get_option( 'rtrs_schema_settings', [] );
		$helper   = new \Rtrs\Helpers\Functions();
		$site_url = rtrim( home_url( '/' ), '/' );

		// Base entity type.
		$site_category = $settings['site_category'] ?? 'Organization';
		$is_person     = 'Person' === $site_category;

		// Specific @type: organization_category (e.g. PoliticalParty, Restaurant) or fallback.
		// Missing or empty sub category: LocalBusiness, the schema output default
		// (Schema::generate_local_business_and_organization_schema()).
		$entity_type = $is_person ? 'Person' : ( ! empty( $settings['organization_category'] ) ? $settings['organization_category'] : 'LocalBusiness' );
		if ( 'none' === $entity_type ) {
			$entity_type = 'Organization';
		}

		// Must equal the @id of the site entity node the frontend actually emits
		// (Schema::site_schema()), so AI publisher/author/seller references resolve.
		$entity_id = ( new \Rtrs\Modules\Schema\Models\Schema() )->get_site_schema_id();

		// Name.
		$name = ! empty( $settings['name'] ) ? $settings['name'] : get_bloginfo( 'name' );

		// Image (attachment ID → URL).
		$image = [];
		if ( ! empty( $settings['image'] ) ) {
			$img = $helper->imageInfo( absint( $settings['image'] ) );
			if ( ! empty( $img['url'] ) ) {
				$image[] = $img['url'];
			}
		}

		// Logo (attachment ID → ImageObject).
		$logo = [];
		if ( ! $is_person && ! empty( $settings['logo'] ) ) {
			$img = $helper->imageInfo( absint( $settings['logo'] ) );
			if ( ! empty( $img['url'] ) ) {
				$logo = [
					'@type'  => 'ImageObject',
					'url'    => $img['url'],
					'height' => $img['height'] ?? 0,
					'width'  => $img['width'] ?? 0,
				];
			}
		}

		// Addresses.
		$addresses = [];
		if ( ! empty( $settings['addresses'] ) && is_array( $settings['addresses'] ) ) {
			foreach ( $settings['addresses'] as $key => $address ) {
				if ( empty( $address['addressLocality'] ) && empty( $address['streetAddress'] ) ) {
					continue;
				}
				$addresses[] = array_filter(
					[
						'@type'           => 'PostalAddress',
						'@id'             => $entity_id . '-address-' . $key,
						'streetAddress'   => $address['streetAddress'] ?? '',
						'addressLocality' => $address['addressLocality'] ?? '',
						'addressRegion'   => $address['addressRegion'] ?? '',
						'postalCode'      => $address['postalCode'] ?? '',
						'addressCountry'  => $address['addressCountry'] ?? '',
					]
				);
			}
		}

		// Geo coordinates.
		$geo = [];
		if ( ! empty( $settings['latitude'] ) || ! empty( $settings['longitude'] ) ) {
			$geo_coordinates = [
				'@type'     => 'GeoCoordinates',
				'latitude'  => $settings['latitude'] ?? '',
				'longitude' => $settings['longitude'] ?? '',
			];
			$geo_radius      = Functions::getGeoRadius( $settings['radius'] ?? '' );

			$geo = $geo_radius > 0
				? [
					'@type'       => 'GeoCircle',
					'@id'         => $entity_id . '-geocircle',
					'geoMidpoint' => $geo_coordinates,
					'geoRadius'   => $geo_radius,
				]
				: $geo_coordinates;
		}

		// Opening hours.
		$opening_hours = [];
		if ( ! empty( $settings['openingHours'] ) && is_array( $settings['openingHours'] ) ) {
			foreach ( $settings['openingHours'] as $entry ) {
				$day = $entry['day'] ?? '';
				if ( empty( $day ) ) {
					continue;
				}
				$opening_hours[] = [
					'@type'     => 'OpeningHoursSpecification',
					'dayOfWeek' => [ $day ],
					'opens'     => $entry['opens'] ?? '',
					'closes'    => $entry['closes'] ?? '',
				];
			}
		}

		// Contact points.
		$contact_points = [];
		if ( ! empty( $settings['contactPoint'] ) && is_array( $settings['contactPoint'] ) ) {
			foreach ( $settings['contactPoint'] as $point ) {
				$cp = array_filter(
					[
						'@type'       => 'ContactPoint',
						'telephone'   => $point['telephone'] ?? '',
						'contactType' => $point['contactType'] ?? '',
						'areaServed'  => $point['areaServed'] ?? '',
					]
				);
				if ( ! empty( $point['language'] ) ) {
					$cp['availableLanguage'] = array_map( 'trim', explode( ',', $point['language'] ) );
				}
				$contact_points[] = $cp;
			}
		}

		// Social profiles (from sub-option).
		$social_settings = get_option( 'rtrs_schema_social_profiles_settings', [] );
		$same_as         = [];
		if ( ! empty( $social_settings['social_profiles'] ) && is_array( $social_settings['social_profiles'] ) ) {
			foreach ( $social_settings['social_profiles'] as $profile ) {
				if ( ! empty( $profile['url'] ) ) {
					$same_as[] = $profile['url'];
				}
			}
		}

		$cached = [
			'entity_type'         => $entity_type,
			'entity_id'           => $entity_id,
			'entity_url'          => $site_url . '/',
			'name'                => $name,
			'alternateName'       => $settings['alternateName'] ?? '',
			'description'         => $settings['description'] ?? '',
			'image'               => $image,
			'logo'                => $logo,
			'priceRange'          => $settings['priceRange'] ?? '',
			'telephone'           => $settings['telephone'] ?? '',
			'addresses'           => $addresses,
			'geo'                 => $geo,
			'openingHours'        => $opening_hours,
			'contactPoints'       => $contact_points,
			'same_as'             => $same_as,
			'servesCuisine'       => $settings['servesCuisine'] ?? '',
			'menu'                => $settings['menu'] ?? '',
			'acceptsReservations' => ! empty( $settings['acceptsReservations'] ),
		];

		return $cached;
	}

	/**
	 * Map rich_snippet_cats keys to Schema.org type names.
	 *
	 * @var array
	 */
	const SNIPPET_TO_SCHEMA_TYPE = [
		'article'                => 'Article',
		'tech_article'           => 'TechArticle',
		'news_article'           => 'NewsArticle',
		'blog_posting'           => 'BlogPosting',
		'event'                  => 'Event',
		'faq'                    => 'FAQPage',
		'service'                => 'Service',
		'question_answer'        => 'QAPage',
		'how_to'                 => 'HowTo',
		'about'                  => 'AboutPage',
		'contact'                => 'ContactPage',
		'person'                 => 'Person',
		'movie'                  => 'Movie',
		'audio'                  => 'AudioObject',
		'video'                  => 'VideoObject',
		'mosque'                 => 'Mosque',
		'church'                 => 'Church',
		'hindutemple'            => 'HinduTemple',
		'buddhisttemple'         => 'BuddhistTemple',
		'touristattraction'      => 'TouristAttraction',
		'profile_page'           => 'ProfilePage',
		'medical_webpage'        => 'MedicalWebPage',
		'product'                => 'Product',
		'book'                   => 'Book',
		'real_state_listing'     => 'RealEstateListing',
		'course'                 => 'Course',
		'job_posting'            => 'JobPosting',
		'recipe'                 => 'Recipe',
		'software_app'           => 'SoftwareApplication',
		'image_license'          => 'ImageObject',
		'Restaurant'             => 'Restaurant',
		'special_announcement'   => 'SpecialAnnouncement',
		'vacation_rental'        => 'VacationRental',
		'vehicle_listing'        => 'Vehicle',
		'tv_series'              => 'TVSeries',
		'PodcastEpisode'         => 'PodcastEpisode',
		'DiscussionForumPosting' => 'DiscussionForumPosting',
		'Dataset'                => 'Dataset',
		'TaxiService'            => 'TaxiService',
	];

	/**
	 * The exact schema.org name of a type the plugin offers, whatever its
	 * casing ("touristattraction" → "TouristAttraction"); any other value is
	 * returned unchanged.
	 *
	 * Before 2026-11-17 the TouristAttraction option had no SNIPPET_TO_SCHEMA_TYPE
	 * entry, so its value was the lower-case snippet key: a post saved then may
	 * hold "touristattraction" in TYPE_META_KEY. Readers and writers of the
	 * saved type go through this, so both forms are accepted.
	 *
	 * @param string $type Schema type.
	 * @return string
	 */
	public static function canonical_schema_type( $type ) {
		static $names = null;
		if ( null === $names ) {
			$names = [];
			foreach ( array_merge( array_values( self::SNIPPET_TO_SCHEMA_TYPE ), self::SOFTWARE_APPLICATION_TYPES, [ 'ProductGroup' ] ) as $name ) {
				$names[ strtolower( $name ) ] = $name;
			}
		}
		$type = trim( (string) $type );

		return $names[ strtolower( $type ) ] ?? $type;
	}

	/**
	 * A comma-separated list of saved types (TYPE_META_KEY), each with its
	 * exact schema.org name (canonical_schema_type()).
	 *
	 * @param string $types Comma-separated types.
	 * @return string
	 */
	public static function canonical_schema_types( $types ) {
		$types = (string) $types;
		if ( '' === trim( $types ) ) {
			return '';
		}

		return implode( ',', array_map( [ self::class, 'canonical_schema_type' ], explode( ',', $types ) ) );
	}

	/**
	 * The post's saved AI schema type(s) (TYPE_META_KEY), with exact
	 * schema.org names: an older lower-case value reads as the right type.
	 *
	 * @param int $post_id Post ID.
	 * @return string Comma-separated types, '' when none.
	 */
	public static function get_saved_schema_type( $post_id ) {
		$saved = $post_id ? get_post_meta( (int) $post_id, self::TYPE_META_KEY, true ) : '';

		return is_string( $saved ) ? self::canonical_schema_types( $saved ) : '';
	}

	/**
	 * Build schema type options for JS from rich_snippet_cats().
	 *
	 * Skips BreadcrumbList (global schema) and maps keys to Schema.org types.
	 *
	 * @return array Array of { value: string, label: string } items.
	 */
	public static function getSchemaTypeOptions() {
		$cats = \Rtrs\Helpers\Functions::rich_snippet_cats();
		$map  = self::SNIPPET_TO_SCHEMA_TYPE;
		$opts = [];

		foreach ( $cats as $key => $label ) {
			// Skip breadcrumb — it's a global schema, not content.
			// Skip local_business — the entity is built from site settings and
			// SchemaExtractor strips LocalBusiness from AI output, so it is a
			// metabox-only type.
			if ( in_array( $key, [ 'breadcrumb', 'local_business' ], true ) ) {
				continue;
			}

			$schema_type = $map[ $key ] ?? $key;

			// Strip [Pro] suffix from label for clean display.
			$clean_label = preg_replace( '/\s*\[Pro\]\s*$/', '', $label );

			$opts[] = [
				'value' => $schema_type,
				'label' => $clean_label,
			];
		}

		return $opts;
	}

	/**
	 * SoftwareApplication and its subtypes (Pro-only AI extraction).
	 */
	const SOFTWARE_APPLICATION_TYPES = [ 'SoftwareApplication', 'WebApplication', 'MobileApplication' ];

	/**
	 * Get pro-only schema type values derived from rich_snippet_cats().
	 *
	 * Identifies types whose label contains [Pro] and maps them to
	 * Schema.org type names (matching schemaTypes[].value in JS).
	 * Always includes 'auto_detect' as a pro-only feature.
	 *
	 * @return array List of pro-gated schema type values.
	 */
	public static function getProSchemaTypes() {
		$cats = \Rtrs\Helpers\Functions::rich_snippet_cats();
		$map  = self::SNIPPET_TO_SCHEMA_TYPE;
		$pro  = [ 'auto_detect' ];

		foreach ( $cats as $key => $label ) {
			// Same non-AI types getSchemaTypeOptions() skips — they are never
			// offered in the panel, so they must not gate AI generation either
			// (local_business is Pro in the metabox, not in the AI panel).
			if ( in_array( $key, [ 'breadcrumb', 'local_business' ], true ) ) {
				continue;
			}
			if ( strpos( $label, '[Pro]' ) !== false ) {
				$pro[] = $map[ $key ] ?? $key;
			}
		}

		// SoftwareApplication subtypes share its Pro-only extraction.
		if ( in_array( 'SoftwareApplication', $pro, true ) ) {
			$pro = array_merge( $pro, self::SOFTWARE_APPLICATION_TYPES );
		}

		return $pro;
	}

	/**
	 * How the post's saved schema types were chosen (CLASSIFICATION_META_KEY),
	 * sanitized for the editors' classification badge; null when not recorded.
	 *
	 * @param int $post_id Post ID.
	 * @return array{source:string,reasons:object}|null
	 */
	public static function get_classification( $post_id ) {
		$stored = $post_id ? get_post_meta( (int) $post_id, self::CLASSIFICATION_META_KEY, true ) : '';
		$stored = is_string( $stored ) ? json_decode( $stored, true ) : null;
		if ( ! is_array( $stored ) || ! in_array( $stored['source'] ?? '', [ 'settings', 'suggested', 'combined' ], true ) ) {
			return null;
		}
		$reasons = [];
		foreach ( is_array( $stored['reasons'] ?? null ) ? $stored['reasons'] : [] as $type => $reason ) {
			if ( is_string( $type ) && is_string( $reason ) && '' !== $reason ) {
				$reasons[ self::canonical_schema_type( sanitize_text_field( $type ) ) ] = sanitize_text_field( $reason );
			}
		}

		return [
			'source'  => $stored['source'],
			'reasons' => (object) $reasons,
		];
	}

	/**
	 * Get translatable UI strings for the AI editor panels.
	 *
	 * Shared by both the block editor sidebar and classic editor metabox.
	 * Uses __() (not esc_html__) to avoid double-encoding — JS handles HTML escaping.
	 *
	 * @return array Keyed array of translated strings.
	 */
	public static function getI18nStrings() {
		return [
			// Shared AI glyph (raw SVG markup) used on every "…with AI" button.
			'aiIcon'                    => \Rtrs\Helpers\Functions::aiIconSvg(),

			// Deep link to the SEO Report settings (XML sitemap URL lives there).
			'seoReportUrl'              => admin_url( 'admin.php?page=review-schema#/seo_report' ),
			'seoReportSettingsLabel'    => __( 'Open SEO Report settings', 'review-schema' ),

			// Panel header / branding.
			'schemaEngineAi'            => __( 'SchemaEngine AI', 'review-schema' ),
			'structuredDataPoweredByAi' => __( 'Structured data powered by AI', 'review-schema' ),

			// Status labels.
			'noSchemaGenerated'         => __( 'No schema generated', 'review-schema' ),
			'analyzingContent'          => __( 'Analyzing content', 'review-schema' ),
			'savingPage'                => __( 'Saving page', 'review-schema' ),
			'generatedNotSavedYet'      => __( 'Generated — not saved yet', 'review-schema' ),

			// MultiSelect / Type dropdown.
			'autoDetectAi'              => __( 'Auto-detect (AI)', 'review-schema' ),
			'selectSchemaType'          => __( 'Select schema type...', 'review-schema' ),
			'selectSchemaTypeRequired'  => __( 'Select at least one schema type to generate.', 'review-schema' ),
			'remove'                    => __( 'Remove', 'review-schema' ),
			'clearAll'                  => __( 'Clear all', 'review-schema' ),
			'searchSchemaTypes'         => __( 'Search schema types...', 'review-schema' ),
			'noMatchingSchemaTypes'     => __( 'No matching schema types', 'review-schema' ),
			'schemaTypeLabel'           => __( 'Schema Type', 'review-schema' ),

			// Generate button.
			'generateSchema'            => __( 'Generate Schema', 'review-schema' ),
			'regenerateSchema'          => __( 'Regenerate Schema', 'review-schema' ),
			'generating'                => __( 'Generating', 'review-schema' ),

			// FAQ Content button.
			'generateFaqContent'        => __( 'Generate FAQ Content', 'review-schema' ),
			'faqGenerated'              => __( 'FAQ content inserted into editor.', 'review-schema' ),
			'faqGenerationFailed'       => __( 'FAQ generation failed.', 'review-schema' ),
			'reviewFaqContent'          => __( 'Review Generated FAQ', 'review-schema' ),
			'insertFaq'                 => __( 'Insert FAQ', 'review-schema' ),
			'faqElementorUnsaved'       => __( 'Click Update in Elementor first to save your changes, then save the FAQ again. Nothing was saved.', 'review-schema' ),
			'faqSavedToMeta'            => __( 'FAQ saved to metabox.', 'review-schema' ),

			// Confirm / Error / Success messages.
			'confirmRegenerate'         => __( 'This will regenerate the schema and replace the current one. Continue?', 'review-schema' ),
			'schemaGeneratedReview'     => __( 'Schema generated. Review and click "Save Schema".', 'review-schema' ),
			'generationFailed'          => __( 'Generation failed.', 'review-schema' ),
			'schemaSavedSuccessfully'   => __( 'Schema saved successfully!', 'review-schema' ),
			'saveFailed'                => __( 'Save failed.', 'review-schema' ),
			'confirmDeleteAll'          => __( 'The AI schema is removed. The FAQ is kept; edit or remove it in the FAQ Content tab.', 'review-schema' ),
			'schemaDeleted'             => __( 'Schema deleted.', 'review-schema' ),
			'invalidJson'               => __( 'Invalid JSON. Please fix syntax errors.', 'review-schema' ),
			'schemaSaved'               => __( 'Schema saved!', 'review-schema' ),

			// Clipboard toasts.
			'copiedToClipboard'         => __( 'Copied to clipboard!', 'review-schema' ),

			// Notice messages.
			'protectedPostNotice'       => __( 'Password-protected: no schema is printed while the post has a password. Saved schema is kept and prints again when the password is removed.', 'review-schema' ),
			'schemaStoredNotice'        => __( 'AI-generated schema is stored in the database. Editing post content will not update the schema automatically. Click "Regenerate Schema" to update it.', 'review-schema' ),
			'apiKeyNotConfigured'       => __( 'API key not configured.', 'review-schema' ),
			'configureNow'              => __( 'Configure now', 'review-schema' ),
			'aiUnavailable'             => __( 'AI suggestions unavailable', 'review-schema' ),
			'manualSchema'              => __( 'Manually generate schema', 'review-schema' ),
			// What the page prints (status pill + View).
			'outputAi'                  => __( 'AI schema is live', 'review-schema' ),
			'outputManual'              => __( 'Manual schema is live', 'review-schema' ),
			'outputAuto'                => __( 'Automatic schema is live', 'review-schema' ),
			'outputNone'                => __( 'No schema is printed', 'review-schema' ),
			'outputTagLive'             => __( 'LIVE', 'review-schema' ),
			'outputTagNone'             => __( 'NONE', 'review-schema' ),
			'outputViewNote'            => __( 'This is the schema the page prints.', 'review-schema' ),
			'metaDescOk'                => __( 'Meta description looks good', 'review-schema' ),
			'opensNewTab'               => __( '(opens the WordPress editor in a new tab)', 'review-schema' ),
			'aiGenOff'                  => __( 'AI schema generation is turned off.', 'review-schema' ),
			'aiGenNoKey'                => __( 'Add an API key to generate schema with AI.', 'review-schema' ),
			'enableAi'                  => __( 'Turn on AI provider', 'review-schema' ),
			'addApiKey'                 => __( 'Add API key', 'review-schema' ),
			'aiAskAdmin'                => __( 'AI features aren’t enabled on this site. Ask your site admin.', 'review-schema' ),
			'orUseMcp'                  => __( 'Or Use MCP', 'review-schema' ),
			'orUseMcpHint'              => __( 'Use Claude or another AI app with its own AI. No API key needed.', 'review-schema' ),
			'mcpAskAdmin'               => __( 'You can also use an MCP client such as Claude. Ask your site administrator.', 'review-schema' ),
			'manualSchemaPanelOff'      => __( 'Enable the SchemaEngine AI panel in Preferences > Panels to edit schema manually.', 'review-schema' ),
			'configureApiKey'           => __( 'configure API key', 'review-schema' ),
			'openAiSettings'            => __( 'Open AI Settings', 'review-schema' ),

			// Modal UI labels.
			'jsonLdSchema'              => __( 'JSON-LD Schema', 'review-schema' ),
			'close'                     => __( 'Close', 'review-schema' ),
			'preview'                   => __( 'Preview', 'review-schema' ),
			'edit'                      => __( 'Edit', 'review-schema' ),
			'pro'                       => __( 'Pro', 'review-schema' ),
			'proFeature'                => __( 'Pro feature', 'review-schema' ),
			'rawSchemaLocked'           => \Rtrs\Helpers\RawSchemaPolicy::notice(),
			'applyWithAi'               => __( 'Generate with AI', 'review-schema' ),
			'applyTitleWithAi'          => __( 'Apply title with AI', 'review-schema' ),
			'applyMetaWithAi'           => __( 'Apply meta with AI', 'review-schema' ),
			'refining'                  => __( 'Refining…', 'review-schema' ),
			'suggestLeadWithAi'         => __( 'Improve with AI', 'review-schema' ),
			'generateMetaDesc'          => __( 'Generate meta description', 'review-schema' ),

			/* Internal-link suggestions (AI panel + Elementor drawer). */
			'applyLink'                 => __( 'Apply', 'review-schema' ),
			'applied'                   => __( 'Applied', 'review-schema' ),
			'anchorNotFound'            => __( 'Anchor not found — copy instead', 'review-schema' ),
			'anchorNotFoundEl'          => __( 'Text not found — copy instead', 'review-schema' ),
			'copyLink'                  => __( 'Copy link', 'review-schema' ),
			'copySentence'              => __( 'Copy sentence', 'review-schema' ),
			'copyPhrase'                => __( 'Copy phrase', 'review-schema' ),
			'noLinks'                   => __( 'No internal link suggestions were found.', 'review-schema' ),
			'relatedOpp'                => __( 'Related content opportunity', 'review-schema' ),
			'recHelp'                   => __( 'These pages are relevant, but your content has no phrase to link yet. Copy a suggested sentence below — it comes with the link already applied — and paste it into your article where it fits.', 'review-schema' ),
			'configure'                 => __( 'Configure', 'review-schema' ),
			'cancel'                    => __( 'Cancel', 'review-schema' ),
			'aiNotConfigured'           => __( 'AI is not configured', 'review-schema' ),
			'aiNotConfiguredBody'       => __( 'Turn on “Use AI provider (your API key)” and add a provider API key in the plugin settings to use AI features.', 'review-schema' ),
			'proRequired'               => __( 'This is a Pro feature — upgrade to use it.', 'review-schema' ),
			'aiSetupRequired'           => __( 'Turn on “Use AI provider (your API key)” and add a provider API key in the plugin settings.', 'review-schema' ),
			'copy'                      => __( 'Copy', 'review-schema' ),
			'copied'                    => __( 'Copied', 'review-schema' ),
			'verifyWithAi'              => __( 'Review with AI', 'review-schema' ),
			'reverifyWithAi'            => __( 'Refresh AI review', 'review-schema' ),
			'removeAiReview'            => __( 'Remove AI review', 'review-schema' ),
			'verifying'                 => __( 'Reviewing…', 'review-schema' ),
			'aiVerified'                => __( 'AI reviewed', 'review-schema' ),
			'seoFieldNotFound'          => __( 'Open the "Search Engine Listing" section, then generate again.', 'review-schema' ),
			'seoTitleLabel'             => __( 'SEO title', 'review-schema' ),
			'metaDescLabel'             => __( 'Meta description', 'review-schema' ),
			'aiNotesTitle'              => __( 'AI review notes', 'review-schema' ),
			'aiReviewFailed'            => __( 'AI review failed', 'review-schema' ),
			'aiReviewSaveFirst'         => __( 'Save your changes first, then review with AI.', 'review-schema' ),
			'aiReviewSaveFirstTitle'    => __( 'Unsaved changes', 'review-schema' ),
			'saving'                    => __( 'Saving…', 'review-schema' ),
			'saved'                     => __( 'Saved', 'review-schema' ),
			'savedCopyHint'             => __( "If it isn't saved, copy the content and paste it into the relevant field.", 'review-schema' ),
			'discard'                   => __( 'Discard', 'review-schema' ),
			'save'                      => __( 'Save', 'review-schema' ),

			// Apply-with-AI confirm modal + post-save notice.
			'confirmChangeTitle'        => __( 'Confirm change', 'review-schema' ),
			'confirm'                   => __( 'Confirm', 'review-schema' ),
			'currentValue'              => __( 'Current value', 'review-schema' ),
			'newValue'                  => __( 'New value', 'review-schema' ),
			'savesTo'                   => __( 'Saves to', 'review-schema' ),
			'destPostTitle'             => __( 'Post title', 'review-schema' ),
			'destYoastTitle'            => __( 'Yoast SEO title', 'review-schema' ),
			'destRankmathTitle'         => __( 'Rank Math SEO title', 'review-schema' ),
			'destSeoTitle'              => __( 'SEO meta title', 'review-schema' ),
			'destMetaDesc'              => __( 'Meta description', 'review-schema' ),
			'destFocusKeyword'          => __( 'Focus keyword', 'review-schema' ),
			'noticeFocusKeyword'        => __( 'Focus keyword saved.', 'review-schema' ),
			'noticePostTitle'           => __( 'Post title updated.', 'review-schema' ),
			'noticeYoastTitle'          => __( 'Yoast SEO title updated.', 'review-schema' ),
			'noticeRankmathTitle'       => __( 'Rank Math SEO title updated.', 'review-schema' ),
			'noticeSeoTitle'            => __( 'SEO meta title updated.', 'review-schema' ),
			'noticeMetaDesc'            => __( 'Meta description updated.', 'review-schema' ),
			'alsoUpdatePostTitle'       => __( 'Also update the post title', 'review-schema' ),
			'noPluginTitleNote'         => __( 'No SEO plugin is active, so your page shows the post title. Applying this changes the post’s visible headline.', 'review-schema' ),
			'applyFailed'               => __( 'This change could not be applied. Reload the editor and try again.', 'review-schema' ),
			'noticeTitleAndPost'        => __( 'SEO title and post title updated.', 'review-schema' ),
			'aiOffButton'               => __( 'The AI provider is turned off. Turn on “Use AI provider (your API key)” in SchemaEngine AI → Settings → AI.', 'review-schema' ),
			/* translators: %s: SEO plugin name. */
			'appliedReload'             => __( 'Saved. Reload the editor to see it in %s.', 'review-schema' ),
			/* translators: %s: what changed, e.g. "SEO title". */
			'appliedElsewhere'          => __( '%s was changed while this editor was open (for example by AI over MCP). Reload the editor to see it. Update keeps the new value.', 'review-schema' ),
			'appliedTargetTitle'        => __( 'SEO title', 'review-schema' ),
			'appliedTargetMeta'         => __( 'Meta description', 'review-schema' ),
			'appliedTargetKeyword'      => __( 'Focus keyword', 'review-schema' ),
			'noticeFirstPara'           => __( 'First paragraph updated in the editor — click Update to save.', 'review-schema' ),
			'noticeSubheading'          => __( 'Subheading updated in the editor — click Update to save.', 'review-schema' ),
			'noticeKeywordDensity'      => __( 'Paragraph updated to reduce keyword repetition — click Update to save.', 'review-schema' ),
			'applySubheadingTitle'      => __( 'Apply subheading', 'review-schema' ),
			'newSubheading'             => __( 'New subheading', 'review-schema' ),
			'replacesSubheading'        => __( 'Replaces this subheading', 'review-schema' ),
			'replaceSubheading'         => __( 'Replace subheading', 'review-schema' ),
			'noSubheadingFound'         => __( 'No subheading found in your content. Copy the text and paste it where you want a heading.', 'review-schema' ),
			'noticeCopied'              => __( 'Copied — paste it where you need it.', 'review-schema' ),
			'copy'                      => __( 'Copy', 'review-schema' ),
			'aiError'                   => __( 'Something went wrong. Please try again.', 'review-schema' ),
			/* translators: %s: qualitative impact level (High, Medium, or Low). */
			'estImpact'                 => __( 'Estimated impact: %s', 'review-schema' ),
			'impactHigh'                => __( 'High', 'review-schema' ),
			'impactMedium'              => __( 'Medium', 'review-schema' ),
			'impactLow'                 => __( 'Low', 'review-schema' ),
			'test'                      => __( 'Test', 'review-schema' ),
			'cancel'                    => __( 'Cancel', 'review-schema' ),
			'saveChanges'               => __( 'Save Changes', 'review-schema' ),
			'saveSchema'                => __( 'Save Schema', 'review-schema' ),
			'lines'                     => __( 'lines', 'review-schema' ),
			'schemas'                   => __( 'schema(s)', 'review-schema' ),

			// Results / analysis section.
			'aiConfidence'              => __( 'AI Confidence', 'review-schema' ),
			// Classification badge: how the saved types were chosen (save-client-schema).
			'clsTypes'                  => __( 'Schema types', 'review-schema' ),
			'clsPrimary'                => __( 'primary', 'review-schema' ),
			'clsSourceSettings'         => __( 'From your settings', 'review-schema' ),
			'clsSourceSuggested'        => __( 'Suggested by your AI app', 'review-schema' ),
			'clsSourceCombined'         => __( 'Suggestion and settings combined', 'review-schema' ),
			'detectedSchemaTypes'       => __( 'Detected Schema Types', 'review-schema' ),
			'validSchema'               => __( 'Valid Schema', 'review-schema' ),
			'qualityWithPro'            => __( 'Full quality score with Pro', 'review-schema' ),
			'validationIssues'          => __( 'Validation Issues', 'review-schema' ),
			'qualityScore'              => __( 'Quality Score', 'review-schema' ),

			// Action buttons.
			'viewSchema'                => __( 'View', 'review-schema' ),
			'editSchema'                => __( 'Edit', 'review-schema' ),
			'discard'                   => __( 'Discard', 'review-schema' ),
			'deleteSchema'              => __( 'Delete Schema', 'review-schema' ),
			'testInGoogleRichResults'   => __( 'Test in Google Rich Results', 'review-schema' ),

			// Elementor SEO report panel.
			'seoReportTitle'            => __( 'SEO Report', 'review-schema' ),
			'refresh'                   => __( 'Refresh', 'review-schema' ),
			'contentAnalysis'           => __( 'Content Analysis', 'review-schema' ),
			'moduleOffSchema'           => __( 'Schema is disabled, so structured data is not scored.', 'review-schema' ),
			'moduleOffAnalysis'         => __( 'SEO/AEO/GEO Analysis is disabled.', 'review-schema' ),
			'moduleOffLink'             => __( 'Enable it in settings', 'review-schema' ),
			'seoReportEmpty'            => __( 'No SEO data available. Save the page, then refresh.', 'review-schema' ),
			'suggestionsLabel'          => __( 'Suggestions', 'review-schema' ),
			'issuesLabel'               => __( 'issue(s)', 'review-schema' ),
			'setFocusKeywordHint'       => __( 'Set a focus keyword to score this dimension.', 'review-schema' ),
		];
	}

	// -------------------------------------------------------------------------
	// Block Editor (Gutenberg) assets
	// -------------------------------------------------------------------------

	/**
	 * Enqueue block editor sidebar assets.
	 *
	 * @return void
	 */
	public function enqueueEditorAssets() {
		$screen = get_current_screen();

		if ( ! $screen || ! $screen->is_block_editor() ) {
			return;
		}

		if ( ! in_array( $screen->post_type, self::getSupportedPostTypes(), true ) ) {
			return;
		}

		wp_enqueue_style(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/editor-panel.css' ),
			[],
			rtrs()->get_assets_version( 'ai/css/editor-panel.css' )
		);

		// Shared "edit with Elementor" notice/modal (restricts AI actions on
		// Elementor-built posts in this normal editor).
		$elementor_required = self::registerElementorRequiredScript( get_the_ID() );

		wp_enqueue_script(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/js/editor-panel.js' ),
			[ 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-blocks', 'wp-hooks', $elementor_required, \Rtrs\Modules\Seo\Admin\ReportActionsAsset::HANDLE ],
			rtrs()->get_assets_version( 'ai/js/editor-panel.js' ),
			true
		);

		$post_id     = get_the_ID();
		$schema_data = self::normalizeSchemaData( get_post_meta( $post_id, self::META_KEY, true ) );

		$faq_data         = get_post_meta( $post_id, '_rtrs_faqpage_data', true );
		$has_faq_data_gut = ! empty( $faq_data ) && is_array( $faq_data );

		/** Merge content schemas with global schemas for initial validation/evaluation. */
		$initial_validation = null;
		$initial_evaluation = null;
		$full_graph         = [];

		if ( ! empty( $schema_data ) || $has_faq_data_gut ) {
			$renderer       = new SchemaRenderer();
			$global_schemas = $renderer->build_global_schemas( $post_id, $schema_data );
			$full_graph     = array_merge( $schema_data, $global_schemas );
			$full_graph     = apply_filters( 'rtrs_ai_schema_before_render', $full_graph, $post_id );

			// The shared evaluation of what the page prints (same as the report and MCP).
			$printed            = \Rtrs\Modules\Schema\Helpers\SchemaEvaluation::for_post( $post_id );
			$initial_validation = $printed['validation'];
			$initial_evaluation = $printed['evaluation'];
		}

		wp_localize_script(
			'rtrs-ai-editor-panel',
			'aiseData',
			[
				'restUrl'        => rest_url( 'rtrs-ai/v1/' ),
				'nonce'          => wp_create_nonce( 'wp_rest' ),
				'postId'         => $post_id,
				'isProtected'    => ProtectedPost::is_protected( $post_id ),
				'protectedNotice' => ProtectedPost::notice( $post_id ),
				'schemaData'     => $schema_data,
				'fullGraph'      => $full_graph,
				'schemaType'     => self::get_saved_schema_type( $post_id ),
				'confidence'     => get_post_meta( $post_id, self::CONFIDENCE_META_KEY, true ),
				'classification' => self::get_classification( $post_id ),
				'hasApiKey'      => self::hasApiKey(),
				'aiSettingsUrl'  => admin_url( 'admin.php?page=review-schema#/ai' ),
				// Locked Generate: "Or Use MCP" ('' when the user cannot open the MCP page).
				'mcpUrl'         => \Rtrs\Controllers\Admin\AdminSettings::mcp_setup_url(),
				'logoUrl'        => rtrs()->get_assets_uri( 'imgs/icon-128x128.gif' ),
				'validation'     => $initial_validation,
				'evaluation'     => $initial_evaluation,
				'schemaOutput'   => AiSchemaOutput::editor_data( $post_id ),
				'fallbackGraph'  => self::fallbackGraph( $post_id, $schema_data ),
				// Analysis off: the channels are not computed (no criteria, so the panel hides them).
				// AI-review restore is Pro-only (rtrs_ai_verify_restore); D30: one headline rule, ai_review on every channel.
				'seo'            => \Rtrs\Helpers\ModuleSwitch::analysis_enabled() ? AiVerifyStore::restore_channel( 'seo', $post_id, SeoAnalyzer::analyze( $post_id ) ) : \Rtrs\Helpers\ModuleSwitch::unavailable_section( 'seo_analysis' ),
				'aeo'            => \Rtrs\Helpers\ModuleSwitch::analysis_enabled() ? AiVerifyStore::restore_channel( 'aeo', $post_id, \Rtrs\Modules\Aeo\Analyzers\AeoAnalyzer::analyze( $post_id ) ) : \Rtrs\Helpers\ModuleSwitch::unavailable_section( 'seo_analysis' ),
				'geo'            => \Rtrs\Helpers\ModuleSwitch::analysis_enabled() ? AiVerifyStore::restore_channel( 'geo', $post_id, \Rtrs\Modules\Geo\Analyzers\GeoAnalyzer::analyze( $post_id ) ) : \Rtrs\Helpers\ModuleSwitch::unavailable_section( 'seo_analysis' ),
				'schemaTypes'    => array_merge(
					[
						[
							'value' => 'auto_detect',
							'label' => __( 'Auto-detect (AI)', 'review-schema' ),
						],
					],
					self::getSchemaTypeOptions()
				),
				'proSchemaTypes' => self::getProSchemaTypes(),
				'isPro'              => function_exists( 'rtrsp' ),
				'canEditRawSchema'   => \Rtrs\Helpers\RawSchemaPolicy::can_edit( (int) $post_id ),
				// REST path for saving edited schema; provided by the Pro add-on.
				'schemaEditPath'     => (string) apply_filters( 'rtrs_ai_schema_edit_rest_path', '' ),
				'seoActivePlugin'    => self::getActiveSeoPlugin(),
				'aiEnabled'          => 'yes' === self::getSetting( 'ai_enabled', 'no' ),
				'autoOpenSidebar'    => \Rtrs\Helpers\Functions::sidebar_auto_open(),
				'hasSchemaMetabox'   => \Rtrs\Controllers\Admin\Meta\AddMetaBox::has_schema_fields( $screen->post_type ),
				'canManageOptions'   => current_user_can( 'manage_options' ),
				'schemaEnabled'      => \Rtrs\Helpers\Functions::schema_enabled(),
				'seoFeaturesEnabled' => \Rtrs\Helpers\ModuleSwitch::features_enabled(),
				'seoAnalysisEnabled' => \Rtrs\Helpers\ModuleSwitch::analysis_enabled(),
				'generalSettingsUrl' => admin_url( 'admin.php?page=review-schema#/general' ),
				'seoDescEditable'    => \Rtrs\Modules\Seo\Admin\SeoDescriptionField::editable( $post_id ),
				'isElementorPost'    => ElementorFaq::is_elementor_post( $post_id ),
				'hasElementorFaq'    => ElementorFaq::has_elementor_faq( $post_id ),
				'faqCount'           => (int) self::getSetting( 'faq_count', 5 ),
				// F1 D4: the saved FAQ is a copy of the FAQ block or accordion (label + explanation), or null.
				'faqMirror'          => \Rtrs\Modules\Schema\Helpers\FaqSources::mirror_label( (int) $post_id, 'block' ),
				'i18n'               => self::getI18nStrings(),
			]
		);
	}

	/**
	 * The schema the page prints when the saved AI schema is not the live output
	 * (View shows it instead of the AI graph). Only built for posts that have
	 * saved AI schema — View exists only for them.
	 *
	 * @param int   $post_id     Post ID.
	 * @param array $schema_data Saved AI content schema.
	 * @return array
	 */
	private static function fallbackGraph( $post_id, $schema_data ) {
		if ( empty( $schema_data ) || ! \Rtrs\Helpers\Functions::schema_enabled() || AiSchemaOutput::is_live( $post_id ) ) {
			return [];
		}

		$graph = \Rtrs\Modules\Schema\Ajax\SchemaReportAjax::traditional_graph( $post_id );

		return is_array( $graph ) ? $graph : [];
	}

	/**
	 * Detect the active SEO plugin for the "Apply with AI" confirm/notice UI.
	 *
	 * @return string 'yoast' | 'rank_math' | 'none'.
	 */
	private static function getActiveSeoPlugin() {
		$active = \Rtrs\Modules\Seo\Helpers\SeoMeta::active_seo_plugin();

		return '' !== $active ? $active : 'none';
	}

	// -------------------------------------------------------------------------
	// Classic Editor metabox + assets
	// -------------------------------------------------------------------------

	/**
	 * Register Classic Editor metabox.
	 *
	 * Only registers when the block editor is NOT active for the current post.
	 *
	 * @param string   $post_type Current post type slug.
	 * @param \WP_Post $post      Current post object.
	 *
	 * @return void
	 */
	public function addClassicEditorMetabox( $post_type, $post ) {
		if ( ! self::classic_panel_applies( $post ) ) {
			return;
		}
		add_meta_box(
			'rtrs-ai-schema-metabox',
			__( 'SchemaEngine AI', 'review-schema' ),
			[ $this, 'renderClassicEditorMetabox' ],
			$post_type,
			'side',
			'default'
		);
	}

	/**
	 * Whether a post gets the classic-editor SchemaEngine AI panel: every
	 * AI-supported post type edited without the block editor, AI on or off (as
	 * the block sidebar: with AI off or no API key the panel shows Generate
	 * locked under the locked card; saved AI schema stays viewable, editable and
	 * deletable). Not with the Schema module off, not for the plugin's own post
	 * types. The panel also hosts the Content Analysis report.
	 *
	 * @param \WP_Post|mixed $post Post being edited.
	 * @return bool
	 */
	public static function classic_panel_applies( $post ) {
		return $post instanceof \WP_Post
			&& \Rtrs\Helpers\Functions::schema_enabled()
			&& in_array( $post->post_type, self::getSupportedPostTypes(), true )
			&& ! use_block_editor_for_post( $post )
			&& rtrs()->getPostType() !== $post->post_type
			&& 'rtrs_affiliate' !== $post->post_type;
	}

	/**
	 * Render Classic Editor metabox: the panel container (classic-editor-panel.js),
	 * the Meta Description section and, below it, the Content Analysis report host (rendered and refreshed by
	 * admin.js; outside the panel container, which is re-rendered on every
	 * change). Same place and order as the block-editor sidebar.
	 *
	 * @param \WP_Post $post Current post object.
	 *
	 * @return void
	 */
	public function renderClassicEditorMetabox( $post ) {
		echo '<div id="aise-classic-panel"></div>';
		// Meta Description: its own section (SEO Metadata Management on), with or without the scores.
		\Rtrs\Modules\Seo\Admin\SeoDescriptionField::render_panel_section( $post );
		echo '<div id="rtrs-schema-report" class="rtrs-schema-report rtrs-schema-report--panel"><div class="rtrs-schema-report__inner"></div></div>';
	}

	/**
	 * Enqueue Classic Editor assets (CSS + JS).
	 *
	 * @return void
	 */
	public function enqueueClassicEditorAssets() {
		$screen = get_current_screen();

		if ( ! $screen || $screen->is_block_editor() || 'post' !== $screen->base ) {
			return;
		}

		if ( ! in_array( $screen->post_type, self::getSupportedPostTypes(), true ) ) {
			return;
		}

		/** Shared panel styles. */
		wp_enqueue_style(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/editor-panel.css' ),
			[],
			RTRS_VERSION
		);

		/** Classic editor metabox overrides. */
		wp_enqueue_style(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/classic-editor-panel.css' ),
			[ 'rtrs-ai-editor-panel' ],
			RTRS_VERSION
		);

		/** Resolve the post ID. */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) :
				   // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Admin screen read-only check; no state change.
				   ( isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : get_the_ID() );

		// Shared "edit with Elementor" notice/modal (restricts AI actions on
		// Elementor-built posts in this normal editor).
		$elementor_required = self::registerElementorRequiredScript( $post_id );

		/** Classic editor vanilla JS panel. */
		wp_enqueue_script(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/js/classic-editor-panel.js' ),
			[ 'wp-api-fetch', 'wp-hooks', $elementor_required, \Rtrs\Modules\Seo\Admin\ReportActionsAsset::HANDLE ],
			RTRS_VERSION,
			true
		);

		wp_localize_script(
			'rtrs-ai-classic-editor-panel',
			'aiseData',
			$this->buildBasePanelData( $post_id )
		);
	}

	// -------------------------------------------------------------------------
	// Elementor editor SEO report panel
	// -------------------------------------------------------------------------

	/**
	 * Resolve the post ID being edited in the Elementor editor.
	 *
	 * Returns 0 (skip) unless Elementor is active, the current user can edit
	 * the post, and the post type supports the AI panel. Not gated on AI.
	 *
	 * @return int Post ID, or 0 when the panel should not load.
	 */
	private function getElementorEditPostId() {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return 0;
		}

		// No AI gate: the SEO report is standard analysis and shows with AI off.

		$post_id = (int) \Elementor\Plugin::$instance->editor->get_post_id();

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return 0;
		}

		if ( ! in_array( get_post_type( $post_id ), self::getSupportedPostTypes(), true ) ) {
			return 0;
		}

		return $post_id;
	}

	/**
	 * Enqueue the Elementor SEO report assets.
	 *
	 * Hooked to: elementor/editor/after_enqueue_scripts
	 *
	 * @return void
	 */
	public function enqueueElementorSeoAssets() {
		$post_id = $this->getElementorEditPostId();

		if ( ! $post_id ) {
			return;
		}

		wp_enqueue_style( 'dashicons' );

		/** Shared generate-panel styles (aise-*) + classic panel overrides. */
		wp_enqueue_style(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/editor-panel.css' ),
			[],
			RTRS_VERSION
		);

		wp_enqueue_style(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/classic-editor-panel.css' ),
			[ 'rtrs-ai-editor-panel' ],
			RTRS_VERSION
		);

		wp_enqueue_style(
			'rtrs-ai-elementor-panel',
			rtrs()->get_assets_uri( 'ai/css/elementor-panel.css' ),
			[ 'rtrs-ai-classic-editor-panel' ],
			RTRS_VERSION
		);

		/**
		 * The full schema generate panel (brand, schema type, FAQ settings,
		 * action cards, Generate → preview → save) is the same vanilla-JS module
		 * used by the classic editor, Tutor, FluentCart and SureCart. Mounting it
		 * into the Elementor drawer gives the Elementor panel full generate parity.
		 */
		wp_enqueue_script(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/js/classic-editor-panel.js' ),
			[ 'wp-api-fetch', 'wp-hooks' ],
			RTRS_VERSION,
			true
		);

		// Elementor's editor starts with a fresh script registry (Editor::init
		// replaces $wp_scripts), so the shared report-actions runner registered
		// on `init` must be registered again here.
		\Rtrs\Modules\Seo\Admin\ReportActionsAsset::register();

		wp_enqueue_script(
			'rtrs-ai-elementor-panel',
			rtrs()->get_assets_uri( 'ai/js/elementor-panel.js' ),
			[ 'wp-api-fetch', 'rtrs-ai-classic-editor-panel', \Rtrs\Modules\Seo\Admin\ReportActionsAsset::HANDLE ],
			RTRS_VERSION,
			true
		);

		wp_localize_script(
			'rtrs-ai-classic-editor-panel',
			'aiseData',
			array_merge(
				$this->buildBasePanelData( $post_id ),
				[
					'isElementor'   => true,
					// The drawer pushes applied SEO values into this plugin's editor store.
					'seoActivePlugin' => self::getActiveSeoPlugin(),
					// Meta Description field in the drawer (null: nothing to show).
					'seoDesc'       => \Rtrs\Modules\Seo\Admin\SeoDescriptionField::elementor_config( $post_id ),
					'elementorIcon' => rtrs()->get_assets_uri( 'imgs/icon-128x128.gif' ),
					'editPostUrl'   => get_edit_post_link( $post_id, 'raw' ),
					// Locked Generate section + "Manually generate schema" (opens the WP editor).
					'hasSchemaMetabox' => \Rtrs\Controllers\Admin\Meta\AddMetaBox::has_schema_fields( (string) get_post_type( $post_id ) ),
					'siteSchemaUrl' => admin_url( 'admin.php?page=review-schema#/schema' ),
					// The Elementor drawer renders its own SEO/AEO/GEO report, so
					// suppress the classic module's duplicate report inside the
					// mounted generate panel.
					'suppressReport' => true,
				]
			)
		);

		/**
		 * Elementor V2 top bar (App Bar) launcher button.
		 *
		 * Registers into the LEFT tools cluster (toolsMenu), beside the Design
		 * System button — not the right-side utilities row, which only fits four
		 * inline icons and overflowed native controls into the "⋮" menu. When the
		 * App Bar package is unavailable the panel falls back to its floating FAB.
		 */
		if ( wp_script_is( 'elementor-v2-editor-app-bar', 'registered' ) ) {
			wp_enqueue_script(
				'rtrs-ai-elementor-appbar',
				rtrs()->get_assets_uri( 'ai/js/elementor-appbar.js' ),
				[ 'react', 'elementor-v2-editor-app-bar', 'elementor-v2-icons', 'rtrs-ai-elementor-panel' ],
				RTRS_VERSION,
				true
			);
		}
	}

	/**
	 * Render the Elementor SEO report mount container.
	 *
	 * The floating launcher and slide-in drawer are built by the JS into this
	 * root, matching the plugin's other footer-panel surfaces.
	 *
	 * Hooked to: elementor/editor/footer
	 *
	 * @return void
	 */
	public function renderElementorSeoPanel() {
		if ( ! $this->getElementorEditPostId() ) {
			return;
		}

		echo '<div id="rtrs-elementor-seo"></div>';
	}

	// -------------------------------------------------------------------------
	// Tutor LMS Course Builder support
	// -------------------------------------------------------------------------

	/**
	 * Check if current admin page is the Tutor LMS course builder with a course ID.
	 *
	 * @return int|false Course post ID or false.
	 */
	private function getTutorCourseId() {
		global $pagenow;

		if ( ! is_admin() || 'admin.php' !== $pagenow ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'create-course' !== $page ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;

		if ( ! $course_id || ! current_user_can( 'edit_post', $course_id ) ) {
			return false;
		}

		return $course_id;
	}

	/**
	 * Render AI panel container on the Tutor course builder page.
	 *
	 * Hooked to: tutor_course_builder_footer
	 *
	 * @return void
	 */
	public function renderTutorCourseBuilderPanel() {
		$course_id = $this->getTutorCourseId();

		if ( ! $course_id ) {
			return;
		}

		echo '<div id="aise-tutor-wrapper" class="aise-tutor-wrapper aise-tutor-wrapper--collapsed">';
		echo '<button type="button" id="aise-tutor-toggle" class="aise-tutor-toggle">';
		echo '<span class="aise-tutor-toggle__icon dashicons dashicons-schema"></span>';
		echo '<span class="aise-tutor-toggle__label">' . esc_html__( 'SchemaEngine AI', 'review-schema' ) . '</span>';
		echo '<span class="aise-tutor-toggle__arrow dashicons dashicons-arrow-up-alt2"></span>';
		echo '</button>';
		echo '<div id="aise-classic-panel" class="aise-tutor-panel"></div>';
		echo '</div>';
	}

	/**
	 * Enqueue AI panel assets on the Tutor course builder page.
	 *
	 * Hooked to: admin_enqueue_scripts
	 *
	 * @return void
	 */
	public function enqueueTutorCourseBuilderAssets() {
		$course_id = $this->getTutorCourseId();

		if ( ! $course_id ) {
			return;
		}

		/** Shared panel styles. */
		wp_enqueue_style(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/editor-panel.css' ),
			[],
			RTRS_VERSION
		);

		/** Classic editor metabox overrides. */
		wp_enqueue_style(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/classic-editor-panel.css' ),
			[ 'rtrs-ai-editor-panel' ],
			RTRS_VERSION
		);

		/** Classic editor vanilla JS panel. */
		wp_enqueue_script(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/js/classic-editor-panel.js' ),
			[ 'wp-api-fetch', 'wp-hooks' ],
			RTRS_VERSION,
			true
		);

		wp_localize_script(
			'rtrs-ai-classic-editor-panel',
			'aiseData',
			array_merge(
				$this->buildBasePanelData( $course_id ),
				[
					'isTutor' => true, // Dedicated builder surface; show the SEO/AEO/GEO report.
				]
			)
		);

		/** Toggle script for the collapsible Tutor panel. */
		wp_add_inline_script(
			'rtrs-ai-classic-editor-panel',
			'(function(){' .
				'var toggle=document.getElementById("aise-tutor-toggle");' .
				'var wrapper=document.getElementById("aise-tutor-wrapper");' .
				'var panel=document.getElementById("aise-classic-panel");' .
				'if(!toggle||!wrapper||!panel)return;' .
				'var maxH=window.innerHeight-100;' .
				'toggle.addEventListener("click",function(){' .
					'var isOpen=panel.classList.contains("aise-tutor-panel--open");' .
					'if(isOpen){' .
						'panel.style.maxHeight=panel.scrollHeight+"px";' .
						'panel.offsetHeight;' .
						'panel.style.maxHeight="0";' .
						'panel.classList.remove("aise-tutor-panel--open");' .
						'wrapper.classList.add("aise-tutor-wrapper--collapsed");' .
					'}else{' .
						'wrapper.classList.remove("aise-tutor-wrapper--collapsed");' .
						'panel.classList.add("aise-tutor-panel--open");' .
						'var h=panel.scrollHeight;' .
						'panel.style.maxHeight=Math.min(h,maxH)+"px";' .
						'panel.addEventListener("transitionend",function fn(){' .
							'panel.removeEventListener("transitionend",fn);' .
							'panel.style.maxHeight=maxH+"px";' .
						'});' .
					'}' .
				'});' .
			'})();'
		);
	}

	// -------------------------------------------------------------------------
	// FluentCart Product Builder support
	// -------------------------------------------------------------------------

	/**
	 * Check if current admin page is the FluentCart product editor.
	 *
	 * FluentCart uses a SPA admin interface. Product editing happens at:
	 * admin.php?page=fluent-cart#/products/{product_id}/...
	 *
	 * Since URL hash is not available server-side, we detect the FluentCart
	 * admin page and let JS handle product ID detection.
	 *
	 * @return bool True if on FluentCart admin page.
	 */
	private function isFluentCartAdminPage() {
		if ( ! is_admin() ) {
			return false;
		}

		global $pagenow;

		if ( 'admin.php' !== $pagenow ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		return 'fluent-cart' === $page;
	}

	/**
	 * Render AI panel container on the FluentCart product builder page.
	 *
	 * Hooked to: fluent_cart/admin_js_loaded
	 *
	 * @param mixed $app FluentCart app instance.
	 *
	 * @return void
	 */
	public function renderFluentCartProductPanel( $app ) {
		if ( ! $this->isFluentCartAdminPage() ) {
			return;
		}

		echo '<div id="aise-fluentcart-wrapper" class="aise-fluentcart-wrapper aise-fluentcart-wrapper--collapsed" style="display:none;">';
		echo '<button type="button" id="aise-fluentcart-toggle" class="aise-fluentcart-toggle">';
		echo '<span class="aise-fluentcart-toggle__icon dashicons dashicons-schema"></span>';
		echo '<span class="aise-fluentcart-toggle__label">' . esc_html__( 'SchemaEngine AI', 'review-schema' ) . '</span>';
		echo '<span class="aise-fluentcart-toggle__arrow dashicons dashicons-arrow-up-alt2"></span>';
		echo '</button>';
		echo '<div id="aise-classic-panel" class="aise-fluentcart-panel"></div>';
		echo '</div>';
	}

	/**
	 * Enqueue AI panel assets on the FluentCart product builder page.
	 *
	 * Hooked to: admin_enqueue_scripts
	 *
	 * @return void
	 */
	public function enqueueFluentCartProductAssets() {
		if ( ! $this->isFluentCartAdminPage() ) {
			return;
		}

		/** Shared panel styles. */
		wp_enqueue_style(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/editor-panel.css' ),
			[],
			RTRS_VERSION
		);

		/** Classic editor metabox overrides. */
		wp_enqueue_style(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/classic-editor-panel.css' ),
			[ 'rtrs-ai-editor-panel' ],
			RTRS_VERSION
		);

		/** FluentCart-specific styles. */
		wp_enqueue_style(
			'rtrs-ai-fluentcart-panel',
			rtrs()->get_assets_uri( 'ai/css/fluentcart-panel.css' ),
			[ 'rtrs-ai-classic-editor-panel' ],
			RTRS_VERSION
		);

		/** Dashicons for icons. */
		wp_enqueue_style( 'dashicons' );

		/** Classic editor vanilla JS panel. */
		wp_enqueue_script(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/js/classic-editor-panel.js' ),
			[ 'wp-api-fetch', 'wp-hooks' ],
			RTRS_VERSION,
			true
		);

		/**
		 * FluentCart-specific JS for product detection and panel initialization.
		 * We pass initial data without a post ID; JS will detect the product ID
		 * from the URL hash and fetch schema data via REST API.
		 */
		wp_localize_script(
			'rtrs-ai-classic-editor-panel',
			'aiseData',
			$this->buildFluentCartPanelData()
		);

		/** FluentCart product detection and panel toggle script. */
		wp_enqueue_script(
			'rtrs-ai-fluentcart-panel',
			rtrs()->get_assets_uri( 'ai/js/fluentcart-panel.js' ),
			[ 'rtrs-ai-classic-editor-panel' ],
			RTRS_VERSION,
			true
		);
	}

	/**
	 * Build localized data for FluentCart panel without a specific product ID.
	 *
	 * Since FluentCart uses hash-based routing, we can't determine the product ID
	 * server-side. The JS will detect it and fetch product-specific data via REST.
	 *
	 * @return array Localized data for aiseData.
	 */
	private function buildFluentCartPanelData() {
		// FluentCart is a hash-routed SPA: the product ID is unknown server-side,
		// so start from the shared base with post ID 0 and let the JS detect the
		// product and fetch its schema data via REST. Reuses the base payload so
		// the panel exposes the same actions and SEO report as every other surface.
		return array_merge(
			$this->buildBasePanelData( 0 ),
			[
				'isFluentCart' => true, // Flag for JS to handle specially.
			]
		);
	}

	// -------------------------------------------------------------------------
	// SureCart Product Builder support
	// -------------------------------------------------------------------------

	/**
	 * Check if current admin page is the SureCart product editor.
	 *
	 * SureCart uses query parameter-based routing:
	 * - admin.php?page=sc-products&action=edit&id={product_id} (edit existing)
	 * - admin.php?page=sc-products&action=edit (add new)
	 *
	 * @return bool True if on SureCart product edit page.
	 */
	private function isSureCartProductEditPage() {
		if ( ! is_admin() ) {
			return false;
		}

		global $pagenow;

		if ( 'admin.php' !== $pagenow ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$page   = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';

		// Must be on sc-products page with edit action.
		return 'sc-products' === $page && 'edit' === $action;
	}

	/**
	 * Get the WordPress post ID for a SureCart product.
	 *
	 * SureCart uses its own platform IDs (e.g., 'prod_abc123') in the URL,
	 * not WordPress post IDs. We need to look up the WordPress post by the
	 * 'sc_id' meta key.
	 *
	 * @return int WordPress post ID or 0 if not found.
	 */
	private function getSureCartProductId() {
		if ( ! $this->isSureCartProductEditPage() ) {
			return 0;
		}

		// The 'id' parameter is the SureCart platform ID, not WordPress post ID.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen read-only check; no state change.
		$sc_id = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';

		if ( empty( $sc_id ) ) {
			return 0;
		}

		// Check user permission first.
		if ( ! current_user_can( 'edit_sc_products' ) ) {
			return 0;
		}

		// Look up the WordPress post by SureCart ID stored in meta.
		$posts = get_posts( [
			'post_type'      => 'sc_product',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Necessary meta query for plugin feature.
			'meta_key'       => 'sc_id',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Necessary meta query for plugin feature.
			'meta_value'     => $sc_id,
			'fields'         => 'ids',
		] );

		return ! empty( $posts ) ? (int) $posts[0] : 0;
	}

	/**
	 * Render AI panel container on the SureCart product edit page.
	 *
	 * Hooked to: admin_footer
	 *
	 * @return void
	 */
	public function renderSureCartProductPanel() {
		if ( ! $this->isSureCartProductEditPage() ) {
			return;
		}

		echo '<div id="aise-surecart-wrapper" class="aise-surecart-wrapper aise-surecart-wrapper--collapsed">';
		echo '<button type="button" id="aise-surecart-toggle" class="aise-surecart-toggle">';
		echo '<span class="aise-surecart-toggle__icon dashicons dashicons-schema"></span>';
		echo '<span class="aise-surecart-toggle__label">' . esc_html__( 'SchemaEngine AI', 'review-schema' ) . '</span>';
		echo '<span class="aise-surecart-toggle__arrow dashicons dashicons-arrow-up-alt2"></span>';
		echo '</button>';
		echo '<div id="aise-classic-panel" class="aise-surecart-panel"></div>';
		echo '</div>';
	}

	/**
	 * Enqueue AI panel assets on the SureCart product edit page.
	 *
	 * Hooked to: admin_enqueue_scripts
	 *
	 * @return void
	 */
	public function enqueueSureCartProductAssets() {
		if ( ! $this->isSureCartProductEditPage() ) {
			return;
		}

		/** Shared panel styles. */
		wp_enqueue_style(
			'rtrs-ai-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/editor-panel.css' ),
			[],
			self::assetVersion( 'ai/css/editor-panel.css' )
		);

		/** Classic editor metabox overrides. */
		wp_enqueue_style(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/css/classic-editor-panel.css' ),
			[ 'rtrs-ai-editor-panel' ],
			self::assetVersion( 'ai/css/classic-editor-panel.css' )
		);

		/** SureCart-specific styles. */
		wp_enqueue_style(
			'rtrs-ai-surecart-panel',
			rtrs()->get_assets_uri( 'ai/css/surecart-panel.css' ),
			[ 'rtrs-ai-classic-editor-panel' ],
			self::assetVersion( 'ai/css/surecart-panel.css' )
		);

		/** Dashicons for icons. */
		wp_enqueue_style( 'dashicons' );

		/** Classic editor vanilla JS panel. */
		wp_enqueue_script(
			'rtrs-ai-classic-editor-panel',
			rtrs()->get_assets_uri( 'ai/js/classic-editor-panel.js' ),
			[ 'wp-api-fetch', 'wp-hooks' ],
			self::assetVersion( 'ai/js/classic-editor-panel.js' ),
			true
		);

		/**
		 * Pass product data to JS. Since SureCart uses query parameter routing,
		 * we can get the product ID server-side from the URL.
		 */
		$product_id = $this->getSureCartProductId();

		wp_localize_script(
			'rtrs-ai-classic-editor-panel',
			'aiseData',
			$this->buildSureCartPanelData( $product_id )
		);

		/** SureCart panel toggle script. */
		wp_enqueue_script(
			'rtrs-ai-surecart-panel',
			rtrs()->get_assets_uri( 'ai/js/surecart-panel.js' ),
			[ 'rtrs-ai-classic-editor-panel' ],
			self::assetVersion( 'ai/js/surecart-panel.js' ),
			true
		);
	}

	/**
	 * Cache-busting version for a built asset.
	 *
	 * The plugin version (RTRS_VERSION) is pinned per release, so rebuilt panel
	 * bundles keep the same `?ver=` and browsers serve the stale cached copy.
	 * Using the file's modification time guarantees a fresh URL whenever the
	 * asset actually changes, falling back to the plugin version if unreadable.
	 *
	 * @param string $relative Asset path relative to the plugin's `assets/` dir.
	 * @return string
	 */
	private static function assetVersion( $relative ) {
		$file = RTRS_PATH . 'assets/' . ltrim( $relative, '/' );

		return file_exists( $file ) ? (string) filemtime( $file ) : RTRS_VERSION;
	}

	/**
	 * Build localized data for SureCart panel.
	 *
	 * SureCart uses query parameter routing (admin.php?page=sc-products&action=edit&id=123)
	 * so we can determine the product ID server-side.
	 *
	 * @param int $product_id The product post ID (0 for new products).
	 *
	 * @return array Localized data for aiseData.
	 */
	private function buildSureCartPanelData( $product_id = 0 ) {
		// SureCart resolves a real WordPress post ID server-side, so the shared
		// base builder supplies the complete payload — schema actions, FAQ and
		// Elementor detection, plus the validation/SEO report — identical to the
		// classic editor and FluentCart panels.
		return array_merge(
			$this->buildBasePanelData( $product_id ),
			[
				'isSureCart' => true, // Flag for JS to handle specially.
			]
		);
	}

	// -------------------------------------------------------------------------
	// Shared helpers
	// -------------------------------------------------------------------------

	/**
	 * Build the shared, complete localized data payload for every AI panel.
	 *
	 * Single source of truth for the classic editor, Tutor course builder,
	 * FluentCart and SureCart integrations. Guarantees every surface receives
	 * the same schema-generation actions and SEO/validation report data.
	 *
	 * @param int $post_id The post ID (0 when unknown, e.g. FluentCart SPA).
	 *
	 * @return array Localized data for aiseData.
	 */
	private function buildBasePanelData( $post_id ) {
		$schema_data = self::normalizeSchemaData( get_post_meta( $post_id, self::META_KEY, true ) );

		$faq_data     = get_post_meta( $post_id, '_rtrs_faqpage_data', true );
		$has_faq_data = false;
		if ( ! empty( $faq_data ) && is_array( $faq_data ) ) {
			foreach ( $faq_data as $item ) {
				if ( ! empty( $item['question'] ) ) {
					$has_faq_data = true;
					break;
				}
			}
		}

		$initial_validation = null;
		$initial_evaluation = null;
		$full_graph         = [];

		// Build full graph when content schemas exist or when FAQ data is stored
		// (FAQPage may be the only generated type and is stripped from content schemas).
		if ( ! empty( $schema_data ) || $has_faq_data ) {
			$renderer       = new SchemaRenderer();
			$global_schemas = $renderer->build_global_schemas( $post_id, $schema_data );
			$full_graph     = array_merge( $schema_data, $global_schemas );
			$full_graph     = apply_filters( 'rtrs_ai_schema_before_render', $full_graph, $post_id );

			// The shared evaluation of what the page prints (same as the report and MCP).
			$printed            = \Rtrs\Modules\Schema\Helpers\SchemaEvaluation::for_post( $post_id );
			$initial_validation = $printed['validation'];
			$initial_evaluation = $printed['evaluation'];
		}

		return [
			'restUrl'        => rest_url( 'rtrs-ai/v1/' ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'postId'         => $post_id,
			'isProtected'    => ProtectedPost::is_protected( $post_id ),
			'protectedNotice' => ProtectedPost::notice( $post_id ),
			'schemaData'     => $schema_data,
			'fullGraph'      => $full_graph,
			'schemaType'     => self::get_saved_schema_type( $post_id ),
			'confidence'     => get_post_meta( $post_id, self::CONFIDENCE_META_KEY, true ),
			'classification' => self::get_classification( $post_id ),
			'hasApiKey'      => self::hasApiKey(),
			'logoUrl'        => rtrs()->get_assets_uri( 'imgs/icon-128x128.gif' ),
			'validation'     => $initial_validation,
			'evaluation'     => $initial_evaluation,
			'schemaOutput'   => AiSchemaOutput::editor_data( $post_id ),
			'fallbackGraph'  => self::fallbackGraph( $post_id, $schema_data ),
			'settingsUrl'    => admin_url( 'admin.php?page=review-schema&tab=ai' ),
			'aiSettingsUrl'  => admin_url( 'admin.php?page=review-schema#/ai' ),
			// Locked Generate (classic editor, Elementor drawer): "Add API key" /
			// "Enable AI" for users who can change settings, and "Or Use MCP"
			// ('' when the user cannot open the MCP page).
			'canManageOptions' => current_user_can( 'manage_options' ),
			'mcpUrl'         => \Rtrs\Controllers\Admin\AdminSettings::mcp_setup_url(),
			'schemaTypes'    => array_merge(
				[
					[
						'value' => 'auto_detect',
						'label' => __( 'Auto-detect (AI)', 'review-schema' ),
					],
				],
				self::getSchemaTypeOptions()
			),
			'proSchemaTypes' => self::getProSchemaTypes(),
			'isPro'              => function_exists( 'rtrsp' ),
			'canEditRawSchema'   => \Rtrs\Helpers\RawSchemaPolicy::can_edit( (int) $post_id ),
			// REST path for saving edited schema; provided by the Pro add-on.
			'schemaEditPath'     => (string) apply_filters( 'rtrs_ai_schema_edit_rest_path', '' ),
			'aiEnabled'          => 'yes' === self::getSetting( 'ai_enabled', 'no' ),
			'schemaEnabled'      => \Rtrs\Helpers\Functions::schema_enabled(),
			'seoFeaturesEnabled' => \Rtrs\Helpers\ModuleSwitch::features_enabled(),
			'seoAnalysisEnabled' => \Rtrs\Helpers\ModuleSwitch::analysis_enabled(),
			'generalSettingsUrl' => admin_url( 'admin.php?page=review-schema#/general' ),
			'hasFaqData'         => $has_faq_data,
			'isElementorPost'    => ElementorFaq::is_elementor_post( $post_id ),
			'hasElementorFaq'    => ElementorFaq::has_elementor_faq( $post_id ),
			'faqCount'           => (int) self::getSetting( 'faq_count', 5 ),
			// F1 D4: the saved FAQ is a copy of the FAQ block or accordion (label + explanation), or null.
			'faqMirror'          => $post_id ? \Rtrs\Modules\Schema\Helpers\FaqSources::mirror_label( (int) $post_id, ElementorFaq::is_elementor_post( $post_id ) ? 'elementor' : 'classic' ) : null,
			'i18n'               => self::getI18nStrings(),
		];
	}
}
