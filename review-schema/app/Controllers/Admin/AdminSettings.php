<?php

namespace Rtrs\Controllers\Admin;

use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Review\Helpers\RecaptchaSecret;
use Rtrs\Modules\Schema\Helpers\SiteSchemaChangeLog;
use Rtrs\Modules\Schema\Helpers\SiteSchemaSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminSettings {
	protected $tabs = [];

	protected $active_tab;

	protected $current_section;

	protected $subtabs;

	protected $option = '';

	/**
	 * Site entity keys in rtrs_schema_settings an unrelated save must not write.
	 *
	 * Missing keys fall back to the output defaults (Schema::get_site_schema_category(),
	 * Schema::generate_local_business_and_organization_schema()).
	 */
	const SITE_TYPE_KEYS = [ 'site_category', 'organization_category' ];

	/**
	 * MCP Docs page (views/pages/mcp.php): slug and the capability that opens it.
	 */
	const MCP_PAGE_SLUG = 'rtrs-mcp-docs';
	const MCP_PAGE_CAP  = 'manage_options';

	/**
	 * MCP Setup page (views/pages/mcp-setup.php, D24): slug; the same capability as MCP Docs.
	 */
	const MCP_SETUP_SLUG = 'rtrs-mcp-setup';

	/**
	 * URL of the MCP Setup page for the current user, or '' when the user
	 * cannot open it. Every "set up MCP" link points here (D24).
	 *
	 * @return string
	 */
	public static function mcp_setup_url() {
		return current_user_can( self::MCP_PAGE_CAP ) ? admin_url( 'admin.php?page=' . self::MCP_SETUP_SLUG ) : '';
	}

	/**
	 * URL of the MCP Docs page for the current user, or '' when the user
	 * cannot open it.
	 *
	 * @return string
	 */
	public static function mcp_page_url() {
		return current_user_can( self::MCP_PAGE_CAP ) ? admin_url( 'admin.php?page=' . self::MCP_PAGE_SLUG ) : '';
	}

	/**
	 * Hello.
	 */
	public function __construct() {
		add_action( 'admin_head', [ $this, 'remove_admin_notices_on_settings_page' ], 99 );
		add_action( 'init', [ $this, 'edd_comments' ], 999 );
		add_action( 'admin_init', [ $this, 'setTabs' ] );
		add_action( 'admin_menu', [ $this, 'add_rtrs_menu' ], 10 );
		add_action( 'admin_menu', [ $this, 'add_settings_menu' ], 30 );
		add_filter( 'plugin_action_links_' . plugin_basename( RTRS_PLUGIN_FILE ), [ $this, 'marketing_links' ] );
		add_action( 'wp_ajax_rtrs_update_options', [ $this, 'handle_update_options' ] );
		add_action( 'wp_ajax_rtrs_get_options', [ $this, 'handle_get_options' ] );
		RecaptchaSecret::register_hooks();
		SiteSchemaSettings::register_hooks();
	}
	/**
	 * Remove all admin notices on plugin settings pages.
	 */
	public function remove_admin_notices_on_settings_page() {
		$screen = get_current_screen();
		if ( ! empty( $screen ) && strpos( $screen->id, 'page_review-schema' ) !== false ) {
			remove_all_actions( 'admin_notices' );
			remove_all_actions( 'all_admin_notices' );
		}
	}
	/**
	 * Handle updating plugin options.
	 */
	public function handle_update_options() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied' ], 403 );
		}

		$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ?? '' ) );
		if ( ! wp_verify_nonce( $nonce, rtrs()->getNonceId() ) ) {
			wp_send_json_error( [ 'message' => 'Invalid nonce' ], 400 );
		}
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$options = json_decode( wp_unslash( $_POST['payload'] ?? '{}' ), true );
		if ( empty( $options ) || ! is_array( $options ) ) {
			wp_send_json_error( [ 'message' => 'Invalid Data' ] );
		}

		// Remove action & nonce.
		unset( $options['action'], $options['security'] );

		// Module switches the page loaded with: an unchanged switch keeps its
		// stored value (ModuleSwitch::protect_on_save()).
		$switch_baseline = isset( $options['_rtrs_switch_baseline'] ) && is_array( $options['_rtrs_switch_baseline'] ) ? $options['_rtrs_switch_baseline'] : null;
		unset( $options['_rtrs_switch_baseline'] );

		// Site type the page loaded with: an unchanged key keeps its stored value.
		$site_type_baseline = isset( $options['_rtrs_site_type_baseline'] ) && is_array( $options['_rtrs_site_type_baseline'] ) ? $options['_rtrs_site_type_baseline'] : null;
		unset( $options['_rtrs_site_type_baseline'] );

		// Only the settings page's own option groups can be written; any other
		// name (e.g. rtrs_ai_secret_*, rtrs_migrations_*) is refused.
		$known   = $this->known_option_names();
		$refused = [];
		$cleaned = [];
		$fixed   = [];
		$pro     = [];
		$logged  = [];
		$logs    = SiteSchemaChangeLog::groups();
		$denied  = [];
		$saved   = 0;
		foreach ( $options as $option_name => $settings ) {
			if ( ! is_string( $option_name ) || ! in_array( $option_name, $known, true ) ) {
				$refused[] = substr( wp_strip_all_tags( (string) $option_name ), 0, 191 );
				continue;
			}

			if ( ModuleSwitch::OPTION === $option_name ) {
				$settings = ModuleSwitch::protect_on_save( $settings, $switch_baseline );
			}
			if ( 'rtrs_schema_settings' === $option_name ) {
				$settings = $this->protect_site_type( $settings, $site_type_baseline );
			}

			/**
			 * Lets a settings group refuse this save (e.g. Pro's licence on a
			 * multisite network for a sub-site administrator). A WP_Error leaves
			 * the group as stored (nothing written); its message is shown instead
			 * of "Updated successfully" (an empty message: skipped silently).
			 * Only a WP_Error refuses; any other value saves. $settings is the
			 * raw submission, for the decision only: never store it.
			 *
			 * @param null|\WP_Error $refusal  null to save.
			 * @param mixed          $settings Submitted settings of the group.
			 */
			$refusal = apply_filters( 'rtrs_settings_save_refusal_' . $option_name, null, $settings );
			if ( is_wp_error( $refusal ) ) {
				$message = wp_strip_all_tags( $refusal->get_error_message() );
				if ( '' !== $message ) {
					$denied[] = $message;
				}
				continue;
			}

			$sanitized_new_settings = apply_filters( 'rtrs_settings_api_sanitized_fields_' . $option_name, $settings, $this );
			// Site schema groups: report every value the save cleaned, dropped or fixed.
			$report  = SiteSchemaSettings::report( $option_name, $settings, $sanitized_new_settings );
			$cleaned = array_merge( $cleaned, $report['cleaned'] );
			$fixed   = array_merge( $fixed, $report['fixed'] );
			$pro     = array_merge( $pro, $report['pro'] );
			do_action( 'rtrs_admin_settings_before_ddd_' . $option_name, $sanitized_new_settings, $settings, $this );
			$old_value = in_array( $option_name, $logs, true ) ? get_option( $option_name, [] ) : null;
			update_option( $option_name, $sanitized_new_settings );
			if ( null !== $old_value ) {
				// Site schema groups: log the real changes (one entry per save).
				$logged = array_merge( $logged, SiteSchemaChangeLog::diff( $option_name, $old_value, get_option( $option_name, [] ) ) );
			}
			// Let add-ons react to a saved settings group.
			$section = str_replace( 'rtrs_', '', $option_name );
			do_action( 'rtrs_admin_settings_saved', $section, $this );
			/**
			 * Lets a settings group report a problem found after its save (e.g.
			 * Pro's licence activation failed). The group stays saved; a
			 * WP_Error's message is shown instead of "Updated successfully"
			 * (the same message path as rtrs_settings_save_refusal_{option}).
			 *
			 * @param null|\WP_Error $error null when there is nothing to report.
			 */
			$after = apply_filters( 'rtrs_settings_saved_error_' . $option_name, null );
			if ( is_wp_error( $after ) ) {
				$message = wp_strip_all_tags( $after->get_error_message() );
				if ( '' !== $message ) {
					$denied[] = $message;
				}
			}
			++$saved;
		}
		SiteSchemaChangeLog::record( 'settings', $logged );
		if ( $denied ) {
			wp_send_json_error(
				[
					'message' => implode( ' ', array_unique( $denied ) ) . ( $saved ? ' ' . __( 'Your other settings were saved.', 'review-schema' ) : '' ),
					'refused' => $refused,
				]
			);
		}
		wp_send_json_success(
			[
				'message'        => 'Updated successfully',
				'refused'        => $refused,
				'cleaned'        => $cleaned,
				'fixed'          => $fixed,
				'pro_rows_kept'  => $pro,
				'cleaned_notice' => $this->cleaned_notice( $cleaned, $fixed, $pro ),
			]
		);
	}

	/**
	 * The settings page notice for values a save cleaned, dropped or fixed.
	 *
	 * @param string[] $cleaned Labels of cleaned or dropped values.
	 * @param string[] $fixed   Labels of web addresses that got https:// added.
	 * @param string[] $pro     Pro groups whose extra rows were kept as stored.
	 * @return string '' when nothing changed.
	 */
	private function cleaned_notice( array $cleaned, array $fixed, array $pro = [] ) {
		$parts = [];
		if ( $cleaned ) {
			/* translators: %s: comma-separated field labels. */
			$parts[] = sprintf( __( 'These fields were cleaned: %s.', 'review-schema' ), implode( ', ', $cleaned ) );
		}
		if ( $fixed ) {
			/* translators: %s: comma-separated field labels. */
			$parts[] = sprintf( __( 'These fields were fixed (https:// added): %s.', 'review-schema' ), implode( ', ', $fixed ) );
		}
		if ( $pro ) {
			$parts[] = __( 'Extra Contact Point / Services rows are kept; adding or editing them needs SchemaEngine AI Pro.', 'review-schema' );
		}

		return implode( ' ', $parts );
	}

	/**
	 * Option names of the settings page's groups: rtrs_{tab}_settings and
	 * rtrs_{tab}_{sub}_settings for every tab and sub-tab (the same names
	 * get_settings_value() loads).
	 *
	 * @return string[]
	 */
	private function known_option_names() {
		$names = [];
		if ( empty( $this->tabs ) ) {
			$this->setTabs(); // Normally set on admin_init, before the AJAX handler.
		}
		if ( empty( $this->tabs ) || ! is_array( $this->tabs ) ) {
			return $names;
		}
		$sub_tabs = $this->get_subtabs();
		foreach ( array_keys( $this->tabs ) as $tab ) {
			$names[] = 'rtrs_' . $tab . '_settings';
			if ( ! empty( $sub_tabs[ $tab ] ) && is_array( $sub_tabs[ $tab ] ) ) {
				foreach ( array_filter( array_keys( $sub_tabs[ $tab ] ) ) as $sub ) {
					$names[] = 'rtrs_' . $tab . '_' . $sub . '_settings';
				}
			}
		}

		return $names;
	}
	/**
	 * Keep the stored site type when this save did not change it.
	 *
	 * The settings app sends every loaded group with its view defaults filled in,
	 * so an unrelated save would otherwise write those defaults. A key the user
	 * left as loaded keeps its stored value, or stays missing. Without a baseline
	 * (older callers) the incoming values are saved as before.
	 *
	 * @param mixed      $settings Incoming rtrs_schema_settings.
	 * @param array|null $baseline Site type values the page loaded with.
	 * @return mixed
	 */
	private function protect_site_type( $settings, $baseline ) {
		if ( ! is_array( $settings ) || ! is_array( $baseline ) ) {
			return $settings;
		}

		$stored = get_option( 'rtrs_schema_settings' );
		$stored = is_array( $stored ) ? $stored : [];
		foreach ( self::SITE_TYPE_KEYS as $key ) {
			$incoming = isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ? (string) $settings[ $key ] : null;
			$loaded   = isset( $baseline[ $key ] ) && is_scalar( $baseline[ $key ] ) ? (string) $baseline[ $key ] : null;
			if ( $incoming !== $loaded ) {
				continue; // Changed by the user in this save.
			}

			if ( array_key_exists( $key, $stored ) ) {
				$settings[ $key ] = $stored[ $key ];
			} else {
				unset( $settings[ $key ] );
			}
		}

		return $settings;
	}

	/**
	 * Handle retrieving plugin options.
	 */
	public function handle_get_options() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied' ], 403 );
		}

		$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ?? '' ) );
		if ( ! wp_verify_nonce( $nonce, rtrs()->getNonceId() ) ) {
			wp_send_json_error( [ 'message' => 'Invalid nonce' ], 400 );
		}
		$settingsTabs   = json_decode( sanitize_text_field( wp_unslash( $_REQUEST['settingsTabs'] ?? '' ) ), true ) ?: [];
		$settingSubTabs = json_decode( sanitize_text_field( wp_unslash( $_REQUEST['settingSubTabs'] ?? '' ) ), true ) ?: [];
		// Only the settings page's own option groups are read (exact names;
		// option lookups ignore case). Also sets the tabs the fields need.
		$known          = $this->known_option_names();
		$allFields      = $this->get_all_fields();
		$options        = [];
		$prefix         = 'rtrs_';
		if ( ! empty( $settingsTabs ) && is_array( $settingsTabs ) ) {
			foreach ( array_keys( $settingsTabs ) as $option_key ) {
				$root_key          = $prefix . $option_key;
				$root_options_name = $root_key . '_settings';
				if ( ! in_array( $root_options_name, $known, true ) ) {
					continue;
				}
				$rootDefaultSettings           = $this->extract_defaults( $allFields[ $option_key ] ?? [] );
				$saved_value                   = get_option( $root_options_name, [] );
				$options[ $root_options_name ] = wp_parse_args( is_array( $saved_value ) ? $saved_value : [], $rootDefaultSettings );
				if ( ! empty( $settingSubTabs[ $option_key ] ) && is_array( $settingSubTabs[ $option_key ] ) ) {
					$sub_settings = array_filter( array_keys( $settingSubTabs[ $option_key ] ) );
					foreach ( $sub_settings  as $sub_key ) {
						$sub_options_name = $root_key . '_' . $sub_key . '_settings';
						if ( ! in_array( $sub_options_name, $known, true ) ) {
							continue;
						}
						$subDefaultSettings           = $this->extract_defaults( $allFields[ $option_key . '/' . $sub_key ] ?? [] );
						$sub_saved_value              = get_option( $sub_options_name, [] );
						$options[ $sub_options_name ] = wp_parse_args( is_array( $sub_saved_value ) ? $sub_saved_value : [], $subDefaultSettings );
					}
				}
			}
		}
		wp_send_json_success( [ 'options' => $this->redact_secrets( $options ) ] );
	}
	/**
	 * Support EDD for review system.
	 *
	 * @param string
	 *
	 * @return void
	 */
	public function edd_comments() {
		add_post_type_support( 'download', 'comments' );
	}

	public function add_rtrs_menu() {
		add_menu_page(
			esc_html__( 'SchemaEngine AI', 'review-schema' ),
			esc_html__( 'SchemaEngine AI', 'review-schema' ),
			'manage_options',
			'review-schema',
			false,
			RTRS_URL . '/assets/imgs/icon-20x20.svg',
			20
		);
	}

	public function add_settings_menu() {
		add_submenu_page(
			'review-schema',
			esc_html__( 'Settings', 'review-schema' ),
			esc_html__( 'Settings', 'review-schema' ),
			'manage_options',
			'review-schema',
			[ $this, 'display_settings_form_react' ],
			20
		);

		add_submenu_page(
			'review-schema',
			esc_html__( 'MCP Setup', 'review-schema' ),
			esc_html__( 'MCP Setup', 'review-schema' ),
			self::MCP_PAGE_CAP,
			self::MCP_SETUP_SLUG,
			[ $this, 'mcp_setup_page' ],
			24
		);

		add_submenu_page(
			'review-schema',
			esc_html__( 'MCP Docs', 'review-schema' ),
			esc_html__( 'MCP Docs', 'review-schema' ),
			self::MCP_PAGE_CAP,
			self::MCP_PAGE_SLUG,
			[ $this, 'mcp_page' ],
			25
		);

		add_submenu_page(
			'review-schema',
			esc_html__( 'Get Help', 'review-schema' ),
			esc_html__( 'Get Help', 'review-schema' ),
			'manage_options',
			'rtrs-reviews-get-help',
			[ $this, 'get_help_page' ],
			30
		);
		add_submenu_page(
			'review-schema',
			esc_html__( 'Our Plugins', 'review-schema' ),
			esc_html__( 'Our Plugins', 'review-schema' ),
			'manage_options',
			'rtrs-our-plugins',
			[ $this, 'our_plugins' ]
		);
	}
	/**
	 * get Help
	 */
	public function our_plugins() {
		require_once RTRS_PATH . 'views/pages/our-plugins.php';
	}

	/**
	 * get Help
	 */
	public function get_help_page() {
		require_once RTRS_PATH . 'views/pages/get-help.php';
	}

	/**
	 * Render the MCP page.
	 *
	 * @return void
	 */
	public function mcp_page() {
		require_once RTRS_PATH . 'views/pages/mcp.php';
	}

	/**
	 * Render the MCP Setup page (D24).
	 *
	 * @return void
	 */
	public function mcp_setup_page() {
		if ( ! current_user_can( self::MCP_PAGE_CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'review-schema' ), 403 );
		}
		// D24.1: the MCP Adapter notice above "AI app access" while the adapter is not ready.
		$this->enqueue_mcp_notice();
		require_once RTRS_PATH . 'views/pages/mcp-setup.php';
	}

	/**
	 * Load the MCP Adapter notice (React, from the settings bundle) on the MCP Setup page (D24.1), the only place it shows.
	 *
	 * @return void
	 */
	private function enqueue_mcp_notice() {
		$notice = McpAdapterNotice::get_setup_notice();
		if ( empty( $notice ) ) {
			return;
		}

		wp_enqueue_style( 'rtrs-mcp-notice' );
		wp_enqueue_script( 'rtrs-settings' );
		wp_localize_script(
			'rtrs-settings',
			'rtrsParams',
			[
				'ajaxurl'     => admin_url( 'admin-ajax.php' ),
				'admin_nonce' => wp_create_nonce( rtrs()->getNonceId() ),
				'mcpNotice'   => $notice,
			]
		);
	}

	/**
	 * Get all subtabs for each main tab.
	 *
	 * @return array Subtabs grouped by tab key.
	 */
	private function get_subtabs(): array {
		$subTabs = [];
		if ( empty( $this->tabs ) || ! is_array( $this->tabs ) ) {
			return $subTabs;
		}
		foreach ( $this->tabs as $tabKey => $tabLabel ) {
			$tabSubsections = [];
			// Call dynamic method if it exists.
			$method = $tabKey . '_add_subsections';
			if ( method_exists( $this, $method ) ) {
				$tabSubsections = $this->$method();
				// Ensure it's an array.
				if ( ! is_array( $tabSubsections ) ) {
					$tabSubsections = [];
				}
			}
			// Merge with any filtered sub-sections.
			$filtered = apply_filters( "rtrs_{$tabKey}_sub_sections", $tabSubsections );
			if ( is_array( $filtered ) && ! empty( $filtered ) ) {
				$tabSubsections = array_merge( $tabSubsections, $filtered );
			}
			if ( ! empty( $tabSubsections ) ) {
				$subTabs[ $tabKey ] = $tabSubsections;
			}
		}
		return $subTabs;
	}
	/**
	 * Extract default values from a fields array.
	 *
	 * @param array $fields Field definitions.
	 *
	 * @return array Associative array of field_id => default_value.
	 */
	private function extract_defaults( array $fields ): array {
		$defaults = [];
		foreach ( $fields as $id => $field ) {
			if ( is_array( $field ) && array_key_exists( 'default', $field ) ) {
				$defaults[ $id ] = $field['default'];
			}
		}
		return $defaults;
	}
	/**
	 * Get all Fields
	 * return array
	 */
	/**
	 * Strip provider credentials from a settings payload bound for the browser.
	 *
	 * Every settings group leaves the server through this, so a secret can only
	 * reach the browser if it is added to a group that is not redacted here.
	 *
	 * @param array $options Settings keyed by option name.
	 * @return array Redacted copy.
	 */
	private function redact_secrets( $options ) {
		/**
		 * Filter a settings payload bound for the browser.
		 *
		 * Add-ons that store a credential in a settings group redact it here.
		 *
		 * @since 3.1.4
		 *
		 * @param array $options Settings keyed by option name.
		 */
		$filtered = apply_filters( 'rtrs_settings_redacted_options', $options );
		$options  = is_array( $filtered ) ? $filtered : $options;

		// AI credentials last, so no filter can put them back.
		if ( isset( $options[ \Rtrs\AI\AIInit::OPTION_NAME ] ) && is_array( $options[ \Rtrs\AI\AIInit::OPTION_NAME ] ) ) {
			$options[ \Rtrs\AI\AIInit::OPTION_NAME ] = \Rtrs\AI\AIInit::redactSettings( $options[ \Rtrs\AI\AIInit::OPTION_NAME ] );
		}

		// The reCAPTCHA secret is handled like the AI provider keys: the browser
		// gets only whether one is saved (and a hint), never the value. Applied
		// after the filter, so no filter can put it back.
		if ( isset( $options[ RecaptchaSecret::SETTINGS_OPTION ] ) && is_array( $options[ RecaptchaSecret::SETTINGS_OPTION ] ) ) {
			$options[ RecaptchaSecret::SETTINGS_OPTION ] = RecaptchaSecret::redact_settings( $options[ RecaptchaSecret::SETTINGS_OPTION ] );
		}

		return $options;
	}

	private function get_settings_value() {
		$allFields      = $this->get_all_fields();
		$settingsTabs   = $this->tabs;
		$settingSubTabs = $this->get_subtabs();
		// Retrieve requested keys or all.
		$options = [];
		$prefix  = 'rtrs_';
		if ( ! empty( $this->tabs ) && is_array( $settingsTabs ) ) {
			foreach ( array_keys( $settingsTabs ) as $option_key ) {
				$rootDefaultSettings           = $this->extract_defaults( $allFields[ $option_key ] ?? [] );
				$root_key                      = $prefix . $option_key;
				$root_options_name             = $root_key . '_settings';
				$saved_value                   = get_option( $root_options_name, [] );
				$options[ $root_options_name ] = wp_parse_args( is_array( $saved_value ) ? $saved_value : [], $rootDefaultSettings );

				if ( ! empty( $settingSubTabs[ $option_key ] ) && is_array( $settingSubTabs[ $option_key ] ) ) {
					$sub_settings = array_filter( array_keys( $settingSubTabs[ $option_key ] ) );
					foreach ( $sub_settings  as $sub_key ) {
						$subDefaultSettings           = $this->extract_defaults( $allFields[ $option_key . '/' . $sub_key ] ?? [] );
						$sub_options_name             = $root_key . '_' . $sub_key . '_settings';
						$sub_saved_value              = get_option( $sub_options_name, [] );
						$options[ $sub_options_name ] = wp_parse_args( is_array( $sub_saved_value ) ? $sub_saved_value : [], $subDefaultSettings );
					}
				}
			}
		}

		return $this->redact_secrets( $options );
	}
	/**
	 * Get all Fields
	 */
	private function get_all_fields() {
		$fields = [];
		if ( ! empty( $this->tabs ) ) {
			$subTabs = $this->get_subtabs();
			foreach ( $this->tabs as $tabKey => $tabLabel ) {
				$file_name = RTRS_PATH . "views/settings/{$tabKey}-settings.php";
				if ( file_exists( $file_name ) ) {
					$field             = include $file_name;
					$fields[ $tabKey ] = apply_filters( 'rtrs_settings_option_fields', $field, $tabKey, null );
				}
				if ( empty( $subTabs[ $tabKey ] ) || ! is_array( $subTabs[ $tabKey ] ) ) {
					continue;
				}
				foreach ( $subTabs[ $tabKey ] as $subTabKey => $sabTabLabel ) {
					if ( empty( $subTabKey ) ) {
						continue;
					}
					$sub_file_name = RTRS_PATH . "views/settings/{$tabKey}-{$subTabKey}-settings.php";
					if ( file_exists( $sub_file_name ) ) {
						$subfield                             = include $sub_file_name;
						$fields[ $tabKey . '/' . $subTabKey ] = apply_filters( 'rtrs_settings_option_fields', $subfield, $tabKey, $subTabKey );
					}
				}
			}
		}

		return apply_filters( 'rtrs_settings_all_option_fields', $fields );
	}

	/**
	 * Display the settings form for the plugin using React.
	 *
	 * This method enqueues the necessary styles and scripts for the settings form,
	 * localizes the script with the required parameters, and renders the settings
	 * form container.
	 *
	 * @return void
	 */
	public function display_settings_form_react() {
		// Change this to your actual page slug
		wp_enqueue_style( 'rtrs-settings' );
		wp_enqueue_script( 'rtrs-settings' );
		$params = [
			'logoUrl'            => esc_url( rtrs()->get_assets_uri( 'imgs/icon-128x128.gif' ) ),
			'admin_nonce'        => wp_create_nonce( rtrs()->getNonceId() ),
			'ajaxurl'            => admin_url( 'admin-ajax.php' ),
			'adminUrl'           => admin_url(),
			'version'            => RTRS_VERSION,
			'settingFields'      => $this->get_all_fields(),
			'allPostTypes'       => Functions::getPostTypes( false, false ),
			'settingFieldsValue' => $this->get_settings_value(),
			'snippetAutoCats'    => Functions::rich_snippet_auto_cats(),
			'settingTabs'        => $this->tabs,
			'settingSubTabs'     => $this->get_subtabs(),
			'hasPro'             => function_exists( 'rtrsp' ),
			'seoFeaturesEnabled' => ModuleSwitch::features_enabled(),
			'seoAnalysisEnabled' => ModuleSwitch::analysis_enabled(),
			'promothumb'         => esc_url( rtrs()->get_assets_uri( 'imgs/Review-Schema_Promo_thumb.webp' ) ),
			'recommendedPlugins' => $this->get_recommended_plugins(),
			'pluginInstallNonce' => wp_create_nonce( 'updates' ),
			'pluginActivateBase' => esc_url( admin_url( 'plugins.php' ) ),
			'proUpdateNotice'    => ProCompatibilityNotice::get_settings_notice(),
		];
		/**
		 * Filter the data passed to the React settings app.
		 *
		 * @since 3.1.4
		 *
		 * @param array $params Localized `rtrsParams` data.
		 */
		$filtered = apply_filters( 'rtrs_settings_app_params', $params );
		$params   = is_array( $filtered ) ? $filtered : $params;
		wp_localize_script( 'rtrs-settings', 'rtrsParams', $params );
		?>
		<div class="rtrs-settings">
			<div id="rtrs-settings-root"></div>
		</div>
		<?php
	}

	/**
	 * Return the list of recommended companion plugins for the Power Up
	 * wizard step, each annotated with install/active status.
	 *
	 * Each entry contains:
	 *  - slug        : wp.org plugin slug (matches the directory name).
	 *  - name        : Display name.
	 *  - description : Short marketing description.
	 *  - icon        : Dashicons class shown on the card.
	 *  - installed   : Whether the plugin folder is present.
	 *  - active      : Whether the plugin is currently active.
	 *
	 * @return array
	 */
	protected function get_recommended_plugins() {
		$plugins = [
			[
				'slug'        => 'radius-booking',
				'name'        => esc_html__( 'Radius Booking', 'review-schema' ),
				'description' => esc_html__( 'WordPress booking plugin for appointments, staff management...', 'review-schema' ),
				'icon'        => 'dashicons-calendar-alt',
			],
			[
				'slug'        => 'classified-listing',
				'name'        => esc_html__( 'Classified Listing', 'review-schema' ),
				'description' => esc_html__( 'AI-powered WordPress plugin for classified listings and directories.', 'review-schema' ),
				'icon'        => 'dashicons-star-filled',
			],
			[
				'slug'        => 'shopbuilder',
				'name'        => esc_html__( 'ShopBuilder', 'review-schema' ),
				'description' => esc_html__( 'Build stunning WooCommerce stores with drag-and-drop builder.', 'review-schema' ),
				'icon'        => 'dashicons-cart',
			],
			[
				'slug'        => 'tlp-food-menu',
				'name'        => esc_html__( 'Food Menu', 'review-schema' ),
				'description' => esc_html__( 'Create beautiful restaurant menus, categories, and layouts.', 'review-schema' ),
				'icon'        => 'dashicons-carrot',
			],
			[
				'slug'        => 'tlp-team',
				'name'        => esc_html__( 'Team Members', 'review-schema' ),
				'description' => esc_html__( 'Showcase your team with beautiful profiles and social links.', 'review-schema' ),
				'icon'        => 'dashicons-groups',
			],
			[
				'slug'        => 'testimonial-slider-and-showcase',
				'name'        => esc_html__( 'Testimonial Slider', 'review-schema' ),
				'description' => esc_html__( 'Display customer testimonials with responsive slider and grid layouts.', 'review-schema' ),
				'icon'        => 'dashicons-groups',
			],
			[
				'slug'        => 'woo-product-variation-gallery',
				'name'        => esc_html__( 'Variation Gallery', 'review-schema' ),
				'description' => esc_html__( 'WooCommerce plugin for unlimited additional variation image galleries.', 'review-schema' ),
				'icon'        => 'dashicons-groups',
			],
			[
				'slug'        => 'woo-product-variation-swatches',
				'name'        => esc_html__( 'Variation Swatches', 'review-schema' ),
				'description' => esc_html__( 'WooCommerce variations into images, colors, labels, and radios.', 'review-schema' ),
				'icon'        => 'dashicons-groups',
			],
		];

		// Check installed/active status.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed_plugins = get_plugins();
		$active_plugins    = (array) get_option( 'active_plugins', [] );

		foreach ( $plugins as $key => $plugin ) {
			$plugin_file = $this->get_plugin_file( $plugin['slug'], $installed_plugins );

			$plugins[ $key ]['installed'] = ! empty( $plugin_file );
			$plugins[ $key ]['active']    = ! empty( $plugin_file ) && in_array( $plugin_file, $active_plugins, true );
		}

		return $plugins;
	}

	/**
	 * Locate a plugin's main file inside the installed-plugins map by slug.
	 *
	 * Matches entries whose path starts with "{$slug}/".
	 *
	 * @param string $slug              Plugin folder slug.
	 * @param array  $installed_plugins Result of get_plugins().
	 *
	 * @return string Plugin file path relative to /plugins/, or '' if not installed.
	 */
	protected function get_plugin_file( $slug, $installed_plugins ) {
		foreach ( array_keys( $installed_plugins ) as $plugin_file ) {
			if ( 0 === strpos( $plugin_file, $slug . '/' ) ) {
				return $plugin_file;
			}
		}

		return '';
	}

	protected function add_subsections() {
		if ( ! $this->active_tab ) {
			return;
		}
		if ( method_exists( $this, $this->active_tab . '_add_subsections' ) ) {
			$this->{$this->active_tab . '_add_subsections'}();
		} else {
			$sub_sections = apply_filters( 'rtrs_' . $this->active_tab . '_sub_sections', [] );
			if ( is_array( $sub_sections ) && ! empty( $sub_sections ) ) {
				$this->subtabs = $sub_sections;
			}
		}
	}

	protected function schema_add_subsections() {
		$sub_sections = [
			''                   => [
				'label'         => esc_html__( 'Site Info', 'review-schema' ),
				'is_pro'        => false,
				'section_group' => 'IDENTITY',
				'iconHtml'      => '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="2" width="4" height="3" rx=".5"/><rect x="2" y="11" width="4" height="3" rx=".5"/><rect x="10" y="11" width="4" height="3" rx=".5"/><path d="M8 5v3M4 8h8v3"/></svg>',
			],
			'social_profiles'    => [
				'label'         => esc_html__( 'Social Profiles', 'review-schema' ),
				'is_pro'        => false,
				'section_group' => 'IDENTITY',
				'iconHtml'      => '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="3.5" cy="8" r="1.5"/><circle cx="12" cy="3.5" r="1.5"/><circle cx="12" cy="12.5" r="1.5"/><path d="M5 7l5.5-2.5M5 9l5.5 2.5"/></svg>',
			],
			'corporate_contacts' => [
				'label'         => esc_html__( 'Corporate Contacts', 'review-schema' ),
				'is_pro'        => false,
				'section_group' => 'IDENTITY',
				'iconHtml'      => '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3.5A1 1 0 014 2.5h1.5l1 3-1.5.8a8 8 0 003.7 3.7l.8-1.5 3 1V11a1 1 0 01-1 1A9 9 0 013 3.5z"/></svg>',
			],
			'post_types'         => [
				'label'         => esc_html__( 'Post Type Mapping', 'review-schema' ),
				'is_pro'        => false,
				'section_group' => 'GENERATION',
				'iconHtml'      => '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M2 4h2.5l7 8H14"/><path d="M2 12h2.5l7-8H14"/><path d="M11.5 2L14 4l-2.5 2"/><path d="M11.5 14L14 12l-2.5-2"/></svg>',
			],
			'archive'            => [
				'label'         => esc_html__( 'Archive Page', 'review-schema' ),
				'is_pro'        => true,
				'section_group' => 'GENERATION',
				'iconHtml'      => '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="12" height="3" rx=".5"/><path d="M3 6v7a1 1 0 001 1h8a1 1 0 001-1V6"/><path d="M6.5 9h3"/></svg>',
			],
		];

		// Only show TPP tab if its settings file returns any fields.
		$tpp_fields = (array) include RTRS_PATH . 'views/settings/schema-tpp-settings.php';
		if ( ! empty( $tpp_fields ) ) {
			$sub_sections['tpp'] = [
				'label'         => esc_html__( 'Third Party Conflict', 'review-schema' ),
				'is_pro'        => false,
				'section_group' => 'GENERATION',
				'iconHtml'      => '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2l6.5 11.5h-13L8 2z"/><path d="M8 6.5v3M8 12v.5"/></svg>',
			];
		}

		$this->subtabs = apply_filters( 'rtrs_schema_sub_sections', $sub_sections );
		return $this->subtabs;
	}

	/**
	 * Define sub-sections for the Review tab.
	 *
	 * @return array
	 */
	protected function review_add_subsections() {
		$sub_sections = [
			''      => [
				'label'    => esc_html__( 'Review Settings', 'review-schema' ),
				'is_pro'   => false,
				'iconHtml' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20l-7 4 2-8-6-5 8-.7L12 3l3 7.3 8 .7-6 5 2 8z"/></svg>',
			],
			'media' => [
				'label'    => esc_html__( 'Media', 'review-schema' ),
				'is_pro'   => false,
				'iconHtml' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>',
			],
			'misc'  => [
				'label'    => esc_html__( 'Misc', 'review-schema' ),
				'is_pro'   => false,
				'iconHtml' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><rect x="3" y="3" width="8" height="8" rx="1"/><rect x="13" y="3" width="8" height="8" rx="1"/><rect x="3" y="13" width="8" height="8" rx="1"/><rect x="13" y="13" width="8" height="8" rx="1"/></svg>',
			],
		];

		$this->subtabs = apply_filters( 'rtrs_review_sub_sections', $sub_sections );
		return $this->subtabs;
	}

	/**
	 * @return void
	 */
	public function setTabs() {
		$tabs = [
			'general'          => [
				'iconHtml' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33a1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/></svg>',
				'label'    => esc_html__( 'General', 'review-schema' ),
			],
			'schema'           => [
				'iconHtml' => ' <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"> <rect x="3" y="3" width="7" height="7" /> <rect x="14" y="3" width="7" height="7" /> <rect x="3" y="14" width="7" height="7" /> <rect x="14" y="14" width="7" height="7" /> </svg> ',
				'label'    => esc_html__( 'Schema', 'review-schema' ),
			],
			'schema_ecommerce' => [
				'iconHtml' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"> <circle cx="9" cy="21" r="1" /> <circle cx="20" cy="21" r="1" /> <path d="M1 1h4l2.7 13.4a2 2 0 002 1.6h9.7a2 2 0 002-1.6L23 6H6" /> </svg> ',
				'label'    => esc_html__( 'E-Commerce', 'review-schema' ),
				'is_pro'   => true,
			],
			'ai'               => [
				'iconHtml' => \Rtrs\Helpers\Functions::aiIconSvg( 17, 21 ),
				'label'    => esc_html__( 'AI Settings', 'review-schema' ),
			],
			'review'           => [
				'iconHtml' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20l-7 4 2-8-6-5 8-.7L12 3l3 7.3 8 .7-6 5 2 8z" /> </svg>',
				'label'    => esc_html__( 'Review', 'review-schema' ),
			],
			'seo_report'       => [
				'iconHtml' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 14l3-4 3 3 4-6"/></svg>',
				// Plain __(): React renders labels as text (it escapes them), and an
				// HTML-escaped "&amp;" would show literally in this nested l10n value.
				'label'    => __( 'SEO & Reports', 'review-schema' ),
			],
		];
		if ( class_exists( 'KcSeoWPSchema' ) ) {
			$tabs['migration'] = [
				'iconHtml' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v4m0 12v4M2 12h4m12 0h4"/><path d="M7.8 7.8L5.6 5.6m12.8 12.8l-2.2-2.2m0-9l2.2-2.2M7.8 16.2l-2.2 2.2"/></svg>',
				'label'    => esc_html__( 'Migration', 'review-schema' ),
			];
		}
		// Hook to register custom tabs.
		$tabs            = apply_filters( 'rtrs_register_settings_tabs', $tabs );
		$normalized_tabs = [];
		foreach ( $tabs as $key => $tab ) {
			// If old format: 'schema' => 'Schema'.
			if ( is_string( $tab ) ) {
				$normalized_tabs[ $key ] = [
					'iconHtml' => '',
					'label'    => $tab,
				];
				continue;
			}
			// Ensure array structure.
			if ( is_array( $tab ) ) {
				$normalized_tabs[ $key ] = [
					'iconHtml' => isset( $tab['iconHtml'] ) && is_string( $tab['iconHtml'] ) ? $tab['iconHtml'] : '',
					'label'    => isset( $tab['label'] ) ? $tab['label'] : '',
					'is_pro'   => ! empty( $tab['is_pro'] ),
				];
			}
		}
		$this->tabs = $normalized_tabs;
		// Find the active tab.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab parameter; sanitized via sanitize_key( wp_unslash() ) and checked against allow-list.
		$rtrs_get_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$this->option = $this->active_tab = ( '' !== $rtrs_get_tab && array_key_exists( $rtrs_get_tab, $this->tabs ) ) ? $rtrs_get_tab : 'review';
		$this->add_subsections();
		if ( ! empty( $this->subtabs ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only section parameter; sanitized via sanitize_key( wp_unslash() ) and checked against allow-list.
			$rtrs_get_section      = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
			$this->current_section = ( '' !== $rtrs_get_section && array_key_exists( $rtrs_get_section, $this->subtabs ) ) ? $rtrs_get_section : '';
			$this->option          = $this->current_section ? $this->option . '_' . $this->current_section : $this->active_tab;
			$this->option         .= '_settings';
		} else {
			$this->option = $this->option . '_settings';
		}
	}

	/**
	 * Marketing links.
	 *
	 * @param array $links
	 *
	 * @return array
	 */
	public function marketing_links( $links ) {
		$new_links[] = '<a target="_blank" href="' . admin_url( 'admin.php?page=review-schema' ) . '">Settings</a>';
		$new_links[] = '<a target="_blank" href="' . esc_url( 'https://www.radiustheme.com/demo/plugins/review-schema' ) . '">Demo</a>';
		$new_links[] = '<a target="_blank" href="' . esc_url( 'https://schemaengineai.com/docs/docs/ai-settings/' ) . '">Documentation</a>';
		$links       = array_merge( $new_links, $links );
		if ( ! function_exists( 'rtrsp' ) ) {
			$links[] = '<a target="_blank" style="color: #39b54a;font-weight: 700;" href="' . esc_url( 'https://www.radiustheme.com/downloads/wordpress-review-structure-data-schema-plugin?utm_source=wordpress_dashboard&utm_medium=reviewschema&utm_campaign=free' ) . '">Get Pro</a>';
		}
		return $links;
	}
}
