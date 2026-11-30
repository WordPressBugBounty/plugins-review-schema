<?php
/**
 * Site schema settings sanitizer, shared by the settings page save and the
 * MCP site-schema tools so both apply exactly the same checks.
 *
 * Driven by the settings field definitions (views/settings/schema-*.php): each
 * value is checked by its field type (text, textarea, url, email, number with
 * its range, time, date, checkbox, image, select / radio / schema_type /
 * multiselect against the field's options, opening hours, group rows with
 * their sub-fields). Pro-only group rows are limited on the server when Pro
 * is not active. Keys without a definition pass through unchanged. Output
 * cleaning when printing (Functions::sanitizeOutPut() etc.) is separate.
 *
 * @package Rtrs\Modules\Schema\Helpers
 */

namespace Rtrs\Modules\Schema\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteSchemaSettings
 */
class SiteSchemaSettings {

	/**
	 * Groups this sanitizer handles: option => [ settings tab, sub-tab ].
	 */
	const GROUPS = [
		'rtrs_schema_settings'                    => [ 'schema', '' ],
		'rtrs_schema_social_profiles_settings'    => [ 'schema', 'social_profiles' ],
		'rtrs_schema_corporate_contacts_settings' => [ 'schema', 'corporate_contacts' ],
	];

	/**
	 * Groups whose changes are reported after the save (GROUPS plus Pro's sub
	 * organization, which keeps Pro's own sanitizer).
	 */
	const REPORTED = [
		'rtrs_schema_settings'                    => [ 'schema', '' ],
		'rtrs_schema_social_profiles_settings'    => [ 'schema', 'social_profiles' ],
		'rtrs_schema_corporate_contacts_settings' => [ 'schema', 'corporate_contacts' ],
		'rtrs_schema_sub_organization_settings'   => [ 'schema', 'sub_organization' ],
	];

	/**
	 * Site type keys: a value equal to the stored one is kept as is
	 * (AdminSettings::protect_site_type()); a new value must be allowed.
	 */
	const SITE_TYPE_KEYS = [ 'site_category', 'organization_category' ];

	/**
	 * Opening hours days.
	 */
	const DAYS = [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ];

	/**
	 * Field types that store nothing.
	 */
	const DISPLAY_TYPES = [ 'title', 'heading', 'html', 'html_content' ];

	/**
	 * Hook the sanitizer into the settings page save.
	 *
	 * @return void
	 */
	public static function register_hooks() {
		foreach ( array_keys( self::GROUPS ) as $option ) {
			add_filter(
				'rtrs_settings_api_sanitized_fields_' . $option,
				static function ( $settings ) use ( $option ) {
					return self::sanitize( $option, $settings );
				}
			);
		}
	}

	/**
	 * Sanitize one settings group.
	 *
	 * @param string $option   Option name (a key of GROUPS).
	 * @param mixed  $settings Submitted settings.
	 * @return mixed Sanitized settings (unchanged when the group is unknown).
	 */
	public static function sanitize( $option, $settings ) {
		if ( ! isset( self::GROUPS[ $option ] ) || ! is_array( $settings ) ) {
			return $settings;
		}
		$fields = self::fields( $option );
		$stored = 'rtrs_schema_settings' === $option ? get_option( $option, [] ) : [];
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( $settings as $key => $value ) {
			if ( ! isset( $fields[ $key ] ) || ! is_array( $fields[ $key ] ) ) {
				continue; // No definition: unchanged.
			}
			$field = $fields[ $key ];
			if ( in_array( $field['type'] ?? '', self::DISPLAY_TYPES, true ) ) {
				continue;
			}
			if ( in_array( $key, self::SITE_TYPE_KEYS, true ) && array_key_exists( $key, $stored ) && is_scalar( $value ) && is_scalar( $stored[ $key ] ) && (string) $value === (string) $stored[ $key ] ) {
				continue; // The stored site type is kept as is.
			}
			$settings[ $key ] = self::value( $field, $value, $stored[ $key ] ?? null );
		}
		// Without Pro, a Pro group missing from the save keeps its stored rows.
		foreach ( $fields as $key => $field ) {
			if ( is_array( $field ) && self::pro_locked( $field ) && ! array_key_exists( $key, $settings ) && isset( $stored[ $key ] ) ) {
				$settings[ $key ] = $stored[ $key ];
			}
		}

		return $settings;
	}

