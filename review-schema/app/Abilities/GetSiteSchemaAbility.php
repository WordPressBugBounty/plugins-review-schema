<?php
/**
 * Ability: schemaengine/get-site-schema (Free, read-only, admins only).
 *
 * Returns the site-wide schema settings (the same field definitions the
 * settings page and the SiteSchemaSettings sanitizer use) with their values,
 * labels, allowed values, risk and whether a later tool may change them, plus
 * the site nodes exactly as pages print them, their validation (Pro adds the
 * quality evaluation) and a state_token of the site schema options. Never
 * returns secrets, the licence key, review settings or other options.
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

use Rtrs\AI\RestApi;
use Rtrs\AI\SchemaValidator;
use Rtrs\Helpers\Functions;
use Rtrs\Helpers\ModuleSwitch;
use Rtrs\Modules\Schema\Helpers\PrintedSchema;
use Rtrs\Modules\Schema\Helpers\SiteSchemaChangeLog;
use Rtrs\Modules\Schema\Helpers\SiteSchemaSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class GetSiteSchemaAbility
 */
class GetSiteSchemaAbility {

	/**
	 * Ability name.
	 */
	const NAME = 'schemaengine/get-site-schema';

	/**
	 * Capability required on every call.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Site schema groups: option => [ tab, sub-tab, writable later, Pro-only ].
	 * Writable groups are the 17.6b sanitizer's (SiteSchemaSettings::REPORTED);
	 * the others are shown for context only.
	 */
	const GROUPS = [
		'rtrs_schema_settings'                    => [ 'schema', '', true, false ],
		'rtrs_schema_social_profiles_settings'    => [ 'schema', 'social_profiles', true, false ],
		'rtrs_schema_corporate_contacts_settings' => [ 'schema', 'corporate_contacts', true, false ],
		'rtrs_schema_sub_organization_settings'   => [ 'schema', 'sub_organization', true, true ],
		'rtrs_schema_post_types_settings'         => [ 'schema', 'post_types', false, false ],
		'rtrs_schema_archive_settings'            => [ 'schema', 'archive', false, true ],
		'rtrs_schema_ecommerce_settings'          => [ 'schema_ecommerce', '', false, true ],
		'rtrs_schema_tpp_settings'                => [ 'schema', 'tpp', false, false ],
	];

	/**
	 * Fields that change the schema on every page or turn schema off.
	 */
	const HIGH_RISK = [ 'site_category', 'organization_category', 'name', 'logo' ];

	/**
	 * Fields with business facts printed on every page.
	 */
	const MEDIUM_RISK = [ 'addresses', 'latitude', 'longitude', 'radius', 'telephone', 'email', 'faxNumber', 'openingHours', 'priceRange', 'checkinTime', 'checkoutTime', 'about_page', 'contact_page', 'contactPoint' ];

	/**
	 * Field types that store nothing.
	 */
	const DISPLAY_TYPES = [ 'title', 'heading', 'html', 'html_content' ];

