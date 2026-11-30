<?php

namespace Rtrs\Controllers\Admin\Meta;

use Rtrs\Controllers\Admin\ProCompatibilityNotice;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\RawSchemaPolicy;
use Rtrs\Modules\Review\Helpers\ReviewFns;
use Rtrs\Modules\Schema\Admin\Meta\FaqPageMeta;
use Rtrs\Modules\Schema\Helpers\FaqSources;
use Rtrs\Modules\Schema\Helpers\SerpPreviewHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AddMetaBox {

	/**
	 * Nonce action of the post-editor metaboxes. Distinct from the review
	 * nonce (rtrs()->getNonceId()), which is printed on public pages.
	 */
	const NONCE_ACTION = 'rtrs_save_post_meta';

	/**
	 * Nonce field name of the post-editor metaboxes.
	 */
	const NONCE_FIELD = 'rtrs_post_meta_nonce';

	/**
	 * Hidden field of the FAQ Content tab (F1c): present only when the tab
	 * was printed and submitted, so the FAQ fields are saved only then.
	 */
	const FAQ_PRESENT_FIELD = 'rtrs_faq_fields_present';

	public function __construct() {
		// Actions.
		add_action( 'admin_head', [ $this, 'add_meta_boxes' ] );
		add_action( 'save_post', [ $this, 'save_meta_data' ], 10, 2 );
	}

	public function add_meta_boxes() {
		if ( Functions::is_edit_page() ) {
			global $post;
			$post_type = $post->post_type;
			if ( rtrs()->getPostType() === $post_type || 'rtrs_affiliate' === $post_type ) {
				return;
			}
			if ( Functions::isEnableReviewByPostType( $post_type ) || Functions::schema_enabled() || self::shows_analysis( $post_type ) ) {
				add_meta_box(
					'rtrs_meta',
					esc_html__( 'SchemaEngine AI Settings', 'review-schema' ),
					[ $this, 'rtrs_single_meta_settings' ],
					[ $post_type ],
					'normal',
					'low'
				);
			}
		}
	}

	/**
	 * Whether the metabox carries the SEO/AEO/GEO report for this post type
	 * (Analysis ON, post type analysed), independent of the Schema module.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function shows_analysis( $post_type ) {
		return \Rtrs\Helpers\ModuleSwitch::analysis_enabled() && in_array( $post_type, \Rtrs\AI\AIInit::getSupportedPostTypes(), true );
	}

	/**
	 * Whether the metabox carries the manual schema fields for a post type
	 * (Schema module on; the plugin's own post types get no schema metabox).
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function has_schema_fields( $post_type ) {
		return Functions::schema_enabled()
			&& rtrs()->getPostType() !== $post_type
			&& 'rtrs_affiliate' !== $post_type;
	}

	/**
	 * Whether the score area lives in the SchemaEngine AI panel for this post.
	 *
	 * True on the block editor for post types that get the SchemaEngine AI
	 * sidebar, and on the classic editor when the post gets the classic AI panel
	 * (AIInit::classic_panel_applies(); the panel hosts the Content Analysis
	 * report). The metabox then shows a "Show SEO Score" button instead of
	 * rendering and fetching its own report. Other screens (e.g. Schema module
	 * off, so no classic AI panel) keep the inline score area.
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return bool
	 */
	public static function uses_sidebar_report( $post ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $post instanceof \WP_Post || ! $screen ) {
			return false;
		}
		if ( ! $screen->is_block_editor() ) {
			return \Rtrs\AI\AIInit::classic_panel_applies( $post );
		}

		return use_block_editor_for_post( $post )
			&& in_array( $post->post_type, \Rtrs\AI\AIInit::getSupportedPostTypes(), true );
	}

	/**
	 * Schema-tab notice for a post with saved AI schema: says what the page
	 * prints. While the AI schema is live it takes priority over the manual
	 * schema, so the whole manual schema section is hidden (kept in the form,
	 * so saving the post keeps its values) and only this notice shows, as in
	 * 3.1.3. Carries every message so the metabox can switch them after an AI
	 * save or delete. Rendered hidden when the post has no saved AI schema.
	 *
	 * @param int  $post_id       Post ID.
	 * @param bool $has_ai_schema Whether the post has saved AI schema.
	 * @return string
	 */
	private static function ai_schema_notice( $post_id, $has_ai_schema ) {
		$output   = \Rtrs\AI\AiSchemaOutput::editor_data( $post_id );
		$messages = [
			'ai'        => __( 'AI schema is live. It\'s printed for this post. View, edit or delete it in the SchemaEngine AI panel. Your manual schema settings are kept but hidden while AI schema exists; delete the AI schema to use them again.', 'review-schema' ),
			'other'     => __( 'Saved AI schema isn’t printed for this post type. The manual or automatic schema is used instead, when set.', 'review-schema' ),
			'render_off' => __( 'Saved AI schema isn’t printed because “Render AI-generated Schema” is off in AI Settings. It is kept; the manual or automatic schema is used instead, when set.', 'review-schema' ),
		];
		$state    = isset( $messages[ $output['state'] ] ) ? $output['state'] : ( $output['renderAi'] ? 'other' : 'render_off' );

		$html  = '<div class="rtrs-ai-schema-notice' . ( $has_ai_schema ? '' : ' rtrs-hidden' ) . '" data-state="' . esc_attr( str_replace( '_', '-', $state ) ) . '" data-render-ai="' . ( $output['renderAi'] ? '1' : '0' ) . '"';
		foreach ( $messages as $key => $message ) {
			$html .= ' data-msg-' . esc_attr( str_replace( '_', '-', $key ) ) . '="' . esc_attr( $message ) . '"';
		}
		$html .= '>';
		$html .= '<span class="dashicons dashicons-info"></span>';
		$html .= '<div>';
		$html .= '<p class="rtrs-ai-schema-notice__msg">' . esc_html( $messages[ $state ] ) . '</p>';
		$html .= '</div>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * "Show SEO Score" button that opens the sidebar's score section. With
	 * SEO/AEO/GEO Analysis off the sidebar shows only Structured Data Health,
	 * so the button says "Show Schema Health".
	 *
	 * @param bool $analysis_on Whether SEO/AEO/GEO Analysis is shown.
	 * @return string HTML.
	 */
	private static function show_score_button( $analysis_on = true ) {
		return '<div class="rtrs-show-score">'
			. '<button type="button" class="rtrs-show-score__btn" data-rtrs-show-score="1">'
			. '<span class="dashicons dashicons-chart-area" aria-hidden="true"></span>'
			. ( $analysis_on ? esc_html__( 'Show SEO Score', 'review-schema' ) : esc_html__( 'Show Schema Health', 'review-schema' ) )
			. '</button></div>';
	}

	public function postType() {
		return apply_filters( 'rtrs_post_type', Functions::getPostTypes() );
	}

	public function rtrs_single_meta_settings( $post ) {

		$post = [
			'post' => $post,
		];
		self::nonce_field();
		$post_type = $post['post']->post_type;

		// auto select tab.
		$tab = get_post_meta( get_the_ID(), '_rtrs_sc_tab', true );

		if ( ! $tab ) {
			$tab = ( Functions::isEnableReviewByPostType( $post_type ) ) ? 'review' : 'schema';
		} else {
			if ( Functions::schema_enabled() && $tab == 'review' ) {
				$tab = 'schema';
			}
		}

		$is_classic_editor = ! use_block_editor_for_post( $post['post'] );
		$schema_on         = Functions::schema_enabled();
		$analysis_on       = self::shows_analysis( $post_type );
		// Block editor: the scores live in the sidebar — the metabox neither
		// renders nor fetches its own report (a button opens the sidebar instead).
		$sidebar_report    = ( $schema_on || $analysis_on ) && self::uses_sidebar_report( $post['post'] );
		// Schema off + Analysis on: the score tab holds only the score area.
		$score_only_tab    = ! $schema_on && $analysis_on && ! $sidebar_report;
		$ai_on             = 'yes' === \Rtrs\AI\AIInit::getSetting( 'ai_enabled', 'no' );

		// Schema off: its tabs are not rendered, so fall back to a tab that is.
		if ( ! $schema_on && in_array( $tab, [ 'schema', 'preview', 'serp', 'faqpage' ], true ) ) {
			$tab = $score_only_tab ? 'schema' : 'review';
		}
		if ( 'review' === $tab && $score_only_tab && ! Functions::isEnableReviewByPostType( $post_type ) ) {
			$tab = 'schema';
		}

		$review_tab  = ( $tab == 'review' ) ? 'active' : '';
		$schema_tab  = ( $tab == 'schema' ) ? 'active' : '';
		$preview_tab = ( $tab == 'preview' ) ? 'active' : '';
		$serp_tab    = ( $tab == 'serp' ) ? 'active' : '';
		$faqpage_tab = ( $tab == 'faqpage' ) ? 'active' : '';

		$html  = null;
		// Schema off: no schema tab to hold the button, so it leads the metabox.
		if ( $sidebar_report && ! $schema_on ) {
			$html .= self::show_score_button( $analysis_on );
		}
		$html .= '<div id="sc-tabs" class="rtrs-tab-container">';
		$html .= '<ul class="rtrs-tab-nav">';
		if ( Functions::isEnableReviewByPostType( $post_type ) ) {
			$html .= '<li class="' . esc_attr( $review_tab ) . '"><a href="#sc-review"><i class="dashicons dashicons-star-filled"></i>' . esc_html__( 'Review', 'review-schema' ) . '</a></li>';
		}
		if ( $is_classic_editor && $schema_on ) {
			$html .= '<li class="' . esc_attr( $faqpage_tab ) . '"><a href="#sc-faqpage"><i class="dashicons dashicons-format-chat"></i>' . esc_html__( 'FAQ Content', 'review-schema' ) . '</a></li>';
		}
		if ( $schema_on ) {
			$schema_label = $sidebar_report ? __( 'Schema', 'review-schema' ) : ( $analysis_on ? __( 'Schema and SEO Score', 'review-schema' ) : __( 'Schema and Schema Health', 'review-schema' ) );
			$html        .= '<li class="' . esc_attr( $schema_tab ) . '"><a href="#sc-schema"><i class="dashicons dashicons-editor-table"></i>' . esc_html( $schema_label ) . '</a></li>';
		} elseif ( $score_only_tab ) {
			$html .= '<li class="' . esc_attr( $schema_tab ) . '"><a href="#sc-schema"><i class="dashicons dashicons-chart-area"></i>' . esc_html__( 'SEO/AEO/GEO Score', 'review-schema' ) . '</a></li>';
		}
		if ( Functions::schema_enabled() ) {
			$html .= '<li class="' . esc_attr( $preview_tab ) . '"><a href="#sc-schema-preview"><i class="dashicons dashicons-editor-table"></i>' . esc_html__( 'Schema Preview', 'review-schema' ) . '</a></li>';
			$html .= '<li class="' . esc_attr( $serp_tab ) . '"><a href="#sc-serp"><i class="dashicons dashicons-search"></i>' . esc_html__( 'SERP', 'review-schema' ) . '</a></li>';
		}
		if ( Functions::schema_enabled() && 'yes' === \Rtrs\AI\AIInit::getSetting( 'ai_enabled', 'no' ) ) {
			$html .= '<li><a href="#sc-generate-ai">' . Functions::aiIconSvg( 17, 21 ) . esc_html__( 'Generate with AI', 'review-schema' ) . '</a></li>';
		}
		$html .= '</ul>';

		$review_tab    = ( 'review' === $tab ) ? 'display: block' : '';
		$schema_tab    = ( 'schema' === $tab ) ? 'display: block' : '';
		$preview_tab   = ( 'preview' === $tab ) ? 'display: block' : '';
		$serp_style    = ( 'serp' === $tab ) ? 'display: block' : '';
		$faqpage_style = ( 'faqpage' === $tab ) ? 'display: block' : '';

		$html .= '<input type="hidden" id="_rtrs_sc_tab" name="_rtrs_sc_tab" value="' . esc_attr( $tab ) . '" />';

		$html .= '<div id="sc-review" class="rtrs-tab-content" style="' . esc_attr( $review_tab ) . '">';
		if ( Functions::isEnableReviewByPostType( $post_type ) ) {
			$html .= rtrs()->render( 'metas.single.review', $post, true );
			$html .= rtrs()->render( 'metas.single.review-graph', $post, true );
		} else {
			$html .= '<div class="rtrs-preview-message"><p> <span class="dashicons dashicons-info"></span>' . esc_html__( 'Review Is Not Enabled.', 'review-schema' ) . '</p></div>';
		}
		$html .= '</div>';

		$has_ai_schema = \Rtrs\AI\AiSchemaOutput::has_ai_schema( $post['post']->ID );
		if ( $score_only_tab ) {
			// Schema off, Analysis on: the SEO/AEO/GEO report only.
			$html .= '<div id="sc-schema" class="rtrs-tab-content" style="' . esc_attr( $schema_tab ) . '">';
			$html .= '<div id="rtrs-schema-report" class="rtrs-schema-report"><div class="rtrs-schema-report__inner"></div></div>';
			$html .= '</div>';
		} elseif ( $schema_on ) {
			$html .= '<div id="sc-schema" class="rtrs-tab-content" style="' . esc_attr( $schema_tab ) . '">';
			$html .= self::ai_schema_notice( $post['post']->ID, $has_ai_schema );
			// Schema Report section: in the SchemaEngine AI panel (block sidebar or
			// classic AI metabox), so here only a button that opens it. Without an
			// AI panel it stays here (hidden when AI schema exists and AI is on).
			if ( $sidebar_report ) {
				$html .= self::show_score_button( $analysis_on );
			} else {
				$html .= '<div id="rtrs-schema-report" class="rtrs-schema-report' . ( $has_ai_schema && $ai_on ? ' rtrs-hidden' : '' ) . '">';
				$html .= '<div class="rtrs-schema-report__inner"></div>';
				$html .= '</div>';
			}

			// Manual schema section (Override and every manual field): hidden while
			// the AI schema is live, but kept in the form so a post save keeps
			// every value.
			$ai_live = $has_ai_schema && \Rtrs\AI\AiSchemaOutput::is_live( $post['post']->ID );
			$html   .= '<div class="rtrs-schema-fields' . ( $ai_live ? ' rtrs-ai-live' : '' ) . '">';
			$html .= rtrs()->render( 'metas.single.schema', $post, true );
			$html .= '</div>';
			$html .= '</div>';
		}

		if ( Functions::schema_enabled() ) {
			$html .= '<div id="sc-schema-preview" class="rtrs-tab-content" style="' . esc_attr( $preview_tab ) . '">';
			$html .= rtrs()->render( 'metas.single.schema-preview', $post, true );
			$html .= '</div>';
		}
		if ( Functions::schema_enabled() ) {
			if ( $is_classic_editor ) {
				$html .= '<div id="sc-faqpage" class="rtrs-tab-content" style="' . esc_attr( $faqpage_style ) . '">';
				$html .= rtrs()->render( 'metas.single.faqpage', $post, true );
				$html .= '</div>';
			}
		}
		if ( Functions::schema_enabled() ) {
			$html    .= '<div id="sc-serp" class="rtrs-tab-content" style="' . esc_attr( $serp_style ) . '">';
			$serpData = SerpPreviewHelper::extract( $post['post']->ID );
			$html    .= rtrs()->render( 'metas.single.serp-preview', compact( 'serpData' ), true );
			$html    .= '</div>';
		}
		if ( Functions::schema_enabled() && 'yes' === \Rtrs\AI\AIInit::getSetting( 'ai_enabled', 'no' ) ) {
			$html .= '<div id="sc-generate-ai" class="rtrs-tab-content">';
			$html .= '<div class="rtrs-ai-tab-message">';
			$html .= '<span class="dashicons dashicons-arrow-right-alt"></span>';
			$html .= '<p>' . esc_html__( 'Use the SchemaEngine AI panel in the right sidebar to auto-generate structured data for this post.', 'review-schema' ) . '</p>';
			$html .= '</div>';
			$html .= '</div>';
		}

		$html .= '</div>'; // wrap div
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is built with esc_attr/esc_html/wp_kses on dynamic parts.
		echo $html;
	}

	public function sanitize_field( $type, $value ) {
		$fValue = '';
		switch ( $type ) {
			case 'textarea':
				$fValue = isset( $value ) ? sanitize_textarea_field( $value ) : null;
				break;
			case 'text':
			case 'select':
			case 'tab':
			case 'radio-image':
				$fValue = isset( $value ) ? sanitize_text_field( $value ) : null;
				break;

			case 'url':
				$fValue = isset( $value ) ? esc_url_raw( $value ) : null;
				break;

			// A `multiple` select2 posts an array; a single one posts a string.
			case 'select2':
				if ( is_array( $value ) ) {
					$fValue = array_values( array_filter( array_map( 'sanitize_text_field', $value ) ) );
				} else {
					$fValue = isset( $value ) ? sanitize_text_field( $value ) : null;
				}
				break;

			case 'number':
			case 'switch':
			case 'checkbox':
			case 'image':
				$fValue = isset( $value ) ? absint( $value ) : null;
				break;

			case 'float':
				$fValue = isset( $value ) ? floatval( $value ) : null;
				// Numeric schema fields (price, ratings, fees, counts) are never
				// negative — clamp the minimum to 0 so a minus value can't be saved.
				if ( is_numeric( $fValue ) && $fValue < 0 ) {
					$fValue = 0;
				}
				break;

			case 'gallery':
				$fValue = isset( $value ) && is_array( $value ) ? array_map( 'absint', $value ) : null;
				break;

			case 'repeater':
				$fValue = isset( $value ) && is_array( $value ) ? array_map( 'sanitize_text_field', array_filter( $value ) ) : null;
				break;

			case 'color':
				$fValue = isset( $value ) ? sanitize_hex_color( $value ) : null;
				break;

			case 'style':
				$fValue = isset( $value ) ? array_map( 'sanitize_text_field', $value ) : null;
				break;

			default:
				$fValue = isset( $value ) ? sanitize_text_field( $value ) : null;
				break;
		}

		return $fValue;
	}

	/**
	 * Whether a submitted pagination type can be used on this install.
	 *
	 * @param mixed $value Sanitized pagination type.
	 * @return bool
	 */
	private function is_available_pagination_type( $value ) {
		$value = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		$types = ReviewFns::pagination_types();

		return is_array( $types ) && array_key_exists( $value, $types );
	}

	public function searchArray( $value, $key, $array ) {
		foreach ( $array as $k => $val ) {
			if ( ! empty( $val[ $key ] ) && $val[ $key ] == $value ) {
				return $k;
			}
		}

		return null;
	}

	/**
	 * Print the metabox nonce (admin edit screens only).
	 *
	 * @return void
	 */
	public static function nonce_field() {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
	}

	/**
	 * `save_post` handler: saves the metabox fields only for a real edit-screen
	 * submit of this post by a user who can edit it.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @return int|void
	 */
	public function save_meta_data( $post_id, $post ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return $post_id;
		}

		// Only someone who may edit this post may change it — checked before any input is read.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return $post_id;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce value, verified below.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return $post_id;
		}

		// Bind to the post being edited: a nested wp_insert_post() in the same
		// request must not receive this form's fields.
		$form_post_id = isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0;
		if ( (int) $post_id !== $form_post_id || ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
			return $post_id;
		}

		$this->save_fields( $post_id, $post );
	}

	/**
	 * Save the metabox fields of a post. Callers must have verified a nonce
	 * and `edit_post` on $post_id. Raw JSON fields (RawSchemaPolicy::FIELDS)
	 * are kept unchanged for users who may not write raw schema JSON.
	 *
	 * With $scope 'schema' (the metabox report's AJAX save, which posts only
	 * the Schema tab) only the Schema tab's fields are saved: fields of other
	 * tabs (Review, FAQ Content) and the remembered tab are not in that
	 * request and must be left unchanged, not reset.
	 *
	 * The FAQ fields (the saved FAQ, the product FAQ-tab switch and, through
	 * the saved FAQ, the mirror marker) are saved only when the FAQ Content
	 * tab's hidden field (FAQ_PRESENT_FIELD) is in the request (F1c).
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @param string   $scope   'all' (edit-screen save) or 'schema'.
	 * @return void
	 */
	public function save_fields( $post_id, $post, $scope = 'all' ) {
		$raw_allowed  = RawSchemaPolicy::can_edit( $post_id );
		$schema_only  = 'schema' === $scope;
		$schema_names = [];
		if ( $schema_only ) {
			foreach ( \Rtrs\Modules\Schema\Admin\Meta\SchemaMeta::getInstance()->sectionSchemaFields() as $schema_field ) {
				if ( ! empty( $schema_field['name'] ) ) {
					$schema_names[ $schema_field['name'] ] = true;
				}
			}
		}
		// F1c: the FAQ Content tab (printed in the classic editor only) sends this
		// field; the FAQ fields are saved only when the tab was submitted.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
		$faq_submitted = isset( $_POST[ self::FAQ_PRESENT_FIELD ] ) && is_string( $_POST[ self::FAQ_PRESENT_FIELD ] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST[ self::FAQ_PRESENT_FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
		$meta_options = null;
		if ( rtrs()->getPostType() == $post->post_type ) {
			$meta_options = Functions::post_type_rtrs_meta();
		} elseif ( 'rtrs_affiliate' == $post->post_type ) {
			$meta_options = Functions::affiliate_meta();
		} else {
			$meta_options    = Functions::single_page_meta_for_review_and_schema();
			$selected_schema = [];
			foreach ( $meta_options as $value ) {
				if ( in_array( ( $value['type'] ?? '' ), [ 'group', 'info' ], true ) ) {
					continue;
				}
				$selected_schema[] = $value;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
			if ( isset( $_POST['_rtrs_rich_snippet_cat'] ) && is_array( $_POST['_rtrs_rich_snippet_cat'] ) ) {
				$rtrs_cats = array_map( 'sanitize_text_field', wp_unslash( $_POST['_rtrs_rich_snippet_cat'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
				foreach ( $rtrs_cats as $value ) {
					$index = $this->searchArray( 'rtrs_' . $value . '_schema', 'name', $meta_options );
					if ( $index != null ) {
						$selected_schema[] = $meta_options[ $index ];
					}
				}
			}

			// Re-add FAQPage dedicated group (not part of rich snippet dropdown).
			$faqpage_index = $this->searchArray( FaqPageMeta::META_KEY, 'name', $meta_options );
			if ( $faqpage_index !== null ) {
				$selected_schema[] = $meta_options[ $faqpage_index ];
			}

			$meta_options = $selected_schema;
		}
		$skip_field_types = [ 'heading', 'auto-fill' ];
		foreach ( $meta_options as $field ) {
			if ( in_array( ( $field['type'] ?? '' ), $skip_field_types, true ) ) {
				continue;
			}
			if ( ! $raw_allowed && in_array( ( $field['name'] ?? '' ), RawSchemaPolicy::FIELDS, true ) ) {
				continue;
			}
			if ( $schema_only && ! isset( $schema_names[ $field['name'] ?? '' ] ) ) {
				continue;
			}
			// F1c: no FAQ Content tab in this request (block editor): the saved
			// FAQ, the product FAQ-tab switch and the mirror marker stay as they are.
			if ( ! $faq_submitted && in_array( ( $field['name'] ?? '' ), [ FaqPageMeta::META_KEY, FaqPageMeta::TAB_META_KEY ], true ) ) {
				continue;
			}
			if ( $field['type'] == 'group' ) {
				// escape pro field
				if ( $field['name'] != 'rating_criteria' ) {
					if ( isset( $field['is_pro'] ) && ! function_exists( 'rtrsp' ) ) {
						continue;
					}
				}
				// save group field
				$groupValue = [];
				// remove heading type from groups field.
				foreach ( $field['fields'] as $key => $single_meta ) {
					if ( in_array( ( $single_meta['type'] ?? '' ), $skip_field_types, true ) ) {
						unset( $field['fields'][ $key ] );
					}
				}
				// after remove heading type sort again.
				$field['fields'] = array_values( $field['fields'] );
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
				if ( isset( $_REQUEST[ $field['name'] ] ) && is_array( $_REQUEST[ $field['name'] ] ) ) {
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- Nested group values are sanitized per-field below via $this->sanitize_field(); nonce and edit_post verified by the callers.
					$rtrs_group_input = wp_unslash( $_REQUEST[ $field['name'] ] );
					foreach ( $rtrs_group_input as $key => $group_fields ) {
						$i = 0;
						foreach ( $group_fields as $group_key => $group_field ) {
							// if 1st nested group
							if ( $field['fields'][ $i ]['type'] == 'group' ) {
								foreach ( $group_field as $group_two_key => $group_two_field ) {
									foreach ( $group_two_field as $group_three_key => $group_three_field ) {
										$nested_index = array_search( $group_three_key, array_column( $field['fields'][ $i ]['fields'], 'name' ) );
										// if 2nd nested group
										if ( $field['fields'][ $i ]['fields'][ $nested_index ]['type'] == 'group' ) {
											foreach ( $group_three_field as $group_four_key => $group_four_field ) {
												foreach ( $group_four_field as $group_five_key => $group_five_field ) {
													$second_nested_index = array_search( $group_five_key, array_column( $field['fields'][ $i ]['fields'][ $nested_index ]['fields'], 'name' ) );
													$groupValue[ $key ][ $group_key ][ $group_two_key ][ $group_three_key ][ $group_four_key ][ $group_five_key ] = $this->sanitize_field( $field['fields'][ $i ]['fields'][ $nested_index ]['fields'][ $second_nested_index ]['type'], $group_five_field );
												}
											}
										} else {
											$groupValue[ $key ][ $group_key ][ $group_two_key ][ $group_three_key ] = $this->sanitize_field( $field['fields'][ $i ]['fields'][ $nested_index ]['type'], $group_three_field );
										}
									}
								}
							} else {
								$groupValue[ $key ][ $group_key ] = $this->sanitize_field( $field['fields'][ $i ]['type'], $group_field );
							}
							$i++;
						}
					}
				}

				// Filter out FAQ entries with empty question or answer.
				if ( $field['name'] === FaqPageMeta::META_KEY ) {
					$groupValue = array_filter(
						$groupValue,
						function ( $entry ) {
							return ! empty( trim( $entry['question'] ?? '' ) ) && ! empty( trim( $entry['answer'] ?? '' ) );
						}
					);
					$groupValue = array_values( $groupValue );
					// Saved in the saved-FAQ panel with other questions or answers: the
					// post's own saved FAQ, no longer a mirror of the FAQ block or
					// accordion (F1 D4). Unchanged text keeps the marker.
					if ( FaqSources::faq_text( FaqSources::meta_pairs( $post_id ) ) !== FaqSources::faq_text( $groupValue ) ) {
						FaqSources::set_mirror( $post_id, '' );
					}
				}

				update_post_meta( $post_id, $field['name'], $groupValue );
			} else {
				if ( isset( $field['multiple'] ) ) {
					if ( $field['multiple'] ) {
						delete_post_meta( $post_id, $field['name'] );
						// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
						$mValueA = isset( $_REQUEST[ $field['name'] ] ) && is_array( $_REQUEST[ $field['name'] ] ) ? array_map( 'sanitize_text_field', wp_unslash( $_REQUEST[ $field['name'] ] ) ) : [];
						if ( is_array( $mValueA ) && ! empty( $mValueA ) ) {
							foreach ( $mValueA as $item ) {
								add_post_meta( $post_id, $field['name'], trim( $item ) );
							}
						}
					}
				} else {
					// escape pro field (Pro absent, or outdated for this feature: value kept).
					if ( isset( $field['is_pro'] ) && ProCompatibilityNotice::is_pro_field_locked( $field['name'], $field['type'] ?? '' ) ) {
						continue;
					}
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
					if ( isset( $_REQUEST[ $field['name'] ] ) ) {
						// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- Sanitized via $this->sanitize_field() per-type below; nonce and edit_post verified by the callers.
						$rtrs_field_input = is_array( $_REQUEST[ $field['name'] ] ) ? wp_unslash( $_REQUEST[ $field['name'] ] ) : wp_unslash( $_REQUEST[ $field['name'] ] );
						$fValue           = $this->sanitize_field( $field['type'], $rtrs_field_input );
						// A pagination mode this install cannot run (Pro inactive or
						// outdated) is never stored; the saved value is kept as is.
						if ( 'pagination_type' === $field['name'] && ! $this->is_available_pagination_type( $fValue ) ) {
							continue;
						}
						update_post_meta( $post_id, $field['name'], $fValue );
					} elseif ( $field['type'] == 'switch' || $field['type'] == 'checkbox' ) {
						update_post_meta( $post_id, $field['name'], null );
					}
				}
			}
		}

		// Save current tab (edit-screen save only).
		if ( ! $schema_only ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- save_fields() runs only after its callers verified the nonce and edit_post (save_meta_data(), SchemaReportAjax::save_and_validate()).
			$sc_tab = isset( $_REQUEST['_rtrs_sc_tab'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_rtrs_sc_tab'] ) ) : '';
			update_post_meta( $post_id, '_rtrs_sc_tab', $sc_tab );
		}

		// Validate affiliate pricing: regular_price must be >= offer_price.
		if ( 'rtrs_affiliate' === $post->post_type ) {
			$regular_price = get_post_meta( $post_id, 'regular_price', true );
			$offer_price   = get_post_meta( $post_id, 'offer_price', true );

			if ( '' !== $regular_price && '' !== $offer_price && is_numeric( $regular_price ) && is_numeric( $offer_price ) ) {
				if ( floatval( $regular_price ) < floatval( $offer_price ) ) {
					// Swap the prices so regular is always >= offer.
					update_post_meta( $post_id, 'regular_price', $offer_price );
					update_post_meta( $post_id, 'offer_price', $regular_price );
					set_transient( 'rtrs_admin_notice', esc_html__( 'Regular Price cannot be less than Offer Price. The values have been swapped automatically.', 'review-schema' ), 30 );
				}
			}
		}

		// generate shortcode.
		if ( rtrs()->getPostType() == $post->post_type ) {
			Functions::generatorShortCodeCss( $post_id, 'review' );
		} elseif ( 'rtrs_affiliate' == $post->post_type ) {
			Functions::generatorShortCodeCss( $post_id, 'affiliate' );
		}
	} // end function
}
