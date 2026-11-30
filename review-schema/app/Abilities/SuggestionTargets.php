<?php
/**
 * Which fix each report suggestion points to (MCP get-schema-report).
 *
 * Maps a suggestion (channel + criterion, plus the suggestion `kind` where a
 * criterion raises several different suggestions) onto:
 *   - target:        the schemaengine/suggest-seo-fix target, or null;
 *   - fix_tool:      the MCP tool that fixes it, or null;
 *   - fix_available: whether that tool is registered and usable right now and
 *                    (suggest-seo-fix) supports the target — read from the
 *                    tool's own input schema, so targets mapped before Pro
 *                    builds them stay unavailable;
 *   - fix_note:      "Available with SchemaEngine AI Pro." when the tool needs
 *                    Pro and Pro is not active (omitted otherwise).
 * An explicit `apply.target` already on the suggestion wins over the map, so
 * rows built by any version of Pro keep their own target. Read-only: never
 * changes scores, ordering or the editor payload.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\AIInit;
use Rtrs\AI\AiSchemaOutput;
use Rtrs\Helpers\ElementorRoute;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Schema\Helpers\PrintedSchema;
use Rtrs\Modules\Seo\Helpers\SeoMeta;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SuggestionTargets
 */
class SuggestionTargets {

	/**
	 * Copy fixes (Pro): the context for one target; the MCP client writes the fix.
	 */
	const SUGGEST_TOOL = 'schemaengine/suggest-seo-fix';

	/**
	 * FAQ context (Free); the MCP client writes the pairs and saves them with
	 * schemaengine/save-faq.
	 */
	const FAQ_TOOL = 'schemaengine/generate-faq';

	/**
	 * Schema context (Free); the MCP client writes the JSON-LD and saves it
	 * with schemaengine/save-client-schema.
	 */
	const SCHEMA_TOOL = 'schemaengine/generate-schema';

	/**
	 * The fix when saved AI schema does not print only because "Render
	 * AI-generated Schema" is off (19.3, #9): turn it on, never regenerate.
	 */
	const RENDER_TOOL = 'schemaengine/set-ai-render-setting';

	/**
	 * Fix tools whose availability is reported.
	 */
	const FIX_TOOL_NAMES = [ self::SUGGEST_TOOL, self::FAQ_TOOL, self::SCHEMA_TOOL ];

	/**
	 * Fix tools that come with SchemaEngine AI Pro.
	 */
	const PRO_TOOLS = [ self::SUGGEST_TOOL ];

	/**
	 * suggest-seo-fix target by "channel.criterion" or "channel.criterion.kind"
	 * (the kind entry wins). null: no AI copy fix. Page Performance has a
	 * target only for images without width / height (kind missing_dimensions
	 * → image_sizes, D29: Pro's apply-content-fix set_image_size). Heading issues (17.7a kinds missing_h1,
	 * multiple_h1, no_h2, skipped_level, empty_heading, long_heading) map to
	 * heading_structure, the keyword_subheading kind to subheading. Rows of Title & Meta,
	 * Internal Links and Pro's Keyword Coverage carry their own apply.target
	 * (title, meta, internal_links, first_paragraph, subheading, keyword_density,
	 * focus_keyword); their other rows (e.g. a description another plugin
	 * manages, a keyword missing from the content) have none.
	 */
	const TARGETS = [
		'seo.title_meta'                          => null,
		'seo.heading_hierarchy'                   => 'heading_structure',
		'seo.heading_hierarchy.keyword_subheading' => 'subheading',
		'seo.internal_links'                      => null,
		'seo.keyword_coverage'                    => null,
		'seo.page_performance'                    => null,
		'seo.page_performance.missing_dimensions' => 'image_sizes',
		'aeo.faq_presence'                        => 'faq_pairs',
		'aeo.faq_presence.no_schema'              => null,
		'aeo.faq_presence.not_visible'            => null,
		'aeo.faq_presence.faq_section'            => null,
		'aeo.faq_presence.schema_off'             => null,
		'aeo.faq_coverage'                        => 'faq_pairs',
		'aeo.faq_coverage.faq_section'            => null,
		'aeo.direct_answers'                      => 'section_lead',
		'aeo.answer_conciseness'                  => 'tighten_paragraph',
		'aeo.answer_conciseness.passive_voice'    => null,
		'aeo.snippet_fit'                         => 'snippet_list',
		'aeo.snippet_fit.list'                    => 'snippet_list',
		'aeo.snippet_fit.table'                   => 'snippet_table',
		'aeo.snippet_fit.steps'                   => 'snippet_steps',
		'aeo.snippet_fit.heading'                 => 'snippet_heading',
		'aeo.voice_phrasing'                      => 'shorten_sentence',
		'aeo.voice_phrasing.no_question'          => 'question_heading',
		'geo.named_entities'                      => 'geo_entities',
		'geo.citable_statistics'                  => 'geo_statistics',
		'geo.statement_density'                   => 'geo_statistics',
		'geo.source_authority'                    => 'geo_sources',
		'geo.high_authority_sources'              => 'geo_sources',
	];

