<?php
/**
 * Registers ACF field definitions in the NF field map.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Storage\DataTable;
use NFields\Storage\FieldDef;
use NFields\Storage\FieldMap;
use NFields\Storage\FieldRetype;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a field, a Series' sub-fields and a group's children into `nfields_fields`. Used by the bridge (ACF active) and
 * by the standalone writer (fields registered locally).
 */
final class FieldRegistrar {

	/**
	 * Constructor.
	 *
	 * @param FieldMap $fields Field map.
	 */
	/**
	 * Constructor.
	 *
	 * @param FieldMap         $fields Field map.
	 * @param FieldRetype|null $retype Type changes (null: the plugin's).
	 */
	public function __construct( private FieldMap $fields, private ?FieldRetype $retype = null ) {}

	/**
	 * Register a field; when it is registered with other storage (its type changed), move it first.
	 *
	 * @param string    $key      Field key.
	 * @param string    $name     Field name.
	 * @param DataTable $table    Data table.
	 * @param bool      $multi    Multi-valued.
	 * @param int       $parentId Parent field_id.
	 * @return FieldDef
	 */
	private function put( string $key, string $name, DataTable $table, bool $multi, int $parentId = 0 ): FieldDef {
		$existing = $this->fields->byKey( $key );
		if ( null !== $existing && ( $existing->table !== $table || $existing->multi !== $multi ) ) {
			$this->retype ??= \NFields\Plugin::retype();
			$this->retype->retype( $existing, $table, $multi );
		}
		if ( null !== $existing && '' !== $name && $existing->name !== $name ) {
			$this->fields->rename( $key, $name );
		}
		return $this->fields->register( $key, $name, $table, $multi, $parentId );
	}

	/**
	 * Register a field (and a Series' sub-fields) in the field map.
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @return FieldDef
	 */
	public function ensure( array $field ): FieldDef {
		[ $table, $multi ] = TypeMap::storage( $field );
		$def               = $this->put( (string) $field['key'], (string) ( $field['name'] ?? '' ), $table, $multi );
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
				$this->put( (string) $sub['key'], (string) ( $sub['name'] ?? '' ), $sub_table, $sub_multi, $def->id );
			}
		}
		$this->registerParts( $def, $field );
		foreach ( TypeMap::seamlessFields( $field ) as $cloned ) {
			$this->ensure( $cloned );
		}
		return $def;
	}

	/**
	 * Fields of a definition already registered with a different storage than the definition now needs (a type
	 * change that would move their values to another table). Walks the same fields ensure() registers.
	 *
	 * @param array<string,mixed> $field    ACF field array.
	 * @param array<string,true>  $flagOnly Receives the keys whose only change is the multi flag.
	 * @return array<string,string> Field key => field label or name.
	 */
	public function conflicts( array $field, array &$flagOnly = array() ): array {
		$out               = array();
		[ $table, $multi ] = TypeMap::storage( $field );
		$this->check( $field, $table, $multi, $out, $flagOnly );
		if ( DataTable::Rows === $table ) {
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				if ( ! is_array( $sub ) || empty( $sub['key'] ) || 'repeater' === ( $sub['type'] ?? '' ) ) {
					continue;
				}
				[ $sub_table, $sub_multi ] = TypeMap::storage( $sub );
				$this->check( $sub, DataTable::None === $sub_table ? DataTable::Json : $sub_table, $sub_multi, $out, $flagOnly );
			}
		}
		if ( DataTable::None === $table ) {
			$this->checkParts( $field, $out, $flagOnly );
		}
		foreach ( TypeMap::seamlessFields( $field ) as $cloned ) {
			$out += $this->conflicts( $cloned, $flagOnly );
		}
		return $out;
	}

	/**
	 * Composite parts (Group sub-fields, link and map parts) of a field stored as parts, checked recursively.
	 *
	 * @param array<string,mixed>  $field Field.
	 * @param array<string,string> $out   Conflicts so far.
	 * @param array<string,true>   $flagOnly Keys whose only change is the multi flag.
	 * @return void
	 */
	private function checkParts( array $field, array &$out, array &$flagOnly ): void {
		foreach ( TypeMap::composite( $field ) ?? array() as $part ) {
			$sub = is_array( $part['field'] ) ? $part['field'] : array( 'name' => $part['name'] );
			$this->check( array( 'key' => $part['key'] ) + $sub, $part['table'], $part['multi'], $out, $flagOnly );
			if ( DataTable::None === $part['table'] && is_array( $part['field'] ) ) {
				$this->checkParts( $part['field'], $out, $flagOnly );
			}
		}
	}

	/**
	 * Record a field whose registered storage differs from the wanted one.
	 *
	 * @param array<string,mixed>  $field Field (key, label, name).
	 * @param DataTable            $table Wanted table.
	 * @param bool                 $multi Wanted multi flag.
	 * @param array<string,string> $out   Conflicts so far.
	 * @param array<string,true>   $flagOnly Keys whose only change is the multi flag.
	 * @return void
	 */
	private function check( array $field, DataTable $table, bool $multi, array &$out, array &$flagOnly ): void {
		$key = (string) ( $field['key'] ?? '' );
		$def = '' === $key ? null : $this->fields->byKey( $key );
		if ( null !== $def && ( $def->table !== $table || $def->multi !== $multi ) ) {
			if ( $def->table === $table ) {
				$flagOnly[ $key ] = true;
			}
			$out[ $key ] = (string) ( $field['label'] ?? '' ) !== '' ? (string) $field['label'] : (string) ( $field['name'] ?? $key );
		}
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
			$child = $this->put( $part['key'], $part['name'], $part['table'], $part['multi'], $owner->id );
			if ( is_array( $part['field'] ) ) {
				$this->registerParts( $child, $part['field'] );
			}
		}
	}
}
