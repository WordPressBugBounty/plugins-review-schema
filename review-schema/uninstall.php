<?php
/**
 * Uninstall SchemaEngine AI: remove the MCP Setup user meta (D25).
 *
 * The saved MCP connections, the Generate-prompt rate-limit rows, the
 * request lock and the old MCP Adapter notice dismissal (before D24.1) are
 * removed for every user, with the option recording that dismissal's cleanup. The application passwords those
 * connections used stay: WordPress owns them (Users → Profile → Application
 * Passwords). Nothing else is removed here.
 *
 * @package Rtrs
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( [ '_rtrs_mcp_connections', '_rtrs_mcp_setup_prompts', '_rtrs_mcp_setup_lock', 'rtrs_mcp_notice_dismissed' ] as $rtrs_uninstall_meta_key ) {
	delete_metadata( 'user', 0, $rtrs_uninstall_meta_key, '', true );
}
delete_option( 'rtrs_mcp_notice_meta_cleaned' );
