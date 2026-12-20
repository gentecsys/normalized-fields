<?php
/**
 * Reads and validates a schema file for import (WP 4.5a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\SchemaIO;

defined( 'ABSPATH' ) || exit;

/**
 * Turns NF JSON, an ACF or SCF Tools export, a single group object or an `acf-json` file into one normalised
 * bundle, and validates it against the rules in `contracts/nf-json.schema.json`. Pure: nothing is written and no
 * PHP is ever evaluated or unserialized. Unknown field types are listed with their `json` fallback, and fields of
 * type `flexible_content` are reported and their collection is skipped.
 */
final class SchemaReader {

	/**
	 * Largest input read, in bytes.
	 */
	public const MAX_BYTES = 5242880;

	/**
	 * Deepest sub-field nesting accepted.
	 */
	public const MAX_DEPTH = 8;

	/**
	 * Most fields accepted in one collection.
	 */
	public const MAX_FIELDS = 2000;

	/**
	 * Field types NF handles as ACF does. `flexible_content` is not one of them (ADR-0008).
	 *
	 * @var string[]
	 */
	public const KNOWN_TYPES = array(
		'text',
		'textarea',
		'number',
		'range',
		'email',
		'url',
		'password',
		'image',
		'file',
		'wysiwyg',
		'oembed',
		'select',
		'checkbox',
		'radio',
		'button_group',
		'true_false',
		'link',
		'post_object',
		'page_link',
		'relationship',
		'taxonomy',
		'user',
		'google_map',
		'date_picker',
		'date_time_picker',
		'time_picker',
		'color_picker',
		'message',
		'accordion',
		'tab',
		'group',
		'repeater',
		'clone',
		'gallery',
	);

	/**
	 * Key prefix of the other definitions an ACF 6.1+ export can hold, by bundle section.
	 *
	 * @var array<string,string>
	 */
	private const SECTIONS = array(
		'post_type_'       => 'post_types',
		'taxonomy_'        => 'taxonomies',
		'ui_options_page_' => 'options_pages',
	);

	/**
	 * Read JSON text.
	 *
	 * @param string $json Raw file contents.
	 * @return array<string,mixed> See {@see self::result()}.
	 */
	public function read( string $json ): array {
		$out = self::result();
		if ( strlen( $json ) > self::MAX_BYTES ) {
			$out['errors'][] = 'The file is larger than ' . self::MAX_BYTES . ' bytes.';
			return $out;
		}
		$data = json_decode( ltrim( $json, "\xEF\xBB\xBF" ), true );
		if ( ! is_array( $data ) ) {
			$out['errors'][] = 'The file is not valid JSON.';
			return $out;
		}
		return $this->readData( $data );
	}

