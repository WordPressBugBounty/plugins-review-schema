<?php
/**
 * Content Extractor - Extracts structured content signals from WordPress posts/pages.
 *
 * Analyzes post content across 4 signal layers:
 * Primary (title, body, author), Secondary (custom fields, media),
 * Structural (FAQ patterns, steps), and Contextual (site info, breadcrumbs).
 *
 * @package Rtrs\AI
 * @since   1.0.0
 */

namespace Rtrs\AI;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Review\Helpers\ReviewFns;
use Rtrs\Modules\Schema\Helpers\SchemaFns;

defined( 'ABSPATH' ) || exit;

class ContentExtractor {

	/**
	 * Maximum word count for AI payload to optimize token usage.
	 *
	 * @var int
	 */
	const MAX_WORDS = 3000;

	/**
	 * Post object being analyzed.
	 *
	 * @var \WP_Post|null
	 */
	private $post;

	/**
	 * Set the post object for extraction.
	 *
	 * Used by Pro plugin to call extraction methods via filter hooks.
	 *
	 * @param \WP_Post $post The post object.
	 *
	 * @return void
	 */
	public function set_post( $post ) {
		// Password-protected: title and SEO meta only, never the body.
		$this->post = Functions::schema_safe_post( $post, true );
	}

	/**
	 * Extract all content signals from a given post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id The post ID to extract content from.
	 *
	 * @return array|\WP_Error Structured payload array or WP_Error on failure.
	 */
	public function extract( $post_id ) {
		// Password-protected: title and SEO meta only, never the body (see Functions::schema_safe_post()).
		$this->post = Functions::schema_safe_post( get_post( $post_id ), true );

		if ( ! $this->post ) {
			return new \WP_Error( 'invalid_post', __( 'Post not found.', 'review-schema' ) );
		}

		$payload = [
			'primary'    => $this->extract_primary_signals(),
			'secondary'  => $this->extract_secondary_signals(),
			'structural' => $this->extract_structural_signals(),
			'contextual' => $this->extract_contextual_signals(),
		];

		/**
		 * Filter the complete extraction payload before AI processing.
		 *
		 * @since 1.0.0
		 *
		 * @param array    $payload Extracted content payload.
		 * @param \WP_Post $post    The post object.
		 */
		return apply_filters( 'rtrs_ai_extraction_payload', $payload, $this->post );
	}

	/**
	 * Extract primary content signals (high priority).
	 *
	 * @since 1.0.0
	 *
	 * @return array Primary signal data.
	 */
	private function extract_primary_signals() {
		$author_id = $this->post->post_author;

		return [
			'title'          => get_the_title( $this->post ),
			'slug'           => $this->post->post_name,
			'body'           => $this->get_clean_body(),
			'excerpt'        => $this->get_excerpt(),
			'post_type'      => $this->post->post_type,
			// Privacy-safe author: no login-revealing name or archive url, and
			// no Gravatar URL (an email hash the schema does not need).
			'author'         => [
				'name' => SchemaFns::get_author_schema_name( $author_id ),
				'bio'  => get_the_author_meta( 'description', $author_id ),
				'url'  => SchemaFns::get_author_schema_url( $author_id ),
			],
			'publish_date'   => get_the_date( 'c', $this->post ),
			'modified_date'  => get_the_modified_date( 'c', $this->post ),
			'featured_image' => $this->get_featured_image_data(),
			'permalink'      => get_permalink( $this->post ),
		];
	}

