<?php
/**
 * Maps ACF field types to NF storage.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Storage\DataTable;

defined( 'ABSPATH' ) || exit;

/**
 * Pure mapping from an ACF field array to a data table, plus value normalisation for storage.
 */
final class TypeMap {

	/**
	 * Data table and multi flag for an ACF field array.
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @return array{0:DataTable,1:bool}
	 */
	public static function storage( array $field ): array {
		$type     = (string) ( $field['type'] ?? 'text' );
		$multiple = ! empty( $field['multiple'] );
		switch ( $type ) {
			case 'repeater':
				return array( DataTable::Rows, false );
			case 'group':
			case 'clone':
			case 'link':
			case 'google_map':
				// Stored as child fields on the parent (see composite()); the parent itself holds no value.
				return array( DataTable::None, false );
			case 'number':
			case 'range':
				return array( DataTable::Dec, false );
			case 'time_picker':
				return array( DataTable::Int, false );
			case 'true_false':
			case 'image':
			case 'file':
				return array( DataTable::Int, false );
			case 'gallery':
			case 'relationship':
				return array( DataTable::Int, true );
			case 'post_object':
			case 'page_link':
			case 'user':
			case 'taxonomy':
				return array( DataTable::Int, $multiple || 'taxonomy' === $type );
			case 'date_picker':
			case 'date_time_picker':
				return array( DataTable::Date, false );
			case 'textarea':
			case 'wysiwyg':
			case 'oembed':
				return array( DataTable::Text, false );
			case 'text':
			case 'email':
			case 'url':
			case 'password':
			case 'radio':
			case 'button_group':
			case 'color_picker':
				// Values over 191 chars spill to nfields_text inside the Store; the field stays in nfields_str.
				return array( DataTable::Str, false );
			case 'select':
				// Multi-select: one nfields_str row per chosen value, position = order.
				return array( DataTable::Str, $multiple );
			case 'checkbox':
				return array( DataTable::Str, true );
			default:
				return array( DataTable::Json, false );
		}
	}

