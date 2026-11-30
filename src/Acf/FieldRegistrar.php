<?php
/**
 * Registers ACF field definitions in the NF field map.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

use NF\Storage\DataTable;
use NF\Storage\FieldDef;
use NF\Storage\FieldMap;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a field, a Series' sub-fields and a group's children into `nf_fields`. Used by the bridge (ACF active) and
 * by the standalone writer (fields registered locally).
 */
final class FieldRegistrar {

	/**
	 * Constructor.
	 *
	 * @param FieldMap $fields Field map.
	 */
	public function __construct( private FieldMap $fields ) {}

	/**
	 * Register a field (and a Series' sub-fields) in the field map.
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @return FieldDef
	 */
	public function ensure( array $field ): FieldDef {
		[ $table, $multi ] = TypeMap::storage( $field );
		$def               = $this->fields->register( (string) $field['key'], (string) ( $field['name'] ?? '' ), $table, $multi );
		if ( DataTable::Rows === $table ) {
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				if ( ! is_array( $sub ) || empty( $sub['key'] ) || 'repeater' === ( $sub['type'] ?? '' ) ) {
					continue;
				}
				[ $sub_table, $sub_multi ] = TypeMap::storage( $sub );
				if ( DataTable::None === $sub_table ) {
					// Link, Google Map and Group inside a Series are kept as JSON until Series rows recurse into children.
					$sub_table = DataTable::Json;
				}
				$this->fields->register( (string) $sub['key'], (string) ( $sub['name'] ?? '' ), $sub_table, $sub_multi, $def->id );
			}
		}
		$this->registerParts( $def, $field );
		foreach ( TypeMap::seamlessFields( $field ) as $cloned ) {
			$this->ensure( $cloned );
		}
		return $def;
	}

	/**
	 * Register the children of a group, link or Google Map field (recursively for nested groups).
	 *
	 * @param FieldDef            $owner Parent definition.
	 * @param array<string,mixed> $field ACF field.
	 * @return void
	 */
	private function registerParts( FieldDef $owner, array $field ): void {
		if ( DataTable::None !== $owner->table ) {
			return;
		}
		foreach ( TypeMap::composite( $field ) ?? array() as $part ) {
			$child = $this->fields->register( $part['key'], $part['name'], $part['table'], $part['multi'], $owner->id );
			if ( is_array( $part['field'] ) ) {
				$this->registerParts( $child, $part['field'] );
			}
		}
	}
}
