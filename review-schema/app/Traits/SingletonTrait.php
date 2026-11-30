<?php

namespace Rtrs\Traits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait SingletonTrait {

	/**
	 * Store the singleton object.
	 */
	private static $singleton = false;

	/**
	 * Create an inaccessible constructor.
	 */
	private function __construct() {
		$this->__instance();
	}

	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
	}

	/**
	 * Fetch an instance of the class.
	 */
	public static function getInstance() {
		if ( self::$singleton === false ) {
			self::$singleton = new self();
		}

		return self::$singleton;
	}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {
	}

	/**
	 * Prevent unserializing.
	 */
	public function __wakeup() {
	}
}
