<?php
/**
 * Copy meta descriptions and focus keywords from an integrated SEO plugin into
 * SchemaEngine AI's own fields, and keep copied descriptions in sync.
 *
 * SchemaEngine AI is authoritative for the meta description when an integrated
 * SEO plugin is running (SeoMeta::description_owner()), so posts that only have
 * a description in that plugin get it copied into `_rtrs_seo_desc`. Rules:
 *
 * - a copied description follows later changes of the plugin's description
 *   while it is still demonstrably the copy: it equals the value recorded in
 *   the `_rtrs_seo_desc_synced` marker, for the same plugin. A cleared plugin
 *   description removes such a copy and its marker;
 * - a description that differs from the marker (edited after the copy, or
 *   saved by Pro's apply) is never overwritten, and the marker is released;
 * - a description without a marker (saved before the marker existed) is
 *   adopted as a copy only when it equals the plugin's current description and
 *   that description has no template variables; otherwise it is left alone;
 * - the copy is the plugin's rendered description (template variables
 *   replaced through the plugin's own API), never the raw template;
 * - the SEO plugin's own data is only read, never changed or deleted;
 * - the focus keyword is copied into `_rtrs_focus_keyword` only when that is
 *   empty, from the plugin's own keyword field (SeoMeta::get_focus_keyword());
 * - revisions, autosaves and unsupported post types are skipped;
 * - running it again changes nothing (idempotent).
 *
 * Syncing does not change who owns the meta description: with "Another plugin
 * or my theme" selected the copy is kept up to date but not output.
 *
 * When: existing posts by a background WP-Cron batch started from the admin
 * whenever the integrated plugin or the migration version changes (never on
 * frontend requests); later edits when the plugin's description or keyword
 * field is added, updated or deleted, and on save_post. AIOSEO v4 keeps its
 * description in its own table, which these meta hooks do not see: its changes
 * sync on save_post and the batch.
 *
 * @package Rtrs\Modules\Seo\Helpers
 */

namespace Rtrs\Modules\Seo\Helpers;

use Rtrs\AI\AIInit;
use Rtrs\Helpers\ModuleSwitch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SeoMetaMigration
 */
class SeoMetaMigration {

	/**
	 * Option tracking the batch: [ plugin => slug, version => int, last_id => int, done => bool ].
	 */
	const STATE_OPTION = 'rtrs_seo_meta_migration';

	/**
	 * Batch version. A state saved by an older version restarts the batch, so
	 * existing copies get their sync marker.
	 */
	const VERSION = 2;

	/**
	 * WP-Cron hook of one batch.
	 */
	const CRON_HOOK = 'rtrs_seo_meta_migration_batch';

	/**
	 * Posts per batch.
	 */
	const BATCH_SIZE = 50;

	/**
	 * Own description and focus keyword meta keys.
	 */
	const DESC_KEY    = '_rtrs_seo_desc';
	const KEYWORD_KEY = '_rtrs_focus_keyword';

	/**
	 * Sync marker of the description: [ plugin => slug, value => last synced
	 * description ]. An empty plugin means released: the description is the
	 * user's and is never synced or adopted. No marker means not yet known.
	 */
	const SYNC_KEY = '_rtrs_seo_desc_synced';

	/**
	 * Plugin meta keys holding the focus keyword, watched for later edits.
	 *
	 * @var array<string,string>
	 */
	const KEYWORD_META = [
		'yoast'     => '_yoast_wpseo_focuskw',
		'rank_math' => 'rank_math_focus_keyword',
		'aioseo'    => '_aioseo_keyphrases',
		'seopress'  => '_seopress_analysis_target_kw',
	];

