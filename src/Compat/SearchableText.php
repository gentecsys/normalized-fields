<?php
/**
 * Plain-text NF values of a post, for search and facet indexers.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Compat;

use NF\Storage\DataTable;
use NF\Storage\ObjectType;
use NF\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the single-value text and textarea values of a post: top-level fields, fields inside a group and sub-field
 * values of every Series row. Each value is reported under the name of the top-level field that holds it, so an
 * indexer's field setting (a list of field names) applies to the whole group or Series. Reads only.
 */
final class SearchableText {

	/**
	 * Constructor.
	 *
	 * @param Store    $store  Value store.
	 * @param \Closure $fields Returns every field row (`FieldMap::rows()` shape).
	 */
	public function __construct( private Store $store, private \Closure $fields ) {}

	/**
	 * Text values of a post.
	 *
	 * @param int $id Post ID.
	 * @return array<int,array{name:string,key:string,value:string}> One entry per value, in field order.
	 */
	public function values( int $id ): array {
		$rows     = ( $this->fields )();
		$children = array();
		foreach ( $rows as $row ) {
			$children[ (int) $row['parent_id'] ][] = $row;
		}
		$out = array();
		foreach ( array_keys( $this->store->topLevelWithValues( ObjectType::Post, $id ) ) as $field_id ) {
			$row = $rows[ $field_id ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$name  = (string) $row['field_name'];
			$table = (string) $row['data_table'];
			if ( DataTable::Rows->value === $table ) {
				foreach ( $this->store->getRows( ObjectType::Post, $id, (string) $row['field_key'] ) as $series_row ) {
					$this->collectRow( $series_row, $name, (string) $row['field_key'], $out );
				}
			} elseif ( DataTable::None->value === $table ) {
				foreach ( $children[ $field_id ] ?? array() as $child ) {
					$this->collectField( $id, $child, $name, $out );
				}
			} else {
				$this->collectField( $id, $row, $name, $out );
			}
		}
		return $out;
	}

	/**
	 * Collect one field's value when it is single-value text.
	 *
	 * @param int                                                    $id   Post ID.
	 * @param array<string,mixed>                                    $row  Field row.
	 * @param string                                                 $name Top-level field name.
	 * @param array<int,array{name:string,key:string,value:string}> $out  Collected values.
	 */
	private function collectField( int $id, array $row, string $name, array &$out ): void {
		if ( ! in_array( (string) $row['data_table'], array( DataTable::Str->value, DataTable::Text->value ), true ) || 1 === (int) $row['multi'] ) {
			return;
		}
		$value = $this->store->get( ObjectType::Post, $id, (string) $row['field_key'] );
		$this->push( $value, $name, (string) $row['field_key'], $out );
	}

	/**
	 * Collect the string values of one Series row (sub-fields keyed by name; nested rows are walked too).
	 *
	 * @param array<string,mixed>                                    $series_row Row values.
	 * @param string                                                 $name       Top-level field name.
	 * @param string                                                 $key        Series field key.
	 * @param array<int,array{name:string,key:string,value:string}> $out        Collected values.
	 */
	private function collectRow( array $series_row, string $name, string $key, array &$out ): void {
		foreach ( $series_row as $value ) {
			if ( is_array( $value ) ) {
				$this->collectRow( $value, $name, $key, $out );
			} else {
				$this->push( $value, $name, $key, $out );
			}
		}
	}

	/**
	 * Add a non-empty string value.
	 *
	 * @param mixed                                                  $value Value.
	 * @param string                                                 $name  Top-level field name.
	 * @param string                                                 $key   Field key.
	 * @param array<int,array{name:string,key:string,value:string}> $out   Collected values.
	 */
	private function push( mixed $value, string $name, string $key, array &$out ): void {
		if ( is_string( $value ) && '' !== trim( wp_strip_all_tags( $value ) ) ) {
			$out[] = array(
				'name'  => $name,
				'key'   => $key,
				'value' => wp_strip_all_tags( $value ),
			);
		}
	}
}