	/**
	 * Fix tool overrides by "channel.criterion" or "channel.criterion.kind".
	 * Otherwise: suggest-seo-fix when there is a target, else none.
	 */
	const FIX_TOOLS = [
		'aeo.faq_presence'             => self::FAQ_TOOL,
		// F1: a post with no FAQ writes one (generate-faq; generate-schema never adds FAQPage).
		'aeo.faq_presence.no_schema'   => self::FAQ_TOOL,
		'aeo.faq_presence.not_visible' => null,
		'aeo.faq_presence.faq_section' => null,
		'aeo.faq_presence.schema_off'  => null,
		'aeo.faq_coverage'             => self::FAQ_TOOL,
		'aeo.faq_coverage.faq_section' => null,
	];

	/**
	 * Kinds fixed by hand in the editor (F1): their fix_note.
	 */
	const MANUAL_KINDS = [ 'aeo.faq_presence.faq_section', 'aeo.faq_presence.schema_off', 'aeo.faq_coverage.faq_section' ];

	/**
	 * Fix fields for one channel suggestion.
	 *
	 * @param string     $channel    Channel key (seo|aeo|geo).
	 * @param array      $suggestion Raw suggestion row.
	 * @param array|null $available  Tool availability (availability()); null to compute it.
	 * @return array{criterion:string|null,target:string|null,fix_tool:string|null,fix_available:bool,fix_note?:string}
	 */
	public static function resolve( $channel, array $suggestion, $available = null ) {
		$criterion = isset( $suggestion['criterion'] ) && is_scalar( $suggestion['criterion'] ) ? sanitize_key( (string) $suggestion['criterion'] ) : '';
		$kind      = isset( $suggestion['kind'] ) && is_scalar( $suggestion['kind'] ) ? sanitize_key( (string) $suggestion['kind'] ) : '';
		$explicit  = isset( $suggestion['apply']['target'] ) && is_scalar( $suggestion['apply']['target'] ) ? sanitize_key( (string) $suggestion['apply']['target'] ) : '';
		$key       = sanitize_key( (string) $channel ) . '.' . $criterion;
		$kind_key  = '' !== $kind ? $key . '.' . $kind : '';

		if ( '' !== $explicit ) {
			$target = $explicit;
		} elseif ( '' !== $kind_key && array_key_exists( $kind_key, self::TARGETS ) ) {
			$target = self::TARGETS[ $kind_key ];
		} else {
			$target = '' !== $criterion && isset( self::TARGETS[ $key ] ) ? self::TARGETS[ $key ] : null;
		}

		if ( '' !== $kind_key && array_key_exists( $kind_key, self::FIX_TOOLS ) ) {
			$tool = self::FIX_TOOLS[ $kind_key ];
		} elseif ( '' !== $criterion && array_key_exists( $key, self::FIX_TOOLS ) ) {
			$tool = self::FIX_TOOLS[ $key ];
		} else {
			$tool = null !== $target ? self::SUGGEST_TOOL : null;
		}

		$fields = self::fields( '' !== $criterion ? $criterion : null, $target, $tool, $available );
		if ( in_array( $kind_key, self::MANUAL_KINDS, true ) ) {
			$fields['fix_note'] = self::manual_note( $kind );
		}

		return $fields;
	}

	/**
	 * The editor route of a FAQ fixed by hand (F1): a FAQ written as headings
	 * (D3) or a FAQ whose FAQ schema is off.
	 *
	 * @param string $kind Suggestion kind.
	 * @return string
	 */
	private static function manual_note( $kind ) {
		return 'faq_section' === $kind
			? SaveFaqAbility::heading_section_message()
			: __( 'Turn on the FAQ schema of the FAQ block or accordion in the editor.', 'review-schema' );
	}

