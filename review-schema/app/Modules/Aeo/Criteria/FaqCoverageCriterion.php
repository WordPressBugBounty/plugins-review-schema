<?php
/**
 * AEO criterion: FAQ Coverage.
 *
 * Scores how many question/answer pairs the FAQ covers — answer engines lift
 * more when a FAQ addresses several real questions. Independent of whether the
 * FAQ carries schema (that is FaqPresenceCriterion's job); a page with no FAQ
 * scores 0.
 *
 * @package Rtrs\Modules\Aeo\Criteria
 * @since   1.0.0
 */

namespace Rtrs\Modules\Aeo\Criteria;

use Rtrs\Modules\Aeo\Helpers\FaqSignals;
use Rtrs\Modules\Seo\Analysis\AnalysisContext;
use Rtrs\Modules\Seo\Analysis\CriterionResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqCoverageCriterion
 */
class FaqCoverageCriterion extends AbstractAeoCriterion {

	/**
	 * Number of Q&A pairs considered strong coverage.
	 */
	const STRONG_COVERAGE = 3;

	/**
	 * @inheritDoc
	 */
	public function key() {
		return 'faq_coverage';
	}

	/**
	 * @inheritDoc
	 */
	public function name() {
		return __( 'FAQ Coverage', 'review-schema' );
	}

	/**
	 * @inheritDoc
	 */
	public function weight() {
		return 10;
	}

	/**
	 * @inheritDoc
	 *
	 * @param AnalysisContext $context Per-post content context.
	 * @return CriterionResult
	 */
	public function evaluate( AnalysisContext $context ) {
		$signals   = FaqSignals::detect( $context );
		$pairs     = (int) $signals['pairs'];
		$questions = isset( $signals['questions'] ) ? (array) $signals['questions'] : [];
		$has_schema = ! empty( $signals['schema'] );

		if ( $pairs >= self::STRONG_COVERAGE ) {
			$value = 100;
		} elseif ( $pairs >= 2 ) {
			$value = 70;
		} elseif ( $pairs >= 1 ) {
			$value = 40;
		} else {
			$value = 0;
		}

		$to_two    = max( 0, 2 - $pairs );
		$to_strong = max( 0, self::STRONG_COVERAGE - $pairs );

		$checks = [
			$this->check(
				sprintf(
					/* translators: %d: number of Q&A pairs found. */
					__( 'Multiple Q&A pairs (2+) — %d found', 'review-schema' ),
					$pairs
				),
				$pairs >= 2,
				$pairs >= 2
					? ''
					: sprintf(
						/* translators: %d: number of additional Q&A pairs to add. */
						_n( 'Add %d more Q&A pair to reach 2.', 'Add %d more Q&A pairs to reach 2.', $to_two, 'review-schema' ),
						$to_two
					)
			),
			$this->check(
				sprintf(
					/* translators: 1: Q&A pairs found, 2: recommended minimum. */
					__( 'Strong FAQ coverage (%2$d+) — %1$d found', 'review-schema' ),
					$pairs,
					self::STRONG_COVERAGE
				),
				$pairs >= self::STRONG_COVERAGE,
				$pairs >= self::STRONG_COVERAGE
					? ''
					: sprintf(
						/* translators: 1: number of additional Q&A pairs, 2: recommended minimum. */
						_n( 'Add %1$d more Q&A pair to reach %2$d.', 'Add %1$d more Q&A pairs to reach %2$d.', $to_strong, 'review-schema' ),
						$to_strong,
						self::STRONG_COVERAGE
					)
			),
		];

		// List exactly which Q&A pairs were counted, so the "N found" figure is
		// transparent. Rendered as passing, non-scoring rows under the notice.
		foreach ( $questions as $i => $question ) {
			$checks[] = $this->check(
				sprintf(
					/* translators: 1: index, 2: the FAQ question text. */
					__( 'Q%1$d: %2$s', 'review-schema' ),
					$i + 1,
					$question
				),
				true
			);
		}

		// D22: questions asked twice count once (FaqSignals::dedupe()); say which, no score penalty.
		$repeats = isset( $signals['repeats'] ) ? (array) $signals['repeats'] : [];
		if ( $repeats ) {
			$checks[] = $this->check(
				sprintf(
					/* translators: %d: number of repeated questions. */
					_n( '%d section heading repeats a FAQ question: give the FAQ different questions', '%d section headings repeat FAQ questions: give the FAQ different questions', count( $repeats ), 'review-schema' ),
					count( $repeats )
				),
				true,
				implode(
					' · ',
					array_map(
						static fn( $pair ) => '“' . wp_strip_all_tags( (string) $pair[0] ) . '” / “' . wp_strip_all_tags( (string) $pair[1] ) . '”',
						array_slice( $repeats, 0, 10 )
					)
				) . ( count( $repeats ) > 10 ? ' · +' . ( count( $repeats ) - 10 ) : '' ),
				null,
				'info'
			);
		}

		$suggestions = [];

		if ( $pairs < self::STRONG_COVERAGE ) {
			$suggestion = $this->suggestion(
				0 === $pairs ? 'high' : 'med',
				__( 'Cover more questions in the FAQ', 'review-schema' ),
				sprintf(
					/* translators: %d: recommended minimum number of Q&A pairs. */
					__( 'Include at least %d question/answer pairs so the FAQ covers what people actually ask. When you generate the FAQ, produce a complete set of questions rather than only one or two.', 'review-schema' ),
					self::STRONG_COVERAGE
				),
				30,
				'Med'
			);
			// F1 D3: a FAQ written as headings is edited in the editor (manual route), not through save-faq.
			$suggestions[] = isset( $signals['state'] ) && 'section' === $signals['state'] ? array_merge( $suggestion, [ 'kind' => 'faq_section' ] ) : $suggestion;
		}

		// A FAQ without FAQPage schema is reported once, by FAQ Content & Schema
		// (FaqPresenceCriterion), which scores it.

		return $this->result( $value, $checks, $suggestions );
	}
}
