<?php
/**
 * Schema Settings Sanitizer.
 *
 * The settings app only sends a switch field once it has been toggled; a
 * switch that was never touched is shown as OFF but is missing from the saved
 * `rtrs_schema_settings` option. The site schema builder reads a missing
 * petsAllowed as "unknown" and omits it, so saving with the switch already
 * OFF did not output `"petsAllowed": false` until it was toggled ON and OFF.
 *
 * This persists the OFF state the user saw: any save that leaves petsAllowed
 * unset or not 'yes' / 'no' stores it as 'no'.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SchemaSettingsSanitizer
 *
 * Normalizes switch values on the Settings → Schema save.
 */
class SchemaSettingsSanitizer {

	use SingletonTrait;

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
		add_filter( 'rtrs_settings_api_sanitized_fields_rtrs_schema_settings', [ $this, 'sanitize_settings' ] );
	}

	/**
	 * Store an untouched petsAllowed switch as its displayed OFF state.
	 *
	 * @param mixed $settings Settings submitted for rtrs_schema_settings.
	 *
	 * @return mixed Settings with petsAllowed normalized to 'yes' or 'no'.
	 */
	public function sanitize_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$pets_allowed = $settings['petsAllowed'] ?? '';
		if ( 'yes' !== $pets_allowed && 'no' !== $pets_allowed ) {
			$settings['petsAllowed'] = 'no';
		}

		return $settings;
	}
}
