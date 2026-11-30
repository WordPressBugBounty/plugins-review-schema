<?php
/**
 * WordPress Abilities API registration.
 *
 * Registers SchemaEngine AI abilities so MCP clients (via the official MCP
 * Adapter) and other Abilities API consumers can discover and run them. Does
 * nothing on WordPress versions without the Abilities API (< 6.9).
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
use Rtrs\Helpers\JsonPrecision;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class AbilitiesInit
 */
class AbilitiesInit {

	/**
	 * Ability category slug shared by all SchemaEngine AI abilities.
	 */
	const CATEGORY = 'schemaengine';

	/**
	 * Hook registration into the Abilities API lifecycle.
	 */
	public function __construct() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
		// D26.1: MCP off — last, so no schemaengine/ ability stays registered (older Pro too).
		add_action( 'wp_abilities_api_init', [ McpAccess::class, 'sweep' ], PHP_INT_MAX );
		// D26.1 upgrade: drop the old read-only key ("allow_changes") from the stored option.
		add_action( 'init', [ McpAccess::class, 'upgrade' ] );
		// Read tools: "Call again with post_title and post_url" when either is missing (D13, 19.2).
		add_filter( 'wp_ability_validate_input', [ PostTitleCheck::class, 'explain_missing_read_input' ], 10, 3 );
		// Same users on every route (D18): the default server only needs `read` to connect.
		add_filter( 'wp_register_ability_args', [ __CLASS__, 'require_transport_capability' ], 10, 2 );
		// SEC-FLOAT-1: results print 4.7, not 4.7000000000000002, whatever serialize_precision the host sets.
		add_action( 'wp_before_execute_ability', [ JsonPrecision::class, 'before_ability' ] );

		// Dedicated MCP server (/wp-json/schemaengine-ai/v1/mcp); inert without the MCP Adapter.
		new McpServer();
	}

	/**
	 * Every SchemaEngine AI ability also needs the SchemaEngine AI server's
	 * connection capability (edit_posts), so the MCP Adapter's default server
	 * (connect: read) or any other route never lets in a user the SchemaEngine
	 * AI server refuses (D18). Wraps the ability's own permission callback,
	 * which still runs unchanged; it only narrows. The check also refuses
	 * every tool while MCP Setup turns AI app access off (D26.1).
	 *
	 * @param array  $args Ability arguments.
	 * @param string $name Ability name.
	 * @return array
	 */
	public static function require_transport_capability( $args, $name ) {
		if ( ! is_array( $args ) || ! is_string( $name ) || 0 !== strpos( $name, self::CATEGORY . '/' ) || ! isset( $args['permission_callback'] ) || ! is_callable( $args['permission_callback'] ) ) {
			return $args;
		}
		$args['permission_callback'] = [ new TransportPermission( $args['permission_callback'] ), 'check' ];

		return $args;
	}

	/**
	 * Register the SchemaEngine AI ability category.
	 *
	 * @return void
	 */
	public function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'SchemaEngine AI', 'review-schema' ),
				'description' => __( 'Structured data and SEO/AEO/GEO analysis and review management from SchemaEngine AI.', 'review-schema' ),
			]
		);
	}

	/**
	 * Register SchemaEngine AI abilities.
	 *
	 * @return void
	 */
	public function register_abilities() {
		// D26.1: MCP off registers nothing.
		if ( ! McpAccess::enabled() ) {
			return;
		}
		// Post lookup by title, keywords or URL (read-only): the post_id for every tool.
		( new FindPostAbility() )->register();
		( new SchemaReportAbility() )->register();
		( new SeoDetailsAbility() )->register();
		// Site-wide report from the saved scores (read-only).
		( new SiteReportAbility() )->register();

		// AI schema and FAQ generation.
		( new GenerateSchemaAbility() )->register();
		( new GenerateFaqAbility() )->register();
		( new SaveFaqAbility() )->register();
		( new GetSavedSchemaAbility() )->register();
		( new DeleteSavedSchemaAbility() )->register();
		( new SaveClientSchemaAbility() )->register();

		// Site-wide schema settings (read-only, administrators).
		( new GetSiteSchemaAbility() )->register();

		// "Render AI-generated Schema" (D10): read, and change on the user's explicit request (administrators).
		( new GetAiRenderSettingAbility() )->register();
		( new SetAiRenderSettingAbility() )->register();

		// Review management (moderate_comments).
		( new ListReviewsAbility() )->register();
		( new GetReviewAbility() )->register();
		( new ApproveReviewAbility() )->register();
		( new ApproveReplyAbility() )->register();
		( new ReplyToReviewAbility() )->register();
		( new TrashReviewAbility() )->register();
	}
}
