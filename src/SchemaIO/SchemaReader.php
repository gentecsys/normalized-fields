<?php
/**
 * Reads and validates a schema file for import (WP 4.5a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\SchemaIO;

use NFields\Collections\CollectionSanitizer;
use NFields\Migration\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Turns NF JSON, an ACF or SCF Tools export, a single group object or an `acf-json` file into one normalised
 * bundle, and validates it against the rules in `contracts/nfields-json.schema.json`. Nothing is written and no PHP is
 * ever evaluated or unserialized. Unknown field types are listed with their `json` fallback; a collection with
 * flexible content is skipped. Messages hold text from the file: escape them on output.
 */
final class SchemaReader {

	/**
	 * Largest input read, in bytes.
	 */
	public const MAX_BYTES = 5242880;

	/**
	 * Most errors reported for one file.
	 */
	public const MAX_ERRORS = 100;

	/**
	 * Field types without a value, which may come without a name.
	 */
	private const NAMELESS = array( 'message', 'accordion', 'tab' );

	/**
	 * Key prefix of the other definitions an ACF 6.1+ export can hold, by bundle section.
	 */
	private const SECTIONS = array(
		'post_type_'       => 'post_types',
		'taxonomy_'        => 'taxonomies',
		'ui_options_page_' => 'options_pages',
	);

	/**
	 * On/off settings in an `nfields` block.
	 */
	private const NFIELDS_FLAGS = array( 'filterable', 'rest_filterable', 'count', 'count_date' );

	/**
	 * Values of the settings in `nfields.sort`; `by` is free text.
	 */
	private const NFIELDS_SORT = array(
		'mode'    => array( 'manual', 'on_save', 'on_read' ),
		'order'   => array( 'asc', 'desc' ),
		'compare' => array( 'locale', 'natural', 'binary' ),
		'empty'   => array( 'first', 'last' ),
	);

	/**
	 * Keys of the accepted collections and their fields.
	 *
	 * @var array<string,true>
	 */
	private array $seen = array();

	/**
	 * Keys in the collection being read.
	 *
	 * @var array<string,true>
	 */
	private array $keys = array();

	/**
	 * Errors of the collection being read.
	 *
	 * @var array<int,array{path:string,message:string}>
	 */
	private array $errors = array();

	/**
	 * Flexible content fields in the collection being read.
	 *
	 * @var string[]
	 */
	private array $flexible = array();

	/**
	 * Unknown types in the collection being read: field key => type.
	 *
	 * @var array<string,string>
	 */
	private array $unknown = array();

	/**
	 * Fields counted in the collection being read.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Read JSON text.
	 *
	 * @param string $json Raw file contents.
	 * @return array<string,mixed> See {@see self::result()}.
	 */
	public function read( string $json ): array {
		if ( strlen( $json ) > self::MAX_BYTES ) {
			/* translators: %s: file size, such as "5 MB". */
			return self::failed( sprintf( __( 'The file is larger than %s.', 'normalized-fields' ), (string) size_format( self::MAX_BYTES ) ) );
		}
		$data = json_decode( str_starts_with( $json, "\xEF\xBB\xBF" ) ? substr( $json, 3 ) : $json, true );
		return is_array( $data ) ? $this->readData( $data ) : self::failed( __( 'The file is not valid JSON.', 'normalized-fields' ) );
	}

