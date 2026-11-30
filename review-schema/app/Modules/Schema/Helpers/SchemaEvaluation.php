<?php
/**
 * One schema evaluation for every surface, on the schema the page prints.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\AI\RestApi;
use Rtrs\AI\SchemaValidator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validation (SchemaValidator) and quality evaluation (Pro SchemaEvaluator via
 * `rtrs_ai_schema_evaluation` / `rtrs_manual_schema_evaluation`; Free's
 * none without Pro: Free's placeholder is never returned) of the full printed graph (PrintedSchema::graph():
 * site nodes included, so references resolve as on the page).
 *
 * The block sidebar, classic panel, Elementor drawer (via the report) and the
 * MCP get-schema-report / get-saved-schema tools all use this, so one post
 * gets one score and one set of suggestions everywhere. The render is cached
 * per request (PrintedSchema::blocks()) and so is this result, keyed to the
 * exact printed graph.
 */
class SchemaEvaluation {

	/**
	 * Results for this request, keyed by post, source and printed graph.
	 *
	 * @var array<string,array>
	 */
	private static $cache = [];

	/**
	 * Evaluation of a post's printed schema.
	 *
	 * @param int $post_id Post ID.
	 * @return array{
	 *     source: string,
	 *     graph: array,
	 *     validation: array|null,
	 *     evaluation: array|null,
	 *     detected_types: string[]
	 * } validation / evaluation are null when nothing prints; evaluation is
	 *   also null without Pro (no real evaluation: validation only).
	 */
	public static function for_post( $post_id ) {
		$post   = get_post( (int) $post_id );
		$source = PrintedSchema::source( (int) $post_id );
		$graph  = [];
		if ( $post instanceof \WP_Post ) {
			try {
				$graph = PrintedSchema::graph( $post );
			} catch ( \Throwable $e ) {
				$graph = []; // A failing render-path filter must not break the editor or the report.
			}
		}
		$key = (int) $post_id . ':' . $source . ':' . md5( (string) wp_json_encode( $graph ) );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$out = [
			'source'         => $source,
			'graph'          => $graph,
			'validation'     => null,
			'evaluation'     => null,
			'detected_types' => [],
		];
		if ( empty( $graph ) ) {
			self::$cache[ $key ] = $out;
			return $out;
		}

		foreach ( $graph as $node ) {
			if ( ! empty( $node['@type'] ) ) {
				$type = is_array( $node['@type'] ) ? implode( '/', array_filter( $node['@type'], 'is_string' ) ) : (string) $node['@type'];
				if ( '' !== $type && ! in_array( $type, $out['detected_types'], true ) ) {
					$out['detected_types'][] = $type;
				}
			}
		}

		$out['validation'] = ( new SchemaValidator() )->validate( $graph );
		// Both filters resolve to the same Pro SchemaEvaluator; the AI one for
		// printed AI schema (as the editor's own generate / save responses).
		$out['evaluation'] = RestApi::real_evaluation(
			PrintedSchema::SOURCE_AI === $source ? 'rtrs_ai_schema_evaluation' : 'rtrs_manual_schema_evaluation',
			$graph
		);

		self::$cache[ $key ] = $out;
		return $out;
	}
}