	/**
	 * Extract secondary content signals (medium priority).
	 *
	 * @since 1.0.0
	 *
	 * @return array Secondary signal data.
	 */
	private function extract_secondary_signals() {
		$taxonomies = $this->get_post_type_taxonomies();

		$signals = [
			'categories'     => $this->get_term_names( $taxonomies['category'] ),
			'tags'           => $this->get_term_names( $taxonomies['tag'] ),
			'custom_fields'  => $this->get_relevant_custom_fields(),
			'comment_count'  => (int) $this->post->comment_count,
			'has_reviews'    => $this->detect_reviews(),
			'word_count'     => $this->count_body_words(),
			'embedded_media' => $this->extract_embedded_media(),
		];

		/**
		 * Product data extraction (WooCommerce/EDD).
		 * Delegated via filter so Pro can provide full product data.
		 * Free version defaults to null (no product data extraction).
		 */
		// An installed Pro older than the paired version still calls extraction
		// methods that now live in Pro; skip its product/course hooks.
		$pro_outdated = \Rtrs\Controllers\Admin\ProCompatibilityNotice::is_pro_outdated();

		$product_data = $pro_outdated ? null : apply_filters( 'rtrs_ai_extract_wc_product_data', null, $this->post );

		if ( $product_data ) {
			$signals['wc_product'] = $product_data;
		}

		$edd_data = $pro_outdated ? null : apply_filters( 'rtrs_ai_extract_edd_product_data', null, $this->post );

		if ( $edd_data ) {
			$signals['edd_product'] = $edd_data;
		}

		// RTCL Classified Listing rating data.
		if ( 'rtcl_listing' === $this->post->post_type ) {
			$rtcl_rating = $this->extract_rtcl_rating_data();
			if ( $rtcl_rating ) {
				$signals['rtcl_rating'] = $rtcl_rating;
			}
		}

		// Course data extraction — delegated to Pro via filter.
		$course_data = $pro_outdated ? null : apply_filters( 'rtrs_ai_extract_course_data', null, $this->post );

		if ( $course_data ) {
			$signals['tutor_course'] = $course_data;
		}

		/**
		 * FluentCart product data extraction.
		 * Delegated via filter so Pro can provide full product data.
		 * Free version defaults to null (no FluentCart data extraction).
		 */
		$fluentcart_data = apply_filters( 'rtrs_ai_extract_fluentcart_product_data', null, $this->post );

		if ( $fluentcart_data ) {
			$signals['fluentcart_product'] = $fluentcart_data;
		}

		/**
		 * SureCart product data extraction.
		 * Delegated via filter so Pro can provide full product data.
		 * Free version defaults to null (no SureCart data extraction).
		 */
		$surecart_data = apply_filters( 'rtrs_ai_extract_surecart_product_data', null, $this->post );

		if ( $surecart_data ) {
			$signals['surecart_product'] = $surecart_data;
		}

		// Review-schema plugin's own ratings for any post type with review enabled.
		if ( Functions::isEnableReviewByPostType( $this->post->post_type ) ) {
			$avg   = ReviewFns::getAvgRatings( $this->post->ID, true );
			$total = ReviewFns::getTotalRatings( $this->post->ID );

			if ( $avg && $total ) {
				$signals['review_rating'] = [
					'average_rating' => (float) $avg,
					'review_count'   => (int) $total,
					'rating_count'   => (int) $total,
				];
			}
		}

		return $signals;
	}

	/**
	 * Extract structural patterns from the content.
	 *
	 * @since 1.0.0
	 *
	 * @return array Structural signal data.
	 */
	private function extract_structural_signals() {
		$content = $this->post->post_content;

		return [
			'headings'            => $this->extract_heading_hierarchy( $content ),
			'faq_patterns'        => $this->detect_faq_patterns( $content ),
			'has_faq_block'       => $this->has_faq_block( $content ),
			'has_faq_meta'        => $this->has_faq_meta(),
			'howto_patterns'      => $this->detect_howto_patterns( $content ),
			'has_tables'          => (bool) preg_match( '/<table[\s>]/i', $content ),
			'has_ordered_list'    => (bool) preg_match( '/<ol[\s>]/i', $content ),
			'has_recipe_markers'  => $this->detect_recipe_markers( $content ),
			'has_event_markers'   => $this->detect_event_markers( $content ),
			'has_product_markers' => $this->detect_product_markers(),
			'internal_links'      => $this->count_internal_links( $content ),
			'external_links'      => $this->count_external_links( $content ),
		];
	}

	/**
	 * Extract contextual signals (site-wide data).
	 *
	 * @since 1.0.0
	 *
	 * @return array Contextual signal data.
	 */
	private function extract_contextual_signals() {
		$custom_logo_id = get_theme_mod( 'custom_logo' );

		return [
			'site_name'     => get_bloginfo( 'name' ),
			'site_url'      => home_url( '/' ),
			'site_logo'     => $custom_logo_id ? wp_get_attachment_image_url( $custom_logo_id, 'full' ) : '',
			'language'      => SchemaFns::sanitize_bcp47_language( get_locale() ), // BCP 47, so the AI copies de-DE, not de_DE.
			'breadcrumbs'   => $this->build_breadcrumbs(),
			'page_template' => get_page_template_slug( $this->post ) ?: 'default',
			'is_front_page' => ( (int) get_option( 'page_on_front' ) === $this->post->ID ),
		];
	}