	/**
	 * Schema-section suggestions: validation errors and warnings, the (Pro)
	 * evaluation criteria below full marks, and each criterion's advisory tips. Fixed by regenerating the
	 * schema (schemaengine/generate-schema), so none has a copy target.
	 *
	 * @param array|null $validation Raw validation result ({errors, warnings}).
	 * @param array|null $evaluation Formatted evaluation ({criteria: [{key, label, score, details, suggestions}]}), or null.
	 * @param array|null $available  Tool availability; null to compute it.
	 * @return array[]
	 */
	public static function schema_suggestions( $validation, $evaluation, $available = null ) {
		$rows = [];
		$add  = static function ( $sev, $title, $body, $criterion ) use ( &$rows, $available ) {
			$title = ReportFormatter::text( $title );
			if ( '' === $title ) {
				return;
			}
			$row  = [
				'severity' => $sev,
				'priority' => ReportFormatter::priority( $sev ),
				'title'    => $title,
			];
			$body = ReportFormatter::text( $body );
			if ( '' !== $body ) {
				$row['body'] = $body;
			}
			$rows[] = array_merge( $row, ! empty( $available['_render_off'] ) ? self::render_off_fields( $criterion ) : self::fields( $criterion, null, self::SCHEMA_TOOL, $available ) );
		};
		if ( ! empty( $available['_render_off'] ) ) {
			$add( 'high', __( 'The saved AI schema is not printed: "Render AI-generated Schema" is off.', 'review-schema' ), __( 'The page prints its manual or automatic schema instead (judged below). Turn the setting on to print the saved AI schema; regenerating it would not print it either.', 'review-schema' ), 'render_off' );
		}

		if ( is_array( $validation ) ) {
			foreach ( ReportFormatter::strings( isset( $validation['errors'] ) ? $validation['errors'] : [] ) as $error ) {
				$add( 'high', $error, __( 'This error can stop search engines from reading the schema. Regenerate the schema, then save it.', 'review-schema' ), 'validation_error' );
			}
			foreach ( ReportFormatter::strings( isset( $validation['warnings'] ) ? $validation['warnings'] : [] ) as $warning ) {
				$add( 'med', $warning, __( 'Fixing this makes the schema more complete. Regenerate the schema, then save it.', 'review-schema' ), 'validation_warning' );
			}
		}

		if ( is_array( $evaluation ) && ! empty( $evaluation['criteria'] ) && is_array( $evaluation['criteria'] ) ) {
			foreach ( $evaluation['criteria'] as $criterion ) {
				if ( ! is_array( $criterion ) ) {
					continue;
				}
				$score = isset( $criterion['score'] ) ? (int) $criterion['score'] : 100;
				$key   = isset( $criterion['key'] ) ? sanitize_key( (string) $criterion['key'] ) : null;
				if ( $score < 100 ) {
					$details = isset( $criterion['details'] ) && is_array( $criterion['details'] ) ? implode( ' ', ReportFormatter::strings( $criterion['details'] ) ) : '';
					$add( $score < 50 ? 'high' : ( $score < 80 ? 'med' : 'low' ), isset( $criterion['label'] ) ? $criterion['label'] : '', $details, $key );
				}
				// Advisory tips (no points), as the editor panels list them.
				foreach ( isset( $criterion['suggestions'] ) && is_array( $criterion['suggestions'] ) ? ReportFormatter::strings( $criterion['suggestions'] ) : [] as $tip ) {
					$add( 'low', $tip, '', $key );
				}
			}
		}

		return $rows;
	}

