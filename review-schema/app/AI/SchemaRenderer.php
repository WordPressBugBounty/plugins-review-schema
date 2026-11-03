<?php
/**
 * Schema Renderer - Outputs JSON-LD schema in the page head.
 *
 * Merges content-specific schemas (saved in post meta) with global schemas
 * (Organization, WebSite, WebPage, BreadcrumbList) built on-demand from
 * site settings at render time.
 *
 * @package Rtrs\AI
 * @since   1.0.0
 */

namespace Rtrs\AI;

use Rtrs\Helpers\Functions;
use Rtrs\Modules\Schema\Helpers\SchemaFns;
use Rtrs\Modules\Schema\Models\Schema;

defined( 'ABSPATH' ) || exit;

class SchemaRenderer {

	/**
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'wp_head', [ $this, 'render_schema' ], 1 );
		add_action( 'save_post', [ $this, 'clear_schema_cache' ] );
	}

	/**
	 * @return void
	 */
	public function render_schema() {
		if ( ! is_singular() ) {
			return;
		}

		if ( 'yes' !== AIInit::getSetting( 'ai_enabled', 'no' ) ) {
			return;
		}

		// Do not emit schema JSON-LD if the Schema module is disabled,
		// even when AI is enabled for FAQ content generation.
		if ( ! \Rtrs\Helpers\Functions::schema_enabled() ) {
			return;
		}

		$post_id = get_the_ID();

		if ( ! $post_id ) {
			return;
		}

		$supported = AIInit::getSupportedPostTypes();

		if ( ! in_array( get_post_type( $post_id ), $supported, true ) ) {
			return;
		}

		// Password-protected: drop content-derived text at render time only.
		$content_schemas = SchemaFns::redact_protected_content_schemas( $this->get_schemas( $post_id ), $post_id );

		if ( empty( $content_schemas ) ) {
			return;
		}

		// Build global schemas on-demand from current settings.
		$global_schemas = $this->build_global_schemas( $post_id, $content_schemas );

		// Merge content + global into a single @graph.
		$schemas = array_merge( $content_schemas, $global_schemas );
		$schemas = apply_filters( 'rtrs_ai_schema_before_render', $schemas, $post_id );

		// Last gate for password-protected posts, after every filter has run.
		$schemas = SchemaFns::omit_protected_content( $schemas, $post_id );

		// Last gate before encoding: Google rejects negative ratings outright, and
		// AI-generated ratings are not guaranteed to be in range.
		$schemas = SchemaFns::normalize_rating_values( $schemas );

		// BCP 47 inLanguage for every node, including AI output saved before
		// the generator normalized it (de-DE, not the WP locale de_DE).
		$schemas = SchemaFns::normalize_in_language( $schemas );

		// Saved AI schema generated before the author-privacy fix may carry a
		// login-revealing author archive url / @id. Only values with that exact
		// generated signature are rewritten, in the output only — the stored
		// _aise_schema_data and user-edited author values are left alone.
		$schemas = SchemaFns::sanitize_author_nodes( $schemas );

		$graph = [
			'@context' => 'https://schema.org',
			'@graph'   => $schemas,
		];

		// JSON_HEX_TAG encodes < and > as \u003C / \u003E, so text values
		// cannot open or close tags (e.g. "<!--<script") inside the script element.
		$json = wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_HEX_TAG );

