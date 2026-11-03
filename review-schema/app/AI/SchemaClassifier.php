<?php
/**
 * Deprecated stub: the AI schema classifier moved to SchemaEngine AI Pro.
 *
 * The free plugin ships no classifier. Auto-detect is provided by Pro through
 * the `rtrs_ai_auto_classify` filter (Rtrsp\AI\SchemaClassifier). This empty
 * class only exists so an older Pro that still calls `new Rtrs\AI\SchemaClassifier()`
 * gets an "update Pro" error instead of a fatal; it makes no AI request.
 *
 * @package Rtrs\AI
 * @deprecated 3.1.4 Use Rtrsp\AI\SchemaClassifier (Pro).
 */

namespace Rtrs\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Class SchemaClassifier
 *
 * @deprecated 3.1.4
 */
class SchemaClassifier {

	/**
	 * Always refuse: classification is a Pro feature that needs an updated Pro.
	 *
	 * @param array $compact_payload Unused.
	 *
	 * @return \WP_Error
	 */
	public function classify( $compact_payload = [] ) {
		return new \WP_Error(
			'pro_update_required',
			sprintf(
				/* translators: %s: minimum SchemaEngine AI Pro version */
				__( 'Auto-detect requires SchemaEngine AI Pro %s or later. Please update the Pro plugin.', 'review-schema' ),
				\Rtrs\Controllers\Admin\ProCompatibilityNotice::MIN_PRO_VERSION
			),
			[ 'status' => 403 ]
		);
	}
}
