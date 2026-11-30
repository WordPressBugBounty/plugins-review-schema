<?php
/**
 * Raw JSON-LD policy: who may write user-supplied schema JSON.
 *
 * @package Rtrs\Helpers
 */

namespace Rtrs\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Raw, user-supplied JSON-LD (the manual snippet, edited AI schema, the
 * MCP update tool) is printed as-is on the front end, so writing it needs
 * `unfiltered_html` — Administrators and Editors on a single site, Super
 * Admins on multisite. Everyone who can edit the post keeps the AI
 * generate/save flow and the structured manual schema fields.
 *
 * Every raw-JSON write path calls can_edit() and returns forbidden_error()
 * when it is false. Existing raw JSON is never removed by this policy.
 * Exception: schema written by an MCP client (save-client-schema) is checked
 * plain text, so Administrators and Editors may save it without
 * unfiltered_html; the `rtrs_can_edit_raw_schema` filter still limits it, and
 * `rtrs_can_save_client_schema` narrows it further.
 */
class RawSchemaPolicy {

	/**
	 * Manual metabox fields that carry raw JSON-LD (or switch it on).
	 */
	const FIELDS = [ '_rtrs_generated_snippet_code', '_rtrs_disable_snippet_generator' ];

	/**
	 * Whether the current user may write raw schema JSON for a post.
	 *
	 * @param int $post_id Post ID (0 when not post-specific).
	 * @return bool
	 */
	public static function can_edit( $post_id = 0 ) {
		/**
		 * Filters whether the current user may write raw schema JSON.
		 *
		 * The filter widens or narrows the default only within the edit-post
		 * floor: every write path that calls can_edit() also requires edit access
		 * to the post — edit_post, or for SureCart / FluentCart products their
		 * product capability (RestApi::current_user_can_edit) — on the REST
		 * routes, the MCP tools and the metabox save, so returning true never
		 * lets a user without edit access write schema for that post.
		 *
		 * @param bool $can     Default: current_user_can( 'unfiltered_html' ).
		 * @param int  $post_id Post ID (0 when not post-specific).
		 */
		return (bool) apply_filters( 'rtrs_can_edit_raw_schema', current_user_can( 'unfiltered_html' ), absint( $post_id ) );
	}

	/**
	 * Short explanation shown where raw JSON editing is read-only.
	 *
	 * @return string
	 */
	public static function notice() {
		return __( 'Only administrators and editors can edit raw schema JSON.', 'review-schema' );
	}

	/**
	 * REST/MCP error returned when a raw JSON write is refused.
	 *
	 * @return \WP_Error
	 */
	public static function forbidden_error() {
		return new \WP_Error( 'rtrs_raw_schema_forbidden', self::notice(), [ 'status' => 403 ] );
	}
}