	/**
	 * Register the ability. Runs on `wp_abilities_api_init`.
	 *
	 * @return void
	 */
	public function register() {
		wp_register_ability(
			self::NAME,
			[
				'label'               => __( 'Get site schema settings', 'review-schema' ),
				'description'         => __( 'Read the site-wide schema settings (business type, name, logo, address, opening hours, petsAllowed…) and the site schema every page prints. To change them, use update-site-schema (Pro). Returns site_type; groups of fields with label, type, value, allowed values, risk and writable; printed_site_nodes (the site entity, WebSite and sub organizations exactly as pages print them) with printed_on and notes; validation of those nodes; recent_changes (the latest 10 saves of these settings, newest first: id, who, when, source mcp | settings, changes, undo_of; update-site-schema can undo one by id); state_token; pro_active. Administrators only. Read-only.', 'review-schema' ),
				'category'            => AbilitiesInit::CATEGORY,
				// No input. (No `properties` key: core's validator needs an array,
				// and an empty array would encode as a JSON list.)
				'input_schema'        => [
					'type'                 => 'object',
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'site_type'          => [ 'type' => 'object' ],
						'groups'             => [ 'type' => 'array' ],
						'printed_site_nodes' => [ 'type' => 'array' ],
						'printed_on'         => [ 'type' => [ 'object', 'null' ] ],
						'notes'              => [ 'type' => 'array' ],
						'validation'         => [ 'type' => [ 'object', 'null' ] ],
						'recent_changes'     => [ 'type' => 'array' ],
						'state_token'        => [ 'type' => 'string' ],
						'pro_active'         => [ 'type' => 'boolean' ],
					],
					'required'   => [ 'site_type', 'groups', 'printed_site_nodes', 'state_token', 'pro_active' ],
				],
				'execute_callback'    => [ $this, 'run' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'meta'                => [
					'annotations' => [
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					],
					'mcp'         => [
						'public' => true,
					],
				],
			]
		);
	}

	/**
	 * Permission: administrators (manage_options).
	 *
	 * @param array $input Ability input (unused).
	 * @return bool
	 */
	public function check_permission( $input = [] ) {
		return is_user_logged_in() && current_user_can( self::CAPABILITY );
	}

	/**
	 * Execute callback: refuse while the Schema module is off, then build
	 * the result (capability checked again).
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function run( $input = [] ) {
		if ( ! $this->check_permission() ) {
			return new \WP_Error( 'rtrs_forbidden', __( 'Only administrators can read the site schema settings.', 'review-schema' ), [ 'status' => 403 ] );
		}
		ModuleSwitch::refresh();
		if ( ! Functions::schema_enabled() ) {
			return ModuleSwitch::disabled_error( 'schema' );
		}

		return $this->execute();
	}

	/**
	 * Build the result.
	 *
	 * @return array
	 */
	public function execute() {
		$pro     = SiteSchemaSettings::pro_active();
		$site    = self::values( 'rtrs_schema_settings', SiteSchemaSettings::group_fields( 'schema', '' ) );
		$context = [ 'rtrs_schema_settings' => $site ];

		$groups = [];
		foreach ( self::GROUPS as $option => [ $tab, $sub, $writable, $pro_only ] ) {
			$groups[] = $this->group( $option, $tab, $sub, $writable, $pro_only, $pro, $context );
		}
		$groups[] = [
			'key'      => 'schema_enabled',
			'label'    => __( 'Schema module', 'review-schema' ),
			'option'   => 'rtrs_general_settings',
			'pro'      => false,
			'writable' => false,
			'fields'   => [
				[
					'path'     => 'rtrs_general_settings.schema_enabled',
					'label'    => __( 'Schema', 'review-schema' ),
					'type'     => 'flag',
					'value'    => Functions::schema_enabled(),
					'risk'     => 'high',
					'pro'      => false,
					'writable' => false,
				],
			],
		];

		$printed = self::printed_site();

		return [
			'site_type'          => [
				'site_category'         => (string) ( $site['site_category'] ?? '' ),
				'organization_category' => 'Person' === ( $site['site_category'] ?? '' ) ? '' : (string) ( $site['organization_category'] ?? '' ),
				'label'                 => 'Person' === ( $site['site_category'] ?? '' )
					? __( 'Person', 'review-schema' )
					: sprintf( '%s (%s)', (string) ( $site['organization_category'] ?? '' ), (string) ( $site['site_category'] ?? '' ) ),
				'writable'              => false,
				'note'                  => __( 'The site type changes the site entity @id on every page; it is read-only through MCP in this version. Change it in SchemaEngine AI → Settings → Schema → Site Info.', 'review-schema' ),
			],
			'groups'             => $groups,
			'printed_site_nodes' => $printed['nodes'],
			'printed_on'         => $printed['on'],
			'notes'              => $printed['notes'],
			'validation'         => $printed['validation'],
			'recent_changes'     => SiteSchemaChangeLog::recent(),
			'state_token'        => self::state_token(),
			'pro_active'         => $pro,
		];
	}