	/**
	 * Word count of the post text: the same text and counter as the saved
	 * articleBody / wordCount (ArticleBodySync), so the AI signal, AI schema
	 * and automatic schema count alike (Unicode-aware, shortcodes left out,
	 * an Elementor post's rendered layout). 0 for a password-protected post
	 * (its body is never read).
	 *
	 * @return int
	 */
	private function count_body_words() {
		return Functions::count_words( ArticleBodySync::get_plain_text( $this->post, true ) );
	}

	/**
	 * Get cleaned post body content with HTML stripped and word count limited.
	 *
	 * @since 1.0.0
	 *
	 * @return string Cleaned body text.
	 */
	private function get_clean_body() {
		// Password-protected (any output mode): never render the body for the AI
		// provider (builder filters may ignore the emptied copy).
		if ( \Rtrs\Helpers\ProtectedPost::is_protected( $this->post ) ) {
			return '';
		}

		// Shared with ArticleBodySync so the_content renders once per request.
		$content = ArticleBodySync::get_plain_text( $this->post );

		$words = explode( ' ', $content );

		if ( count( $words ) > self::MAX_WORDS ) {
			$words   = array_slice( $words, 0, self::MAX_WORDS );
			$content = implode( ' ', $words ) . '...';
		}

		return $content;
	}

	/**
	 * Get the post excerpt or auto-generate from content.
	 *
	 * @since 1.0.0
	 *
	 * @return string Post excerpt.
	 */
	private function get_excerpt() {
		// Decode once, space block tags and <br>, then strip tags (an encoded tag never survives as markup).
		if ( $this->post->post_excerpt ) {
			return Functions::html_to_text( $this->post->post_excerpt, true );
		}

		return wp_trim_words( Functions::html_to_text( $this->post->post_content, true ), 55, "\u{2026}" );
	}

	/**
	 * Get featured image data including URL, alt text, and dimensions.
	 *
	 * @since 1.0.0
	 *
	 * @return array|null Image data array or null if no featured image.
	 */
	private function get_featured_image_data() {
		$thumbnail_id = get_post_thumbnail_id( $this->post );

		if ( ! $thumbnail_id ) {
			return null;
		}

		$image = wp_get_attachment_image_src( $thumbnail_id, 'full' );

		if ( ! $image ) {
			return null;
		}

		return [
			'url'    => $image[0],
			'width'  => $image[1],
			'height' => $image[2],
			'alt'    => get_post_meta( $thumbnail_id, '_wp_attachment_image_alt', true ),
		];
	}

	private function get_term_names( $taxonomy ) {
		if ( ! $taxonomy ) {
			return [];
		}

		$terms = get_the_terms( $this->post, $taxonomy );

		if ( ! $terms || is_wp_error( $terms ) ) {
			return [];
		}

		return wp_list_pluck( $terms, 'name' );
	}

	/**
	 * Get the primary category and tag taxonomy for the current post type.
	 *
	 * Falls back to 'category' / 'post_tag' for standard post types.
	 *
	 * @return array { category: string|null, tag: string|null }
	 */
	private function get_post_type_taxonomies() {
		$post_type  = $this->post->post_type;
		$taxonomies = get_object_taxonomies( $post_type, 'objects' );

		$category = null;
		$tag      = null;

		// Standard post types.
		if ( isset( $taxonomies['category'] ) ) {
			$category = 'category';
		}
		if ( isset( $taxonomies['post_tag'] ) ) {
			$tag = 'post_tag';
		}

		// For CPTs, find the first hierarchical (category-like) and non-hierarchical (tag-like).
		if ( ! $category || ! $tag ) {
			foreach ( $taxonomies as $tax ) {
				if ( ! $tax->public ) {
					continue;
				}
				if ( ! $category && $tax->hierarchical ) {
					$category = $tax->name;
				} elseif ( ! $tag && ! $tax->hierarchical ) {
					$tag = $tax->name;
				}

				if ( $category && $tag ) {
					break;
				}
			}
		}

		return [
			'category' => $category,
			'tag'      => $tag,
		];
	}

