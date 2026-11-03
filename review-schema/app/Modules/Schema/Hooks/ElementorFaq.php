<?php
/**
 * Elementor FAQ Schema Support.
 *
 * Adds FAQPage structured data for Elementor accordion and nested-accordion widgets.
 *
 * @package review-schema
 * @since   1.2.0
 */

namespace Rtrs\Modules\Schema\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Helpers\SchemaFns;
use Rtrs\Traits\SingletonTrait;

class ElementorFaq {

	use SingletonTrait;

	private function __instance() {
		if ( ! Functions::is_plugin_active( 'elementor/elementor.php' ) ) {
			return;
		}

		add_action( 'elementor/element/accordion/section_title/before_section_end', [ $this, 'add_faq_control' ], 99 );
		add_action( 'elementor/element/nested-accordion/section_items/before_section_end', [ $this, 'add_faq_control' ], 99 );
		add_filter( 'rtrs_schema_graph_data', [ $this, 'add_faq_schema' ], 15, 2 );
		add_filter( 'rtrs_schema_graph_data', [ $this, 'link_faq_to_webpage' ], 20 );
	}

	/**
	 * Store the FAQ @id when FAQ schema is generated.
	 *
	 * @var string|null
	 */
	private $faq_schema_id = null;

	/**
	 * Add FAQ schema toggle control to accordion widget settings.
	 *
	 * @param \Elementor\Widget_Base $widget The widget instance.
	 */
	public function add_faq_control( $widget ) {
		$widget->add_control(
			'rtrs_add_faq_schema',
			[
				'label'        => esc_html__( 'Enable FAQ Schema', 'review-schema' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => esc_html__( 'Yes', 'review-schema' ),
				'label_off'    => esc_html__( 'No', 'review-schema' ),
				'return_value' => 'yes',
				'default'      => '',
				'separator'    => 'before',
				'description'  => sprintf(
					/* translators: %s: plugin name */
					esc_html__( 'Output FAQPage structured data from this accordion. Added by %s plugin.', 'review-schema' ),
					'<strong style="color:#0028ff;">SchemaEngine AI</strong>'
				),
			]
		);
	}

	/**
	 * Add FAQPage schema to the graph data on the frontend.
	 *
	 * @param array $schema_graph_list Existing schema graph list.
	 * @param int   $post_id           Current post ID.
	 * @return array Modified schema graph list.
	 */
	public function add_faq_schema( $schema_graph_list, $post_id ) {
		if ( ! is_singular() && ! is_admin() && ! wp_doing_ajax() ) {
			return $schema_graph_list;
		}

		// Password-protected: FAQ text is post content, keep it out of public schema.
		if ( Functions::is_schema_protected( $post_id ) ) {
			return $schema_graph_list;
		}

		if ( ! Functions::is_plugin_active( 'elementor/elementor.php' ) ) {
			return $schema_graph_list;
		}

		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return $schema_graph_list;
		}

		$document = \Elementor\Plugin::$instance->documents->get( $post_id );
		if ( ! $document || ! $document->is_built_with_elementor() ) {
			return $schema_graph_list;
		}

		$elementor_data = get_post_meta( $post_id, '_elementor_data', true );
		if ( empty( $elementor_data ) ) {
			return $schema_graph_list;
		}

		$elements = is_string( $elementor_data ) ? json_decode( $elementor_data, true ) : $elementor_data;
		if ( empty( $elements ) || ! is_array( $elements ) ) {
			return $schema_graph_list;
		}

		$faqs = self::extract_faqs( $elements );
		if ( empty( $faqs ) ) {
			return $schema_graph_list;
		}

		$main_entity = [];
		foreach ( $faqs as $faq ) {
			$question = $faq['question'];
			$answer   = $faq['answer'];

			$main_entity[] = [
				'@type'          => 'Question',
				'name'           => $question,
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => $answer,
				],
			];
		}