	/**
	 * One settings group.
	 *
	 * @param string $option   Option name.
	 * @param string $tab      Settings tab.
	 * @param string $sub      Sub-tab.
	 * @param bool   $writable Writable by later tools.
	 * @param bool   $pro_only Pro-only group.
	 * @param bool   $pro      Pro active.
	 * @param array  $context  Effective values used by `depends` rules.
	 * @return array
	 */
	private function group( $option, $tab, $sub, $writable, $pro_only, $pro, array $context ) {
		$defs   = SiteSchemaSettings::group_fields( $tab, $sub );
		$values = self::values( $option, $defs );
		$context[ $option ] = $values;
		$fields = [];
		$hidden = [];
		foreach ( self::flatten( $defs ) as $key => $def ) {
			if ( ! self::depends_met( $def, $context ) ) {
				$hidden[] = SiteSchemaSettings::label( $def, $key );
				continue;
			}
			$fields[] = $this->field( $option, $key, $def, $values, $writable && ( $pro || ! $pro_only ) );
		}

		$group = [
			'key'      => '' === $sub ? $tab : $sub,
			'label'    => self::group_label( $option ),
			'option'   => $option,
			'pro'      => $pro_only,
			'writable' => $writable && ( $pro || ! $pro_only ),
			'fields'   => $fields,
		];
		if ( $hidden ) {
			$group['hidden_fields'] = $hidden;
			$group['note']          = __( 'Fields that do not apply to the current site type are left out (hidden_fields).', 'review-schema' );
		}
		if ( $pro_only && ! $pro ) {
			$group['note'] = __( 'Needs SchemaEngine AI Pro.', 'review-schema' );
		}
		if ( ! $defs ) {
			$group['note'] = 'rtrs_schema_tpp_settings' === $option
				? __( 'Shown only when WooCommerce, Easy Digital Downloads, SureCart, Rank Math or Yoast is active.', 'review-schema' )
				: __( 'Needs SchemaEngine AI Pro.', 'review-schema' );
		}

		return $group;
	}

	/**
	 * One field.
	 *
	 * @param string $option   Option name.
	 * @param string $key      Field key.
	 * @param array  $def      Field definition.
	 * @param array  $values   Effective group values.
	 * @param bool   $writable Group writable.
	 * @return array
	 */
	private function field( $option, $key, array $def, array $values, $writable ) {
		$type  = (string) ( $def['type'] ?? 'text' );
		$field = [
			'path'     => $option . '.' . $key,
			'label'    => SiteSchemaSettings::label( $def, $key ),
			'type'     => $type,
			'value'    => $values[ $key ] ?? null,
			'required' => ! empty( $def['required'] ),
		];
		if ( ! empty( $def['recommended'] ) ) {
			$field['recommended'] = true;
		}
		$allowed = self::allowed( $def );
		if ( null !== $allowed ) {
			$field['allowed'] = $allowed;
		}
		if ( ! empty( $def['depends'] ) ) {
			$field['shown_when'] = self::shown_when( $def['depends'] );
		}
		if ( 'group' === $type && isset( $def['fields'] ) && is_array( $def['fields'] ) ) {
			$sub = [];
			foreach ( $def['fields'] as $sub_key => $sub_def ) {
				if ( ! is_array( $sub_def ) || in_array( $sub_def['type'] ?? '', self::DISPLAY_TYPES, true ) ) {
					continue;
				}
				$item = [
					'path'  => $option . '.' . $key . '[].' . $sub_key,
					'label' => SiteSchemaSettings::label( $sub_def, $sub_key ),
					'type'  => (string) ( $sub_def['type'] ?? 'text' ),
				];
				$sub_allowed = self::allowed( $sub_def );
				if ( null !== $sub_allowed ) {
					$item['allowed'] = $sub_allowed;
				}
				$sub[] = $item;
			}
			$field['fields'] = $sub;
			if ( ! empty( $def['is_pro'] ) ) {
				$field['note'] = __( 'Without Pro only the first row can be added or edited; stored extra rows are kept.', 'review-schema' );
			}
		}
		$field['pro']      = ! empty( $def['is_pro'] );
		$field['risk']     = in_array( $key, self::HIGH_RISK, true ) || 'rtrs_schema_post_types_settings' === $option || 'rtrs_schema_tpp_settings' === $option
			? 'high'
			: ( in_array( $key, self::MEDIUM_RISK, true ) ? 'medium' : 'low' );
		$field['writable'] = $writable && ! in_array( $key, SiteSchemaSettings::SITE_TYPE_KEYS, true );

		return $field;
	}

