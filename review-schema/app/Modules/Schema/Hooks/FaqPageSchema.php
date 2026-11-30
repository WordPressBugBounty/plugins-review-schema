<?php
/**
 * FAQPage Schema from dedicated meta.
 *
 * Generates FAQPage JSON-LD schema from the _rtrs_faqpage_data post meta
 * and hooks into both traditional and AI schema pipelines — only while the
 * saved FAQ is visible on the page (shortcode, WooCommerce FAQ tab or the
 * automatic display: FaqSources::meta_visible()). The node is marked "meta";
 * FaqPageFilter keeps one FAQPage per page.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Modules\Schema\Helpers\SchemaFns;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FaqPageSchema {

	use SingletonTrait;

	/**
	 * @var string|null
	 */
	private $faq_schema_id = null;

	/**
	 * Initialize hooks.
	 */
	// phpcs:ignore PHPCompatibility.FunctionNameRestrictions.ReservedFunctionNames.MethodDoubleUnderscore -- SingletonTrait hook name (called by its constructor), not a PHP magic method; renaming it would break every singleton.
	private function __instance() {
		add_filter( 'rtrs_schema_graph_data', [ $this, 'add_faqpage_schema' ], 12, 2 );
		add_filter( 'rtrs_schema_graph_data', [ $this, 'link_faq_to_webpage' ], 22 );

		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'add_faqpage_schema' ], 12, 2 );
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'link_faq_to_webpage' ], 22 );
	}

	/**
	 * Add FAQPage schema from dedicated meta to the graph.
	 *
	 * @param array $schema_graph_list Existing schema graph.
	 * @param int   $post_id           Current post ID.
	 * @return array
	 */
	public function add_faqpage_schema( $schema_graph_list, $post_id ) {
		// Reset per graph so a previous post's @id is never linked.
		$this->faq_schema_id = null;

		if ( ! $post_id ) {
			return $schema_graph_list;
		}

		// Password-protected: FAQ text is post content, keep it out of public schema.
		if ( Functions::is_schema_protected( $post_id ) ) {
			return $schema_graph_list;
		}

		// Google requires the FAQ to be on the page: no schema for a hidden one.
		if ( ! FaqSources::meta_visible( $post_id ) ) {
			return $schema_graph_list;
		}

		$main_entity = [];
		foreach ( FaqSources::meta_pairs( $post_id ) as $item ) {
			$main_entity[] = [
				'@type'          => 'Question',
				'name'           => sanitize_text_field( $item['question'] ),
				'acceptedAnswer' => [
					'@type' => 'Answer',
					// The saved answer is HTML (FaqPlacement::answer_html()): entities decoded once (21, item 6).
					'text'  => Functions::html_to_text( $item['answer'], true ),
				],
			];
		}

		if ( empty( $main_entity ) ) {
			return $schema_graph_list;
		}

		$permalink           = get_permalink( $post_id );
		$faq_id              = trailingslashit( $permalink ) . '#faqpage';
		$this->faq_schema_id = $faq_id;

		$schema_graph_list[] = [
			'@type'            => 'FAQPage',
			'@id'              => $faq_id,
			'url'              => $permalink,
			'mainEntity'       => $main_entity,
			FaqSources::MARKER => FaqSources::META,
		];

		return $schema_graph_list;
	}

	/**
	 * Link the FAQPage to the main content schema and WebPage.
	 *
	 * @param array $schema_graph_list The schema graph list.
	 * @return array Modified schema graph list.
	 */
	public function link_faq_to_webpage( $schema_graph_list ) {
		return SchemaFns::link_faq_to_graph( $schema_graph_list, $this->faq_schema_id );
	}
}