	/**
	 * Set while this class writes its own meta (re-entrancy guard).
	 *
	 * @var bool
	 */
	private static $writing = false;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', [ __CLASS__, 'maybe_schedule' ] );
		add_action( self::CRON_HOOK, [ __CLASS__, 'run_batch' ] );
		add_action( 'save_post', [ __CLASS__, 'on_save_post' ], 99 );
		add_action( 'update_post_meta', [ __CLASS__, 'before_plugin_meta_update' ], 10, 3 );
		add_action( 'added_post_meta', [ __CLASS__, 'on_plugin_meta_added' ], 10, 3 );
		add_action( 'updated_post_meta', [ __CLASS__, 'on_plugin_meta' ], 10, 3 );
		add_action( 'deleted_post_meta', [ __CLASS__, 'on_plugin_meta' ], 10, 3 );
	}

	/**
	 * The running integrated SEO plugin, or ''.
	 *
	 * @return string
	 */
	public static function source_plugin() {
		$plugin = SeoMeta::active_seo_plugin();

		return in_array( $plugin, SeoMeta::INTEGRATED, true ) ? $plugin : '';
	}

	/**
	 * Copy or sync the description, and copy the focus keyword when SchemaEngine AI's is empty.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $adopt   Whether a description without a marker may be adopted as a copy.
	 * @return array{ description: bool, keyword: bool } What was written.
	 */
	public static function migrate_post( $post_id, $adopt = true ) {
		$copied  = [
			'description' => false,
			'keyword'     => false,
		];
		$plugin  = self::source_plugin();
		$post_id = absint( $post_id );

		if ( '' === $plugin || ! self::is_supported_post( $post_id ) ) {
			return $copied;
		}

		try {
			$copied['description'] = self::sync_description( $post_id, $plugin, $adopt );

			if ( self::is_empty( get_post_meta( $post_id, self::KEYWORD_KEY, true ) ) ) {
				// With the plugin running, this reads only the plugin's own keyword field.
				$keyword = sanitize_text_field( (string) SeoMeta::get_focus_keyword( $post_id ) );
				if ( '' !== $keyword ) {
					$copied['keyword'] = (bool) update_post_meta( $post_id, self::KEYWORD_KEY, $keyword );
				}
			}
		} catch ( \Throwable $e ) {
			// Leave everything as it is; the next run retries.
			return $copied;
		}

		return $copied;
	}

	/**
	 * Apply the ownership rules to one post's description.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $plugin  Running integrated plugin slug.
	 * @param bool   $adopt   Whether a description without a marker may be adopted.
	 * @return bool Whether the description itself was written or removed.
	 */
	private static function sync_description( $post_id, $plugin, $adopt ) {
		$raw      = SeoMeta::plugin_description( $post_id, $plugin );
		$external = self::rendered_description( $post_id, $plugin, $raw );
		if ( null === $external ) {
			return false; // Template the plugin could not render: change nothing.
		}

		$own    = get_post_meta( $post_id, self::DESC_KEY, true );
		$own    = is_string( $own ) ? $own : '';
		$marker = self::marker( $post_id );

		// Nothing in SchemaEngine AI: copy the plugin's description.
		if ( self::is_empty( $own ) ) {
			if ( '' === $external ) {
				if ( null !== $marker && $plugin === $marker['plugin'] ) {
					self::delete( $post_id, self::SYNC_KEY ); // Nothing left to track.
				}
				return false;
			}
			if ( ! self::write( $post_id, self::DESC_KEY, $external ) ) {
				return false;
			}
			self::write( $post_id, self::SYNC_KEY, self::marker_value( $plugin, $external ) );
			return true;
		}

		// A copy synced from this plugin.
		if ( null !== $marker && $plugin === $marker['plugin'] ) {
			if ( ! self::same( $own, $marker['value'] ) ) {
				self::release( $post_id ); // Edited after the copy: the user's now.
				return false;
			}
			if ( '' === $external ) {
				if ( ! empty( $marker['mirrored'] ) ) {
					// D11.12: after an approved save to both fields, an emptied box is
					// not followed: our description stays (printed); a new text typed
					// in the box later is followed again.
					return false;
				}
				// Plugin description cleared: drop the copy so the plugin's output applies.
				if ( ! self::delete( $post_id, self::DESC_KEY ) ) {
					return false;
				}
				self::delete( $post_id, self::SYNC_KEY );
				return true;
			}
			if ( self::same( $own, $external ) ) {
				return false;
			}
			if ( ! self::write( $post_id, self::DESC_KEY, $external ) ) {
				return false;
			}
			self::write( $post_id, self::SYNC_KEY, self::marker_value( $plugin, $external, ! empty( $marker['mirrored'] ) ) );
			return true;
		}

		// No marker, or another plugin's: adopt only a provable, untemplated copy.
		// A released marker (the user's description) is never adopted.
		$adoptable = null === $marker || '' !== $marker['plugin'];
		if ( $adopt && $adoptable && '' !== $external && ! self::has_template( $plugin, $raw ) && self::same( $own, $external ) ) {
			self::write( $post_id, self::SYNC_KEY, self::marker_value( $plugin, $own ) );
		}

		return false;
	}

	/**
	 * Release a description from syncing: it is the user's from now on.
	 *
	 * Called when SchemaEngine AI's description is saved as a user-approved value
	 * (Pro's apply), so it never starts following the SEO plugin, even when it
	 * equals the plugin's description.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function release( $post_id ) {
		$post_id = absint( $post_id );
		if ( $post_id ) {
			self::write( $post_id, self::SYNC_KEY, self::marker_value( '', '' ) );
		}
	}

	/**
	 * After an approved save that wrote the same description to SchemaEngine AI's
	 * field and to the running integrated plugin's own field (Pro's mirror):
	 * track it as a copy of the plugin's description, so a later edit in the
	 * plugin's box is followed (sync_description()) instead of being hidden by
	 * our field. When the two differ (e.g. the plugin's field holds a template),
	 * the description is released instead: the user's own, as before.
	 *
	 * @param int $post_id Post ID.
	 * @return bool Whether it now follows the plugin's field.
	 */
	public static function follow_plugin( $post_id ) {
		$post_id = absint( $post_id );
		$plugin  = self::source_plugin();
		if ( ! $post_id || '' === $plugin ) {
			return false;
		}
		$own      = get_post_meta( $post_id, self::DESC_KEY, true );
		$raw      = SeoMeta::plugin_description( $post_id, $plugin );
		$external = self::rendered_description( $post_id, $plugin, $raw );
		if ( ! is_string( $own ) || self::is_empty( $own ) || null === $external || ! self::same( $own, $external ) ) {
			self::release( $post_id );
			return false;
		}

		return self::write( $post_id, self::SYNC_KEY, self::marker_value( $plugin, $own, true ) );
	}

	/**
	 * Restart the batch from the first post (SEO Metadata Management turned back on):
	 * plugin changes made while it was off are caught up. The H1 rules keep
	 * this safe — only demonstrable copies are updated.
	 *
	 * @return void
	 */
	public static function restart() {
		$plugin = self::source_plugin();
		if ( '' === $plugin ) {
			return;
		}

		update_option(
			self::STATE_OPTION,
			[
				'plugin'  => $plugin,
				'version' => self::VERSION,
				'last_id' => 0,
				'done'    => false,
			],
			false
		);
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_HOOK );
		}
	}

	/**
	 * Whether SchemaEngine AI's description is a synced copy the plugin has
	 * changed since (read-only; nothing is written).
	 *
	 * True when the marker belongs to the active plugin, the stored description
	 * still equals the marker's value and the plugin's current rendered
	 * description differs from it. Templates the plugin cannot render here
	 * (Rank Math) are never synced, so they are never stale. Cached per request.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_stale_copy( $post_id ) {
		static $cache = [];

		$post_id = absint( $post_id );
		$plugin  = self::source_plugin();
		$marker  = '' !== $plugin ? self::marker( $post_id ) : null;
		if ( null === $marker || $plugin !== $marker['plugin'] ) {
			return false;
		}
		$own = get_post_meta( $post_id, self::DESC_KEY, true );
		if ( ! is_string( $own ) || ! self::same( $own, $marker['value'] ) ) {
			return false;
		}

		// The plugin's rendered description is the costly read: cache it per
		// post and synced value, so a re-sync in the same request is seen.
		$key = $post_id . '|' . md5( $plugin . '|' . $marker['value'] . '|' . ( empty( $marker['mirrored'] ) ? '' : 'm' ) );
		if ( ! isset( $cache[ $key ] ) ) {
			$external = self::rendered_description( $post_id, $plugin, SeoMeta::plugin_description( $post_id, $plugin ) );
			// D11.12: after an approved save to both fields, an emptied box keeps ours printed.
			$cache[ $key ] = null !== $external && ! self::same( $external, $marker['value'] ) && ! ( '' === $external && ! empty( $marker['mirrored'] ) );
		}

		return $cache[ $key ];
	}

	/**
	 * Start (or restart) the batch when the integrated plugin or the version is new. Admin only.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		$plugin = self::source_plugin();
		// admin_init also runs for anonymous admin-ajax/admin-post requests.
		if ( '' === $plugin || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$state = get_option( self::STATE_OPTION, [] );
		if ( ! self::is_current_state( $state, $plugin ) ) {
			$state = [
				'plugin'  => $plugin,
				'version' => self::VERSION,
				'last_id' => 0,
				'done'    => false,
			];
			update_option( self::STATE_OPTION, $state, false );
		}

		if ( empty( $state['done'] ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_HOOK );
		}
	}

	/**
	 * Migrate the next batch of posts; reschedule until all are done.
	 *
	 * @return int Posts examined.
	 */
	public static function run_batch() {
		// An event queued before SEO Metadata Management was turned off does nothing.
		if ( ! ModuleSwitch::features_enabled() ) {
			return 0;
		}
		$plugin = self::source_plugin();
		$state  = get_option( self::STATE_OPTION, [] );
		if ( '' === $plugin || ! self::is_current_state( $state, $plugin ) || ! empty( $state['done'] ) ) {
			return 0;
		}

		global $wpdb;
		$types = AIInit::getSupportedPostTypes();
		if ( ! $types ) {
			$state['done'] = true;
			update_option( self::STATE_OPTION, $state, false );
			return 0;
		}

		$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the IN list is a fixed run of %s placeholders built above; every value is passed to prepare().
				"SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ($in) AND post_status NOT IN ('trash','auto-draft','inherit') ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list is a fixed run of %s placeholders built above; every value is passed to prepare().
				array_merge( [ (int) $state['last_id'] ], $types, [ self::BATCH_SIZE ] )
			)
		);

		foreach ( $ids as $id ) {
			self::migrate_post( (int) $id );
			$state['last_id'] = (int) $id;
		}

		if ( count( $ids ) < self::BATCH_SIZE ) {
			$state['done'] = true;
		}
		update_option( self::STATE_OPTION, $state, false );

		if ( empty( $state['done'] ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		return count( $ids );
	}

	/**
	 * Later edits: sync after a post is saved (the plugin may save its fields on save_post).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_save_post( $post_id ) {
		self::migrate_post( $post_id );
	}

	/**
	 * Timing bridge, before the plugin's description meta is updated.
	 *
	 * The old plugin value is still stored here. A description without a marker
	 * that equals it (and has no template variables) is a provable copy: adopt it
	 * now, so the update that follows (on_plugin_meta) syncs it even when the
	 * batch has not reached the post yet.
	 *
	 * @param int    $meta_id  Meta ID (unused).
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public static function before_plugin_meta_update( $meta_id, $post_id, $meta_key ) {
		$plugin = self::source_plugin();
		if ( self::$writing || '' === $plugin || SeoMeta::SUPPORTED[ $plugin ][1] !== $meta_key || ! self::is_supported_post( $post_id ) ) {
			return;
		}

		$marker = self::marker( $post_id );
		if ( null !== $marker && ( '' === $marker['plugin'] || $plugin === $marker['plugin'] ) ) {
			return; // Released, or already tracked.
		}

		$own = get_post_meta( $post_id, self::DESC_KEY, true );
		$old = get_post_meta( $post_id, $meta_key, true );
		if ( self::is_empty( $own ) || self::is_empty( $old ) || self::has_template( $plugin, $old ) ) {
			return;
		}

		if ( self::same( $own, $old ) ) {
			self::write( $post_id, self::SYNC_KEY, self::marker_value( $plugin, $own ) );
		}
	}

	/**
	 * Later edits: the plugin's description or keyword field was added. There is
	 * no previous value, so nothing is adopted here.
	 *
	 * @param int    $meta_id  Meta ID (unused).
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return void
	 */
	public static function on_plugin_meta_added( $meta_id, $post_id, $meta_key ) {
		if ( self::is_plugin_key( $meta_key ) ) {
			self::migrate_post( $post_id, false );
		}
	}

	/**
	 * Later edits: the plugin's description or keyword field was updated or deleted.
	 *
	 * @param int|int[] $meta_id  Meta ID(s) (unused).
	 * @param int       $post_id  Post ID.
	 * @param string    $meta_key Meta key.
	 * @return void
	 */
	public static function on_plugin_meta( $meta_id, $post_id, $meta_key ) {
		if ( self::is_plugin_key( $meta_key ) ) {
			self::migrate_post( $post_id );
		}
	}

	/**
	 * Whether a meta key is the running plugin's description or keyword field.
	 *
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	private static function is_plugin_key( $meta_key ) {
		$plugin = self::source_plugin();
		if ( self::$writing || '' === $plugin ) {
			return false;
		}

		return SeoMeta::SUPPORTED[ $plugin ][1] === $meta_key || ( self::KEYWORD_META[ $plugin ] ?? '' ) === $meta_key;
	}

	/**
	 * Whether a post is one this class syncs (not a revision/autosave, supported type).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_supported_post( $post_id ) {
		$post = $post_id ? get_post( (int) $post_id ) : null;

		return $post instanceof \WP_Post && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post )
			&& in_array( $post->post_type, AIInit::getSupportedPostTypes(), true );
	}

	/**
	 * Whether the saved batch state is for this plugin and the current version.
	 *
	 * @param mixed  $state  Saved state.
	 * @param string $plugin Running integrated plugin slug.
	 * @return bool
	 */
	private static function is_current_state( $state, $plugin ) {
		return is_array( $state ) && ( $state['plugin'] ?? '' ) === $plugin && (int) ( $state['version'] ?? 1 ) >= self::VERSION;
	}

	/**
	 * The plugin's description as it renders, sanitized like the copy, or null.
	 *
	 * Template variables are replaced through the plugin's own API for the post:
	 * Yoast wpseo_replace_vars(), AIOSEO aioseo()->tags->replaceTags(), SEOPress
	 * its ContextPage + TagsToString services. Rank Math is not rendered: its
	 * replacer only has variables after its own admin-screen or frontend setup
	 * and otherwise strips them all, so a save, REST or cron context would get
	 * an empty value. Null when the value has variables and cannot be rendered
	 * (or renders to nothing or leaves variables behind): such a value is not
	 * synced.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $plugin  Integrated plugin slug.
	 * @param string $raw     The plugin's stored description.
	 * @return string|null
	 */
	private static function rendered_description( $post_id, $plugin, $raw ) {
		if ( '' === $raw || ! self::has_template( $plugin, $raw ) ) {
			return sanitize_textarea_field( $raw );
		}

		$rendered = null;
		try {
			$post = get_post( $post_id );
			if ( 'yoast' === $plugin && function_exists( 'wpseo_replace_vars' ) ) {
				$rendered = wpseo_replace_vars( $raw, $post );
			} elseif ( 'aioseo' === $plugin && function_exists( 'aioseo' ) && isset( aioseo()->tags ) && is_callable( [ aioseo()->tags, 'replaceTags' ] ) ) {
				$rendered = aioseo()->tags->replaceTags( $raw, $post_id );
			} elseif ( 'seopress' === $plugin && function_exists( 'seopress_get_service' ) ) {
				$context  = seopress_get_service( 'ContextPage' )->buildContextWithCurrentId( $post_id )->getContext();
				$rendered = seopress_get_service( 'TagsToString' )->replace( $raw, $context );
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		if ( ! is_string( $rendered ) ) {
			return null;
		}

		$rendered = sanitize_textarea_field( wp_strip_all_tags( $rendered ) );
		if ( '' === $rendered || self::has_percent_variable( $rendered ) ) {
			return null; // Rendered to nothing, or variables left unresolved.
		}

		return $rendered;
	}

	/**
	 * Whether a stored plugin description has template variables.
	 *
	 * Yoast, Rank Math and SEOPress use %%var%% / %var%; AIOSEO uses #tag.
	 *
	 * @param string $plugin Integrated plugin slug.
	 * @param mixed  $value  Stored value.
	 * @return bool
	 */
	private static function has_template( $plugin, $value ) {
		$value = (string) $value;
		if ( 'aioseo' === $plugin && preg_match( '/#[a-z][a-z0-9_]*/i', $value ) ) {
			return true;
		}

		return self::has_percent_variable( $value );
	}

	/**
	 * Whether a value has %%var%% or %var% tokens.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function has_percent_variable( $value ) {
		return (bool) preg_match( '/%%[^%\s]+%%|%[a-z_][a-z0-9_\-():]*%/i', (string) $value );
	}

	/**
	 * The description sync marker, normalized, or null when there is none.
	 *
	 * An unreadable marker counts as released, so it never authorizes a write.
	 *
	 * @param int $post_id Post ID.
	 * @return array{ plugin: string, value: string }|null
	 */
	private static function marker( $post_id ) {
		if ( ! metadata_exists( 'post', $post_id, self::SYNC_KEY ) ) {
			return null;
		}

		$marker = get_post_meta( $post_id, self::SYNC_KEY, true );
		if ( ! is_array( $marker ) || ! isset( $marker['plugin'], $marker['value'] ) || ! is_string( $marker['plugin'] ) || ! is_string( $marker['value'] )
			|| ( '' !== $marker['plugin'] && ! in_array( $marker['plugin'], SeoMeta::INTEGRATED, true ) ) ) {
			return self::marker_value( '', '' );
		}

		return self::marker_value( $marker['plugin'], $marker['value'], ! empty( $marker['mirrored'] ) );
	}

	/**
	 * A marker value.
	 *
	 * @param string $plugin   Plugin slug ('' = released).
	 * @param string $value    Last synced description.
	 * @param bool   $mirrored Tracking began with an approved save to both
	 *                         fields (follow_plugin()): an emptied box then
	 *                         keeps our description (D11.12).
	 * @return array{ plugin: string, value: string, mirrored?: bool }
	 */
	private static function marker_value( $plugin, $value, $mirrored = false ) {
		return [
			'plugin' => (string) $plugin,
			'value'  => (string) $value,
		] + ( $mirrored && '' !== (string) $plugin ? [ 'mirrored' => true ] : [] );
	}

	/**
	 * Whether two descriptions are the same after the copy's sanitization.
	 *
	 * @param mixed $a Value.
	 * @param mixed $b Value.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		return self::normalize( $a ) === self::normalize( $b );
	}

	/**
	 * A description as compared: sanitized like the copy, entities decoded, trimmed.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function normalize( $value ) {
		$value = sanitize_textarea_field( is_string( $value ) ? $value : '' );

		return trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Write own meta when it differs, with the re-entrancy guard.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 * @return bool Whether the stored value now equals $value.
	 */
	private static function write( $post_id, $key, $value ) {
		if ( metadata_exists( 'post', $post_id, $key ) && get_post_meta( $post_id, $key, true ) === $value ) {
			return true;
		}

		self::$writing = true;
		try {
			// wp_slash() counteracts the wp_unslash() inside update_post_meta().
			$done = (bool) update_post_meta( $post_id, $key, wp_slash( $value ) );
		} finally {
			self::$writing = false;
		}

		return $done;
	}

	/**
	 * Delete own meta, with the re-entrancy guard.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return bool Whether the meta is gone.
	 */
	private static function delete( $post_id, $key ) {
		if ( ! metadata_exists( 'post', $post_id, $key ) ) {
			return true;
		}

		self::$writing = true;
		try {
			$done = delete_post_meta( $post_id, $key );
		} finally {
			self::$writing = false;
		}

		return $done;
	}

	/**
	 * Whether a stored value counts as empty.
	 *
	 * @param mixed $value Stored meta value.
	 * @return bool
	 */
	private static function is_empty( $value ) {
		return ! is_string( $value ) || '' === trim( $value );
	}
}