	/**
	 * Stored values merged with the field defaults (as the settings page shows them).
	 *
	 * @param string $option Option name.
	 * @param array  $defs   Field definitions.
	 * @return array
	 */
	private static function values( $option, array $defs ) {
		$stored   = get_option( $option, [] );
		$stored   = is_array( $stored ) ? $stored : [];
		$defaults = [];
		foreach ( self::flatten( $defs ) as $key => $def ) {
			if ( array_key_exists( 'default', $def ) ) {
				$defaults[ $key ] = $def['default'];
			}
		}

		return array_merge( $defaults, $stored );
	}

	/**
	 * Storing field definitions, one level (post-type tabs flattened).
	 * Shared with Pro's update-site-schema.
	 *
	 * @param array $defs Field definitions.
	 * @return array<string,array>
	 */
	public static function flatten( array $defs ) {
		$out = [];
		foreach ( $defs as $key => $def ) {
			if ( ! is_array( $def ) ) {
				continue;
			}
			$type = (string) ( $def['type'] ?? '' );
			if ( 'post_type_tabs' === $type ) {
				foreach ( (array) ( $def['tabs'] ?? [] ) as $tab ) {
					foreach ( is_array( $tab ) ? (array) ( $tab['fields'] ?? [] ) : [] as $sub_key => $sub_def ) {
						if ( is_array( $sub_def ) && ! in_array( $sub_def['type'] ?? '', self::DISPLAY_TYPES, true ) ) {
							$sub_def['title'] = trim( wp_strip_all_tags( (string) ( $tab['label'] ?? '' ) ) . ' › ' . wp_strip_all_tags( (string) ( $sub_def['title'] ?? $sub_key ) ) );
							$out[ $sub_key ]  = $sub_def;
						}
					}
				}
				continue;
			}
			if ( in_array( $type, self::DISPLAY_TYPES, true ) ) {
				continue;
			}
			$out[ (string) $key ] = $def;
		}

		return $out;
	}

	/**
	 * Allowed values of a field, or null.
	 *
	 * @param array $def Field definition.
	 * @return array|null
	 */
	private static function allowed( array $def ) {
		$type = (string) ( $def['type'] ?? 'text' );
		switch ( $type ) {
			case 'select':
			case 'radio_button':
			case 'multiselect':
				$options = [];
				foreach ( (array) ( $def['options'] ?? [] ) as $value => $label ) {
					if ( '' !== (string) $value && is_scalar( $label ) ) {
						$options[ (string) $value ] = html_entity_decode( wp_strip_all_tags( (string) $label ), ENT_QUOTES, 'UTF-8' );
					}
				}
				return [ 'options' => (object) $options ];
			case 'schema_type':
				return [ 'values' => self::tree( (array) ( $def['options'] ?? [] ) ) ];
			case 'number':
				return array_filter(
					[
						'min'  => $def['min'] ?? null,
						'max'  => $def['max'] ?? null,
						'step' => $def['step'] ?? null,
					],
					static function ( $v ) {
						return null !== $v;
					}
				);
			case 'checkbox':
			case 'switch':
				return [ 'values' => [ 'yes', 'no', '' ] ];
			case 'time':
				return [ 'format' => 'HH:MM' ];
			case 'date':
				return [ 'format' => 'YYYY-MM-DD' ];
			case 'url':
				return [ 'format' => 'http(s) URL; a web address without a scheme gets https://' ];
			case 'email':
				return [ 'format' => 'email address' ];
			case 'image':
				return [ 'format' => 'attachment ID of an image in the Media Library' ];
			case 'opening_hours':
				return [
					'days'   => SiteSchemaSettings::DAYS,
					'format' => '[ { day, opens: HH:MM, closes: HH:MM } ]',
				];
		}

		return null;
	}

