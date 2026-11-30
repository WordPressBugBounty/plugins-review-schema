<?php
/**
 * SEO Metadata Management and SEO/AEO/GEO Analysis module switches.
 *
 * Both live in `rtrs_general_settings` ('yes' | 'no'), next to the Schema and
 * Review switches:
 *
 * - `seo_analysis_enabled`: missing means ON.
 * - `seo_features_enabled`: missing means OFF when a supported SEO plugin is
 *   detected, otherwise ON (default_value()).
 *
 * A missing key is resolved read-only on every request and written once, on
 * the first admin_init of a manage_options user (persist_defaults()). A
 * stored value is never re-detected. This class also holds the shared
 * module-disabled error, the REST gate for the gated routes, the settings-save
 * protection for the two keys, and the background work done when a switch
 * changes.
 *
 * @package Rtrs\Helpers
 */

namespace Rtrs\Helpers;

use Rtrs\Modules\Seo\Analysis\ThemeH1Detector;
use Rtrs\Modules\Seo\Helpers\SeoMeta;
use Rtrs\Modules\Seo\Helpers\SeoMetaMigration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ModuleSwitch
 */
class ModuleSwitch {

	/**
	 * Option holding the module switches.
	 */
	const OPTION = 'rtrs_general_settings';

	/**
	 * Switch keys.
	 */
	const FEATURES = 'seo_features_enabled';
	const ANALYSIS = 'seo_analysis_enabled';

	/**
	 * Error code of every module-disabled refusal.
	 */
	const ERROR_CODE = 'rtrs_module_disabled';

	/**
	 * Gated REST routes (regex on WP_REST_Request::get_route()) => module.
	 * Case-insensitive, like WordPress's own route matching.
	 * Includes Pro's routes so an older Pro cannot bypass the switches.
	 *
	 * @var array<string,string>
	 */
	const REST_ROUTES = [
		// SEO/AEO/GEO Analysis only hides the editor scores: these routes run
		// with it off ('' = no module gate); ai-apply keeps the K3 apply gate.
		'#^/rtrs-ai/v1/seo/\d+/ai-apply/?$#i' => '',
	];

	/**
	 * Gated abilities => module (Free's and Pro's, all on Free's PostAbility base).
	 *
	 * @var array<string,string>
	 */
	const ABILITIES = [
		'schemaengine/generate-schema'       => 'schema',
		'schemaengine/get-saved-schema'      => 'schema',
		'schemaengine/delete-saved-schema'   => 'schema',
		'schemaengine/update-saved-schema'   => 'schema',
		'schemaengine/save-client-schema'    => 'schema',
		'schemaengine/get-site-schema'       => 'schema',
		'schemaengine/update-site-schema'    => 'schema',
		'schemaengine/get-ai-render-setting' => 'schema',
		'schemaengine/set-ai-render-setting' => 'schema',
		// The SEO/AEO/GEO tools work with Analysis off (it only hides editor scores).
	];

	/**
	 * Register the hooks that run regardless of the switches.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', [ __CLASS__, 'persist_defaults' ] );
		add_action( 'update_option_' . self::OPTION, [ __CLASS__, 'on_option_updated' ], 10, 2 );
		add_filter( 'rest_pre_dispatch', [ __CLASS__, 'rest_gate' ], 10, 3 );
		add_filter( 'rtrs_settings_api_sanitized_fields_' . self::OPTION, [ __CLASS__, 'sanitize_settings' ] );
	}

	/**
	 * Values a General settings checkbox / switch may store: the switch UI saves
	 * 'yes' / 'no'; '' is the legacy "not set" (default applies).
	 */
	const CHECKBOX_VALUES = [ 'yes', 'no', '' ];

	/**
	 * Sanitize the General settings on save: every checkbox / switch field keeps
	 * only an allowed value; anything else is stored as '' — which every reader
	 * already treats exactly like an invalid value (switch default, else off).
	 * Other keys are left untouched.
	 *
	 * @param mixed $settings Submitted rtrs_general_settings.
	 * @return mixed
	 */
	public static function sanitize_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$fields = include RTRS_PATH . 'views/settings/general-settings.php';
		foreach ( is_array( $fields ) ? $fields : [] as $key => $field ) {
			$type = isset( $field['type'] ) ? $field['type'] : '';
			if ( ! array_key_exists( $key, $settings ) || ! in_array( $type, [ 'checkbox', 'switch' ], true ) ) {
				continue;
			}
			$value            = $settings[ $key ];
			$settings[ $key ] = is_string( $value ) && in_array( $value, self::CHECKBOX_VALUES, true ) ? $value : '';
		}