	/**
	 * Field definitions of a group, as the settings page builds them.
	 *
	 * @param string $option Option name (a key of REPORTED).
	 * @return array
	 */
	public static function fields( $option ) {
		if ( ! isset( self::REPORTED[ $option ] ) ) {
			return [];
		}
		[ $tab, $sub ] = self::REPORTED[ $option ];

		return self::group_fields( $tab, $sub );
	}

	/**
	 * Field definitions of any settings tab / sub-tab, as the settings page
	 * builds them (views/settings/{tab}[-{sub}]-settings.php plus filters).
	 *
	 * @param string $tab Settings tab key (e.g. 'schema', 'schema_ecommerce').
	 * @param string $sub Sub-tab key, or ''.
	 * @return array
	 */
	public static function group_fields( $tab, $sub = '' ) {
		$tab    = sanitize_key( (string) $tab );
		$sub    = sanitize_key( (string) $sub );
		$key    = '' === $sub ? $tab : $tab . '/' . $sub;
		$file   = RTRS_PATH . 'views/settings/' . $tab . ( '' === $sub ? '' : '-' . $sub ) . '-settings.php';
		$fields = [];
		if ( '' !== $tab && file_exists( $file ) ) {
			$fields = include $file;
			$fields = apply_filters( 'rtrs_settings_option_fields', is_array( $fields ) ? $fields : [], $tab, '' === $sub ? null : $sub );
		}
		$all = apply_filters( 'rtrs_settings_all_option_fields', [ $key => $fields ] );

		return isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : [];
	}

	/**
	 * Clean one value by its field definition.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	public static function value( array $field, $value, $stored = null ) {
		$type = (string) ( $field['type'] ?? 'text' );

		switch ( $type ) {
			case 'group':
				return self::group( $field, $value, $stored );
			case 'opening_hours':
				return self::opening_hours( $value );
			case 'multiselect':
				return self::multiselect( $field, $value );
			case 'image':
				return self::image( $value );
		}

		if ( null === $value || '' === $value ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = (string) $value;

		switch ( $type ) {
			case 'textarea':
				return sanitize_textarea_field( $text );
			case 'url':
				return self::url( $text );
			case 'email':
				$email = sanitize_email( $text );
				return is_email( $email ) ? $email : '';
			case 'number':
				return self::number( $field, $value );
			case 'time':
				return 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $text ) ? $value : '';
			case 'date':
				return self::date( $text );
			case 'checkbox':
			case 'switch':
				return in_array( $text, [ 'yes', 'no' ], true ) ? $value : '';
			case 'select':
			case 'radio_button':
				return array_key_exists( $text, (array) ( $field['options'] ?? [] ) ) ? $value : '';
			case 'schema_type':
				return in_array( $text, self::tree_values( (array) ( $field['options'] ?? [] ) ), true ) ? $value : '';
			default:
				return sanitize_text_field( $text );
		}
	}

	/**
	 * Group rows: each row's sub-fields by their definitions. Without Pro, a
	 * Pro group (contactPoint, offer_catalog) saves only its first row; rows
	 * 2+ are always the stored ones, unchanged (never added, edited or lost).
	 *
	 * @param array $field  Group definition.
	 * @param mixed $rows   Submitted rows.
	 * @param mixed $stored Stored rows of this group.
	 * @return array
	 */
	private static function group( array $field, $rows, $stored = null ) {
		$sub  = isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : [];
		$rows = is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : [];
		$keep = [];
		if ( self::pro_locked( $field ) ) {
			$stored = is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : [];
			$keep   = array_slice( $stored, 1 );
			$rows   = array_slice( $rows, 0, 1 );
			if ( $keep && ! $rows ) {
				$rows = [ [] ]; // Keep the stored extra rows in their places.
			}
		}
		foreach ( $rows as $i => $row ) {
			foreach ( $row as $key => $value ) {
				if ( isset( $sub[ $key ] ) && is_array( $sub[ $key ] ) ) {
					$rows[ $i ][ $key ] = self::value( $sub[ $key ], $value );
				}
			}
		}

		return array_merge( $rows, $keep );
	}