	/**
	 * Every selectable value of a nested type tree.
	 *
	 * @param array $tree Options tree.
	 * @return string[]
	 */
	private static function tree( array $tree ) {
		$out = [];
		foreach ( $tree as $key => $value ) {
			if ( is_array( $value ) ) {
				$out[] = (string) $key;
				$out   = array_merge( $out, self::tree( $value ) );
			} elseif ( is_scalar( $value ) ) {
				$out[] = (string) $value;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Whether a field's `depends` rule holds for the current values (the
	 * settings app's isConditionField()).
	 *
	 * @param array $def     Field definition.
	 * @param array $context Values keyed by option name.
	 * @return bool
	 */
	private static function depends_met( array $def, array $context ) {
		$on = isset( $def['depends']['on'] ) && is_array( $def['depends']['on'] ) ? $def['depends']['on'] : [];
		if ( ! $on ) {
			return true;
		}
		$results = [];
		foreach ( $on as $rule ) {
			$path    = explode( '.', (string) ( $rule['field'] ?? '' ), 2 );
			$current = $context[ $path[0] ][ $path[1] ?? '' ] ?? '';
			$value   = $rule['value'] ?? null;
			switch ( (string) ( $rule['condition'] ?? '=' ) ) {
				case '!=':
					$results[] = $current !== $value;
					break;
				case 'includes':
					$results[] = is_array( $value ) ? in_array( $current, $value, true ) : ( is_array( $current ) && in_array( $value, $current, true ) );
					break;
				case 'notIncludes':
					$results[] = is_array( $value ) ? ! in_array( $current, $value, true ) : ( is_array( $current ) && ! in_array( $value, $current, true ) );
					break;
				default:
					$results[] = $current === $value;
			}
		}

		return 'and' === ( $def['depends']['relation'] ?? 'or' ) ? ! in_array( false, $results, true ) : in_array( true, $results, true );
	}

	/**
	 * A `depends` rule in words, e.g. "Site Represents Type is Person".
	 *
	 * @param array $depends Rule.
	 * @return string
	 */
	private static function shown_when( array $depends ) {
		$site  = SiteSchemaSettings::group_fields( 'schema', '' );
		$parts = [];
		foreach ( (array) ( $depends['on'] ?? [] ) as $rule ) {
			$path  = explode( '.', (string) ( $rule['field'] ?? '' ), 2 );
			$label = SiteSchemaSettings::label( isset( $site[ $path[1] ?? '' ] ) && is_array( $site[ $path[1] ?? '' ] ) ? $site[ $path[1] ?? '' ] : [], $path[1] ?? '' );
			$value = $rule['value'] ?? '';
			if ( is_array( $value ) ) {
				$list  = array_map( 'strval', $value );
				$shown = array_slice( $list, 0, 8 );
				$value = implode( ', ', $shown ) . ( count( $list ) > 8 ? sprintf( ' (+%d)', count( $list ) - 8 ) : '' );
			}
			$cond    = (string) ( $rule['condition'] ?? '=' );
			$verb    = '!=' === $cond ? __( 'is not', 'review-schema' ) : ( 'includes' === $cond ? __( 'is one of', 'review-schema' ) : ( 'notIncludes' === $cond ? __( 'is not one of', 'review-schema' ) : __( 'is', 'review-schema' ) ) );
			$parts[] = $label . ' ' . $verb . ' ' . $value;
		}

		return implode( 'and' === ( $depends['relation'] ?? 'or' ) ? ' ' . __( 'and', 'review-schema' ) . ' ' : ' ' . __( 'or', 'review-schema' ) . ' ', $parts );
	}

	/**
	 * Group label.
	 *
	 * @param string $option Option name.
	 * @return string
	 */
	private static function group_label( $option ) {
		$labels = [
			'rtrs_schema_settings'                    => __( 'Site Info', 'review-schema' ),
			'rtrs_schema_social_profiles_settings'    => __( 'Social Profiles', 'review-schema' ),
			'rtrs_schema_corporate_contacts_settings' => __( 'Corporate Contacts', 'review-schema' ),
			'rtrs_schema_sub_organization_settings'   => __( 'Sub Organization', 'review-schema' ),
			'rtrs_schema_post_types_settings'         => __( 'Post Type Mapping', 'review-schema' ),
			'rtrs_schema_archive_settings'            => __( 'Archive Page', 'review-schema' ),
			'rtrs_schema_ecommerce_settings'          => __( 'E-Commerce', 'review-schema' ),
			'rtrs_schema_tpp_settings'                => __( 'Third Party Conflict', 'review-schema' ),
		];

		return $labels[ $option ] ?? $option;
	}

	/**
	 * The site nodes as a page prints them now (with the options as they are
	 * read at this moment, so pre_option_* overrides apply), with validation.
	 * Shared with Pro's update-site-schema (before / after).
	 *
	 * @return array{nodes: array, on: array|null, notes: string[], validation: array|null}
	 */
	public static function printed_site() {
		$notes = [
			__( 'The site entity, WebSite and sub organizations are the same on every page.', 'review-schema' ),
			__( 'Password-protected posts print no schema by default, so no site nodes either.', 'review-schema' ),
		];
		$post  = self::sample_post();
		if ( ! $post ) {
			$notes[] = __( 'No published page or post to render the site nodes from.', 'review-schema' );
			return [
				'nodes'      => [],
				'on'         => null,
				'notes'      => $notes,
				'validation' => null,
			];
		}
		try {
			$nodes = PrintedSchema::site_nodes( PrintedSchema::graph( $post ) );
		} catch ( \Throwable $e ) {
			$nodes = [];
		}
		$validation = $nodes ? self::site_validation( $nodes ) : null;
		if ( ! empty( $validation['evaluation_available'] ) ) {
			$notes[] = __( 'The quality evaluation scores the site nodes alone; page-level criteria (rich results, content depth, the page\'s own entity, breadcrumb) are scored on each post (get-schema-report).', 'review-schema' );
		}

		return [
			'nodes'      => $nodes,
			'on'         => [
				'post_id'    => (int) $post->ID,
				'title'      => wp_strip_all_tags( get_the_title( $post ) ),
				'url'        => (string) get_permalink( $post ),
				'front_page' => (int) get_option( 'page_on_front' ) === (int) $post->ID && 'page' === get_option( 'show_on_front' ),
			],
			'notes'      => $notes,
			'validation' => $validation,
		];
	}

	/**
	 * Validation of the site nodes alone, shared by get-site-schema and Pro's
	 * update-site-schema (dry runs, undo previews, save results): the schema
	 * validation without the page-level checks (WebPage, BreadcrumbList), the
	 * (Pro) site evaluation without the page-level criteria (listed in
	 * evaluation.not_applicable with the reason), and suggestions that are
	 * fixed in the site settings (update-site-schema), not by generate-schema.
	 *
	 * @param array $nodes Site nodes.
	 * @return array schema_section() shape.
	 */
	public static function site_validation( array $nodes ) {
		$types = [];
		foreach ( $nodes as $node ) {
			$type = is_array( $node ) ? ( $node['@type'] ?? '' ) : '';
			$type = is_array( $type ) ? implode( '/', array_filter( $type, 'is_string' ) ) : (string) $type;
			if ( '' !== $type ) {
				$types[] = $type;
			}
		}
		$raw     = RestApi::real_evaluation( 'rtrs_site_schema_evaluation', $nodes );
		$section = ReportFormatter::schema_section(
			( new SchemaValidator() )->validate( $nodes, true ),
			$raw,
			array_values( array_unique( $types ) ),
			[]
		);
		if ( is_array( $section['evaluation'] ) ) {
			$section['evaluation']['not_applicable'] = [];
			foreach ( is_array( $raw['not_applicable'] ?? null ) ? $raw['not_applicable'] : [] as $key => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$section['evaluation']['not_applicable'][] = [
					'key'    => sanitize_key( (string) $key ),
					'label'  => ReportFormatter::text( $item['label'] ?? '' ),
					'reason' => ReportFormatter::text( $item['reason'] ?? '' ),
				];
			}
		}
		$tool      = 'schemaengine/update-site-schema';
		$available = function_exists( 'wp_has_ability' ) && wp_has_ability( $tool );
		foreach ( $section['suggestions'] as $i => $row ) {
			if ( in_array( $row['criterion'] ?? '', [ 'validation_error', 'validation_warning' ], true ) ) {
				$row['body'] = __( 'Fix this in the site schema settings: update-site-schema (Pro), or SchemaEngine AI → Settings → Schema.', 'review-schema' );
			}
			$row['target']                = null;
			$row['fix_tool']              = $tool;
			$row['fix_available']         = $available;
			$section['suggestions'][ $i ] = $row;
		}

		return $section;
	}

	/**
	 * The page to render: the static front page, else the latest published
	 * page or post without a password.
	 *
	 * @return \WP_Post|null
	 */
	private static function sample_post() {
		if ( 'page' === get_option( 'show_on_front' ) ) {
			$front = get_post( (int) get_option( 'page_on_front' ) );
			if ( $front instanceof \WP_Post && 'publish' === $front->post_status && '' === (string) $front->post_password ) {
				return $front;
			}
		}
		$posts = get_posts(
			[
				'post_type'        => [ 'page', 'post' ],
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => 1,
				'orderby'          => 'date',
				'order'            => 'DESC',
			]
		);

		return $posts && $posts[0] instanceof \WP_Post ? $posts[0] : null;
	}

	/**
	 * Storing field definitions of a site schema option (GROUPS), or [].
	 *
	 * @param string $option Option name.
	 * @return array<string,array>
	 */
	public static function option_fields( $option ) {
		if ( ! isset( self::GROUPS[ $option ] ) ) {
			return [];
		}
		[ $tab, $sub ] = self::GROUPS[ $option ];

		return self::flatten( SiteSchemaSettings::group_fields( $tab, $sub ) );
	}

	/**
	 * Whether later tools may change an option (Pro-only groups need Pro).
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function option_writable( $option ) {
		if ( ! isset( self::GROUPS[ $option ] ) ) {
			return false;
		}

		return self::GROUPS[ $option ][2] && ( ! self::GROUPS[ $option ][3] || SiteSchemaSettings::pro_active() );
	}

	/**
	 * Hash of the site schema options (changes when any of them changes).
	 *
	 * @return string
	 */
	public static function state_token() {
		$data = [];
		foreach ( array_keys( self::GROUPS ) as $option ) {
			$data[ $option ] = get_option( $option, null );
		}
		$general                = get_option( 'rtrs_general_settings', [] );
		$data['schema_enabled'] = is_array( $general ) ? ( $general['schema_enabled'] ?? null ) : null;

		return substr( hash( 'sha256', (string) wp_json_encode( $data ) ), 0, 32 );
	}
}