		if ( ! empty( $main_entity ) ) {
			$faq_id              = get_permalink( $post_id ) . '#faq';
			$this->faq_schema_id = $faq_id;

			$schema_graph_list[] = [
				'@type'      => 'FAQPage',
				'@id'        => $faq_id,
				'url'        => get_permalink( $post_id ),
				'mainEntity' => $main_entity,
			];
		}

		return $schema_graph_list;
	}
	/**
	 * Link the FAQPage to the main content schema and WebPage.
	 *
	 * @param array $schema_graph_list The schema graph list.
	 * @return array Modified schema graph list.
	 */
	public function link_faq_to_webpage( $schema_graph_list ) {
		if ( ! is_singular() && ! is_admin() && ! wp_doing_ajax() ) {
			return $schema_graph_list;
		}

		return SchemaFns::link_faq_to_graph( $schema_graph_list, $this->faq_schema_id );
	}

	/**
	 * Maximum Elementor template hops followed (Global Widget → template → …).
	 */
	const MAX_TEMPLATE_DEPTH = 3;

	/**
	 * Maximum template look-ups per extraction. Bounds fan-out when a
	 * template is referenced many times from templates that are themselves
	 * referenced many times.
	 */
	const MAX_TEMPLATE_RESOLUTIONS = 50;

	/**
	 * Template look-ups left in the current extraction.
	 *
	 * @var int
	 */
	private static $resolutions_left = self::MAX_TEMPLATE_RESOLUTIONS;

	/**
	 * Per-request cache of decoded template element trees (false = unusable).
	 *
	 * @var array<int, array|false>
	 */
	private static $template_cache = [];

	/**
	 * Valid FAQ pairs from an element tree: plain-text question and answer,
	 * both non-empty. Shared by the FAQPage output and the AEO question list
	 * so both count the same items.
	 *
	 * @param array $elements Elementor element tree.
	 *
	 * @return array List of [ 'question' => string, 'answer' => string ].
	 */
	private static function extract_faqs( $elements ) {
		self::$resolutions_left = self::MAX_TEMPLATE_RESOLUTIONS;
		$expanded               = [];
		$valid    = [];

		foreach ( self::get_accordion_faqs( $elements, [], 0, $expanded ) as $faq ) {
			$question = wp_strip_all_tags( $faq['question'] );
			$answer   = Functions::html_to_text( $faq['answer'], true );
			if ( '' !== $question && '' !== $answer ) {
				$valid[] = [
					'question' => $question,
					'answer'   => $answer,
				];
			}
		}

		return $valid;
	}

	/**
	 * Recursively extract FAQ pairs from Elementor elements.
	 *
	 * Elements that reference a saved template (Global Widget, Template
	 * widget, [elementor-template] shortcode) are replaced by that template's
	 * elements first, so an accordion that is itself a Global Widget is found
	 * with its real settings. Each template is expanded for FAQ discovery at
	 * most once per tree ($expanded), so a template placed twice does not
	 * duplicate its questions.
	 *
	 * @param array $elements Elementor element tree.
	 * @param int[] $visited  Template IDs on the current reference path.
	 * @param int   $depth    Template hops on the current path.
	 * @param int[] $expanded Template IDs already expanded for FAQ discovery.
	 * @return array Array of ['question' => ..., 'answer' => ...] (raw HTML answers).
	 */
	private static function get_accordion_faqs( $elements, array $visited, $depth, array &$expanded ) {
		$faqs = [];

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			$template_id = self::get_template_reference( $element );
			if ( $template_id ) {
				if ( ! in_array( $template_id, $expanded, true ) ) {
					$resolved = self::resolve_template_elements( $template_id, $visited, $depth );
					if ( null !== $resolved ) {
						$expanded[] = $template_id;
						$faqs       = array_merge( $faqs, self::get_accordion_faqs( $resolved, array_merge( $visited, [ $template_id ] ), $depth + 1, $expanded ) );
					}
				}
				continue;
			}

			$widget_type = ! empty( $element['widgetType'] ) ? $element['widgetType'] : '';
			$settings    = ! empty( $element['settings'] ) ? $element['settings'] : [];
			$faq_enabled = ! empty( $settings['rtrs_add_faq_schema'] ) && 'yes' === $settings['rtrs_add_faq_schema'];

			if ( 'accordion' === $widget_type && $faq_enabled ) {
				$tabs = ! empty( $settings['tabs'] ) ? $settings['tabs'] : [];
				foreach ( $tabs as $tab ) {
					$question = ! empty( $tab['tab_title'] ) ? $tab['tab_title'] : '';
					$answer   = ! empty( $tab['tab_content'] ) ? self::expand_template_shortcodes( $tab['tab_content'], $visited, $depth ) : '';
					if ( $question && $answer ) {
						$faqs[] = [
							'question' => $question,
							'answer'   => $answer,
						];
					}
				}
			} elseif ( 'nested-accordion' === $widget_type && $faq_enabled ) {
				$items = ! empty( $settings['items'] ) ? $settings['items'] : [];
				foreach ( $items as $index => $item ) {
					$question = ! empty( $item['item_title'] ) ? $item['item_title'] : '';
					$answer   = self::render_nested_content( $element, $index, $visited, $depth );
					if ( $question && $answer ) {
						$faqs[] = [
							'question' => $question,
							'answer'   => $answer,
						];
					}
				}
			}

			// Recurse into child elements.
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$faqs = array_merge( $faqs, self::get_accordion_faqs( $element['elements'], $visited, $depth, $expanded ) );
			}
		}

		return $faqs;
	}

	/**
	 * Render the content of a nested accordion item.
	 *
	 * @param array $element The nested-accordion element data.
	 * @param int   $index   The item index.
	 * @param int[] $visited Template IDs on the current reference path.
	 * @param int   $depth   Template hops on the current path.
	 * @return string Rendered HTML content.
	 */
	private static function render_nested_content( $element, $index, array $visited = [], $depth = 0 ) {
		$children = ! empty( $element['elements'] ) ? $element['elements'] : [];
		if ( ! isset( $children[ $index ] ) ) {
			return '';
		}

		$child = $children[ $index ];
		$parts = [];

		if ( ! empty( $child['elements'] ) && is_array( $child['elements'] ) ) {
			foreach ( $child['elements'] as $inner ) {
				$parts[] = self::render_element_content( $inner, $visited, $depth );
			}
		}

		// Separate independent child widgets so their text never runs together.
		return implode( ' ', array_filter( $parts, 'strlen' ) );
	}

	/**
	 * Recursively render element content to HTML string.
	 *
	 * @param array $element Elementor element data.
	 * @param int[] $visited Template IDs on the current reference path.
	 * @param int   $depth   Template hops on the current path.
	 * @return string Rendered content.
	 */
	private static function render_element_content( $element, array $visited = [], $depth = 0 ) {
		if ( ! is_array( $element ) ) {
			return '';
		}

		$template_id = self::get_template_reference( $element );
		if ( $template_id ) {
			$resolved = self::resolve_template_elements( $template_id, $visited, $depth );
			if ( null === $resolved ) {
				return '';
			}

			$parts = [];
			foreach ( $resolved as $inner ) {
				$parts[] = self::render_element_content( $inner, array_merge( $visited, [ $template_id ] ), $depth + 1 );
			}

			return implode( ' ', array_filter( $parts, 'strlen' ) );
		}

		$widget_type = ! empty( $element['widgetType'] ) ? $element['widgetType'] : '';
		$settings    = ! empty( $element['settings'] ) ? $element['settings'] : [];
		$parts       = [];

		if ( 'text-editor' === $widget_type && ! empty( $settings['editor'] ) ) {
			$parts[] = self::expand_template_shortcodes( $settings['editor'], $visited, $depth );
		} elseif ( 'heading' === $widget_type && ! empty( $settings['title'] ) ) {
			$parts[] = '<p>' . $settings['title'] . '</p>';
		}

		if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
			foreach ( $element['elements'] as $child ) {
				$parts[] = self::render_element_content( $child, $visited, $depth );
			}
		}

		return implode( ' ', array_filter( $parts, 'strlen' ) );
	}

	/**
	 * Template ID an element points to, or 0.
	 *
	 * Verified Elementor reference formats only:
	 *  - Elementor Pro Global Widget: element-level `templateID`.
	 *  - Template widget: `widgetType` "template" with settings.template_id.
	 *  - Shortcode widget whose shortcode is [elementor-template id="N"].
	 *
	 * @param array $element Elementor element data.
	 *
	 * @return int
	 */
	private static function get_template_reference( array $element ) {
		if ( ! empty( $element['templateID'] ) && is_scalar( $element['templateID'] ) ) {
			return absint( $element['templateID'] );
		}

		$widget_type = $element['widgetType'] ?? '';
		$settings    = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : [];

		if ( 'template' === $widget_type && ! empty( $settings['template_id'] ) && is_scalar( $settings['template_id'] ) ) {
			return absint( $settings['template_id'] );
		}

		if ( 'shortcode' === $widget_type && ! empty( $settings['shortcode'] ) && is_string( $settings['shortcode'] ) ) {
			$ids = self::parse_template_shortcode_ids( $settings['shortcode'] );
			return $ids ? $ids[0] : 0;
		}

		return 0;
	}

	/**
	 * Template IDs referenced by [elementor-template id="N"] shortcodes.
	 *
	 * Parsed with WordPress's shortcode regex and attribute parser; the
	 * shortcode is never executed.
	 *
	 * @param string $text Text containing shortcodes.
	 *
	 * @return int[]
	 */
	private static function parse_template_shortcode_ids( $text ) {
		if ( false === strpos( (string) $text, '[elementor-template' ) ) {
			return [];
		}

		$ids = [];
		if ( preg_match_all( '/' . get_shortcode_regex( [ 'elementor-template' ] ) . '/', (string) $text, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$atts = shortcode_parse_atts( $match[3] ?? '' );
				if ( is_array( $atts ) && ! empty( $atts['id'] ) && absint( $atts['id'] ) ) {
					$ids[] = absint( $atts['id'] );
				}
			}
		}

		return $ids;
	}

	/**
	 * Replace [elementor-template id="N"] shortcodes in answer HTML with the
	 * referenced template's content (parsed, never executed). Unresolvable
	 * references are removed rather than left as raw shortcode text.
	 *
	 * @param string $html    Answer HTML.
	 * @param int[]  $visited Template IDs on the current reference path.
	 * @param int    $depth   Template hops on the current path.
	 *
	 * @return string
	 */
	private static function expand_template_shortcodes( $html, array $visited, $depth ) {
		$html = (string) $html;
		if ( false === strpos( $html, '[elementor-template' ) ) {
			return $html;
		}

		$expanded = preg_replace_callback(
			'/' . get_shortcode_regex( [ 'elementor-template' ] ) . '/',
			function ( $match ) use ( $visited, $depth ) {
				$ids = self::parse_template_shortcode_ids( $match[0] );
				if ( ! $ids ) {
					return ' ';
				}

				return ' ' . self::render_element_content( [ 'templateID' => $ids[0] ], $visited, $depth ) . ' ';
			},
			$html
		);

		// Regex failure (backtrack / JIT limit): keep the answer text and drop
		// only the [elementor-template] shortcode markup.
		if ( null === $expanded ) {
			$stripped = preg_replace( '/\[\/?elementor-template\b[^\]]*\]/', ' ', $html );
			return null === $stripped ? $html : $stripped;
		}

		return $expanded;
	}

	/**
	 * Saved element tree of a publicly published Elementor template, or null.
	 *
	 * Null when the reference would loop ($visited), exceeds
	 * MAX_TEMPLATE_DEPTH or the per-extraction MAX_TEMPLATE_RESOLUTIONS
	 * budget, or the post is missing, not an elementor_library
	 * post, not published, password-protected, or has no valid
	 * _elementor_data. Decoded trees are cached per request.
	 *
	 * @param int   $template_id Template post ID.
	 * @param int[] $visited     Template IDs on the current reference path.
	 * @param int   $depth       Template hops on the current path.
	 *
	 * @return array|null
	 */
	private static function resolve_template_elements( $template_id, array $visited, $depth ) {
		$template_id = absint( $template_id );
		if ( ! $template_id || $depth >= self::MAX_TEMPLATE_DEPTH || in_array( $template_id, $visited, true ) || self::$resolutions_left <= 0 ) {
			return null;
		}
		--self::$resolutions_left;

		if ( ! array_key_exists( $template_id, self::$template_cache ) ) {
			$elements = false;
			$template = get_post( $template_id );

			if ( $template instanceof \WP_Post
				&& 'elementor_library' === $template->post_type
				&& 'publish' === $template->post_status
				&& '' === (string) $template->post_password
			) {
				$data    = get_post_meta( $template_id, '_elementor_data', true );
				$decoded = is_string( $data ) ? json_decode( $data, true ) : $data;
				if ( is_array( $decoded ) && ! empty( $decoded ) ) {
					$elements = array_values( array_filter( $decoded, 'is_array' ) );
				}
			}

			self::$template_cache[ $template_id ] = $elements ? $elements : false;
		}

		return false === self::$template_cache[ $template_id ] ? null : self::$template_cache[ $template_id ];
	}

	/**
	 * Generate a random Elementor-style element ID.
	 *
	 * @return string 7-character hex string.
	 */
	private static function generate_element_id() {
		return substr( md5( wp_generate_uuid4() ), 0, 7 );
	}

	/**
	 * Section heading + lead paragraph placed above the FAQ accordion. Both are
	 * native, fully-editable Elementor widgets. Mirrors the live-insert version
	 * in classic-editor-panel.js (faqLeadWidgets).
	 *
	 * @return array List of widget element arrays.
	 */
	private static function faq_lead_widgets() {
		$title = __( 'Frequently Asked Questions', 'review-schema' );
		$lead  = __( 'We\'ve gathered the questions people ask most and answered them clearly below. Take a moment to browse through them to better understand how everything works and what to expect. If you still can\'t find what you\'re looking for, don\'t hesitate to reach out — our team is always happy to help.', 'review-schema' );

		return [
			[
				'id'         => self::generate_element_id(),
				'elType'     => 'widget',
				'widgetType' => 'heading',
				'settings'   => [
					'title'       => $title,
					'header_size' => 'h2',
				],
				'elements'   => [],
			],
			[
				'id'         => self::generate_element_id(),
				'elType'     => 'widget',
				'widgetType' => 'text-editor',
				'settings'   => [
					'editor' => '<p>' . esc_html( $lead ) . '</p>',
				],
				'elements'   => [],
			],
		];
	}

	/**
	 * Build nested-accordion settings for a clean "divider list" FAQ — no boxes,
	 * a hairline separator under each item, roomy spacing, and the question +
	 * icon turning accent on open. Keys are Elementor's native nested-accordion
	 * control keys. Mirrors the live-insert style in classic-editor-panel.js
	 * (faqAccordionSettings).
	 *
	 * @param array $items Repeater items ( item_title / _id ).
	 *
	 * @return array Widget settings.
	 */
	private static function faq_accordion_settings( $items ) {
		$accent  = '#5D3DFD';
		$divider = '#e6e6ef';

		$settings = [
			'items'                                      => $items,
			'rtrs_add_faq_schema'                        => 'yes',
			'accordion_item_title_space_between'         => [ 'unit' => 'px', 'size' => 0 ],
			'accordion_item_title_distance_from_content' => [ 'unit' => 'px', 'size' => 8 ],
			'accordion_border_radius'                    => [ 'unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => true ],
			'accordion_padding'                          => [ 'unit' => 'px', 'top' => '18', 'right' => '2', 'bottom' => '18', 'left' => '2', 'isLinked' => false ],
			'title_typography_typography'                => 'custom',
			'title_typography_font_weight'               => '600',
			'title_typography_font_size'                 => [ 'unit' => 'px', 'size' => 17 ],
			'normal_title_color'                         => '#111827',
			'hover_title_color'                          => $accent,
			'active_title_color'                         => $accent,
			'normal_icon_color'                          => '#9ca3af',
			'hover_icon_color'                           => $accent,
			'active_icon_color'                          => $accent,
			'content_border_border'                      => 'none',
			'content_padding'                            => [ 'unit' => 'px', 'top' => '0', 'right' => '2', 'bottom' => '4', 'left' => '2', 'isLinked' => false ],
		];

		// Hairline divider under every item (bottom border only), same in all states.
		foreach ( [ 'normal', 'hover', 'active' ] as $state ) {
			$settings[ 'accordion_border_' . $state . '_border' ] = 'solid';
			$settings[ 'accordion_border_' . $state . '_width' ]  = [ 'unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '1', 'left' => '0', 'isLinked' => false ];
			$settings[ 'accordion_border_' . $state . '_color' ]  = $divider;
		}

		return $settings;
	}

	/**
	 * Check whether the given post is built with Elementor.
	 *
	 * Uses post meta check instead of Elementor's document API to ensure
	 * reliable detection during REST API requests where Elementor's document
	 * manager may not be fully initialized.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_elementor_post( $post_id ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active( 'elementor/elementor.php' ) ) {
			return false;
		}

		return 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true );
	}

	/**
	 * Append a nested-accordion Elementor widget with FAQ data to the page.
	 *
	 * Creates a nested-accordion widget populated with the given question/answer
	 * pairs and enables the "Enable FAQ Schema" toggle. The widget is appended
	 * inside a new top-level container at the end of the Elementor data.
	 *
	 * @param int   $post_id  Post ID.
	 * @param array $faq_data Array of ['question' => ..., 'answer' => ...].
	 * @return bool True on success, false on failure.
	 */
	public static function append_faq_widget( $post_id, $faq_data ) {
		if ( empty( $faq_data ) || ! is_array( $faq_data ) ) {
			return false;
		}

		if ( ! self::is_elementor_post( $post_id ) ) {
			return false;
		}

		$elementor_data = get_post_meta( $post_id, '_elementor_data', true );
		if ( empty( $elementor_data ) ) {
			return false;
		}

		$elements = is_string( $elementor_data ) ? json_decode( $elementor_data, true ) : $elementor_data;
		if ( empty( $elements ) || ! is_array( $elements ) ) {
			return false;
		}

		// Check if a nested-accordion with FAQ schema enabled already exists.
		if ( self::has_faq_accordion( $elements ) ) {
			return false;
		}

		// Build nested-accordion widget structure.
		$items         = [];
		$item_children = [];

		foreach ( $faq_data as $faq ) {
			$question = $faq['question'] ?? '';
			$answer   = $faq['answer'] ?? '';

			if ( empty( $question ) || empty( $answer ) ) {
				continue;
			}

			$items[] = [
				'item_title' => $question,
				'_id'        => self::generate_element_id(),
			];

			$item_children[] = [
				'id'       => self::generate_element_id(),
				'elType'   => 'container',
				'settings' => [],
				'elements' => [
					[
						'id'         => self::generate_element_id(),
						'elType'     => 'widget',
						'widgetType' => 'text-editor',
						'settings'   => [
							'editor' => wp_kses_post( $answer ),
						],
						'elements'   => [],
					],
				],
			];
		}

		if ( empty( $items ) ) {
			return false;
		}

		$accordion_widget = [
			'id'         => self::generate_element_id(),
			'elType'     => 'widget',
			'widgetType' => 'nested-accordion',
			'settings'   => self::faq_accordion_settings( $items ),
			'elements'   => $item_children,
		];

		// Wrap in a top-level container: section heading + lead, then the FAQ.
		$container = [
			'id'       => self::generate_element_id(),
			'elType'   => 'container',
			'settings' => [],
			'elements' => array_merge( self::faq_lead_widgets(), [ $accordion_widget ] ),
		];

		$elements[] = $container;

		update_post_meta(
			$post_id,
			'_elementor_data',
			wp_slash( wp_json_encode( $elements, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) )
		);

		// Clear Elementor CSS cache so the new widget renders on frontend.
		if ( class_exists( '\Elementor\Plugin' ) && ! empty( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}

		return true;
	}

	/**
	 * Check whether a given post has an Elementor FAQ accordion widget.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_elementor_faq( $post_id ) {
		if ( ! self::is_elementor_post( $post_id ) ) {
			return false;
		}

		$elementor_data = get_post_meta( $post_id, '_elementor_data', true );
		if ( empty( $elementor_data ) ) {
			return false;
		}

		$elements = is_string( $elementor_data ) ? json_decode( $elementor_data, true ) : $elementor_data;
		if ( empty( $elements ) || ! is_array( $elements ) ) {
			return false;
		}

		self::$resolutions_left = self::MAX_TEMPLATE_RESOLUTIONS;

		return self::has_faq_accordion( $elements );
	}

	/**
	 * Recursively check if a nested-accordion with FAQ schema enabled exists.
	 *
	 * @param array $elements Elementor element tree.
	 * @return bool
	 */
	private static function has_faq_accordion( $elements, array $visited = [], $depth = 0 ) {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}

			// An accordion placed as a Global Widget / template counts too.
			$template_id = self::get_template_reference( $element );
			if ( $template_id ) {
				$resolved = self::resolve_template_elements( $template_id, $visited, $depth );
				if ( null !== $resolved && self::has_faq_accordion( $resolved, array_merge( $visited, [ $template_id ] ), $depth + 1 ) ) {
					return true;
				}
				continue;
			}

			$widget_type = $element['widgetType'] ?? '';
			$settings    = $element['settings'] ?? [];

			if ( ( 'nested-accordion' === $widget_type || 'accordion' === $widget_type )
				&& ! empty( $settings['rtrs_add_faq_schema'] )
				&& 'yes' === $settings['rtrs_add_faq_schema']
			) {
				return true;
			}

			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				if ( self::has_faq_accordion( $element['elements'], $visited, $depth ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Question titles from every FAQ-schema-enabled accordion on the post.
	 *
	 * Uses the same extraction as the FAQPage output (extract_faqs()), so
	 * callers like the AEO FAQ-coverage report count exactly the questions
	 * that are emitted: accordions with the plugin's "Enable FAQ Schema"
	 * toggle on, including ones placed via Global Widgets / templates, and
	 * only items whose answer is non-empty.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Question titles, in document order.
	 */
	public static function get_faq_questions( $post_id ) {
		if ( ! self::is_elementor_post( $post_id ) ) {
			return [];
		}

		$elementor_data = get_post_meta( $post_id, '_elementor_data', true );
		if ( empty( $elementor_data ) ) {
			return [];
		}

		$elements = is_string( $elementor_data ) ? json_decode( $elementor_data, true ) : $elementor_data;
		if ( empty( $elements ) || ! is_array( $elements ) ) {
			return [];
		}

		// Same extraction as the FAQPage output: only items with a non-empty
		// answer count, and template-backed accordions are included.
		return array_column( self::extract_faqs( $elements ), 'question' );
	}
}
