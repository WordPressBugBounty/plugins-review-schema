<?php
/**
 * Shared "fix it" action runner for the analysis report.
 *
 * Registers `rtrs-report-actions` (src/js/report-actions.js) so every report
 * surface (block-editor sidebar, metabox, classic panel) can take the author
 * to the field a check points at. Surfaces list the handle as a dependency.
 *
 * @package Rtrs\Modules\Seo\Admin
 * @since   1.0.0
 */

namespace Rtrs\Modules\Seo\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ReportActionsAsset
 */
class ReportActionsAsset {

	/**
	 * Script handle.
	 */
	const HANDLE = 'rtrs-report-actions';

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public static function init() {
		// Registered on init (admin only): enqueue_block_editor_assets runs before admin_enqueue_scripts.
		add_action( 'init', [ __CLASS__, 'register' ] );
	}

	/**
	 * Register the script.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! is_admin() ) {
			return;
		}

		wp_register_script(
			self::HANDLE,
			rtrs()->get_assets_uri( 'js/report-actions.js' ),
			[],
			rtrs()->get_assets_version( 'js/report-actions.js' ),
			true
		);
	}
}