	private function get_relevant_custom_fields() {
		$all_meta = get_post_meta( $this->post->ID );
		$relevant = [];

		$skip_prefixes = [ '_', 'aise_', 'rank_math', 'yoast', '_elementor' ];
		$useful_keys   = [ 'price', 'rating', 'location', 'address', 'phone', 'email', 'duration', 'event_date', 'sku', 'brand' ];

		foreach ( $all_meta as $key => $values ) {
			$should_skip = false;

			foreach ( $skip_prefixes as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					$should_skip = true;
					break;
				}
			}

			if ( $should_skip ) {
				continue;
			}

			foreach ( $useful_keys as $useful ) {
				if ( false !== stripos( $key, $useful ) ) {
					$relevant[ $key ] = maybe_unserialize( $values[0] );
					break;
				}
			}
		}

		return $relevant;
	}

	private function detect_reviews() {
		$rating = get_post_meta( $this->post->ID, 'rating', true )
			?: get_post_meta( $this->post->ID, '_rating', true );

		if ( $rating ) {
			return true;
		}

		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $this->post->ID );

			if ( $product && $product->get_review_count() > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract rating data for RTCL Classified Listing posts.
	 *
	 * Checks two sources:
	 * 1. RTCL native ratings (stored in _rtcl_* post meta)
	 * 2. Review-schema plugin's own ratings (via ReviewFns)
	 *
	 * @return array|null Rating data or null if no ratings exist.
	 */
	private function extract_rtcl_rating_data() {
		$post_id = $this->post->ID;

		// Source 1: Review-schema plugin's own ratings.
		if ( Functions::isEnableReviewByPostType( $this->post->post_type ) ) {
			$avg   = ReviewFns::getAvgRatings( $post_id, true );
			$total = ReviewFns::getTotalRatings( $post_id );

			if ( $avg && $total ) {
				return [
					'average_rating' => (float) $avg,
					'review_count'   => (int) $total,
					'rating_count'   => (int) $total,
				];
			}
		} else {
			// Source 2: RTCL native ratings.
			$average_rating = (float) get_post_meta( $post_id, '_rtcl_average_rating', true );
			$review_count   = (int) get_post_meta( $post_id, '_rtcl_review_count', true );
			$rating_count   = get_post_meta( $post_id, '_rtcl_rating_count', true );
			$total_ratings  = is_array( $rating_count ) ? (int) array_sum( $rating_count ) : $review_count;

			if ( $average_rating > 0 && $review_count > 0 ) {
				return [
					'average_rating' => $average_rating,
					'review_count'   => $review_count,
					'rating_count'   => $total_ratings,
				];
			}
		}

		return null;
	}

	private function extract_embedded_media() {
		$content = $this->post->post_content;
		$media   = [];

		if ( preg_match_all( '/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]+)/i', $content, $matches ) ) {
			foreach ( $matches[1] as $vid_id ) {
				$media[] = [
					'type'     => 'video',
					'platform' => 'youtube',
					'url'      => "https://www.youtube.com/watch?v={$vid_id}",
				];
			}
		}

		if ( preg_match_all( '/vimeo\.com\/(\d+)/i', $content, $matches ) ) {
			foreach ( $matches[1] as $vid_id ) {
				$media[] = [
					'type'     => 'video',
					'platform' => 'vimeo',
					'url'      => "https://vimeo.com/{$vid_id}",
				];
			}
		}

		if ( preg_match_all( '/<audio[^>]*src=["\']([^"\']+)/i', $content, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				$media[] = [
					'type' => 'audio',
					'url'  => $url,
				];
			}
		}

		return $media;
	}

	private function extract_heading_hierarchy( $content ) {
		$headings = [];

		if ( preg_match_all( '/<h([2-6])[^>]*>(.*?)<\/h\1>/is', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$headings[] = [
					'level' => (int) $match[1],
					'text'  => wp_strip_all_tags( $match[2] ),
				];
			}
		}

		return $headings;
	}

	private function detect_faq_patterns( $content ) {
		$faqs = [];

		$pattern = '/<h[2-4][^>]*>(.*?(?:what|how|why|when|where|who|which|can|do|does|is|are|will|should|\?)[^<]*)<\/h[2-4]>\s*<p>(.*?)<\/p>/is';

		if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$faqs[] = [
					'question' => wp_strip_all_tags( $match[1] ),
					'answer'   => wp_strip_all_tags( $match[2] ),
				];
			}
		}

		return $faqs;
	}

	/**
	 * Check if the post content contains an rtrs/faq block with schema enabled.
	 *
	 * @param string $content Post content.
	 *
	 * @return bool
	 */
	private function has_faq_block( $content ) {
		// An enabled Divi / Elementor accordion emits FAQPage schema like the FAQ
		// block does; Yoast / Rank Math FAQ blocks are FAQ sources too (4b.2).
		if ( \Rtrs\Modules\Schema\Hooks\DiviFaq::has_divi_faq( $this->post->ID )
			|| \Rtrs\Modules\Schema\Hooks\ElementorFaq::has_elementor_faq( $this->post->ID )
			|| \Rtrs\Modules\Schema\Helpers\FaqSources::third_party_block_questions( $this->post->ID ) ) {
			return true;
		}

		$blocks = parse_blocks( $content );

		return $this->check_blocks_for_faq( $blocks );
	}

	/**
	 * Recursively check parsed blocks for rtrs/faq with enableSchema.
	 *
	 * @param array $blocks Parsed block array.
	 *
	 * @return bool
	 */
	/**
	 * Check if the post has existing FAQ data in the dedicated meta key.
	 *
	 * The _rtrs_faqpage_data meta stores FAQ Q&A pairs for the classic editor.
	 * When data exists, FAQPage schema is already handled by FaqPageFrontend.
	 *
	 * @return bool
	 */
	private function has_faq_meta() {
		$faq_data = get_post_meta( $this->post->ID, '_rtrs_faqpage_data', true );

		if ( empty( $faq_data ) || ! is_array( $faq_data ) ) {
			return false;
		}

		// Check that at least one entry has a non-empty question.
		foreach ( $faq_data as $item ) {
			if ( ! empty( $item['question'] ) ) {
				return true;
			}
		}

		return false;
	}

	private function check_blocks_for_faq( $blocks ) {
		foreach ( $blocks as $block ) {
			if ( 'rtrs/faq' === $block['blockName'] ) {
				$enable_schema = $block['attrs']['enableSchema'] ?? true;

				if ( $enable_schema ) {
					return true;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && 'rtrs/faq' !== $block['blockName'] ) {
				if ( $this->check_blocks_for_faq( $block['innerBlocks'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function detect_howto_patterns( $content ) {
		$steps = [];

		if ( preg_match_all( '/step\s*(\d+)\s*[:\-–]\s*(.+?)(?=step\s*\d+|$)/is', wp_strip_all_tags( $content ), $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$steps[] = [
					'position' => (int) $match[1],
					'text'     => trim( $match[2] ),
				];
			}
		}

		if ( empty( $steps ) && preg_match_all( '/<ol[^>]*>(.*?)<\/ol>/is', $content, $ol_matches ) ) {
			$pos = 1;

			foreach ( $ol_matches[1] as $ol_html ) {
				if ( preg_match_all( '/<li>(.*?)<\/li>/is', $ol_html, $li_matches ) ) {
					foreach ( $li_matches[1] as $item ) {
						$steps[] = [
							'position' => $pos++,
							'text'     => wp_strip_all_tags( $item ),
						];
					}
				}
			}
		}

		return $steps;
	}

	private function detect_recipe_markers( $content ) {
		$plain   = strtolower( wp_strip_all_tags( $content ) );
		$markers = [ 'ingredient', 'tablespoon', 'teaspoon', 'cup of', 'preheat', 'bake at', 'cook time', 'prep time', 'servings' ];

		$found = 0;

		foreach ( $markers as $marker ) {
			if ( false !== strpos( $plain, $marker ) ) {
				$found++;
			}
		}

		return $found >= 3;
	}

	private function detect_event_markers( $content ) {
		$plain   = strtolower( wp_strip_all_tags( $content ) );
		$markers = [ 'event date', 'start time', 'end time', 'venue', 'ticket', 'register', 'registration', 'rsvp', 'attend' ];

		$found = 0;

		foreach ( $markers as $marker ) {
			if ( false !== strpos( $plain, $marker ) ) {
				$found++;
			}
		}

		return $found >= 2;
	}

	private function detect_product_markers() {
		/** WooCommerce product. */
		if ( 'product' === $this->post->post_type ) {
			return true;
		}

		/** Easy Digital Downloads. */
		if ( 'download' === $this->post->post_type ) {
			return true;
		}

		/** FluentCart product. */
		if ( 'fluent-products' === $this->post->post_type ) {
			return true;
		}

		/** SureCart product. */
		if ( 'sc_product' === $this->post->post_type ) {
			return true;
		}

		$price = get_post_meta( $this->post->ID, 'price', true )
			?: get_post_meta( $this->post->ID, '_price', true )
			?: get_post_meta( $this->post->ID, 'edd_price', true );

		return ! empty( $price );
	}

	private function count_internal_links( $content ) {
		$home_url = home_url();
		$count    = 0;

		if ( preg_match_all( '/href=["\']([^"\']+)/i', $content, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				if ( 0 === strpos( $url, $home_url ) || 0 === strpos( $url, '/' ) ) {
					$count++;
				}
			}
		}

		return $count;
	}

	private function count_external_links( $content ) {
		$home_url = home_url();
		$count    = 0;

		if ( preg_match_all( '/href=["\']([^"\']+)/i', $content, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				if ( 0 === strpos( $url, 'http' ) && 0 !== strpos( $url, $home_url ) ) {
					$count++;
				}
			}
		}

		return $count;
	}

	private function build_breadcrumbs() {
		$crumbs = [
			[
				'name' => __( 'Home', 'review-schema' ),
				'url'  => home_url( '/' ),
			],
		];

		$post_type = $this->post->post_type;

		if ( 'product' === $post_type && function_exists( 'wc_get_page_id' ) ) {
			$crumbs = $this->build_product_breadcrumbs( $crumbs );
		} elseif ( 'page' === $post_type ) {
			$crumbs = $this->build_page_breadcrumbs( $crumbs );
		} elseif ( 'post' === $post_type ) {
			$crumbs = $this->build_post_breadcrumbs( $crumbs );
		} else {
			$crumbs = $this->build_cpt_breadcrumbs( $crumbs );
		}

		$crumbs[] = [
			'name' => get_the_title( $this->post ),
		];

		return $crumbs;
	}

	private function build_product_breadcrumbs( $crumbs ) {
		$shop_id = wc_get_page_id( 'shop' );

		if ( $shop_id > 0 ) {
			$crumbs[] = [
				'name' => get_the_title( $shop_id ),
				'url'  => get_permalink( $shop_id ),
			];
		}

		$terms = get_the_terms( $this->post->ID, 'product_cat' );

		if ( ! $terms || is_wp_error( $terms ) ) {
			return $crumbs;
		}

		$deepest   = $terms[0];
		$max_depth = 0;

		foreach ( $terms as $term ) {
			$ancestors = get_ancestors( $term->term_id, 'product_cat', 'taxonomy' );
			$depth     = count( $ancestors );

			if ( $depth > $max_depth ) {
				$max_depth = $depth;
				$deepest   = $term;
			}
		}

		$ancestors = get_ancestors( $deepest->term_id, 'product_cat', 'taxonomy' );
		$ancestors = array_reverse( $ancestors );

		foreach ( $ancestors as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'product_cat' );

			if ( $ancestor && ! is_wp_error( $ancestor ) ) {
				$crumbs[] = [
					'name' => $ancestor->name,
					'url'  => get_term_link( $ancestor ),
				];
			}
		}

		$crumbs[] = [
			'name' => $deepest->name,
			'url'  => get_term_link( $deepest ),
		];

		return $crumbs;
	}

	private function build_page_breadcrumbs( $crumbs ) {
		if ( ! $this->post->post_parent ) {
			return $crumbs;
		}

		$ancestors = get_post_ancestors( $this->post );
		$ancestors = array_reverse( $ancestors );

		foreach ( $ancestors as $ancestor_id ) {
			$crumbs[] = [
				'name' => get_the_title( $ancestor_id ),
				'url'  => get_permalink( $ancestor_id ),
			];
		}

		return $crumbs;
	}

	private function build_post_breadcrumbs( $crumbs ) {
		$categories = get_the_category( $this->post->ID );

		if ( empty( $categories ) ) {
			return $crumbs;
		}

		$deepest   = $categories[0];
		$max_depth = 0;

		foreach ( $categories as $cat ) {
			$ancestors = get_ancestors( $cat->term_id, 'category', 'taxonomy' );
			$depth     = count( $ancestors );

			if ( $depth > $max_depth ) {
				$max_depth = $depth;
				$deepest   = $cat;
			}
		}

		$ancestors = get_ancestors( $deepest->term_id, 'category', 'taxonomy' );
		$ancestors = array_reverse( $ancestors );

		foreach ( $ancestors as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'category' );

			if ( $ancestor && ! is_wp_error( $ancestor ) ) {
				$crumbs[] = [
					'name' => $ancestor->name,
					'url'  => get_category_link( $ancestor ),
				];
			}
		}

		$crumbs[] = [
			'name' => $deepest->name,
			'url'  => get_category_link( $deepest ),
		];

		return $crumbs;
	}

	private function build_cpt_breadcrumbs( $crumbs ) {
		$post_type     = $this->post->post_type;
		$post_type_obj = get_post_type_object( $post_type );

		if ( $post_type_obj && $post_type_obj->has_archive ) {
			$archive_url = get_post_type_archive_link( $post_type );

			if ( $archive_url ) {
				$crumbs[] = [
					'name' => $post_type_obj->labels->name ?? $post_type_obj->label,
					'url'  => $archive_url,
				];
			}
		}

		$taxonomy = $this->get_primary_taxonomy( $post_type );

		if ( ! $taxonomy ) {
			return $crumbs;
		}

		$terms = get_the_terms( $this->post->ID, $taxonomy );

		if ( ! $terms || is_wp_error( $terms ) ) {
			return $crumbs;
		}

		$deepest   = $terms[0];
		$max_depth = 0;

		foreach ( $terms as $term ) {
			$ancestors = get_ancestors( $term->term_id, $taxonomy, 'taxonomy' );
			$depth     = count( $ancestors );

			if ( $depth > $max_depth ) {
				$max_depth = $depth;
				$deepest   = $term;
			}
		}

		$ancestors = get_ancestors( $deepest->term_id, $taxonomy, 'taxonomy' );
		$ancestors = array_reverse( $ancestors );

		foreach ( $ancestors as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, $taxonomy );

			if ( $ancestor && ! is_wp_error( $ancestor ) ) {
				$crumbs[] = [
					'name' => $ancestor->name,
					'url'  => get_term_link( $ancestor ),
				];
			}
		}

		$crumbs[] = [
			'name' => $deepest->name,
			'url'  => get_term_link( $deepest ),
		];

		return $crumbs;
	}

	private function get_primary_taxonomy( $post_type ) {
		$taxonomies = get_object_taxonomies( $post_type, 'objects' );

		foreach ( $taxonomies as $tax ) {
			if ( $tax->public && $tax->hierarchical ) {
				return $tax->name;
			}
		}

		foreach ( $taxonomies as $tax ) {
			if ( $tax->public ) {
				return $tax->name;
			}
		}

		return null;
	}

	/**
	 * Build a compact summary payload for the classification step.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array|\WP_Error Compact payload or WP_Error.
	 */
	public function extract_for_classification( $post_id ) {
		// Password-protected: title and SEO meta only, never the body (see Functions::schema_safe_post()).
		$this->post = Functions::schema_safe_post( get_post( $post_id ), true );

		if ( ! $this->post ) {
			return new \WP_Error( 'invalid_post', __( 'Post not found.', 'review-schema' ) );
		}

		$taxonomies = $this->get_post_type_taxonomies();

		return [
			'title'         => get_the_title( $this->post ),
			'post_type'     => $this->post->post_type,
			'excerpt'       => $this->get_excerpt(),
			'categories'    => $this->get_term_names( $taxonomies['category'] ),
			'headings'      => $this->extract_heading_hierarchy( $this->post->post_content ),
			'has_faq'       => ! empty( $this->detect_faq_patterns( $this->post->post_content ) ),
			'has_faq_block' => $this->has_faq_block( $this->post->post_content ),
			'has_howto'     => ! empty( $this->detect_howto_patterns( $this->post->post_content ) ),
			'has_recipe'    => $this->detect_recipe_markers( $this->post->post_content ),
			'has_event'     => $this->detect_event_markers( $this->post->post_content ),
			'has_product'   => $this->detect_product_markers(),
			'has_video'     => ! empty( $this->extract_embedded_media() ),
			'word_count'    => $this->count_body_words(),
		];
	}
}