	/**
	 * Child fields of a group-like type.
	 *
	 * Link and Google Map become pseudo sub-fields with fixed names; a Group uses its own sub-fields, which are
	 * stored on the parent's row (design: "Field type to table").
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @return array<int,array{key:string,name:string,table:DataTable,multi:bool,field:array<string,mixed>|null}>|null Null when the type is not group-like.
	 */
	public static function composite( array $field ): ?array {
		$type = (string) ( $field['type'] ?? '' );
		$key  = (string) ( $field['key'] ?? '' );
		if ( 'link' === $type ) {
			$parts = array(
				'url'     => DataTable::Str,
				'title'   => DataTable::Str,
				'target'  => DataTable::Str,
				'type'    => DataTable::Str,
				'post_id' => DataTable::Int,
			);
		} elseif ( 'google_map' === $type ) {
			$parts = array(
				'lat'     => DataTable::Dec,
				'lng'     => DataTable::Dec,
				'address' => DataTable::Str,
				'zoom'    => DataTable::Int,
			);
		} elseif ( 'group' === $type || ( 'clone' === $type && self::isGroupClone( $field ) ) ) {
			$out = array();
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				if ( ! is_array( $sub ) || empty( $sub['key'] ) || 'repeater' === ( $sub['type'] ?? '' ) ) {
					continue;
				}
				if ( 'clone' === $type ) {
					// A group clone's sub-fields keep the source keys; give them this clone's own identity.
					// With prefix_name, ACF names them `<clone>_<name>` but returns them by the source name.
					$sub = self::scope( $sub, $key );
					if ( isset( $sub['__name'] ) && '' !== $sub['__name'] ) {
						$sub['name'] = (string) $sub['__name'];
					}
				}
				[ $table, $multi ] = self::storage( $sub );
				$out[]             = array(
					'key'   => (string) $sub['key'],
					'name'  => (string) ( $sub['name'] ?? '' ),
					'table' => $table,
					'multi' => $multi,
					'field' => $sub,
				);
			}
			return $out;
		} else {
			return null;
		}
		$out = array();
		foreach ( $parts as $name => $table ) {
			$out[] = array(
				'key'   => substr( $key, 0, 64 - strlen( $name ) - 2 ) . '__' . $name,
				'name'  => $name,
				'table' => $table,
				'multi' => false,
				'field' => null,
			);
		}
		return $out;
	}

	/**
	 * Whether a clone field behaves as a group (display `group`). A seamless clone has no value of its own.
	 *
	 * @param array<string,mixed> $field ACF clone field.
	 * @return bool
	 */
	public static function isGroupClone( array $field ): bool {
		return 'clone' === ( $field['type'] ?? '' ) && 'group' === ( $field['display'] ?? 'seamless' );
	}

	/**
	 * NF key of a field cloned by a clone field: `<clone key>_<source key>`, the key ACF itself gives a
	 * seamless clone's fields when it loads them. One source field cloned in several places gets one NF
	 * field per clone. Keys over the 64-character column are hashed.
	 *
	 * @param string $clone_key Clone field key.
	 * @param string $source    Source field key.
	 * @return string
	 */
	public static function cloneKey( string $clone_key, string $source ): string {
		$key = $clone_key . '_' . $source;
		return strlen( $key ) <= 64 ? $key : 'field_nfc_' . substr( hash( 'sha256', $key ), 0, 40 );
	}

	/**
	 * Give a cloned field (and its sub-fields, recursively) the clone-scoped NF key.
	 *
	 * ACF saves a cloned field under its source key with `_clone` set to the clone's key, but loads a seamless
	 * clone's fields with `<clone>_<source>` keys and the source key in `__key`. Both map to cloneKey().
	 *
	 * @param array<string,mixed> $field ACF field cloned by $clone_key.
	 * @param string              $clone_key Clone field key.
	 * @return array<string,mixed>
	 */
	public static function scope( array $field, string $clone_key ): array {
		$key = (string) ( $field['key'] ?? '' );
		if ( '' === $key || '' === $clone_key ) {
			return $field;
		}
		$source = (string) ( $field['__key'] ?? '' );
		if ( '' === $source ) {
			$source = str_starts_with( $key, $clone_key . '_' ) ? substr( $key, strlen( $clone_key ) + 1 ) : $key;
		}
		$field['__key'] = $source;
		$field['key']   = self::cloneKey( $clone_key, $source );
		if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
			foreach ( $field['sub_fields'] as $i => $sub ) {
				if ( is_array( $sub ) && ! empty( $sub['key'] ) ) {
					// Nested sub-fields are not cloned by ACF: scope them by their own key, without __key.
					unset( $sub['__key'] );
					$field['sub_fields'][ $i ] = self::scope( $sub, $clone_key );
				}
			}
		}
		return $field;
	}

	/**
	 * The fields a seamless clone adds at its own level, with the names ACF gives them.
	 *
	 * ACF resolves the cloned fields into `sub_fields`. With `prefix_name` on, each name is prefixed with the
	 * clone field's name (`<clone>_<name>`), unless ACF already did. Each gets the clone-scoped key (scope()),
	 * so its values are stored like any top-level field without colliding with other clones of the same source.
	 *
	 * @param array<string,mixed> $field ACF clone field.
	 * @return array<int,array<string,mixed>> Empty for a group clone or any other type.
	 */
	public static function seamlessFields( array $field ): array {
		if ( 'clone' !== ( $field['type'] ?? '' ) || self::isGroupClone( $field ) ) {
			return array();
		}
		$prefix = ! empty( $field['prefix_name'] ) ? (string) ( $field['name'] ?? '' ) . '_' : '';
		$out    = array();
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
			if ( ! is_array( $sub ) || empty( $sub['key'] ) ) {
				continue;
			}
			$name = (string) ( $sub['name'] ?? '' );
			if ( '' !== $prefix && ! str_starts_with( $name, $prefix ) ) {
				$sub['name'] = $prefix . $name;
			}
			$out[] = self::scope( $sub, (string) ( $field['key'] ?? '' ) );
		}
		return $out;
	}

	/**
	 * Normalise a group-like value (see composite()) into an array keyed by child name.
	 *
	 * Link: {url,title,target,type,post_id}. Google Map: {lat,lng,address,zoom}; extra keys are dropped.
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @param mixed               $value Raw ACF value.
	 * @return array<string,mixed>|null Null when empty.
	 */
	public static function normalizeComposite( array $field, mixed $value ): ?array {
		$parts = self::composite( $field );
		if ( null === $parts || ! is_array( $value ) ) {
			return null;
		}
		$out = array();
		foreach ( $parts as $part ) {
			$raw = $value[ $part['name'] ] ?? $value[ $part['key'] ] ?? null;
			if ( null === $raw && is_array( $part['field'] ) && isset( $part['field']['__key'] ) ) {
				// A group clone's value is keyed by the source field keys.
				$raw = $value[ (string) $part['field']['__key'] ] ?? null;
			}
			if ( is_array( $part['field'] ) && null !== $raw ) {
				$sub_parts = self::composite( $part['field'] );
				$raw       = null !== $sub_parts ? self::normalizeComposite( $part['field'], $raw ) : self::normalize( $raw, $part['table'], $part['multi'] );
			} else {
				$raw = self::normalize( $raw, $part['table'], $part['multi'] );
			}
			$out[ $part['name'] ] = $raw;
		}
		return array() === array_filter( $out, static fn( $v ) => null !== $v ) ? null : $out;
	}

	/**
	 * Normalise an ACF value for the target table. Empty values become null (removed).
	 *
	 * @param mixed     $value Raw ACF value.
	 * @param DataTable $table Target table.
	 * @param bool      $multi Multi-valued.
	 * @param bool      $null_is_zero Map the string 'null' to 0 (single-valued ID fields only; list elements pass false).
	 * @return mixed
	 */
	public static function normalize( mixed $value, DataTable $table, bool $multi, bool $null_is_zero = true ): mixed {
		if ( null === $value || '' === $value || array() === $value ) {
			return null;
		}
		if ( $multi ) {
			$list  = is_array( $value ) ? $value : array( $value );
			$items = array_map( fn( $v ) => self::normalize( $v, $table, false, false ), array_values( $list ) );
			return array_values( array_filter( $items, static fn( $v ) => null !== $v ) );
		}
		if ( is_array( $value ) && DataTable::Int !== $table ) {
			// An array in a scalar field (an importer writing arrays into a text field): the Store keeps it as is.
			return $value;
		}
		if ( DataTable::Date === $table ) {
			$s = (string) $value;
			if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $s, $m ) ) {
				return $m[1] . '-' . $m[2] . '-' . $m[3] . ' 00:00:00';
			}
			return $s;
		}
		if ( $null_is_zero && DataTable::Int === $table && 'null' === $value ) {
			// A single post object or user field stores the string 'null' as 0 (ACF); list elements keep it as is.
			return 0;
		}
		if ( DataTable::Int === $table && is_array( $value ) ) {
			// An image/post array becomes its ID; any other array is kept as is (the Store keeps it in nfields_json).
			$id = $value['ID'] ?? $value['term_id'] ?? null;
			return is_numeric( $id ) ? (int) $id : $value;
		}
		if ( DataTable::Int === $table && is_object( $value ) ) {
			// WP_Post, WP_User or WP_Term passed instead of an ID.
			$id = $value->ID ?? $value->term_id ?? null;
			return null === $id ? null : (int) $id;
		}
		if ( DataTable::Int === $table && is_string( $value ) && preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $m ) ) {
			// Time picker: seconds since midnight.
			return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ( $m[3] ?? 0 );
		}
		return $value;
	}

	/**
	 * Raw ACF meta format of a stored scalar: date `Ymd`, date-time `Y-m-d H:i:s`, time `H:i:s`.
	 *
	 * Without a known ACF type, a date column is read as a date picker when its time part is midnight.
	 *
	 * @param mixed     $value    Stored value.
	 * @param string    $acf_type ACF field type, empty when unknown.
	 * @param DataTable $table    Data table of the field.
	 * @return mixed
	 */
	public static function toMeta( mixed $value, string $acf_type, DataTable $table ): mixed {
		if ( DataTable::Date === $table && is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}:\d{2}:\d{2}))?$/', $value, $m ) ) {
			$time = $m[4] ?? '00:00:00';
			if ( 'date_picker' === $acf_type || ( 'date_time_picker' !== $acf_type && '00:00:00' === $time ) ) {
				return $m[1] . $m[2] . $m[3];
			}
			return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $time;
		}
		if ( 'time_picker' === $acf_type && DataTable::Int === $table && is_numeric( $value ) ) {
			return gmdate( 'H:i:s', (int) $value % 86400 );
		}
		if ( DataTable::Dec === $table && is_string( $value ) && 1 === preg_match( '/^-?\d+\.\d+$/', $value ) ) {
			// The column's fixed scale pads decimals ('12.5000000000'); ACF holds the number as entered ('12.5').
			return rtrim( rtrim( $value, '0' ), '.' );
		}
		return $value;
	}

	/**
	 * Raw meta value of a stored field, as core keeps it.
	 *
	 * @param mixed     $stored Store value.
	 * @param string    $type   ACF field type, empty when unknown.
	 * @param DataTable $table  Data table of the field.
	 * @param bool      $multi  Whether it is multi-valued.
	 * @return mixed
	 */
	public static function fieldMeta( mixed $stored, string $type, DataTable $table, bool $multi ): mixed {
		if ( is_array( $stored ) && ! $multi && 'taxonomy' !== $type ) {
			return $stored; // An off-type value (an array kept in a scalar field): as stored, like core's unserialized row.
		}
		$stored = is_array( $stored ) ? array_map( static fn( $v ) => self::toMeta( $v, $type, $table ), $stored ) : self::toMeta( $stored, $type, $table );
		return self::raw( $stored );
	}

	/**
	 * Raw (meta API) shape of a stored value: scalars as strings, lists of strings.
	 *
	 * @param mixed $value Store value.
	 * @return mixed
	 */
	public static function raw( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'raw' ), $value );
		}
		if ( null === $value ) {
			return '';
		}
		return is_bool( $value ) ? ( $value ? '1' : '0' ) : ( is_scalar( $value ) ? (string) $value : $value );
	}

	/**
	 * Raw ACF value of a stored value, as the meta API holds it: dates in ACF's meta format, scalars as strings
	 * (booleans as '1'/'0', null as ''), lists element by element.
	 *
	 * @param mixed     $value    Stored value.
	 * @param string    $acf_type ACF field type, empty when unknown.
	 * @param DataTable $table    Data table of the field.
	 * @param bool      $single   A taxonomy field shown as select or radio (one term).
	 * @return mixed
	 */
	public static function toRaw( mixed $value, string $acf_type, DataTable $table, bool $single = false ): mixed {
		if ( 'taxonomy' === $acf_type && ( is_array( $value ) || is_int( $value ) || ( is_string( $value ) && is_numeric( $value ) ) ) ) {
			// ACF's taxonomy field loads through acf_get_valid_terms(): a list of integer term IDs; a select or
			// radio field (single) holds one ID as a scalar.
			$ids = array_values(
				array_map(
					'intval',
					array_filter( (array) $value, static fn( $v ) => is_int( $v ) || ( is_string( $v ) && is_numeric( $v ) ) )
				)
			);
			return $single && 1 === count( $ids ) ? $ids[0] : $ids;
		}
		if ( is_array( $value ) ) {
			return array_map( static fn( $v ) => self::toRaw( $v, $acf_type, $table ), $value );
		}
		$value = self::toMeta( $value, $acf_type, $table );
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		return is_scalar( $value ) ? (string) $value : $value;
	}

	/**
	 * Normalise raw Series rows (keyed by sub-field key or name) for the store: rows keyed by sub-field name.
	 * The bridge writes with this, and the port verifier compares with it.
	 *
	 * @param array<int,\NFields\Storage\FieldDef> $subs  Sub-field definitions of the Series.
	 * @param array<mixed>                         $value Raw rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function normalizeRows( array $subs, array $value ): array {
		$rows = array();
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out = array();
			foreach ( $subs as $sub ) {
				if ( array_key_exists( $sub->key, $row ) ) {
					$raw = $row[ $sub->key ];
				} elseif ( array_key_exists( $sub->name, $row ) ) {
					$raw = $row[ $sub->name ];
				} else {
					continue;
				}
				$out[ $sub->name ] = self::normalize( $raw, $sub->table, $sub->multi );
			}
			$rows[] = $out;
		}
		return $rows;
	}
}