	/**
	 * Read already decoded data.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return array<string,mixed> See {@see self::result()}.
	 */
	public function readData( array $data ): array {
		$out        = self::result();
		$this->seen = array();
		if ( array_key_exists( 'collections', $data ) ) {
			if ( ! is_array( $data['collections'] ) ) {
				return self::failed( __( '"collections" must be a list.', 'normalized-fields' ) );
			}
			if ( 1 !== ( $data['nfields_schema_version'] ?? 1 ) ) {
				return self::failed( __( 'The file was written by a newer version of Normalized Fields.', 'normalized-fields' ) );
			}
			$items = array_values( $data['collections'] );
			foreach ( self::SECTIONS as $section ) {
				foreach ( (array) ( $data[ $section ] ?? array() ) as $definition ) {
					if ( is_array( $definition ) ) {
						$out[ $section ][] = $definition;
					} else {
						/* translators: %s: part of the file, such as "post_types". */
						$out['errors'][] = self::error( $section, sprintf( __( '"%s" holds an entry that is not an object.', 'normalized-fields' ), $section ) );
					}
				}
			}
		} elseif ( isset( $data['key'] ) ) {
			$items = array( $data ); // A single group file.
		} elseif ( array_is_list( $data ) ) {
			$items = $data; // ACF Tools export.
		} else {
			return self::failed( __( 'This is not a Normalized Fields or ACF export.', 'normalized-fields' ) );
		}

		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) ) {
				/* translators: %d: position in the file. */
				$out['errors'][] = self::error( '', sprintf( __( 'Entry %d is not an object.', 'normalized-fields' ), $i + 1 ) );
				continue;
			}
			$section = self::section( $item['key'] ?? null );
			if ( null !== $section ) {
				$out[ $section ][] = $item;
				continue;
			}
			$this->collection( $item, $i + 1, $out );
		}
		if ( self::result() === $out ) {
			return self::failed( __( 'The file holds no collections.', 'normalized-fields' ) );
		}
		$out['ok']     = array() === $out['errors'];
		$out['errors'] = array_slice( $out['errors'], 0, self::MAX_ERRORS );
		return $out;
	}

	/**
	 * Empty result.
	 *
	 * @return array<string,mixed> `ok`; `collections` (valid, importable); `skipped` (collection key, reason, fields);
	 *                             `post_types`, `taxonomies`, `options_pages` (as read, not checked); `errors` (path,
	 *                             message); `warnings` (code, path, message); `unknown_types` (type => field keys). A
	 *                             path is empty, a collection key, or `group_key/field_key`.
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
	 * Result for a file that cannot be read at all.
	 *
	 * @param string $message What is wrong.
	 * @return array<string,mixed>
	 */
	private static function failed( string $message ): array {
		return array_merge( self::result(), array( 'errors' => array( self::error( '', $message ) ) ) );
	}

	/**
	 * One error.
	 *
	 * @param string $path    Where.
	 * @param string $message What is wrong.
	 * @return array{path:string,message:string}
	 */
	private static function error( string $path, string $message ): array {
		return array(
			'path'    => $path,
			'message' => $message,
		);
	}

	/**
	 * Section of a definition that is not a collection, by key prefix.
	 *
	 * @param mixed $key Entry key.
	 * @return string|null
	 */
	private static function section( mixed $key ): ?string {
		foreach ( self::SECTIONS as $prefix => $section ) {
			if ( is_string( $key ) && str_starts_with( $key, $prefix ) ) {
				return $section;
			}
		}
		return null;
	}

	/**
	 * Validate one collection and add it to the result.
	 *
	 * @param array<mixed>        $item     Collection.
	 * @param int                 $position Position in the file, from 1.
	 * @param array<string,mixed> $out      Result.
	 * @return void
	 */
	private function collection( array $item, int $position, array &$out ): void {
		$this->errors   = array();
		$this->flexible = array();
		$this->unknown  = array();
		$this->count    = 0;

		$key = is_string( $item['key'] ?? null ) ? $item['key'] : '';
		if ( 1 !== preg_match( '/^group_[A-Za-z0-9_]+$/D', $key ) ) {
			/* translators: 1: position in the file, 2: the key found. */
			$out['errors'][] = self::error( $key, sprintf( __( 'Entry %1$d has the key "%2$s". A collection key starts with group_ and holds letters, digits and underscores.', 'normalized-fields' ), $position, $key ) );
			return;
		}
		$this->keys = array( $key => true );
		if ( isset( $this->seen[ $key ] ) ) {
			$this->fail( $key, __( 'The collection is in the file more than once.', 'normalized-fields' ) );
		}
		if ( ! is_string( $item['title'] ?? null ) || '' === trim( $item['title'] ) ) {
			$this->fail( $key, __( 'The collection has no title.', 'normalized-fields' ) );
		}
		if ( array_key_exists( 'location', $item ) ) { // Left out, it stays out: an update keeps the site's rules.
			$item['location'] = $this->locations( $item['location'], $key );
		}
		foreach ( array( 'menu_order', 'modified' ) as $prop ) {
			if ( isset( $item[ $prop ] ) ) {
				$number = is_bool( $item[ $prop ] ) ? false : filter_var( $item[ $prop ], FILTER_VALIDATE_INT );
				if ( false === $number ) {
					/* translators: %s: name of a setting. */
					$this->fail( $key, sprintf( __( '"%s" must be a whole number.', 'normalized-fields' ), $prop ) );
				} else {
					$item[ $prop ] = $number;
				}
			}
		}
		if ( isset( $item['nfields_hash'] ) && ( ! is_string( $item['nfields_hash'] ) || ! str_starts_with( $item['nfields_hash'], 'sha256:' ) ) ) {
			$this->fail( $key, __( '"nfields_hash" is not a SHA-256 hash.', 'normalized-fields' ) );
		}
		$item['fields'] = $this->fields( $item['fields'] ?? null, $key, $key, 1 );

		if ( array() !== $this->flexible ) { // Never imported, so its other faults do not matter.
			$out['skipped'][]  = array(
				'key'    => $key,
				'reason' => 'flexible_content',
				'fields' => $this->flexible,
			);
			$out['warnings'][] = array(
				'code'    => 'flexible_content',
				'path'    => $key,
				'message' => __( 'The collection is skipped: flexible content is not supported.', 'normalized-fields' ),
			);
			return;
		}
		if ( array() !== $this->errors ) {
			array_push( $out['errors'], ...$this->errors );
			return;
		}
		foreach ( $this->unknown as $field => $type ) {
			$out['unknown_types'][ $type ][] = $field;

			$out['warnings'][] = array(
				'code'    => 'unknown_type',
				'path'    => $key . '/' . $field,
				/* translators: %s: field type. */
				'message' => sprintf( __( 'The field type "%s" is unknown. Its values are kept as JSON and can only be viewed.', 'normalized-fields' ), $type ),
			);
		}
		$this->seen          += $this->keys;
		$out['collections'][] = $item;
	}

	/**
	 * Record an error of the collection being read.
	 *
	 * @param string $path    Where.
	 * @param string $message What is wrong.
	 * @return void
	 */
	private function fail( string $path, string $message ): void {
		$this->errors[] = self::error( $path, $message );
	}

	/**
	 * Check location rules.
	 *
	 * @param mixed  $location Location value.
	 * @param string $path     Collection key.
	 * @return array<int,array<int,mixed>> Rules, with numbers as strings.
	 */
	private function locations( mixed $location, string $path ): array {
		if ( ! is_array( $location ) ) {
			$this->fail( $path, __( '"location" must be a list of rule groups.', 'normalized-fields' ) );
			return array();
		}
		$out = array();
		foreach ( array_values( $location ) as $i => $group ) {
			$out[ $i ] = array();
			foreach ( is_array( $group ) ? $group : array( $group ) as $rule ) {
				if ( is_array( $rule ) && is_int( $rule['value'] ?? null ) ) {
					$rule['value'] = (string) $rule['value'];
				}
				if ( ! is_array( $rule ) || ! is_string( $rule['param'] ?? null ) || ! in_array( $rule['operator'] ?? null, array( '==', '!=' ), true ) || ! is_string( $rule['value'] ?? null ) ) {
					$this->fail( $path, __( 'A location rule needs a param, an operator (== or !=) and a value.', 'normalized-fields' ) );
					continue;
				}
				$out[ $i ][] = $rule;
			}
		}
		return $out;
	}

	/**
	 * Check a list of fields and their sub fields.
	 *
	 * @param mixed  $fields Field list.
	 * @param string $path   Where the list is.
	 * @param string $group  Collection key.
	 * @param int    $depth  Nesting depth.
	 * @return array<int,array<string,mixed>> Fields, normalised.
	 */
	private function fields( mixed $fields, string $path, string $group, int $depth ): array {
		if ( ! is_array( $fields ) ) {
			$this->fail( $path, __( 'The fields must be a list.', 'normalized-fields' ) );
			return array();
		}
		if ( array() !== $fields && $depth > CollectionSanitizer::MAX_DEPTH ) {
			/* translators: %d: number of levels. */
			$this->fail( $path, sprintf( __( 'Fields are nested deeper than %d levels.', 'normalized-fields' ), CollectionSanitizer::MAX_DEPTH ) );
			return array();
		}
		$out = array();
		foreach ( $fields as $field ) {
			if ( ++$this->count > CollectionSanitizer::MAX_FIELDS ) {
				if ( CollectionSanitizer::MAX_FIELDS + 1 === $this->count ) {
					/* translators: %d: number of fields. */
					$this->fail( $group, sprintf( __( 'The collection has more than %d fields.', 'normalized-fields' ), CollectionSanitizer::MAX_FIELDS ) );
				}
				return $out;
			}
			$checked = is_array( $field ) ? $this->field( $field, $path, $group, $depth ) : null;
			if ( null !== $checked ) {
				$out[] = $checked;
			} elseif ( ! is_array( $field ) ) {
				$this->fail( $path, __( 'A field is not an object.', 'normalized-fields' ) );
			}
		}
		return $out;
	}

	/**
	 * Check one field and its sub fields.
	 *
	 * @param array<mixed> $field Field.
	 * @param string       $path  Where the field is.
	 * @param string       $group Collection key.
	 * @param int          $depth Nesting depth.
	 * @return array<string,mixed>|null The field, normalised; null when it cannot be read.
	 */
	private function field( array $field, string $path, string $group, int $depth ): ?array {
		$key  = is_string( $field['key'] ?? null ) ? $field['key'] : '';
		$type = is_string( $field['type'] ?? null ) ? $field['type'] : '';
		if ( 'flexible_content' === $type ) {
			$this->flexible[] = $key;
			return null;
		}
		if ( 1 !== preg_match( '/^field_[A-Za-z0-9_]+$/D', $key ) ) {
			/* translators: %s: the key found. */
			$this->fail( $path, sprintf( __( 'A field has the key "%s". A field key starts with field_ and holds letters, digits and underscores.', 'normalized-fields' ), $key ) );
			return null;
		}
		$path = $group . '/' . $key;
		if ( isset( $this->keys[ $key ] ) || isset( $this->seen[ $key ] ) ) {
			$this->fail( $path, __( 'The field key is in the file more than once.', 'normalized-fields' ) );
		}
		$this->keys[ $key ] = true;
		if ( '' === $type ) {
			$this->fail( $path, __( 'The field has no type.', 'normalized-fields' ) );
			return null;
		}
		if ( ! isset( $field['name'] ) && in_array( $type, self::NAMELESS, true ) ) {
			$field['name'] = '';
		}
		if ( ! is_string( $field['name'] ?? null ) ) { // It may be empty: ACF allows that for a clone.
			$this->fail( $path, __( 'The field has no name.', 'normalized-fields' ) );
		}
		if ( ! in_array( $type, self::types(), true ) ) {
			$this->unknown[ $key ] = $type;
		}
		if ( isset( $field['choices'] ) && ! is_array( $field['choices'] ) ) {
			$this->fail( $path, __( 'The choices must be a list.', 'normalized-fields' ) );
		}
		if ( isset( $field['nfields'] ) ) {
			$field['nfields'] = $this->settings( $field['nfields'], $path );
		}
		if ( isset( $field['sub_fields'] ) ) {
			$field['sub_fields'] = $this->fields( $field['sub_fields'], $path, $group, $depth + 1 );
		}
		return $field;
	}

	/**
	 * Field types with storage of their own: the scanner's, and those a collection may hold on this site.
	 *
	 * @return string[]
	 */
	private static function types(): array {
		/** This filter is documented in src/Collections/CollectionSanitizer.php */
		$types = (array) apply_filters( 'nfields/collections/field_types', CollectionSanitizer::TYPES ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return array_merge( Scanner::KNOWN_TYPES, $types );
	}

	/**
	 * Check a field's `nfields` block.
	 *
	 * @param mixed  $nf   Block.
	 * @param string $path Field path.
	 * @return array<string,mixed> Block, with the on/off settings as booleans (the builder stores 1).
	 */
	private function settings( mixed $nf, string $path ): array {
		if ( ! is_array( $nf ) ) {
			$this->fail( $path, __( '"nfields" must be an object.', 'normalized-fields' ) );
			return array();
		}
		foreach ( $nf as $prop => $value ) {
			$ok = match ( true ) {
				in_array( $prop, self::NFIELDS_FLAGS, true ) => in_array( $value, array( true, false, 1, 0, '1', '0' ), true ),
				'slot' === $prop => is_string( $value ) && 1 === preg_match( '/^(i[1-8]|n[1-4]|t[1-6]|s[1-8]|m[1-4])$/D', $value ),
				'storage' === $prop => in_array( $value, array( 'normalized', 'acf' ), true ),
				'sort' === $prop => self::validSort( $value ),
				'rollups' === $prop => self::validRollups( $value ),
				default => false,
			};
			if ( ! $ok ) {
				/* translators: %s: name of a setting, such as "nfields.slot". */
				$this->fail( $path, sprintf( __( 'The setting "%s" is unknown or has a value that is not valid.', 'normalized-fields' ), 'nfields.' . $prop ) );
			} elseif ( in_array( $prop, self::NFIELDS_FLAGS, true ) ) {
				$nf[ $prop ] = (bool) $value;
			}
		}
		return $nf;
	}

	/**
	 * Whether `nfields.sort` is valid.
	 *
	 * @param mixed $sort Value.
	 * @return bool
	 */
	private static function validSort( mixed $sort ): bool {
		foreach ( is_array( $sort ) ? $sort : array( '' => $sort ) as $prop => $value ) {
			if ( 'by' === $prop ? ! is_string( $value ) : ! in_array( $value, self::NFIELDS_SORT[ $prop ] ?? array(), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether `nfields.rollups` is valid: a list like `min:session_date`.
	 *
	 * @param mixed $rollups Value.
	 * @return bool
	 */
	private static function validRollups( mixed $rollups ): bool {
		foreach ( is_array( $rollups ) ? $rollups : array( $rollups ) as $rollup ) {
			if ( ! is_string( $rollup ) || 1 !== preg_match( '/^(min|max|count):.+$/', $rollup ) ) {
				return false;
			}
		}
		return is_array( $rollups );
	}
}
