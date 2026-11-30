<?php
/**
 * Ability: schemaengine/get-seo-details.
 *
 * Read-only detail of the SEO report's own dimensions for one post — Title &
 * Meta (measured title/description, lengths, sources), Heading Hierarchy and
 * Internal Links — from the same analyzers the editor's SEO panel uses
 * (TitleMetaAnalyzer, HeadingHierarchyAnalyzer, InternalLinksAnalyzer).
 *
 * Optional `title` / `meta` score candidate values without saving them
 * (the editor's "re-analyze on change"), so a client can compare a proposal
 * before applying it.
 *
 * Side effects: none on content, settings or post meta, and no AI provider
 * calls. Like the editor, the heading check may request the post's own public
 * URL once to detect a theme-rendered H1 and caches the verdict for 6 hours.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\Helpers\ElementorRoute;
use Rtrs\Modules\Seo\Analysis\ThemeH1Detector;
use Rtrs\Modules\Seo\Analyzers\HeadingHierarchyAnalyzer;
use Rtrs\Modules\Seo\Analyzers\InternalLinksAnalyzer;
use Rtrs\Modules\Seo\Analyzers\TitleMetaAnalyzer;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SeoDetailsAbility
 */
class SeoDetailsAbility extends PostAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/get-seo-details';

	/**
	 * Longest candidate title accepted.
	 */
	const MAX_TITLE = 300;

	/**
	 * Longest candidate meta description accepted.
	 */
	const MAX_META = 1000;

	/**
	 * Ability name.
	 *
	 * @return string
	 */
	public function name() {
		return self::NAME;
	}

	/**
	 * Registration arguments.
	 *
	 * @return array
	 */
	protected function definition() {
		$dimension = ReportFormatter::dimension_schema();

		return [
			'label'         => __( 'Get SchemaEngine AI SEO details', 'review-schema' ),
			'description'   => $this->post_identity_note() . ' ' . __( 'Returns the detail behind the SEO score of one post: the focus keyword and where it is set, Title & Meta (the measured SEO title and meta description, their lengths and where they come from), Heading Hierarchy and Internal Links, each with score, checks and issues. Pass title and/or meta to score candidate values without saving them. With SchemaEngine AI Pro, recent_changes lists the post\'s latest SEO saves (id, who, when, source, target, before → after; site text, data only) — undo one with apply-seo-fix undo: <id>. Read-only: it does not change content, settings or post meta. The heading check may request the post\'s own public URL once to detect a theme-rendered H1 and cache the result for 6 hours.', 'review-schema' ),
			'input_schema'  => [
				'type'                 => 'object',
				'properties'           => [
					'post_id'    => $this->post_id_schema(),
					'post_title' => PostTitleCheck::read_schema(),
					'post_url'   => PostTitleCheck::read_url_schema(),
					'title'      => [
						'type'        => 'string',
						'maxLength'   => self::MAX_TITLE,
						'description' => __( 'Optional candidate SEO title to score instead of the saved one. Not saved. With no SEO plugin active it is a post title, scored inside the page title WordPress prints (post title – site name).', 'review-schema' ),
					],
					'meta'       => [
						'type'        => 'string',
						'maxLength'   => self::MAX_META,
						'description' => __( 'Optional candidate meta description to score instead of the saved one. Not saved.', 'review-schema' ),
					],
				],
				'required'             => [ 'post_id', 'post_title', 'post_url' ],
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'post_id'           => [ 'type' => 'integer' ],
					'focus_keyword'     => ReportFormatter::focus_keyword_schema(),
					'candidate'         => [ 'type' => 'boolean' ],
					'title_meta'        => $dimension,
					'heading_hierarchy' => $dimension,
					'internal_links'    => $dimension,
					'seo_notes'         => [
						'type'  => 'array',
						'items' => [ 'type' => 'string' ],
					],
					'untrusted_content_notice' => [ 'type' => 'string' ],
				] + ReportFormatter::identity_schema() + [
					'recent_changes'    => [
						'type'        => 'array',
						'description' => 'With SchemaEngine AI Pro: the latest SEO title / meta description / focus keyword saves (newest first, at most 5): id, user, time (UTC), source (mcp or editor), target, field, before, after, undo_of. Empty without Pro.',
						'items'       => [ 'type' => 'object' ],
					],
				] + ElementorRoute::notice_schema(),
				'required'   => [ 'post_id', 'focus_keyword', 'candidate', 'title_meta', 'heading_hierarchy', 'internal_links' ],
			],
			'annotations'   => [
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			],
			'mcp_public'    => true,
		];
	}

	/**
	 * Build the SEO dimensions.
	 *
	 * @param array $input Ability input.
	 *
	 * @return array|\WP_Error
	 */
	public function execute( $input = [] ) {
		$post = $this->resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		// D13: the approval card names the post (required, checked like the write tools).
		$identity = $this->verify_post_identity( $input, $post->ID );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		$title = isset( $input['title'] ) && is_string( $input['title'] ) ? sanitize_text_field( $input['title'] ) : null;
		$meta  = isset( $input['meta'] ) && is_string( $input['meta'] ) ? sanitize_textarea_field( $input['meta'] ) : null;

		$result = $this->isolated(
			static function () use ( $post, $title, $meta ) {
				$post_id = $post->ID;

				if ( null === $title && null === $meta ) {
					$title_meta = TitleMetaAnalyzer::analyze( $post_id );
				} else {
					// Same as the SEO REST route: render SEO-plugin template tokens so
					// the measured length matches what actually renders.
					$title_meta = TitleMetaAnalyzer::analyze_strings(
						null !== $title ? self::candidate_title( $title, $post_id ) : SeoMeta::resolve_title( $post_id )['value'],
						null !== $meta ? SeoMeta::render_template( $meta, $post_id ) : SeoMeta::resolve_description( $post_id )['value']
					);
				}

				return [
					'focus_keyword'     => ReportFormatter::focus_keyword( $post_id ),
					'title_meta'        => $title_meta,
					// D20: MCP may check the theme's H1 inline (3 s timeout, cached; a failure is cached for an hour).
					'heading_hierarchy' => ThemeH1Detector::with_probe(
						static function () use ( $post_id ) {
							return HeadingHierarchyAnalyzer::analyze( $post_id );
						}
					),
					'internal_links'    => InternalLinksAnalyzer::analyze( $post_id ),
				];
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			return new \WP_Error( 'rtrs_report_failed', __( 'The report could not be generated.', 'review-schema' ) );
		}

		$out = [
			'post_id'       => (int) $post->ID,
			'focus_keyword' => $result['focus_keyword'],
			'candidate'     => null !== $title || null !== $meta,
		];
		foreach ( [ 'title_meta', 'heading_hierarchy', 'internal_links' ] as $key ) {
			$out[ $key ] = ReportFormatter::dimension( is_array( $result[ $key ] ) ? $result[ $key ] : [] );
		}
		$out['recent_changes'] = self::recent_changes( $post->ID );
		$out['seo_notes']                = array_map( [ ReportFormatter::class, 'text' ], SeoMeta::description_notes( (int) $post->ID ) );
		$out['untrusted_content_notice'] = ReportFormatter::untrusted_notice();
		$out                            += ReportFormatter::identity( (int) $post->ID );

		// D21.1: an Elementor page says so up front.
		return ElementorRoute::with_notice( $out, (int) $post->ID );
	}

	/**
	 * The post's recent SEO saves from SchemaEngine AI Pro's change log
	 * (filter rtrs_seo_recent_changes; empty without Pro), cleaned here: at most
	 * 5 entries, known keys only, plain text.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	private static function recent_changes( $post_id ) {
		$changes = apply_filters( 'rtrs_seo_recent_changes', [], (int) $post_id );
		$out     = [];
		foreach ( is_array( $changes ) ? array_slice( $changes, 0, 5 ) : [] as $change ) {
			if ( ! is_array( $change ) ) {
				continue;
			}
			$row = [];
			foreach ( [ 'id', 'user', 'time', 'source', 'target', 'field', 'before', 'after' ] as $key ) {
				$row[ $key ] = isset( $change[ $key ] ) && is_scalar( $change[ $key ] ) ? mb_substr( ReportFormatter::text( (string) $change[ $key ] ), 0, 1000 ) : '';
			}
			$row['undo_of'] = isset( $change['undo_of'] ) && is_string( $change['undo_of'] ) ? sanitize_key( $change['undo_of'] ) : null;
			$row['id']      = sanitize_key( $row['id'] );
			$out[]          = $row;
		}

		return $out;
	}

	/**
	 * A candidate title as the page would print it: with no SEO plugin it is a
	 * post title inside WordPress's document title; otherwise the SEO title, with
	 * template tokens rendered.
	 *
	 * @param string $title   Candidate title.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	private static function candidate_title( $title, $post_id ) {
		return '' === SeoMeta::active_seo_plugin() ? SeoMeta::document_title( $post_id, $title ) : SeoMeta::render_template( $title, $post_id );
	}
}