	/**
	 * Which fix tools are registered and usable now: the ability exists (Pro
	 * tools only with Pro) and its module is on. On a post built with Elementor
	 * the copy fixes are refused per row (edited in the Elementor editor); the
	 * SEO title / meta / keyword (4c.8) and the FAQ (4b.3) work there.
	 * None of them needs the site's AI provider: the MCP client writes.
	 *
	 * @param int $post_id Post ID, 0 when unknown.
	 * @return array<string,bool>
	 */
	public static function availability( $post_id = 0 ) {
		$elementor = $post_id > 0 && AIInit::isElementorManaged( (int) $post_id );
		$out       = [];

		foreach ( self::FIX_TOOL_NAMES as $tool ) {
			$module       = isset( ModuleSwitch::ABILITIES[ $tool ] ) ? ModuleSwitch::ABILITIES[ $tool ] : '';
			$out[ $tool ] = function_exists( 'wp_has_ability' ) && wp_has_ability( $tool )
				&& ( '' === $module || ModuleSwitch::module_enabled( $module ) )
				// Elementor pages: the SEO title / meta / keyword rows work (D11.6, 4c.8);
				// copy fixes are refused per row in fields().
				&& ( in_array( $tool, [ self::SCHEMA_TOOL, self::FAQ_TOOL, self::SUGGEST_TOOL ], true ) || ! $elementor );
		}
		// Saved AI schema that does not print only because the render setting is off (19.3, #9).
		$out['_render_off'] = $post_id > 0 && ! AiSchemaOutput::render_enabled() && AiSchemaOutput::has_ai_schema( (int) $post_id )
			&& PrintedSchema::SOURCE_AI_RENDER_OFF === PrintedSchema::source( (int) $post_id );
		// Where apply-seo-fix would refuse the target on this post (4c.6, #12): the plain reason.
		$out['_elementor'] = $elementor;
		// D21: on an Elementor page, whether Elementor's own MCP tools can make a copy fix.
		$out['_elementor_route'] = $elementor && class_exists( ElementorRoute::class ) ? ElementorRoute::for_post( (int) $post_id ) : null;
		$out['_refused']   = $post_id > 0 ? self::refused_targets( (int) $post_id ) : [];

		return $out;
	}

	/**
	 * Targets apply-seo-fix refuses on this post, with the reason: title and
	 * meta while SEO Metadata Management is off and no SEO plugin prints them;
	 * meta while another plugin or the theme owns the description.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,string>
	 */
	private static function refused_targets( $post_id ) {
		$out = [];
		if ( ! ModuleSwitch::features_enabled() && '' === SeoMeta::active_seo_plugin() ) {
			$off          = __( 'SEO Metadata Management is off, so SchemaEngine AI saves no SEO title or description for this post. Turn it on in SchemaEngine AI → Settings → General.', 'review-schema' );
			$out['title'] = $off;
			$out['meta']  = $off;
		} elseif ( SeoMeta::OWNER_EXTERNAL === SeoMeta::description_owner( $post_id ) ) {
			$name        = SeoMeta::external_seo_plugin();
			$out['meta'] = '' !== $name
				/* translators: %s: SEO plugin name. */
				? sprintf( __( 'The meta description is managed by %s. Edit it there.', 'review-schema' ), $name )
				: __( 'The meta description is managed by another plugin or your theme. Edit it there.', 'review-schema' );
		}

		return $out;
	}

	/**
	 * Fix fields of a schema suggestion while saved AI schema is not printed
	 * only because "Render AI-generated Schema" is off (19.3, #9).
	 *
	 * @param string|null $criterion Criterion key.
	 * @return array
	 */
	private static function render_off_fields( $criterion ) {
		return [
			'criterion'     => $criterion,
			'target'        => null,
			'fix_tool'      => self::RENDER_TOOL,
			'fix_available' => function_exists( 'wp_has_ability' ) && wp_has_ability( self::RENDER_TOOL ),
			'fix_note'      => __( 'Turn on "Render AI-generated Schema" (AI Settings, or set-ai-render-setting).', 'review-schema' ),
		];
	}

	/**
	 * The fix fields (criterion, target, fix_tool, fix_available; fix_note
	 * when the tool needs Pro and Pro is not active).
	 *
	 * @param string|null $criterion Criterion key.
	 * @param string|null $target    suggest-seo-fix target.
	 * @param string|null $tool      Fix tool.
	 * @param array|null  $available Tool availability; null to compute it.
	 * @return array
	 */
	private static function fields( $criterion, $target, $tool, $available ) {
		if ( null === $available ) {
			$available = self::availability();
		}
		$usable = null !== $tool && ! empty( $available[ $tool ] );
		if ( $usable && self::SUGGEST_TOOL === $tool && null !== $target ) {
			$usable = in_array( $target, self::supported_targets(), true );
		}

		$fields = [
			'criterion'     => $criterion,
			'target'        => $target,
			'fix_tool'      => $tool,
			'fix_available' => $usable,
		];
		$copy = self::SUGGEST_TOOL === $tool && null !== $target && ! in_array( $target, [ 'title', 'meta', 'focus_keyword' ], true );
		if ( $copy && ! empty( $available['_elementor'] ) ) {
			// Copy fixes on an Elementor page: Pro would refuse them too (D21: say what can make them).
			$fields['fix_available'] = false;
			$fields                  = array_merge( $fields, self::elementor_fields( isset( $available['_elementor_route'] ) ? $available['_elementor_route'] : null ) );
		} elseif ( null !== $target && isset( $available['_refused'][ $target ] ) ) {
			$fields['fix_available'] = false;
			$fields['fix_note']      = (string) $available['_refused'][ $target ];
		} elseif ( null !== $tool && in_array( $tool, self::PRO_TOOLS, true ) && ! function_exists( 'rtrsp' ) ) {
			$fields['fix_note'] = __( 'Available with SchemaEngine AI Pro.', 'review-schema' );
		}

		return $fields;
	}