	/**
	 * Read already decoded data.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return array<string,mixed> See {@see self::result()}.
	 */
	public function readData( array $data ): array {
		$out   = self::result();
		$items = array();
		if ( array_key_exists( 'collections', $data ) ) {
			if ( ! is_array( $data['collections'] ) ) {
				$out['errors'][] = '"collections" must be a list.';
				return $out;
			}
			if ( isset( $data['nf_schema_version'] ) && 1 !== $data['nf_schema_version'] ) {
				$out['errors'][] = 'Unsupported nf_schema_version; this version reads 1.';
				return $out;
			}
			$items = array_values( $data['collections'] );
			foreach ( array_values( self::SECTIONS ) as $section ) {
				foreach ( is_array( $data[ $section ] ?? null ) ? $data[ $section ] : array() as $def ) {
					if ( is_array( $def ) ) {
						$out[ $section ][] = $def;
					} else {
						$out['errors'][] = '"' . $section . '" holds an entry that is not an object.';
					}
				}
			}
		} elseif ( isset( $data['key'] ) ) {
			$items = array( $data ); // A single group file.
		} elseif ( array_is_list( $data ) ) {
			$items = $data; // ACF Tools export.
		} else {
			$out['errors'][] = 'Not an NF JSON bundle, an ACF export or an ACF group file.';
			return $out;
		}

		$seen = array();
		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) ) {
				$out['errors'][] = "Entry $i is not an object.";
				continue;
			}
			$key     = is_string( $item['key'] ?? null ) ? $item['key'] : '';
			$section = $this->section( $key );
			if ( null !== $section ) {
				$out[ $section ][] = $item;
				continue;
			}
			$this->collection( $item, $i, $out, $seen );
		}
		if ( array() === $out['errors'] && array() === $out['collections'] && array() === $out['skipped'] && array() === $out['post_types'] && array() === $out['taxonomies'] && array() === $out['options_pages'] ) {
			$out['errors'][] = 'The file holds no collections.';
		}
		$out['ok'] = array() === $out['errors'];
		return $out;
	}

	/**
	 * Empty result.
	 *
	 * @return array<string,mixed> `ok`; `collections` (valid, importable); `skipped` (collection key and reason);
	 *                             `post_types`, `taxonomies`, `options_pages`; `errors` (strings); `warnings`
	 *                             (code, path, message); `unknown_types` (type => field keys).
	 */
	private static function result(): array {
		return array(
			'ok'            => false,
			'collections'   => array(),
			'skipped'       => array(),
			'post_types'    => array(),
			'taxonomies'    => array(),
			'options_pages' => array(),
			'errors'        => array(),
			'warnings'      => array(),
			'unknown_types' => array(),
		);
	}

	/**
	 * Section of a non-collection definition, by key prefix.
	 *
	 * @param string $key Entry key.
	 * @return string|null
	 */
	private function section( string $key ): ?string {
		foreach ( self::SECTIONS as $prefix => $section ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return $section;
			}
		}
		return null;
	}

	/**
	 * Validate one collection and add it to the result.
	 *
	 * @param array<mixed>        $item Collection.
	 * @param int|string          $i    Position in the file.
	 * @param array<string,mixed> $out  Result.
	 * @param array<string,bool>  $seen Keys seen so far, collections and fields.
	 * @return void
	 */
	private function collection( array $item, int|string $i, array &$out, array &$seen ): void {
		$key  = is_string( $item['key'] ?? null ) ? $item['key'] : '';
		$errs = array();
		if ( 1 !== preg_match( '/^group_[A-Za-z0-9_]+$/', $key ) ) {
			$errs[] = "Entry $i: the collection key must look like group_xxx.";
		}
		if ( ! is_string( $item['title'] ?? null ) || '' === trim( $item['title'] ) ) {
			$errs[] = "$key: a title is required.";
		}
		if ( isset( $seen[ $key ] ) ) {
			$errs[] = "$key: appears more than once.";
		}
		$seen[ $key ] = true;
		if ( ! is_array( $item['fields'] ?? null ) || ! array_is_list( $item['fields'] ) ) {
			$errs[] = "$key: fields must be a list.";
		}
		$this->locations( $item['location'] ?? array(), $key, $errs );
		foreach ( array( 'menu_order', 'modified' ) as $prop ) {
			if ( isset( $item[ $prop ] ) && ! is_int( $item[ $prop ] ) && ! ( is_string( $item[ $prop ] ) && ctype_digit( $item[ $prop ] ) ) ) {
				$errs[] = "$key: $prop must be an integer.";
			}
		}
		if ( isset( $item['nf_hash'] ) && ( ! is_string( $item['nf_hash'] ) || ! str_starts_with( $item['nf_hash'], 'sha256:' ) ) ) {
			$errs[] = "$key: nf_hash must start with sha256:.";
		}

		$flex  = array();
		$count = 0;
		$local = array(
			'unknown_types' => array(),
			'warnings'      => array(),
		);
		if ( array() === $errs ) {
			$this->fields( $item['fields'], $key, $key, 1, $errs, $flex, $count, $seen, $local );
		}
		if ( array() !== $errs ) {
			array_push( $out['errors'], ...$errs );
			return;
		}
		if ( array() !== $flex ) {
			$out['skipped'][] = array(
				'key'    => $key,
				'reason' => 'flexible_content',
				'fields' => $flex,
			);
			$out['warnings'][] = array(
				'code'    => 'flexible_content',
				'path'    => $key,
				'message' => 'Flexible content is not supported; the collection is skipped.',
			);
			return;
		}
		foreach ( $local['unknown_types'] as $type => $keys ) {
			$out['unknown_types'][ $type ] = array_merge( $out['unknown_types'][ $type ] ?? array(), $keys );
		}
		array_push( $out['warnings'], ...$local['warnings'] );
		$out['collections'][] = $item;
	}

	/**
	 * Check location rules.
	 *
	 * @param mixed    $location Location value.
	 * @param string   $key      Collection key.
	 * @param string[] $errs     Errors, appended to.
	 * @return void
	 */
	private function locations( mixed $location, string $key, array &$errs ): void {
		if ( ! is_array( $location ) ) {
			$errs[] = "$key: location must be a list of rule groups.";
			return;
		}
		foreach ( $location as $group ) {
			if ( ! is_array( $group ) ) {
				$errs[] = "$key: a location group must be a list of rules.";
				continue;
			}
			foreach ( $group as $rule ) {
				$ok = is_array( $rule ) && is_string( $rule['param'] ?? null )
					&& in_array( $rule['operator'] ?? null, array( '==', '!=' ), true ) && is_string( $rule['value'] ?? null );
				if ( ! $ok ) {
					$errs[] = "$key: a location rule needs a param, an operator (== or !=) and a value.";
				}
			}
		}
	}

	/**
	 * Check a list of fields, recursing into sub fields.
	 *
	 * @param mixed               $fields Field list.
	 * @param string              $path   Path for messages.
	 * @param string              $group  Collection key.
	 * @param int                 $depth  Nesting depth.
	 * @param string[]            $errs   Errors, appended to.
	 * @param string[]            $flex   Paths of flexible content fields, appended to.
	 * @param int                 $count  Fields counted so far.
	 * @param array<string,bool>  $seen   Keys seen so far.
	 * @param array<string,mixed> $out    Result (unknown types and warnings are added to it).
	 * @return void
	 */
	private function fields( mixed $fields, string $path, string $group, int $depth, array &$errs, array &$flex, int &$count, array &$seen, array &$out ): void {
		if ( ! is_array( $fields ) ) {
			$errs[] = "$path: fields must be a list.";
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			$errs[] = "$path: sub fields nest deeper than " . self::MAX_DEPTH . ' levels.';
			return;
		}
		foreach ( $fields as $field ) {
			if ( ++$count > self::MAX_FIELDS ) {
				$errs[] = "$group: more than " . self::MAX_FIELDS . ' fields.';
				return;
			}
			if ( ! is_array( $field ) ) {
				$errs[] = "$path: a field is not an object.";
				continue;
			}
			$key  = is_string( $field['key'] ?? null ) ? $field['key'] : '';
			$type = is_string( $field['type'] ?? null ) ? $field['type'] : '';
			$here = '' !== $key ? $key : $path;
			if ( 1 !== preg_match( '/^field_[A-Za-z0-9_]+$/', $key ) ) {
				$errs[] = "$path: a field key must look like field_xxx.";
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				$errs[] = "$key: field key appears more than once.";
			}
			$seen[ $key ] = true;
			if ( '' === $type ) {
				$errs[] = "$key: a field type is required.";
				continue;
			}
			if ( ! is_string( $field['name'] ?? null ) ) {
				$errs[] = "$key: a field name is required.";
			}
			if ( 'flexible_content' === $type ) {
				$flex[] = $key;
			} elseif ( ! in_array( $type, self::KNOWN_TYPES, true ) ) {
				$out['unknown_types'][ $type ][] = $key;
				$out['warnings'][]               = array(
					'code'    => 'unknown_type',
					'path'    => $key,
					'message' => "Field type \"$type\" is unknown; it is kept as json storage with a read-only editor.",
				);
			}
			if ( isset( $field['choices'] ) && ! is_array( $field['choices'] ) ) {
				$errs[] = "$key: choices must be an object.";
			}
			if ( isset( $field['nf'] ) ) {
				$this->nf( $field['nf'], $key, $errs );
			}
			if ( isset( $field['sub_fields'] ) ) {
				$this->fields( $field['sub_fields'], $here, $group, $depth + 1, $errs, $flex, $count, $seen, $out );
			}
			foreach ( is_array( $field['layouts'] ?? null ) ? $field['layouts'] : array() as $layout ) {
				if ( is_array( $layout ) && is_array( $layout['sub_fields'] ?? null ) ) {
					$this->fields( $layout['sub_fields'], $here, $group, $depth + 1, $errs, $flex, $count, $seen, $out );
				}
			}
		}
	}

	/**
	 * Check a field's `nf` block.
	 *
	 * @param mixed    $nf   Block.
	 * @param string   $key  Field key.
	 * @param string[] $errs Errors, appended to.
	 * @return void
	 */
	private function nf( mixed $nf, string $key, array &$errs ): void {
		$allowed = array( 'filterable', 'rest_filterable', 'slot', 'count', 'count_date', 'storage', 'sort', 'rollups' );
		if ( ! is_array( $nf ) ) {
			$errs[] = "$key: nf must be an object.";
			return;
		}
		foreach ( array_keys( $nf ) as $prop ) {
			if ( ! in_array( $prop, $allowed, true ) ) {
				$errs[] = "$key: unknown nf setting \"" . (string) $prop . '".';
			}
		}
		foreach ( array( 'filterable', 'rest_filterable', 'count', 'count_date' ) as $prop ) {
			if ( isset( $nf[ $prop ] ) && ! is_bool( $nf[ $prop ] ) ) {
				$errs[] = "$key: nf.$prop must be true or false.";
			}
		}
		if ( isset( $nf['slot'] ) && ( ! is_string( $nf['slot'] ) || 1 !== preg_match( '/^(i[1-8]|n[1-4]|t[1-6]|s[1-8]|m[1-4])$/', $nf['slot'] ) ) ) {
			$errs[] = "$key: nf.slot is not a valid slot.";
		}
		if ( isset( $nf['storage'] ) && ! in_array( $nf['storage'], array( 'normalized', 'acf' ), true ) ) {
			$errs[] = "$key: nf.storage must be normalized or acf.";
		}
		if ( isset( $nf['sort'] ) ) {
			$enums = array(
				'mode'    => array( 'manual', 'on_save', 'on_read' ),
				'order'   => array( 'asc', 'desc' ),
				'compare' => array( 'locale', 'natural', 'binary' ),
				'empty'   => array( 'first', 'last' ),
			);
			if ( ! is_array( $nf['sort'] ) ) {
				$errs[] = "$key: nf.sort must be an object.";
			} else {
				foreach ( $nf['sort'] as $prop => $value ) {
					$bad = isset( $enums[ $prop ] ) ? ! in_array( $value, $enums[ $prop ], true ) : 'by' !== $prop || ! is_string( $value );
					if ( $bad ) {
						$errs[] = "$key: nf.sort." . (string) $prop . ' is not valid.';
					}
				}
			}
		}
		if ( isset( $nf['rollups'] ) ) {
			$ok = is_array( $nf['rollups'] );
			foreach ( $ok ? $nf['rollups'] : array() as $rollup ) {
				$ok = $ok && is_string( $rollup ) && 1 === preg_match( '/^(min|max|count):.+$/', $rollup );
			}
			if ( ! $ok ) {
				$errs[] = "$key: nf.rollups must be a list like min:name.";
			}
		}
	}
}
