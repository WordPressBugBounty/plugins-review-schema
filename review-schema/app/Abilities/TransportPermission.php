<?php
/**
 * Permission wrapper for SchemaEngine AI abilities (D18).
 *
 * The abilities are public on the MCP Adapter's default server, which needs
 * only `read` to connect. This wrapper runs the ability's own permission
 * callback unchanged and additionally requires the SchemaEngine AI server's
 * connection capability (McpServer::TRANSPORT_CAPABILITY), so no route lets
 * in a user the SchemaEngine AI server refuses, and refuses every tool while
 * MCP Setup turns AI app access off (D26.1). It only narrows: a refusal
 * (false or WP_Error) is returned as it is.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TransportPermission
 */
class TransportPermission {

	/**
	 * The ability's own permission callback.
	 *
	 * @var callable
	 */
	private $callback;

	/**
	 * Constructor.
	 *
	 * @param callable $callback The ability's own permission callback.
	 */
	public function __construct( callable $callback ) {
		$this->callback = $callback;
	}

	/**
	 * The ability's own check, then the connection capability and MCP
	 * Setup's AI app access (D26.1).
	 *
	 * @param mixed $input Ability input.
	 * @return bool|\WP_Error
	 */
	public function check( $input = null ) {
		$result = call_user_func( $this->callback, $input );
		if ( true !== $result ) {
			return $result;
		}

		return is_user_logged_in() && current_user_can( McpServer::TRANSPORT_CAPABILITY ) && McpAccess::enabled();
	}
}
