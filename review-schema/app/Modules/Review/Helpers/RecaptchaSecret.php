<?php
/**
 * reCAPTCHA secret key storage, handled like the AI provider API keys
 * (Rtrs\AI\AIInit): kept in its own non-autoloaded option, never sent to the
 * browser (the settings page gets only `_set`, `_hint` and `_source`), and
 * saved with keep / replace / remove semantics.
 *
 * @package Rtrs\Modules\Review\Helpers
 */

namespace Rtrs\Modules\Review\Helpers;

use Rtrs\AI\AIInit;

defined( 'ABSPATH' ) || exit;

/**
 * Class RecaptchaSecret
 */
class RecaptchaSecret {

	/**
	 * Settings key of the secret in SETTINGS_OPTION.
	 */
	const KEY = 'recaptcha_secretkey';

	/**
	 * Settings option the field belongs to.
	 */
	const SETTINGS_OPTION = 'rtrs_review_settings';

	/**
	 * Option holding the secret (not autoloaded).
	 */
	const SECRET_OPTION = 'rtrs_review_secret_recaptcha_secretkey';

	/**
	 * Flag option marking the one-time move of the secret out of SETTINGS_OPTION.
	 */
	const MIGRATED_FLAG = 'rtrs_review_secret_migrated';

	/**
	 * Register the save sanitizer and the one-time migration.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		add_filter( 'rtrs_settings_api_sanitized_fields_' . self::SETTINGS_OPTION, [ __CLASS__, 'sanitize_settings' ] );
		add_action( 'admin_init', [ __CLASS__, 'maybe_migrate' ] );
	}

	/**
	 * The stored secret. Falls back to the legacy value inside SETTINGS_OPTION
	 * until the migration has run (read only, never written back here).
	 *
	 * @return string Secret, or '' when unset.
	 */
	public static function get() {
		$stored = get_option( self::SECRET_OPTION, '' );
		if ( is_string( $stored ) && '' !== $stored ) {
			return $stored;
		}

		$legacy = get_option( self::SETTINGS_OPTION, [] );

		return ( is_array( $legacy ) && ! empty( $legacy[ self::KEY ] ) && is_string( $legacy[ self::KEY ] ) )
			? $legacy[ self::KEY ]
			: '';
	}

	/**
	 * Store the secret in its own non-autoloaded option.
	 *
	 * @param string $value Secret.
	 * @return void
	 */
	public static function set( $value ) {
		update_option( self::SECRET_OPTION, (string) $value, false );
	}

	/**
	 * Delete the stored secret.
	 *
	 * @return void
	 */
	public static function delete() {
		delete_option( self::SECRET_OPTION );
	}

	/**
	 * Replace the secret in a settings array with safe browser-facing state:
	 * `<key>_set`, `<key>_hint` and `<key>_source` (same shape as the AI keys).
	 *
	 * @param array $settings Raw rtrs_review_settings.
	 * @return array Redacted copy.
	 */
	public static function redact_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		$secret = self::get();

		$settings[ self::KEY ]             = '';
		$settings[ self::KEY . '_set' ]    = '' !== $secret;
		$settings[ self::KEY . '_hint' ]   = AIInit::secretHint( $secret );
		$settings[ self::KEY . '_source' ] = '' !== $secret ? 'db' : 'none';

		return $settings;
	}

	/**
	 * Take the secret out of the submitted settings before they are stored:
	 * empty or missing = keep, AIInit::SECRET_REMOVE = remove, anything else
	 * = replace.
	 *
	 * @param array $settings Submitted rtrs_review_settings.
	 * @return array Settings to store (without the secret).
	 */
	public static function sanitize_settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		// Browser-facing descriptors are never persisted.
		unset( $settings[ self::KEY . '_set' ], $settings[ self::KEY . '_hint' ], $settings[ self::KEY . '_source' ] );

		$submitted = isset( $settings[ self::KEY ] ) && is_string( $settings[ self::KEY ] ) ? trim( $settings[ self::KEY ] ) : '';
		unset( $settings[ self::KEY ] );

		// The stored settings lose the key with this save, so a legacy copy
		// moves to SECRET_OPTION first (keep) or is dropped (remove).
		$legacy = get_option( self::SETTINGS_OPTION, [] );
		$legacy = is_array( $legacy ) && isset( $legacy[ self::KEY ] ) && is_string( $legacy[ self::KEY ] ) ? trim( $legacy[ self::KEY ] ) : '';
		update_option( self::MIGRATED_FLAG, 1, false );

		if ( AIInit::SECRET_REMOVE === $submitted ) {
			self::delete();
		} elseif ( '' !== $submitted ) {
			self::set( sanitize_text_field( $submitted ) );
		} elseif ( '' !== $legacy && '' === (string) get_option( self::SECRET_OPTION, '' ) ) {
			self::set( $legacy ); // Unchanged: keep it.
		}

		return $settings;
	}

	/**
	 * Run the migration once.
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		if ( get_option( self::MIGRATED_FLAG ) ) {
			return;
		}
		self::migrate();
	}

	/**
	 * Move a plaintext secret out of SETTINGS_OPTION into SECRET_OPTION.
	 * Copied first, removed after, so an interrupted run never loses it.
	 *
	 * @return void
	 */
	public static function migrate() {
		$settings = get_option( self::SETTINGS_OPTION, [] );
		if ( is_array( $settings ) && array_key_exists( self::KEY, $settings ) ) {
			$value = is_string( $settings[ self::KEY ] ) ? trim( $settings[ self::KEY ] ) : '';
			if ( '' !== $value && '' === (string) get_option( self::SECRET_OPTION, '' ) ) {
				self::set( $value );
				if ( '' === (string) get_option( self::SECRET_OPTION, '' ) ) {
					return; // Not stored: keep the legacy copy, try again later.
				}
			}
			unset( $settings[ self::KEY ] );
			update_option( self::SETTINGS_OPTION, $settings );
		}

		update_option( self::MIGRATED_FLAG, 1, false );
	}
}