	/**
	 * The fields of a copy fix on an Elementor page (D21, D21.1): fix_note
	 * (the short route message) and, when Elementor's own MCP tools can make
	 * it, fix_via. The route, its requirements and elementor_how_to are given
	 * once per result at the top level (elementor_notice, elementor_how_to).
	 *
	 * @param array|null $route ElementorRoute::for_post(); null when unknown.
	 * @return array
	 */
	public static function elementor_fields( $route ) {
		if ( ! is_array( $route ) ) {
			return [ 'fix_note' => __( 'This page is built with Elementor. Edit this in the Elementor editor.', 'review-schema' ) ];
		}

		return [ 'fix_note' => (string) $route['message'] ] + ( isset( $route['fix_via'] ) ? [ 'fix_via' => (string) $route['fix_via'] ] : [] );
	}

	/**
	 * Targets the registered suggest-seo-fix supports: the `target` enum of
	 * its input schema (the tool is the one source). Empty when it is not
	 * registered.
	 *
	 * @return string[]
	 */
	public static function supported_targets() {
		static $targets = null;
		if ( null !== $targets ) {
			return $targets;
		}
		if ( ! function_exists( 'wp_get_ability' ) || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( self::SUGGEST_TOOL ) ) {
			return [];
		}
		$ability = wp_get_ability( self::SUGGEST_TOOL );
		$schema  = $ability && is_callable( [ $ability, 'get_input_schema' ] ) ? $ability->get_input_schema() : [];
		$enum    = is_array( $schema ) && isset( $schema['properties']['target']['enum'] ) && is_array( $schema['properties']['target']['enum'] ) ? $schema['properties']['target']['enum'] : [];

		$targets = array_values( array_filter( array_map( 'strval', $enum ) ) );

		return $targets;
	}

	/**
	 * JSON schema properties of the fix fields (all optional).
	 *
	 * @return array
	 */
	public static function fields_schema() {
		return [
			'criterion'     => [
				'type'        => [ 'string', 'null' ],
				'description' => 'Key of the criterion that raised the suggestion.',
			],
			'target'        => [
				'type'        => [ 'string', 'null' ],
				'description' => 'The schemaengine/suggest-seo-fix target that fixes it, or null when none exists. Kept when the fix is not available (e.g. needs Pro).',
			],
			'fix_tool'      => [
				'type'        => [ 'string', 'null' ],
				'description' => 'The MCP tool that fixes it (with target for suggest-seo-fix), or null when it is fixed by hand.',
			],
			'fix_available' => [
				'type'        => 'boolean',
				'description' => 'Whether fix_tool is registered and usable now and supports the target (Pro tools need Pro; on Elementor pages the SEO title, meta description and focus keyword work, copy fixes are false: SchemaEngine AI does not save Elementor content — see fix_via and the result\'s elementor_notice; a target the installed suggest-seo-fix does not offer yet is false).',
			],
			'fix_note'      => [
				'type'        => 'string',
				'description' => 'Why fix_tool cannot fix it here, in plain words: "Available with SchemaEngine AI Pro." when it needs Pro and Pro is not active; for a copy fix on an Elementor page the route message (whether Elementor\'s own MCP tools can make the change, or "This page is built with Elementor. Edit this in the Elementor editor."; the result\'s elementor_notice has the details once); or why apply-seo-fix would refuse this target on this post (SEO Metadata Management off, a description owned by another plugin or the theme). Tell the user.',
			],
			'fix_via'          => [
				'type'        => 'string',
				'description' => '"elementor_mcp" when Elementor\'s own MCP tools can make this change (fix_available stays false: SchemaEngine AI does not save it). The route, its requirements and elementor_how_to are once at the top level of the result (elementor_notice, elementor_how_to).',
			],
		];
	}
}
