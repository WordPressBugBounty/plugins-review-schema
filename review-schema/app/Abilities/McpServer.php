<?php
/**
 * Dedicated SchemaEngine AI MCP server.
 *
 * Registers a separate MCP Adapter server at /wp-json/schemaengine-ai/v1/mcp
 * that exposes ONLY the SchemaEngine AI abilities listed in self::ABILITIES,
 * each as its own MCP tool. Unlike the adapter's default server it has no
 * generic discover/execute tools, so WordPress core, WooCommerce and other
 * plugins' abilities are never reachable through it. The default server is
 * left untouched; the SchemaEngine AI abilities are public there too (D18).
 *
 * Transport, sessions and JSON-RPC handling are provided by the MCP Adapter.
 * Every call still runs the ability's own input validation and permission
 * callback; this class only adds a transport-level capability gate.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Abilities\Reviews\ApproveReplyAbility;
use Rtrs\Abilities\Reviews\ApproveReviewAbility;
use Rtrs\Abilities\Reviews\GetReviewAbility;
use Rtrs\Abilities\Reviews\ListReviewsAbility;
use Rtrs\Abilities\Reviews\ReplyToReviewAbility;
use Rtrs\Abilities\Reviews\TrashReviewAbility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class McpServer
 */
class McpServer {

	/**
	 * MCP server ID (also usable with `wp mcp-adapter serve --server=`).
	 */
	const SERVER_ID = 'schemaengine-ai';

	/**
	 * ID of the MCP Adapter's default server (route mcp/mcp-adapter-default-server).
	 */
	const ADAPTER_DEFAULT_SERVER_ID = 'mcp-adapter-default-server';

	/**
	 * REST namespace of the server endpoint.
	 */
	const ROUTE_NAMESPACE = 'schemaengine-ai/v1';

	/**
	 * REST route of the server endpoint.
	 */
	const ROUTE = 'mcp';

	/**
	 * Oldest MCP Adapter version this server has been verified against.
	 */
	const MIN_ADAPTER_VERSION = '0.7.1';

	/**
	 * Capability required to open an MCP connection to this server. Each
	 * ability still enforces its own per-object permission on every call.
	 */
	const TRANSPORT_CAPABILITY = 'edit_posts';

	/**
	 * Explicit allowlist of abilities exposed by this server. Every one is
	 * also `meta.mcp.public` (D18), so the adapter's default server reaches it
	 * through execute-ability, with the same checks (AbilitiesInit adds this
	 * server's TRANSPORT_CAPABILITY to each permission check). Add-ons
	 * (SchemaEngine AI Pro) append their own abilities through the
	 * `rtrs_mcp_server_abilities` filter; only registered `schemaengine/`
	 * abilities in the `schemaengine` category are accepted, so no
	 * non-SchemaEngine ability can be exposed here.
	 *
	 * @var string[]
	 */
	const ABILITIES = [
		FindPostAbility::NAME,
		SchemaReportAbility::NAME,
		SeoDetailsAbility::NAME,
		SiteReportAbility::NAME,
		GenerateSchemaAbility::NAME,
		GenerateFaqAbility::NAME,
		SaveFaqAbility::NAME,
		GetSavedSchemaAbility::NAME,
		DeleteSavedSchemaAbility::NAME,
		SaveClientSchemaAbility::NAME,
		GetSiteSchemaAbility::NAME,
		GetAiRenderSettingAbility::NAME,
		SetAiRenderSettingAbility::NAME,
		ListReviewsAbility::NAME,
		GetReviewAbility::NAME,
		ApproveReviewAbility::NAME,
		ApproveReplyAbility::NAME,
		ReplyToReviewAbility::NAME,
		TrashReviewAbility::NAME,
	];

	/**
	 * Hook server creation into the MCP Adapter lifecycle.
	 */
	public function __construct() {
		// Priority 20: after the adapter's default server (priority 10), so it
		// stays the first registered server — `wp mcp-adapter serve` without
		// --server keeps serving the default server.
		add_action( 'mcp_adapter_init', [ $this, 'register' ], 20 );
	}

	/**
	 * Whether the installed MCP Adapter is present and recent enough.
	 *
	 * @return bool
	 */
	public static function is_adapter_compatible() {
		return defined( 'WP_MCP_VERSION' )
			&& version_compare( (string) WP_MCP_VERSION, self::MIN_ADAPTER_VERSION, '>=' )
			&& class_exists( '\WP\MCP\Transport\HttpTransport' );
	}

	/**
	 * Full endpoint URL of the dedicated server.
	 *
	 * @return string
	 */
	public static function get_endpoint_url() {
		return rest_url( self::ROUTE_NAMESPACE . '/' . self::ROUTE );
	}