	/**
	 * Whether a group's rows 2+ are Pro-only and Pro is not active.
	 *
	 * @param array $field Group definition.
	 * @return bool
	 */
	private static function pro_locked( array $field ) {
		return 'group' === ( $field['type'] ?? '' ) && ! empty( $field['is_pro'] ) && ! self::pro_active();
	}

	/**
	 * Opening hours rows { day, opens, closes }: a known day and HH:MM times;
	 * other rows are dropped.
	 *
	 * @param mixed $rows Submitted rows.
	 * @return array
	 */
	private static function opening_hours( $rows ) {
		if ( ! is_array( $rows ) ) {
			return [];
		}
		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$day    = isset( $row['day'] ) && is_string( $row['day'] ) ? $row['day'] : '';
			$opens  = isset( $row['opens'] ) && is_string( $row['opens'] ) ? $row['opens'] : '';
			$closes = isset( $row['closes'] ) && is_string( $row['closes'] ) ? $row['closes'] : '';
			$time   = '/^([01]\d|2[0-3]):[0-5]\d$/';
			if ( in_array( $day, self::DAYS, true ) && 1 === preg_match( $time, $opens ) && 1 === preg_match( $time, $closes ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/**
	 * Multiselect: only values that are keys of the field's options.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Submitted value (list, or one value from older data).
	 * @return mixed
	 */
	private static function multiselect( array $field, $value ) {
		$options = (array) ( $field['options'] ?? [] );
		$keep    = static function ( $item ) use ( $options ) {
			return is_scalar( $item ) && '' !== (string) $item && array_key_exists( (string) $item, $options );
		};
		if ( is_array( $value ) ) {
			return array_values( array_filter( $value, $keep ) );
		}
		if ( null === $value || '' === $value ) {
			return $value;
		}

		return $keep( $value ) ? $value : '';
	}

	/**
	 * Image: an attachment ID that is an image (empty is kept).
	 *
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	private static function image( $value ) {
		if ( null === $value || '' === $value || 0 === $value || '0' === $value ) {
			return $value;
		}
		$id = is_scalar( $value ) && ctype_digit( (string) $value ) ? (int) $value : 0;

		return $id && wp_attachment_is_image( $id ) ? $value : null;
	}

	/**
	 * URL: http or https only.
	 *
	 * @param string $text Submitted value.
	 * @return string
	 */
	private static function url( $text ) {
		$text = trim( $text );
		if ( 1 !== preg_match( '#^https?://#i', $text ) ) {
			// No scheme: a web address ("facebook.com/page", "www.example.com")
			// gets https://; anything else is not a URL. (esc_url_raw() alone
			// would turn "example" into "http://example".)
			if ( 1 !== preg_match( '#^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}(?::\d{1,5})?(?:[/?\#]\S*)?$#i', $text ) ) {
				return '';
			}
			$text = 'https://' . $text;
		}
		$url    = esc_url_raw( $text, [ 'http', 'https' ] );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		// A host is required; credentials (user:pass@) would print in public JSON-LD.
		$ok = in_array( $scheme, [ 'http', 'https' ], true ) && '' !== (string) wp_parse_url( $url, PHP_URL_HOST )
			&& '' === (string) wp_parse_url( $url, PHP_URL_USER ) && '' === (string) wp_parse_url( $url, PHP_URL_PASS );

		return $ok ? $url : '';
	}

	/**
	 * Number within the field's min / max.
	 *
	 * @param array $field Field definition.
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	private static function number( array $field, $value ) {
		if ( ! is_numeric( $value ) ) {
			return '';
		}
		$n = (float) $value;
		if ( isset( $field['min'] ) && is_numeric( $field['min'] ) && $n < (float) $field['min'] ) {
			return '';
		}
		if ( isset( $field['max'] ) && is_numeric( $field['max'] ) && $n > (float) $field['max'] ) {
			return '';
		}

		return $value;
	}

	/**
	 * Date YYYY-MM-DD.
	 *
	 * @param string $text Submitted value.
	 * @return string
	 */
	private static function date( $text ) {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m ) ) {
			return '';
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $text : '';
	}

	/**
	 * Every selectable value of a nested type tree: group keys and leaves.
	 *
	 * @param array $tree Options tree.
	 * @return string[]
	 */
	private static function tree_values( array $tree ) {
		$out = [];
		foreach ( $tree as $key => $value ) {
			if ( is_array( $value ) ) {
				$out[] = (string) $key;
				$out   = array_merge( $out, self::tree_values( $value ) );
			} elseif ( is_scalar( $value ) ) {
				$out[] = (string) $value;
			}
		}

		return $out;
	}

	/**
	 * Whether Pro is active (the same test as the settings page's Pro lock).
	 *
	 * @return bool
	 */
	public static function pro_active() {
		return function_exists( 'rtrsp' );
	}

	/**
	 * Labels of the fields a save changed: every submitted value that the
	 * stored result does not keep as it was.
	 *
	 * @param string $option Option name (a key of REPORTED).
	 * @param mixed  $before Submitted settings (before the sanitizers).
	 * @param mixed  $after  Settings to be stored.
	 * @return string[] Field labels, e.g. "Address 2 › Postal Code".
	 */
	public static function changes( $option, $before, $after ) {
		$report = self::report( $option, $before, $after );

		return array_values( array_unique( array_merge( $report['cleaned'], $report['fixed'], $report['pro'] ) ) );
	}

	/**
	 * The save's changes split into `cleaned` (a value cleaned or dropped),
	 * `fixed` (a web address that got https:// added) and `pro` (extra Pro
	 * rows that were added or edited without Pro and kept as stored).
	 *
	 * @param string $option Option name (a key of REPORTED).
	 * @param mixed  $before Submitted settings (before the sanitizers).
	 * @param mixed  $after  Settings to be stored.
	 * @return array{cleaned: string[], fixed: string[], pro: string[]} `pro`: Pro groups whose
	 *         extra rows (2+) were submitted differently and kept as stored (no Pro).
	 */
	public static function report( $option, $before, $after ) {
		$report = [
			'cleaned' => [],
			'fixed'   => [],
			'pro'     => [],
		];
		if ( ! isset( self::REPORTED[ $option ] ) || ! is_array( $before ) ) {
			return $report;
		}
		foreach ( self::diff( $before, is_array( $after ) ? $after : [], self::fields( $option ), '' ) as [ $kind, $label ] ) {
			$report[ $kind ][] = $label;
		}
		$report['cleaned'] = array_values( array_unique( $report['cleaned'] ) );
		$report['fixed']   = array_values( array_unique( $report['fixed'] ) );
		$report['pro']     = array_values( array_unique( $report['pro'] ) );

		return $report;
	}

	/**
	 * Recursive difference between submitted and stored values.
	 *
	 * @param array  $before Submitted values.
	 * @param array  $after  Stored values.
	 * @param array  $fields Definitions for this level.
	 * @param string $prefix Label prefix.
	 * @return array[] [ kind ('cleaned' | 'fixed'), label ] pairs.
	 */
	private static function diff( array $before, array $after, array $fields, $prefix ) {
		$out = [];
		foreach ( $before as $key => $value ) {
			$field = isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ? $fields[ $key ] : [];
			$label = $prefix . self::label( $field, $key );
			if ( ! array_key_exists( $key, $after ) ) {
				if ( ! self::blank( $value ) ) {
					$out[] = [ 'cleaned', $label ];
				}
				continue;
			}
			$kept = $after[ $key ];
			if ( 'group' === ( $field['type'] ?? '' ) && is_array( $value ) && is_array( $kept ) ) {
				$sub  = isset( $field['fields'] ) && is_array( $field['fields'] ) ? $field['fields'] : [];
				$rows = array_values( array_filter( $value, 'is_array' ) );
				if ( count( $rows ) !== count( $value ) ) {
					$out[] = [ 'cleaned', $label ];
				}
				$locked = self::pro_locked( $field );
				foreach ( $rows as $i => $row ) {
					if ( $locked && $i >= 1 ) {
						// Extra Pro rows are kept as stored: an added or edited one is reported.
						if ( ( ! isset( $kept[ $i ] ) || ! is_array( $kept[ $i ] ) ) ? ! self::blank( $row ) : self::normalize( $row ) !== self::normalize( $kept[ $i ] ) ) {
							$out[] = [ 'pro', $label ];
						}
						continue;
					}
					if ( ! isset( $kept[ $i ] ) || ! is_array( $kept[ $i ] ) ) {
						if ( ! self::blank( $row ) ) {
							$out[] = [ 'cleaned', $label . ' ' . ( $i + 1 ) ];
						}
						continue;
					}
					$out = array_merge( $out, self::diff( $row, $kept[ $i ], $sub, $label . ' ' . ( $i + 1 ) . ' › ' ) );
				}
				continue;
			}
			if ( ! self::same( $value, $kept ) ) {
				$out[] = [ self::https_added( $value, $kept ) ? 'fixed' : 'cleaned', $label ];
			}
		}

		return $out;
	}

	/**
	 * Whether a value without a scheme was kept as the same address with
	 * https:// added.
	 *
	 * @param mixed $before Submitted value.
	 * @param mixed $after  Stored value.
	 * @return bool
	 */
	private static function https_added( $before, $after ) {
		// Only https:// added and nothing else changed; otherwise it was cleaned.
		return is_string( $before ) && is_string( $after )
			&& 1 !== preg_match( '#^https?://#i', trim( $before ) )
			&& 'https://' . trim( $before ) === $after;
	}

	/**
	 * A value with scalars as text and empty values dropped, for comparing
	 * submitted and stored rows.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function normalize( $value ) {
		if ( is_array( $value ) ) {
			$out = [];
			foreach ( $value as $k => $v ) {
				if ( ! self::blank( $v ) ) {
					$out[ $k ] = self::normalize( $v );
				}
			}
			ksort( $out );
			return $out;
		}

		return is_scalar( $value ) ? (string) $value : $value;
	}

	/**
	 * Whether two values are the same for reporting (scalars compared as text).
	 *
	 * @param mixed $a Value.
	 * @param mixed $b Value.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		if ( is_array( $a ) || is_array( $b ) ) {
			return wp_json_encode( $a ) === wp_json_encode( $b );
		}
		if ( self::blank( $a ) && self::blank( $b ) ) {
			return true;
		}

		return (string) $a === (string) $b;
	}

	/**
	 * Empty value (null, '', empty array or a row of empty values).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function blank( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( ! self::blank( $item ) ) {
					return false;
				}
			}
			return true;
		}

		return null === $value || '' === $value || false === $value;
	}

	/**
	 * A field's label as plain text (its key when it has no title). Shared
	 * with get-site-schema.
	 *
	 * @param array      $field Field definition.
	 * @param string|int $key   Field key.
	 * @return string
	 */
	public static function label( array $field, $key ) {
		$title = isset( $field['title'] ) && is_string( $field['title'] ) ? trim( html_entity_decode( wp_strip_all_tags( $field['title'] ), ENT_QUOTES, 'UTF-8' ) ) : '';
		$title = rtrim( $title, " *\t" );

		return '' !== $title ? $title : (string) $key;
	}
}
