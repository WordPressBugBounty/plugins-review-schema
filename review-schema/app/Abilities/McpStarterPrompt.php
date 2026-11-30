<?php
/**
 * MCP Setup "Ready-to-use prompt": the universal starter prompt (D32).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the one "Discover SchemaEngine AI" prompt the MCP Setup page offers
 * to copy into a connected AI app. The prompt asks the app to discover this
 * site's SchemaEngine AI tools (ability names starting with the
 * AbilitiesInit::CATEGORY prefix) through the MCP Adapter's discovery and
 * tool-information tools only, explain them, and never run one: report tools
 * can save data (e.g. score snapshots) even when annotated read-only.
 *
 * Built on every page view, never stored: it carries this site's current
 * home_url( '/' ) and the installed edition (Free or Pro), and nothing else
 * from the site (no admin or MCP server URL, no username, password or
 * token). Plain text: the page escapes it on output.
 */
class McpStarterPrompt {

	/**
	 * This site's website address for the prompt: home_url( '/' ), or '' when
	 * WordPress gives no usable http(s) address (the page then shows no prompt).
	 *
	 * @return string
	 */
	public static function site_url() {
		$url = esc_url_raw( home_url( '/' ) );
		if ( '' === $url ) {
			return '';
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );

		return in_array( $scheme, [ 'http', 'https' ], true ) && is_string( $host ) && '' !== $host ? $url : '';
	}

	/**
	 * Whether SchemaEngine AI Pro is active (as the MCP Setup page's Pro box).
	 *
	 * @return bool
	 */
	public static function has_pro() {
		return function_exists( 'rtrsp' );
	}

	/**
	 * The starter prompt for a website address; '' without an address, so an
	 * incomplete prompt is never shown or copied.
	 *
	 * @param string    $url     Website address (from site_url()).
	 * @param bool|null $has_pro Whether Pro is active; null: detect it.
	 * @return string
	 */
	public static function text( $url, $has_pro = null ) {
		$url = is_string( $url ) ? trim( $url ) : '';
		if ( '' === $url ) {
			return '';
		}
		$has_pro = null === $has_pro ? self::has_pro() : (bool) $has_pro;
		$prefix  = AbilitiesInit::CATEGORY . '/';

		$lines = [
			/* translators: %s: this website's address, e.g. https://example.com/. */
			sprintf( __( 'My WordPress website URL: %s', 'review-schema' ), $url ),
			$has_pro
				? __( 'Installed: SchemaEngine AI with SchemaEngine AI Pro.', 'review-schema' )
				: __( 'Installed: SchemaEngine AI (free edition, without SchemaEngine AI Pro).', 'review-schema' ),
			'',
			__( 'I have connected the SchemaEngine AI MCP server for this website.', 'review-schema' ),
			'',
			__( 'Please discover all available SchemaEngine AI MCP tools for this website.', 'review-schema' ),
			'',
			__( 'How to find them:', 'review-schema' ),
			/* translators: %s: the ability name prefix of SchemaEngine AI tools, e.g. schemaengine/. */
			'- ' . sprintf( __( 'Call the MCP Adapter’s discover-abilities tool (mcp-adapter-discover-abilities) once. The SchemaEngine AI tools are the abilities whose names start with “%s”. Do not present WordPress core or other plugins’ tools as SchemaEngine AI tools.', 'review-schema' ), $prefix ),
			'- ' . __( 'Call the get-ability-info tool (mcp-adapter-get-ability-info) only when a tool’s name, label and description are not enough to explain it, at most once per tool.', 'review-schema' ),
			'',
			__( 'For each discovered tool:', 'review-schema' ),
			'1. ' . __( 'Explain its name and purpose in simple language.', 'review-schema' ),
			'2. ' . __( 'Explain what functionality it provides.', 'review-schema' ),
			'3. ' . __( 'Identify whether it is read-only or capable of modifying website data. Use its annotations and its description; a read-only annotation alone does not make a tool safe to run, because some report tools save internal data such as score snapshots.', 'review-schema' ),
			'4. ' . __( 'Explain when and why I would use it.', 'review-schema' ),
			'5. ' . __( 'Mention any requirements or limitations explicitly stated in its tool description.', 'review-schema' ),
			'',
			__( 'Group the tools by functionality so I can easily understand the available capabilities.', 'review-schema' ),
			'',
			__( 'After reviewing the tools, provide practical examples of tasks I can ask you to perform using SchemaEngine AI.', 'review-schema' ),
			'',
			__( 'Important safety rules:', 'review-schema' ),
			'- ' . __( 'This is a discovery-only request.', 'review-schema' ),
			'- ' . __( 'Do not execute operational tools: do not call execute-ability (mcp-adapter-execute-ability) at all in this request, not even for report or read-only tools.', 'review-schema' ),
			'- ' . __( 'Do not read reports or retrieve operational website data.', 'review-schema' ),
			'- ' . __( 'Do not create, update, delete, publish, or modify anything.', 'review-schema' ),
			'- ' . __( 'Do not trigger previews, confirmations, or other operational workflows.', 'review-schema' ),
			'- ' . __( 'Use only the MCP discovery and tool-information capabilities needed to understand available tools.', 'review-schema' ),
			'- ' . __( 'Clearly explain if some capabilities are unavailable because of the installed edition, MCP configuration, or permissions. Discovery does not show my exact permissions: do not claim to know them unless the tool information states them.', 'review-schema' ),
			'- ' . (
				$has_pro
					? __( 'Pro is installed: include the Pro tools you discover, and say if a Pro tool you would expect is missing.', 'review-schema' )
					: __( 'Pro is not installed: do not name or describe Pro tools you have not discovered; you may only say that SchemaEngine AI Pro adds more tools.', 'review-schema' )
			),
			'- ' . __( 'If you discover no SchemaEngine AI tools, explain that MCP may not be configured, the server may not be connected, or AI app access may be turned off on the site. Do not invent tools.', 'review-schema' ),
			'- ' . __( 'Never claim a tool or capability exists unless it was actually discovered.', 'review-schema' ),
		];

		return implode( "\n", $lines );
	}
}