	/**
	 * Create the server. Runs on `mcp_adapter_init`.
	 *
	 * Does nothing when the adapter is incompatible, the server already exists,
	 * or none of the allowlisted abilities is registered.
	 *
	 * @param object $adapter MCP Adapter instance (\WP\MCP\Core\McpAdapter).
	 *
	 * @return void
	 */
	public function register( $adapter ) {
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) || ! self::is_adapter_compatible() ) {
			return;
		}

		if ( method_exists( $adapter, 'get_server' ) && null !== $adapter->get_server( self::SERVER_ID ) ) {
			return;
		}

		$tools = self::available_abilities();
		if ( empty( $tools ) ) {
			return;
		}

		$adapter->create_server(
			self::SERVER_ID,
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			__( 'SchemaEngine AI', 'review-schema' ),
			__( 'SchemaEngine AI structured-data and SEO/AEO/GEO tools for this site.', 'review-schema' ),
			'v1.0.0',
			[ \WP\MCP\Transport\HttpTransport::class ],
			null,
			null,
			$tools,
			[],
			[],
			[ $this, 'check_transport_permission' ]
		);
	}

	/**
	 * Allowlisted abilities that are actually registered on this site.
	 *
	 * @return string[]
	 */
	public static function available_abilities() {
		if ( ! function_exists( 'wp_has_ability' ) ) {
			return [];
		}

		/**
		 * Filter the abilities exposed by the dedicated SchemaEngine AI MCP server.
		 *
		 * Only names in the `schemaengine/` namespace are kept.
		 *
		 * @param string[] $abilities Ability names.
		 */
		$names = apply_filters( 'rtrs_mcp_server_abilities', self::ABILITIES );
		$names = array_filter(
			is_array( $names ) ? $names : [],
			static function ( $name ) {
				return is_string( $name ) && 0 === strpos( $name, AbilitiesInit::CATEGORY . '/' );
			}
		);

		// wp_has_ability() first: wp_get_ability() raises a notice for unknown names.
		return array_values(
			array_filter(
				array_unique( $names ),
				static function ( $name ) {
					if ( ! wp_has_ability( $name ) ) {
						return false;
					}
					$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;

					return is_object( $ability ) && method_exists( $ability, 'get_category' ) && AbilitiesInit::CATEGORY === $ability->get_category();
				}
			)
		);
	}

	/**
	 * Site-specific server key for an MCP client configuration (D18):
	 * "{site}-{$server}", e.g. "plugindev-schemaengine-ai".
	 *
	 * @param string $server Server name, e.g. self::SERVER_ID or "mcp-adapter-default-server".
	 * @return string
	 */
	public static function client_server_key( $server ) {
		return self::server_key_prefix() . '-' . $server;
	}

	/**
	 * The "{site}" part of a client server key: the first label of the site's
	 * host without "www." (shop.example.co.uk → "shop"); for a plain IP or
	 * localhost the site name; else "wordpress". Only a–z, 0–9 and "-", at
	 * most 40 characters.
	 *
	 * @param string|null $url Site URL (default: home_url()).
	 * @return string
	 */
	public static function server_key_prefix( $url = null ) {
		$host = strtolower( trim( (string) wp_parse_url( null === $url ? home_url() : (string) $url, PHP_URL_HOST ), '[]' ) );
		$host = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;

		$prefix = '';
		if ( '' !== $host && 'localhost' !== $host && false === filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$prefix = self::clean_key_part( strtok( $host, '.' ) );
		}
		if ( '' === $prefix ) {
			// sanitize_title() keeps non-Latin letters as %xx octets: drop them.
			$prefix = self::clean_key_part( preg_replace( '/%[0-9a-f]{2}/i', '', sanitize_title( (string) get_bloginfo( 'name' ) ) ) );
		}

		/**
		 * Filter the "{site}" part of the MCP client server keys on the MCP Docs page.
		 *
		 * @param string $prefix Computed prefix (a–z, 0–9 and "-", at most 40 characters).
		 * @param string $host   Site host without "www.".
		 */
		$filtered = self::clean_key_part( (string) apply_filters( 'rtrs_mcp_server_key_prefix', $prefix, $host ) );

		return '' !== $filtered ? $filtered : 'wordpress';
	}

	/**
	 * Keep a–z, 0–9 and single dashes; at most 40 characters.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function clean_key_part( $value ) {
		$value = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' );

		return trim( substr( $value, 0, 40 ), '-' );
	}

	/**
	 * Transport permission: an authenticated user who can edit posts.
	 *
	 * The adapter passes the current WP_REST_Request; it is not needed here.
	 *
	 * @return bool
	 */
	public function check_transport_permission() {
		return is_user_logged_in() && current_user_can( self::TRANSPORT_CAPABILITY );
	}
}
