<?php
/**
 * The FAQ in an Elementor layout (task 4b.3): find accordions with the
 * SchemaEngine AI FAQ toggle, replace their items, or add one accordion
 * (Nested Accordion when the installed Elementor has it, else the classic
 * Accordion; always with our toggle on). Saved only through Elementor's
 * document API (Document::save(): revision, post CSS and cache cleared,
 * post_content copy refreshed) — _elementor_data is never written directly.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Hooks\ElementorFaq;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class FaqElementorEditor
 */
class FaqElementorEditor {

	/** Our FAQ toggle on Elementor accordions. */
	const TOGGLE = 'rtrs_add_faq_schema';

	/**
	 * Whether Elementor (with its document API) is loaded.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->documents ) && method_exists( '\Elementor\Core\Base\Document', 'save' );
	}

	/**
	 * The post's element tree ([] when none).
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function elements( $post_id ) {
		$data     = get_post_meta( (int) $post_id, '_elementor_data', true );
		$elements = is_string( $data ) ? json_decode( $data, true ) : $data;

		return is_array( $elements ) ? $elements : [];
	}

	/**
	 * Accordions with our toggle on (any depth), in order.
	 *
	 * @param array $elements Element tree.
	 * @return array[] { widget_id, widget, pairs }
	 */
	public static function find( array $elements ) {
		$out  = [];
		$walk = static function ( array $list ) use ( &$walk, &$out ) {
			foreach ( $list as $el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}
				$type = $el['widgetType'] ?? '';
				if ( in_array( $type, [ 'accordion', 'nested-accordion' ], true ) && 'yes' === ( $el['settings'][ self::TOGGLE ] ?? '' ) ) {
					$out[] = [
						'widget_id' => (string) ( $el['id'] ?? '' ),
						'widget'    => $type,
						'pairs'     => self::pairs( $el ),
					];
				}
				if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					$walk( $el['elements'] );
				}
			}
		};
		$walk( $elements );

		return $out;
	}

	/**
	 * Question / answer pairs of an accordion widget.
	 *
	 * @param array $el Widget element.
	 * @return array[]
	 */
	public static function pairs( array $el ) {
		$pairs = [];
		$clean = static fn( $html ) => trim( (string) preg_replace( '/\s+/', ' ', wp_kses( (string) $html, [ 'a' => [ 'href' => [] ] ] ) ) );
		if ( 'accordion' === ( $el['widgetType'] ?? '' ) ) {
			foreach ( (array) ( $el['settings']['tabs'] ?? [] ) as $tab ) {
				if ( is_array( $tab ) && '' !== trim( wp_strip_all_tags( (string) ( $tab['tab_title'] ?? '' ) ) ) ) {
					$pairs[] = [ 'question' => Functions::html_to_text( (string) $tab['tab_title'], true ), 'answer' => $clean( $tab['tab_content'] ?? '' ) ];
				}
			}
			return $pairs;
		}
		$children = array_values( (array) ( $el['elements'] ?? [] ) );
		foreach ( array_values( (array) ( $el['settings']['items'] ?? [] ) ) as $i => $item ) {
			$title = is_array( $item ) ? Functions::html_to_text( (string) ( $item['item_title'] ?? '' ), true ) : '';
			if ( '' === $title ) {
				continue;
			}
			$answer = '';
			$child  = isset( $children[ $i ] ) && is_array( $children[ $i ] ) ? $children[ $i ] : [];
			array_walk_recursive(
				$child,
				static function ( $v, $k ) use ( &$answer ) {
					if ( 'editor' === $k && is_string( $v ) ) {
						$answer .= ' ' . $v;
					}
				}
			);
			$pairs[] = [ 'question' => $title, 'answer' => $clean( $answer ) ];
		}

		return $pairs;
	}

	/**
	 * Whether the installed Elementor has the Nested Accordion widget.
	 *
	 * @return bool
	 */
	public static function has_nested() {
		if ( ! class_exists( '\Elementor\Plugin' ) || empty( \Elementor\Plugin::$instance->widgets_manager ) ) {
			return false;
		}
		$experiments = isset( \Elementor\Plugin::$instance->experiments ) ? \Elementor\Plugin::$instance->experiments : null;
		if ( $experiments && method_exists( $experiments, 'is_feature_active' ) && ! $experiments->is_feature_active( 'nested-elements' ) ) {
			return false;
		}

		return null !== \Elementor\Plugin::$instance->widgets_manager->get_widget_types( 'nested-accordion' );
	}

	/**
	 * A new accordion widget for the pairs, with our toggle on.
	 *
	 * @param array[] $pairs  Normalised pairs.
	 * @param bool    $nested Nested Accordion (else classic Accordion).
	 * @return array Widget element.
	 */
	public static function build( array $pairs, $nested ) {
		if ( ! $nested ) {
			return [
				'id'         => ElementorFaq::generate_element_id(),
				'elType'     => 'widget',
				'widgetType' => 'accordion',
				'settings'   => [
					'tabs'      => self::tabs( $pairs ),
					self::TOGGLE => 'yes',
				],
				'elements'   => [],
			];
		}
		list( $items, $children ) = self::nested_items( $pairs );

		return [
			'id'         => ElementorFaq::generate_element_id(),
			'elType'     => 'widget',
			'widgetType' => 'nested-accordion',
			'settings'   => ElementorFaq::faq_accordion_settings( $items ),
			'elements'   => $children,
		];
	}

	/**
	 * The element tree with one accordion's items replaced (its other
	 * settings and every other element unchanged).
	 *
	 * @param array   $elements  Tree.
	 * @param string  $widget_id Widget ID.
	 * @param array[] $pairs     Pairs.
	 * @return array|null Null when the widget is not there.
	 */
	public static function with_items( array $elements, $widget_id, array $pairs ) {
		$found = false;
		$walk  = static function ( array $list ) use ( &$walk, &$found, $widget_id, $pairs ) {
			foreach ( $list as $k => $el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}
				if ( (string) ( $el['id'] ?? '' ) === (string) $widget_id && in_array( $el['widgetType'] ?? '', [ 'accordion', 'nested-accordion' ], true ) ) {
					if ( 'accordion' === $el['widgetType'] ) {
						$el['settings']['tabs'] = self::tabs( $pairs );
					} else {
						list( $items, $children ) = self::nested_items( $pairs );
						$el['settings']['items']  = $items;
						$el['elements']           = $children;
					}
					$list[ $k ] = $el;
					$found      = true;
					continue;
				}
				if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					$el['elements'] = $walk( $el['elements'] );
					$list[ $k ]     = $el;
				}
			}
			return $list;
		};
		$out = $walk( $elements );

		return $found ? $out : null;
	}

	/**
	 * The element tree without one element (undo of an added accordion).
	 *
	 * @param array  $elements Tree.
	 * @param string $id       Element ID.
	 * @return array|null
	 */
	public static function without( array $elements, $id ) {
		$found = false;
		$walk  = static function ( array $list ) use ( &$walk, &$found, $id ) {
			$out = [];
			foreach ( $list as $el ) {
				if ( is_array( $el ) && (string) ( $el['id'] ?? '' ) === (string) $id ) {
					$found = true;
					continue;
				}
				if ( is_array( $el ) && ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					$el['elements'] = $walk( $el['elements'] );
				}
				$out[] = $el;
			}
			return $out;
		};
		$out = $walk( $elements );

		return $found ? $out : null;
	}

	/**
	 * Heading widgets whose title is exactly the text: [ parent path, index ].
	 *
	 * @param array  $elements Tree.
	 * @param string $text     Heading text.
	 * @return array[] [ id of the heading ]
	 */
	public static function headings( array $elements, $text ) {
		$want = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ) ) );
		$out  = [];
		$walk = static function ( array $list ) use ( &$walk, &$out, $want ) {
			foreach ( $list as $el ) {
				if ( ! is_array( $el ) ) {
					continue;
				}
				if ( 'heading' === ( $el['widgetType'] ?? '' ) && '' !== $want && trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) ( $el['settings']['title'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) ) ) === $want ) {
					$out[] = (string) ( $el['id'] ?? '' );
				}
				if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					$walk( $el['elements'] );
				}
			}
		};
		$walk( $elements );

		return $out;
	}

	/**
	 * The tree with a widget added: after the element with $after_id (same
	 * parent), or at the end in a new container.
	 *
	 * @param array       $elements Tree.
	 * @param array       $widget   Widget.
	 * @param string|null $after_id Element to add after, null = end.
	 * @return array|null
	 */
	public static function with_added( array $elements, array $widget, $after_id = null ) {
		if ( null === $after_id ) {
			$elements[] = [
				'id'       => ElementorFaq::generate_element_id(),
				'elType'   => 'container',
				'settings' => [],
				'elements' => [ $widget ],
				'isInner'  => false,
			];
			return $elements;
		}
		$found = false;
		$walk  = static function ( array $list ) use ( &$walk, &$found, $widget, $after_id ) {
			$out = [];
			foreach ( $list as $el ) {
				if ( is_array( $el ) && ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
					$el['elements'] = $walk( $el['elements'] );
				}
				$out[] = $el;
				if ( is_array( $el ) && (string) ( $el['id'] ?? '' ) === (string) $after_id ) {
					$out[] = $widget;
					$found = true;
				}
			}
			return $out;
		};
		$out = $walk( $elements );

		return $found ? $out : null;
	}

	/**
	 * Save a tree through Elementor's document API.
	 *
	 * @param int   $post_id  Post ID.
	 * @param array $elements Tree.
	 * @return true|\WP_Error
	 */
	public static function save( $post_id, array $elements ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'rtrs_elementor_unavailable', __( 'This page is built with Elementor, but Elementor is not active: activate Elementor to change its FAQ.', 'review-schema' ), [ 'status' => 409 ] );
		}
		$document = \Elementor\Plugin::$instance->documents->get( (int) $post_id, false );
		if ( ! $document || ! method_exists( $document, 'save' ) ) {
			return new \WP_Error( 'rtrs_elementor_unavailable', __( 'Elementor cannot open this page for saving.', 'review-schema' ), [ 'status' => 409 ] );
		}
		if ( ! $document->save( [ 'elements' => $elements ] ) ) {
			return new \WP_Error( 'rtrs_elementor_save_failed', __( 'Elementor did not save the page.', 'review-schema' ), [ 'status' => 500 ] );
		}

		return true;
	}

	/**
	 * A plain-text question as Elementor title HTML (Elementor prints titles as
	 * HTML): & < > escaped, so "&lt;b&gt;" shows as typed, the same as the FAQ
	 * block and the saved FAQ (21, item 6).
	 *
	 * @param string $question Plain-text question.
	 * @return string
	 */
	private static function title_html( $question ) {
		return str_replace( [ '&', '<', '>' ], [ '&amp;', '&lt;', '&gt;' ], (string) $question );
	}

	/**
	 * Classic accordion tabs.
	 *
	 * @param array[] $pairs Pairs.
	 * @return array[]
	 */
	private static function tabs( array $pairs ) {
		$tabs = [];
		foreach ( $pairs as $pair ) {
			$tabs[] = [
				'_id'         => ElementorFaq::generate_element_id(),
				'tab_title'   => self::title_html( $pair['question'] ),
				'tab_content' => '<p>' . $pair['answer'] . '</p>',
			];
		}

		return $tabs;
	}

	/**
	 * Nested accordion items and their content containers.
	 *
	 * @param array[] $pairs Pairs.
	 * @return array{0:array,1:array}
	 */
	private static function nested_items( array $pairs ) {
		$items    = [];
		$children = [];
		foreach ( $pairs as $pair ) {
			$items[]    = [
				'item_title' => self::title_html( $pair['question'] ),
				'_id'        => ElementorFaq::generate_element_id(),
			];
			$children[] = [
				'id'       => ElementorFaq::generate_element_id(),
				'elType'   => 'container',
				'settings' => [],
				'elements' => [
					[
						'id'         => ElementorFaq::generate_element_id(),
						'elType'     => 'widget',
						'widgetType' => 'text-editor',
						'settings'   => [ 'editor' => '<p>' . $pair['answer'] . '</p>' ],
						'elements'   => [],
					],
				],
				'isInner'  => true,
			];
		}

		return [ $items, $children ];
	}
}