		if ( $json ) {
			echo "\n" . '<!-- Generated using SchemaEngine AI (v' . esc_html( RTRS_VERSION ) . ') by RadiusTheme -->' . "\n";

			// Prevent "</script>" sequence from breaking out of the JSON-LD script tag.
			$json = str_replace( '</', '<\/', $json );

			printf(
				'<script type="application/ld+json">%s</script>' . "\n",
				$json // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $json is wp_json_encode()-produced JSON; HTML-escaping would break JSON-LD. The str_replace above neutralises </script> injection.
			);
		}
	}

	// -------------------------------------------------------------------------
	// Global schemas (built on-demand from settings + post data)
	// -------------------------------------------------------------------------

	/**
	 * Build global schema nodes from site settings and post data.
	 *
	 * @param  int   $post_id  Current post ID.
	 * @param  array $content_schemas  Content-specific schemas from post meta.
	 *
	 * @return array Array of global schema nodes.
	 */
	public function build_global_schemas( $post_id, $content_schemas = [] ) {
		$entity_data = AIInit::getEntityData();
		$site_url    = rtrim( home_url( '/' ), '/' );
		$permalink   = rtrim( get_permalink( $post_id ), '/' );
		$language    = SchemaFns::sanitize_bcp47_language( get_locale() );
		$entity_id   = $entity_data['entity_id'];

		$schema = new Schema();

		$globals = array_merge(
			$schema->site_schema(),
			[
				$schema->generate_breadcrumb_schema( $post_id ),
				$this->build_webpage_node( $post_id, $permalink, $site_url, $entity_id, $language, $content_schemas ),
			],
		);

		return $globals;
	}

	/**
	 * Build the WebPage node.
	 *
	 * @param  int    $post_id  Post ID.
	 * @param  string $permalink  Post permalink without trailing slash.
	 * @param  string $site_url  Site URL without trailing slash.
	 * @param  string $entity_id  Entity @id reference.
	 * @param  string $language  Site language locale.
	 * @param  array  $content_schemas  Content schemas (for mainEntity links).
	 *
	 * @return array WebPage schema node.
	 */
	private function build_webpage_node( $post_id, $permalink, $site_url, $entity_id, $language, $content_schemas ) {
		$page_type       = 'WebPage';
		$item_page_types = [ 'Product', 'ProductGroup', 'SoftwareApplication' ];
		foreach ( $content_schemas as $schema ) {
			$type = $schema['@type'] ?? '';
			if ( is_array( $type ) ? ! empty( array_intersect( $type, $item_page_types ) ) : in_array( $type, $item_page_types, true ) ) {
				$page_type = 'ItemPage';
				break;
			}
		}

		$node = [
			'@type'         => $page_type,
			'@id'           => trailingslashit( $permalink ) . '#webpage',
			'name'          => get_the_title( $post_id ),
			'url'           => get_permalink( $post_id ),
			'datePublished' => get_the_date( 'c', $post_id ),
			'dateModified'  => get_the_modified_date( 'c', $post_id ),
			'inLanguage'    => $language,
			'isPartOf'      => [ '@id' => $site_url . '/#website' ],
			'breadcrumb'    => [ '@id' => trailingslashit( $permalink ) . '#breadcrumb' ],
		];

		$schema_model          = new Schema( $post_id );
		$description         = $schema_model->get_page_description();
		if ( '' !== (string) $description ) {
			$node['description'] = $description;
		}

		// Link content schemas as mainEntity.
		$main_entities = [];
		foreach ( $content_schemas as $schema ) {
			if ( ! empty( $schema['@id'] ) ) {
				$main_entities[] = [ '@id' => $schema['@id'] ];
			}
		}
		// / The Producr Schema Will Hide so dont use it
		if ( ! empty( $main_entities ) ) {
			$node['mainEntity'] = count( $main_entities ) === 1
				? $main_entities[0]
				: $main_entities;
		}

		return $node;
	}

	// -------------------------------------------------------------------------
	// Content schemas from post meta
	// -------------------------------------------------------------------------

	/**
	 * @param  int $post_id
	 *
	 * @return array
	 */
	private function get_schemas( $post_id ) {
		$cache_key = "rtrs_ai_schemas_{$post_id}";
		$cached    = wp_cache_get( $cache_key, 'rtrs_ai' );

		if ( false !== $cached ) {
			return $cached;
		}

		$schema_data = AIInit::normalizeSchemaData( get_post_meta( $post_id, AIInit::META_KEY, true ) );

		if ( empty( $schema_data ) ) {
			return [];
		}

		wp_cache_set( $cache_key, $schema_data, 'rtrs_ai', HOUR_IN_SECONDS );

		return $schema_data;
	}

	/**
	 * @param  int $post_id
	 *
	 * @return void
	 */
	public function clear_schema_cache( $post_id ) {
		wp_cache_delete( "rtrs_ai_schemas_{$post_id}", 'rtrs_ai' );
	}
}
