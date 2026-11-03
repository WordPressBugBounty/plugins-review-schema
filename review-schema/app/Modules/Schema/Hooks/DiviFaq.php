<?php
/**
 * Divi FAQ Schema Support.
 *
 * Adds an "Enable FAQ Schema" toggle to the Divi (4.x) Accordion module and
 * emits FAQPage structured data from enabled accordions. Questions and answers
 * are read from the saved `[et_pb_accordion_item]` shortcodes in post_content
 * at render time, so the schema always matches the saved layout and nothing
 * is written to post meta.
 *
 * @package Rtrs\Modules\Schema\Hooks
 */

namespace Rtrs\Modules\Schema\Hooks;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Helpers\SchemaFns;
use Rtrs\Traits\SingletonTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class DiviFaq
 *
 * Divi Accordion → FAQPage schema.
 */
class DiviFaq {

	use SingletonTrait;

	/**
	 * Accordion module attribute holding the toggle ('on' / 'off').
	 */
	const ATTR = 'rtrs_faq_schema';

	/**
	 * Version of the field definition. Bump when the field changes so Divi's
	 * cached module definitions are rebuilt once.
	 */
	const FIELDS_VERSION = '1';

	/**
	 * Option recording the field version Divi's builder cache was last cleared for.
	 */
	const FIELDS_OPTION = 'rtrs_divi_faq_fields_version';

	/**
	 * FAQPage @id of the node emitted for the current graph.
	 *
	 * @var string|null
	 */
	private $faq_schema_id = null;

