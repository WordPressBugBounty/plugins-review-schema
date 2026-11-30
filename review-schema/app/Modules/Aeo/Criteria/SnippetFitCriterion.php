<?php
/**
 * AEO criterion: Featured Snippet Fit.
 *
 * Google lifts three snippet formats: paragraph, list and table. Rewards a
 * question-style heading plus snippet-friendly list/table structures.
 *
 * @package Rtrs\Modules\Aeo\Criteria
 * @since   1.0.0
 */

namespace Rtrs\Modules\Aeo\Criteria;

use Rtrs\Modules\Aeo\Helpers\AeoContent;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;
use Rtrs\Modules\Seo\Analysis\CriterionResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SnippetFitCriterion
 */
class SnippetFitCriterion extends AbstractAeoCriterion {

	/**
	 * @inheritDoc
	 */
	public function key() {
		return 'snippet_fit';
	}

	/**
	 * @inheritDoc
	 */
	public function name() {
		return __( 'Featured Snippet Fit', 'review-schema' );
	}

	/**
	 * @inheritDoc
	 */
	public function weight() {
		return 15;
	}

	/**
	 * @inheritDoc
	 *
	 * @param AnalysisContext $context Per-post content context.
	 * @return CriterionResult
	 */
	public function evaluate( AnalysisContext $context ) {
		$html = $context->content();

		// D22: the same section headings as Direct Answer Blocks and SEO Heading Hierarchy.
		$has_question = false;
		foreach ( $context->answer_sections() as $heading ) {
			if ( empty( $heading['is_faq'] ) && AeoContent::is_question( $heading['heading'] ) ) {
				$has_question = true;
				break;
			}
		}

		$has_list    = AeoContent::has_list( $html );
		$has_table   = AeoContent::has_table( $html );
		$has_ordered = AeoContent::has_ordered_list( $html );

		// Ordered lists win "how-to" list snippets, so give a small extra credit.
		$score = ( $has_question ? 45 : 0 ) + ( $has_list ? 35 : 0 ) + ( $has_table ? 20 : 0 ) + ( $has_ordered ? 5 : 0 );
		$value = max( $score, $context->word_count() > 0 ? 20 : 0 );
		$value = min( 100, $value );

		// Labels state the finding (a missing element never reads "Includes …").
		// Once the score is full, a missing element costs nothing, so it is an
		// advisory suggestion rather than a warning.
		$missing = $value >= 100 ? 'suggestion' : null;
		$checks  = [
			$this->check( $has_question ? __( 'Question-style heading present', 'review-schema' ) : __( 'No question-style heading', 'review-schema' ), $has_question, '', $has_question ? null : [ 'target' => 'snippet_heading' ], $has_question ? null : $missing ),
			$this->check( $has_list ? __( 'Includes a list (bulleted or numbered)', 'review-schema' ) : __( 'No list (bulleted or numbered)', 'review-schema' ), $has_list, '', $has_list ? null : [ 'target' => 'snippet_list' ], $has_list ? null : $missing ),
			$this->check( $has_table ? __( 'Includes a comparison table', 'review-schema' ) : __( 'No comparison table', 'review-schema' ), $has_table, '', $has_table ? null : [ 'target' => 'snippet_table' ], $has_table ? null : $missing ),
			$this->check( $has_ordered ? __( 'Includes a numbered step-by-step list', 'review-schema' ) : __( 'No numbered step-by-step list', 'review-schema' ), $has_ordered, '', $has_ordered ? null : [ 'target' => 'snippet_steps' ], $has_ordered ? null : $missing ),
		];

		$suggestions = [];
		if ( ! $has_list && ! $has_table ) {
			$suggestions[] = array_merge(
				$this->suggestion(
					'med',
					__( 'Add a list or table for snippet eligibility', 'review-schema' ),
					__( 'Paragraph, list and table are the three snippet formats Google lifts. A bulleted list or comparison table makes the page eligible.', 'review-schema' ),
					8,
					'Low'
				),
				// Suggestion kind for the MCP fix map: the first missing format.
				[ 'kind' => self::missing_kind( $has_list, $has_table, $has_ordered, $has_question ) ]
			);
		}

		return $this->result( $value, $checks, $suggestions );
	}

	/**
	 * The first missing snippet format, in this order: list, table, steps,
	 * heading ('' when none is missing). Labels the suggestion only; never
	 * affects the score.
	 *
	 * @param bool $has_list     Has a list.
	 * @param bool $has_table    Has a table.
	 * @param bool $has_ordered  Has a numbered list.
	 * @param bool $has_question Has a question-style heading.
	 * @return string list | table | steps | heading | ''
	 */
	public static function missing_kind( $has_list, $has_table, $has_ordered, $has_question ) {
		foreach (
			[
				'list'    => $has_list,
				'table'   => $has_table,
				'steps'   => $has_ordered,
				'heading' => $has_question,
			] as $kind => $present
		) {
			if ( ! $present ) {
				return $kind;
			}
		}

		return '';
	}
}