		return $settings;
	}

	/**
	 * Whether SEO Metadata Management is ON.
	 *
	 * @return bool
	 */
	public static function features_enabled() {
		return 'yes' === self::value( self::FEATURES );
	}

	/**
	 * Whether SEO/AEO/GEO Analysis is ON.
	 *
	 * @return bool
	 */
	public static function analysis_enabled() {
		return 'yes' === self::value( self::ANALYSIS );
	}

	/**
	 * Effective value of a switch: the stored 'yes' / 'no', else the default.
	 *
	 * @param string $key Switch key.
	 * @return string 'yes' | 'no'
	 */
	public static function value( $key ) {
		$stored = self::stored( get_option( self::OPTION ), $key );

		return null !== $stored ? $stored : self::default_value( $key );
	}

	/**
	 * Default of a switch whose value is not stored (the one resolver).
	 *
	 * @param string $key Switch key.
	 * @return string 'yes' | 'no'
	 */
	public static function default_value( $key ) {
		if ( self::FEATURES === $key ) {
			return self::seo_plugin_detected() ? 'no' : 'yes';
		}

		return 'yes';
	}

	/**
	 * Whether an SEO plugin that prints its own meta description is running:
	 * Yoast, Rank Math, AIOSEO, SEOPress, the SeoMeta::EXTERNAL list, or the
	 * Genesis framework (its genesis() function; PARENT_THEME_VERSION is too
	 * generic a signal).
	 *
	 * @return bool
	 */
	public static function seo_plugin_detected() {
		$integrated = array_diff( SeoMeta::active_seo_plugins(), [ 'genesis' ] );

		return ! empty( $integrated ) || '' !== SeoMeta::external_seo_plugin() || function_exists( 'genesis' );
	}

	/**
	 * Write the defaults of missing switches once (first admin load).
	 *
	 * @return void
	 */
	public static function persist_defaults() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = get_option( self::OPTION );
		$missing  = [];
		foreach ( [ self::FEATURES, self::ANALYSIS ] as $key ) {
			if ( null === self::stored( $settings, $key ) ) {
				$missing[ $key ] = self::default_value( $key );
			}
		}
		if ( ! $missing ) {
			return;
		}

		// A missing option must not lose the Schema default ('yes') — same
		// starting point as Functions::schema_enabled() and MigrationV3.
		if ( ! is_array( $settings ) ) {
			$settings = [
				'review_enabled' => '',
				'schema_enabled' => 'yes',
			];
		}

		update_option( self::OPTION, array_merge( $settings, $missing ) );
	}

	/**
	 * The module-disabled error.
	 *
	 * @param string $module schema | review | seo_features | seo_analysis | ai.
	 * @return \WP_Error
	 */
	public static function disabled_error( $module ) {
		$names = [
			'schema'       => __( 'Schema', 'review-schema' ),
			'review'       => __( 'Review', 'review-schema' ),
			'seo_features' => __( 'SEO Metadata Management', 'review-schema' ),
			'seo_analysis' => __( 'SEO/AEO/GEO Analysis', 'review-schema' ),
		];
		$name  = isset( $names[ $module ] ) ? $names[ $module ] : $module;

		// The AI switch lives on the AI settings tab, not General.
		$message = 'ai' === $module
			? __( 'The AI provider is turned off in SchemaEngine AI. Turn on “Use AI provider (your API key)” in SchemaEngine AI → Settings → AI.', 'review-schema' )
			/* translators: %s: module name. */
			: sprintf( __( 'The %s module is disabled in SchemaEngine AI. Enable it in SchemaEngine AI → Settings → General.', 'review-schema' ), $name );

		return new \WP_Error(
			self::ERROR_CODE,
			$message,
			[
				'status' => 403,
				'module' => $module,
			]
		);
	}

	/**
	 * A report section of a disabled module: no scores, grades or checks.
	 *
	 * @param string $module schema | seo_analysis.
	 * @return array
	 */
	public static function unavailable_section( $module ) {
		return [
			'status' => 'unavailable',
			'reason' => [
				'code'   => self::ERROR_CODE,
				'module' => $module,
			],
		];
	}

	/**
	 * Whether a module is ON.
	 *
	 * @param string $module schema | review | seo_features | seo_analysis.
	 * @return bool
	 */
	public static function module_enabled( $module ) {
		switch ( $module ) {
			case 'schema':
				return Functions::schema_enabled();
			case 'review':
				return Functions::review_enabled();
			case 'seo_features':
				return self::features_enabled();
			default:
				return self::analysis_enabled();
		}
	}

	/**
	 * Re-read the switches from the database before an MCP ability runs.
	 *
	 * A long-lived MCP process (`wp mcp-adapter serve`, STDIO) keeps options and
	 * per-request caches in memory; without this, a switch changed in WordPress
	 * would only apply after the MCP server restarts.
	 *
	 * @return void
	 */
	public static function refresh() {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		Functions::flush_review_type_cache();
	}

	/**
	 * Refuse a gated route while its module is OFF, before any route code runs.
	 *
	 * `ai-apply` with SEO Metadata Management OFF also follows K3 here, so an older Pro
	 * cannot write SchemaEngine AI's fields or the post title: a title or
	 * meta description can only be written to an SEO plugin that owns it.
	 *
	 * @param mixed            $result  Response so far (null to continue).
	 * @param \WP_REST_Server  $server  Server (unused).
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function rest_gate( $result, $server, $request ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		// OPTIONS (route discovery / CORS preflight) runs no route callback:
		// core's rest_handle_options_request() answers it on this same filter.
		// That callback is added on rest_api_init, after this gate (added while
		// the plugin loads), so at the shared priority 10 this gate runs first
		// and must step aside.
		if ( 'OPTIONS' === strtoupper( $request->get_method() ) ) {
			return $result;
		}

		$route = $request->get_route();
		foreach ( self::REST_ROUTES as $pattern => $module ) {
			if ( ! preg_match( $pattern, $route ) ) {
				continue;
			}
			if ( '' !== $module && ! self::module_enabled( $module ) ) {
				return self::disabled_error( $module );
			}
			if ( preg_match( '#/ai-apply/?$#i', $route ) ) {
				return self::apply_gate( $request );
			}
			return $result;
		}

		return $result;
	}

	/**
	 * K3: with SEO Metadata Management OFF, a title or meta description is written only to
	 * the SEO plugin (or Genesis) that owns it; the focus keyword may still be
	 * saved (to the plugin's field, or to `_rtrs_focus_keyword`, read only by
	 * Analysis).
	 *
	 * @param \WP_REST_Request $request ai-apply request.
	 * @return null|\WP_Error
	 */
	private static function apply_gate( $request ) {
		if ( self::features_enabled() ) {
			return null;
		}

		// Same sanitizing as the route's `target` argument, so no variant slips past.
		$target = is_string( $request['target'] ) ? sanitize_key( $request['target'] ) : '';
		$target = 'description' === $target ? 'meta' : $target;
		if ( in_array( $target, [ 'title', 'meta' ], true ) && '' === SeoMeta::active_seo_plugin() ) {
			return self::disabled_error( 'seo_features' );
		}

		return null;
	}

	/**
	 * Settings save: keep a switch the user did not change at its stored value.
	 *
	 * The settings app sends every option group on every save, plus the values
	 * the page loaded with ($baseline). A switch is written only when it differs
	 * from that baseline; otherwise the stored value is kept (or the key stays
	 * missing), so an unrelated or stale save never changes it.
	 *
	 * @param array      $settings Incoming rtrs_general_settings.
	 * @param array|null $baseline Values the page loaded with.
	 * @return array
	 */
	public static function protect_on_save( $settings, $baseline ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$stored = get_option( self::OPTION );
		foreach ( [ self::FEATURES, self::ANALYSIS ] as $key ) {
			$incoming = self::stored( $settings, $key );
			$loaded   = is_array( $baseline ) ? self::stored( $baseline, $key ) : null;

			if ( null !== $incoming && null !== $loaded && $incoming !== $loaded ) {
				continue; // Changed by the user in this save.
			}

			$current = self::stored( $stored, $key );
			if ( null !== $current ) {
				$settings[ $key ] = $current;
			} else {
				unset( $settings[ $key ] );
			}
		}

		return $settings;
	}

	/**
	 * Background work when a switch changes (any write of the option).
	 *
	 * @param mixed $old Previous option value.
	 * @param mixed $new New option value.
	 * @return void
	 */
	public static function on_option_updated( $old, $new ) {
		$was = self::stored( $old, self::FEATURES );
		$was = null !== $was ? $was : self::default_value( self::FEATURES );
		$now = self::stored( $new, self::FEATURES );
		$now = null !== $now ? $now : self::default_value( self::FEATURES );
		if ( $was !== $now ) {
			if ( 'yes' === $now ) {
				SeoMetaMigration::restart();
			} else {
				wp_unschedule_hook( SeoMetaMigration::CRON_HOOK );
			}
		}

		$was = self::stored( $old, self::ANALYSIS );
		$was = null !== $was ? $was : 'yes';
		$now = self::stored( $new, self::ANALYSIS );
		$now = null !== $now ? $now : 'yes';
		if ( $was !== $now ) {
			if ( 'yes' === $now ) {
				ThemeH1Detector::flush_all();
			} else {
				wp_unschedule_hook( 'rtrs_seo_theme_h1_probe' );
			}
		}
	}

	/**
	 * A switch's stored 'yes' / 'no', or null when missing or malformed.
	 *
	 * @param mixed  $settings Option value.
	 * @param string $key      Switch key.
	 * @return string|null
	 */
	private static function stored( $settings, $key ) {
		if ( ! is_array( $settings ) || ! isset( $settings[ $key ] ) ) {
			return null;
		}

		return in_array( $settings[ $key ], [ 'yes', 'no' ], true ) ? $settings[ $key ] : null;
	}
}