	/**
	 * Per-request extraction cache, keyed by post ID + content hash.
	 *
	 * @var array
	 */
	private static $cache = [];

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	private function __instance() {
		// Fired by Divi (theme or Divi Builder plugin) once its builder framework is
		// loaded and before modules are created — the point to add module fields.
		add_action( 'et_builder_framework_loaded', [ $this, 'register_divi_hooks' ] );

		add_filter( 'rtrs_schema_graph_data', [ $this, 'add_faq_schema' ], 15, 2 );
		add_filter( 'rtrs_schema_graph_data', [ $this, 'link_faq_to_webpage' ], 20 );
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'add_faq_schema' ], 15, 2 );
		add_filter( 'rtrs_ai_schema_before_render', [ $this, 'link_faq_to_webpage' ], 20 );
	}

	/**
	 * Register the Accordion module field when Divi is active.
	 *
	 * @return void
	 */
	public function register_divi_hooks() {
		if ( ! self::is_divi_active() ) {
			return;
		}

		add_filter( 'et_pb_all_fields_unprocessed_et_pb_accordion', [ $this, 'add_accordion_field' ] );
		$this->maybe_refresh_builder_cache();
	}

	/**
	 * Whether the Divi builder (theme or plugin) is active.
	 *
	 * Divi defines ET_BUILDER_VERSION when its theme/plugin file loads; the
	 * builder's core functions load later, so they are checked at render time.
	 *
	 * @return bool
	 */
	public static function is_divi_active() {
		return defined( 'ET_BUILDER_VERSION' );
	}

	/**
	 * Add the "Enable FAQ Schema" toggle to the Accordion module's Content tab.
	 *
	 * @param array $fields Accordion module fields.
	 * @return array
	 */
	public function add_accordion_field( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}

		$fields[ self::ATTR ] = [
			'label'            => esc_html__( 'Enable FAQ Schema', 'review-schema' ),
			'description'      => esc_html__( 'Output this accordion as FAQPage structured data (Review Schema).', 'review-schema' ),
			'type'             => 'yes_no_button',
			'option_category'  => 'configuration',
			'options'          => [
				'off' => esc_html__( 'Off', 'review-schema' ),
				'on'  => esc_html__( 'On', 'review-schema' ),
			],
			'default'          => 'off',
			'default_on_front' => 'off',
			'tab_slug'         => 'general',
			'toggle_slug'      => 'main_content',
		];

		return $fields;
	}

	/**
	 * Clear Divi's cached module definitions once per field version.
	 *
	 * Divi caches module fields (et-cache) and only re-reads filters when the
	 * cache is rebuilt, so a newly added field would not show in the builder
	 * until then. Uses Divi's own cache-clearing function.
	 *
	 * @return void
	 */
	private function maybe_refresh_builder_cache() {
		if ( self::FIELDS_VERSION === get_option( self::FIELDS_OPTION ) || ! function_exists( 'et_fb_delete_builder_assets' ) ) {
			return;
		}

		et_fb_delete_builder_assets();
		update_option( self::FIELDS_OPTION, self::FIELDS_VERSION, true ); // Autoloaded: read on every Divi request.
	}

	/**
	 * Add (or replace with) the FAQPage built from enabled Divi accordions.
	 *
	 * Divi content takes precedence over any FAQPage already in the graph
	 * (stored FAQ meta, AI, Schema tab); the graph ends with at most one FAQPage.
	 *
	 * @param array $schema_graph_list Schema graph.
	 * @param int   $post_id           Post being rendered.
	 * @return array
	 */
	public function add_faq_schema( $schema_graph_list, $post_id = 0 ) {
		// Reset per graph so a previous post's @id is never linked.
		$this->faq_schema_id = null;

		if ( ! is_array( $schema_graph_list ) ) {
			return $schema_graph_list;
		}

		// Password-protected: FAQ text is post content, keep it out of public schema.
		if ( Functions::is_schema_protected( $post_id ) ) {
			return $schema_graph_list;
		}

		$faqs = self::get_faqs( $post_id );
		if ( empty( $faqs ) ) {
			return $schema_graph_list;
		}

		$main_entity = [];
		foreach ( $faqs as $faq ) {
			$main_entity[] = [
				'@type'          => 'Question',
				'name'           => $faq['question'],
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => $faq['answer'],
				],
			];
		}

		$permalink           = get_permalink( $post_id );
		$faq_id              = trailingslashit( $permalink ) . '#faq';
		$this->faq_schema_id = $faq_id;

		$faq_node = [
			'@type'      => 'FAQPage',
			'@id'        => $faq_id,
			'url'        => $permalink,
			'mainEntity' => $main_entity,
		];

		$replaced    = false;
		$removed     = false;
		$dropped_ids = [];
		foreach ( $schema_graph_list as $idx => $schema ) {
			if ( ! is_array( $schema ) || 'FAQPage' !== ( $schema['@type'] ?? '' ) ) {
				continue;
			}

			if ( ! empty( $schema['@id'] ) && is_string( $schema['@id'] ) && $faq_id !== $schema['@id'] ) {
				$dropped_ids[ $schema['@id'] ] = true;
			}

			if ( ! $replaced ) {
				$schema_graph_list[ $idx ] = $faq_node;
				$replaced                  = true;
			} else {
				unset( $schema_graph_list[ $idx ] );
				$removed = true;
			}
		}

		if ( $removed ) {
			$schema_graph_list = array_values( $schema_graph_list );
		}

		if ( ! $replaced ) {
			$schema_graph_list[] = $faq_node;
		}

		// Point references to replaced FAQPage nodes (e.g. WebPage.mainEntity) at the new node.
		if ( $dropped_ids ) {
			$schema_graph_list = self::remap_refs( $schema_graph_list, $dropped_ids, $faq_id );
		}

		return $schema_graph_list;
	}

	/**
	 * Recursively rewrite `{"@id": old}` references to a new @id.
	 *
	 * Only pure reference objects (a single `@id` key) are rewritten; full
	 * nodes and all other values are left untouched.
	 *
	 * @param array  $value   Graph or sub-array.
	 * @param array  $old_ids Map of old @id => true.
	 * @param string $new_id  Replacement @id.
	 * @return array
	 */
	private static function remap_refs( array $value, array $old_ids, $new_id ) {
		if ( 1 === count( $value ) && isset( $value['@id'] ) && is_string( $value['@id'] ) && isset( $old_ids[ $value['@id'] ] ) ) {
			return [ '@id' => $new_id ];
		}

		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::remap_refs( $item, $old_ids, $new_id );
			}
		}

		return $value;
	}

	/**
	 * Link the FAQPage to the main content schema.
	 *
	 * @param array $schema_graph_list Schema graph.
	 * @return array
	 */
	public function link_faq_to_webpage( $schema_graph_list ) {
		if ( empty( $this->faq_schema_id ) || ! is_array( $schema_graph_list ) ) {
			return $schema_graph_list;
		}

		return SchemaFns::link_faq_to_graph( $schema_graph_list, $this->faq_schema_id );
	}

	/**
	 * Whether the post has an enabled Divi accordion with valid FAQ items.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_divi_faq( $post_id ) {
		return ! empty( self::get_faqs( $post_id ) );
	}

	/**
	 * Question texts from enabled Divi accordions (AEO FAQ coverage).
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public static function get_faq_questions( $post_id ) {
		return array_column( self::get_faqs( $post_id ), 'question' );
	}

	/**
	 * Valid FAQ pairs from enabled Divi accordions on a Divi-built post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array{question:string, answer:string}>
	 */
	public static function get_faqs( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id || ! self::is_divi_active() || ! function_exists( 'et_pb_is_pagebuilder_used' ) ) {
			return [];
		}

		$post = get_post( $post_id );
		if ( ! $post || false === strpos( (string) $post->post_content, '[et_pb_accordion' ) || ! et_pb_is_pagebuilder_used( $post_id ) ) {
			return [];
		}

		$key = $post_id . ':' . md5( $post->post_content );
		if ( ! isset( self::$cache[ $key ] ) ) {
			self::$cache[ $key ] = self::extract_faqs( $post->post_content );
		}

		return self::$cache[ $key ];
	}

	/**
	 * Extract FAQ pairs from Divi shortcode content.
	 *
	 * Only `[et_pb_accordion]` modules with the toggle on are read; standalone
	 * `[et_pb_toggle]` modules are never matched. Empty, duplicate, placeholder
	 * and dynamic-content items are skipped.
	 *
	 * @param string $content Post content.
	 * @return array<int, array{question:string, answer:string}>
	 */
	public static function extract_faqs( $content ) {
		$faqs = [];
		$seen = [];

		if ( ! preg_match_all( '/' . get_shortcode_regex( [ 'et_pb_accordion' ] ) . '/s', (string) $content, $accordions, PREG_SET_ORDER ) ) {
			return $faqs;
		}

		$item_regex = '/' . get_shortcode_regex( [ 'et_pb_accordion_item' ] ) . '/s';

		foreach ( $accordions as $accordion ) {
			// Escaped [[shortcode]] is literal text, not a module.
			if ( '[' === $accordion[1] && ']' === $accordion[6] ) {
				continue;
			}

			if ( ! self::is_faq_enabled( shortcode_parse_atts( $accordion[3] ) ) ) {
				continue;
			}

			if ( ! preg_match_all( $item_regex, $accordion[5], $items, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $items as $item ) {
				$atts      = shortcode_parse_atts( $item[3] );
				$raw_title = is_array( $atts ) && isset( $atts['title'] ) ? (string) $atts['title'] : '';
				$raw_body  = (string) $item[5];

				if ( self::is_dynamic( $raw_title ) || self::is_dynamic( $raw_body ) ) {
					continue;
				}

				$question = self::clean_text( self::decode_attr( $raw_title ) );
				$answer   = self::clean_text( strip_shortcodes( $raw_body ) );

				if ( '' === $question || '' === $answer || self::is_placeholder( $question, $answer ) ) {
					continue;
				}

				$dedupe_key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $question, 'UTF-8' ) : strtolower( $question );
				if ( isset( $seen[ $dedupe_key ] ) ) {
					continue;
				}
				$seen[ $dedupe_key ] = true;

				$faqs[] = [
					'question' => $question,
					'answer'   => $answer,
				];
			}
		}

		return $faqs;
	}

	/**
	 * Whether the accordion's FAQ toggle is on (attribute, else its Divi preset).
	 *
	 * @param array|string $atts Parsed accordion attributes.
	 * @return bool
	 */
	private static function is_faq_enabled( $atts ) {
		$atts = is_array( $atts ) ? $atts : [];

		if ( isset( $atts[ self::ATTR ] ) ) {
			return 'on' === $atts[ self::ATTR ];
		}

		// Divi omits attributes inherited from a Global Preset.
		if ( class_exists( '\ET_Builder_Global_Presets_Settings' ) && method_exists( '\ET_Builder_Global_Presets_Settings', 'get_module_presets_settings' ) ) {
			$preset = \ET_Builder_Global_Presets_Settings::instance()->get_module_presets_settings( 'et_pb_accordion', $atts );

			return is_array( $preset ) && 'on' === ( $preset[ self::ATTR ] ?? '' );
		}

		return false;
	}

	/**
	 * Decode Divi's shortcode-attribute escapes (%22 " %92 \ %91 [ %93 ]).
	 *
	 * @param string $value Attribute value.
	 * @return string
	 */
	private static function decode_attr( $value ) {
		return str_replace( [ '%22', '%92', '%91', '%93' ], [ '"', '\\', '[', ']' ], $value );
	}

	/**
	 * Whether a value holds unresolved Divi dynamic content.
	 *
	 * @param string $value Raw value.
	 * @return bool
	 */
	private static function is_dynamic( $value ) {
		return false !== strpos( $value, '@ET-DC@' );
	}

	/**
	 * Reduce HTML to plain, single-spaced text safe for JSON-LD.
	 *
	 * Tags are stripped before and after entity decoding, so encoded markup
	 * (e.g. &lt;/script&gt;) can never reappear as a tag.
	 *
	 * @param string $value Raw HTML/text.
	 * @return string
	 */
	private static function clean_text( $value ) {
		$text = wp_strip_all_tags( (string) $value );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );

		return trim( (string) $text );
	}

	/**
	 * Whether an item still holds Divi's default dummy title or body.
	 *
	 * @param string $question Cleaned question.
	 * @param string $answer   Cleaned answer.
	 * @return bool
	 */
	private static function is_placeholder( $question, $answer ) {
		$titles = [ 'Your Title Goes Here' ];
		$bodies = [ 'Your content goes here. Edit or remove this text inline or in the module Content settings. You can also style every aspect of this content in the module Design settings and even apply custom CSS to this text in the module Advanced settings.' ];

		if ( function_exists( '_x' ) ) {
			// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Divi's own translated dummy content.
			$titles[] = _x( 'Your Title Goes Here', 'Modules dummy content', 'et_builder' );
		}

		foreach ( $titles as $title ) {
			if ( 0 === strcasecmp( $question, self::clean_text( $title ) ) ) {
				return true;
			}
		}

		foreach ( $bodies as $body ) {
			if ( 0 === strcasecmp( $answer, self::clean_text( $body ) ) ) {
				return true;
			}
		}

		return false;
	}
}
