<?php
/**
 * AEO criterion: FAQ Content & Schema.
 *
 * A page is FAQ-ready only when it shows a real FAQ AND emits FAQPage schema.
 * Neither present → 0; only one present → capped partial; both → full marks.
 * (Coverage — how many Q&A pairs — is scored separately by FaqCoverageCriterion.)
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
 * Class FaqPresenceCriterion
 */
class FaqPresenceCriterion extends AbstractAeoCriterion {

	/**
	 * @inheritDoc
	 */
	public function key() {
		return 'faq_presence';
	}

	/**
	 * @inheritDoc
	 */
	public function name() {
		return __( 'FAQ Content & Schema', 'review-schema' );
	}

	/**
	 * @inheritDoc
	 */
	public function weight() {
		return 15;
	}

	/**
	 * The "Show your FAQ on the page" suggestion (a saved FAQ that is not
	 * shown), with the product wording on WooCommerce products (F1 D1).
	 *
	 * @param bool $product Whether the post is a WooCommerce product.
	 * @return array
	 */
	private function not_visible( $product ) {
		return $product
			? $this->suggestion(
				'high',
				__( 'Show your FAQ on the product page', 'review-schema' ),
				__( 'A FAQ is saved but not shown on the product page, so its FAQPage schema does not print: Google requires the FAQ to be visible. Turn on "Show saved FAQ on the page" (SchemaEngine AI → Settings → General; on products it shows in its own FAQ tab) or the product\'s "Show FAQ in WooCommerce Product Tab", or add the [rtrs_faqpage] shortcode to the product description.', 'review-schema' ),
				50,
				'Med'
			)
			: $this->suggestion(
				'high',
				__( 'Show your FAQ on the page', 'review-schema' ),
				__( 'A FAQ is saved but not shown on the page, so its FAQPage schema does not print: Google requires the FAQ to be visible. Turn on "Show saved FAQ on the page" (SchemaEngine AI → Settings → General), or add the FAQ block or the [rtrs_faqpage] shortcode.', 'review-schema' ),
				50,
				'Med'
			);
	}

	/**
	 * @inheritDoc
	 *
	 * @param AnalysisContext $context Per-post content context.
	 * @return CriterionResult
	 */
	public function evaluate( AnalysisContext $context ) {
		$signals     = FaqSignals::detect( $context );
		$has_content = ! empty( $signals['content'] );
		$has_schema  = ! empty( $signals['schema'] );

		if ( ! $has_content && ! $has_schema ) {
			$value = 0;
		} elseif ( $has_content && $has_schema ) {
			$value = 100;
		} else {
			$value = 50;
		}

		// Labels state the actual outcome — a failing row must not read "present".
		// They also feed CriterionResult::$details (the issue list), so the wording
		// has to make sense on its own.
		$checks = [
			$this->check(
				$has_content
					? __( 'FAQ content present (FAQ block or definition list)', 'review-schema' )
					: __( 'FAQ content missing (add a FAQ block or definition list)', 'review-schema' ),
				$has_content
			),
			$this->check(
				$has_schema
					? __( 'FAQPage schema present', 'review-schema' )
					: __( 'FAQPage schema missing', 'review-schema' ),
				$has_schema
			),
		];

		// F1: what the post's FAQ is decides the fix (FaqSignals state): a FAQ
		// written as headings → the manual route (convert it to the FAQ block);
		// a visible FAQ without FAQPage → its schema switch in the editor; a
		// hidden saved FAQ → show it; no FAQ at all → write one (generate-faq).
		$state       = isset( $signals['state'] ) ? (string) $signals['state'] : 'none';
		$suggestions = [];
		if ( ! $has_content && ! $has_schema && 'hidden' !== $state ) {
			$suggestions[] = array_merge(
				$this->suggestion(
					'high',
					__( 'Add a FAQ with FAQPage schema', 'review-schema' ),
					__( 'This page has no FAQ. Add a FAQ block (or the metabox FAQ) with real question/answer pairs — it renders the Q&A and emits the FAQPage schema answer engines lift.', 'review-schema' ),
					100,
					'Med'
				),
				[ 'kind' => 'no_faq' ] // Suggestion kind for the MCP fix map.
			);
		} elseif ( ! $has_content || ( ! $has_schema && 'hidden' === $state ) ) {
			$suggestions[] = array_merge( $this->not_visible( ! empty( $signals['product'] ) ), [ 'kind' => 'not_visible' ] );
		} elseif ( ! $has_schema && 'section' === $state ) {
			$suggestions[] = array_merge(
				$this->suggestion(
					'high',
					__( 'Convert your FAQ section to the FAQ block', 'review-schema' ),
					__( 'This page\'s FAQ is written as headings, so it prints no FAQPage schema and a saved FAQ is not shown (one FAQ per page). Convert this section to the SchemaEngine FAQ block in the editor: it shows the same questions and prints the FAQPage schema.', 'review-schema' ),
					50,
					'Med'
				),
				[ 'kind' => 'faq_section' ] // Suggestion kind for the MCP fix map (manual route).
			);
		} elseif ( ! $has_schema && 'faq' === $state ) {
			$suggestions[] = array_merge(
				$this->suggestion(
					'high',
					__( 'Turn on FAQ schema for your FAQ', 'review-schema' ),
					__( 'The FAQ on the page prints no FAQPage schema. Turn on the FAQ schema of the FAQ block or accordion in the editor.', 'review-schema' ),
					50,
					'Med'
				),
				[ 'kind' => 'schema_off' ] // Suggestion kind for the MCP fix map (manual route).
			);
		} elseif ( ! $has_schema ) {
			$suggestions[] = array_merge(
				$this->suggestion(
					'high',
					__( 'Add FAQPage schema to your FAQ', 'review-schema' ),
					__( 'Your FAQ is on the page but has no FAQPage structured data, so search and answer engines cannot read it as machine-readable questions and answers. Use the SchemaEngine AI FAQ block, the metabox FAQ or "Generate with AI" to output FAQPage schema.', 'review-schema' ),
					50,
					'Med'
				),
				[ 'kind' => 'no_schema' ] // Suggestion kind for the MCP fix map.
			);
		}

		return $this->result( $value, $checks, $suggestions );
	}
}
