<?php
/**
 * Plain-text NF values of a post, for search and facet indexers.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the single-value text and textarea values of a post: top-level fields, fields inside a group and sub-field
 * values of every Series row. Each value is reported under the name of the top-level field that holds it, so an
 * indexer's field setting (a list of field names) applies to the whole group or Series. Reads only.
 */
final class SearchableText {

	/**
	 * Values read in this request, by post ID (one instance serves one request's indexing pass).
	 *
	 * @var array<int,array<int,array{name:string,key:string,value:string}>>
	 */
	private array $memo = array();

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
		if ( isset( $this->memo[ $id ] ) ) {
			return $this->memo[ $id ];
		}
		$this->memo[ $id ] = $this->read( $id );
		return $this->memo[ $id ];
	}

	/**
	 * Read a post's values.
	 *
	 * @param int $id Post ID.
	 * @return array<int,array{name:string,key:string,value:string}>
	 */
	private function read( int $id ): array {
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
					$this->collectRow( $series_row, $children[ $field_id ] ?? array(), $children, $name, $out );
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
	 * @param int                                                   $id   Post ID.
	 * @param array<string,mixed>                                   $row  Field row.
	 * @param string                                                $name Top-level field name.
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
	 * Collect the single-value text of one Series row, using the sub-fields' storage types; nested Series are walked.
	 *
	 * @param array<string,mixed>                                   $series_row Row values keyed by sub-field name.
	 * @param array<int,array<string,mixed>>                        $subs       Sub-field rows of the Series.
	 * @param array<int,array<int,array<string,mixed>>>             $children   Field rows by parent field ID.
	 * @param string                                                $name       Top-level field name.
	 * @param array<int,array{name:string,key:string,value:string}> $out        Collected values.
	 */
	private function collectRow( array $series_row, array $subs, array $children, string $name, array &$out ): void {
		foreach ( $subs as $sub ) {
			$value = $series_row[ (string) $sub['field_name'] ] ?? null;
			$table = (string) $sub['data_table'];
			if ( DataTable::Rows->value === $table && is_array( $value ) ) {
				foreach ( $value as $inner ) {
					if ( is_array( $inner ) ) {
						$this->collectRow( $inner, $children[ (int) ( $sub['field_id'] ?? 0 ) ] ?? array(), $children, $name, $out );
					}
				}
			} elseif ( in_array( $table, array( DataTable::Str->value, DataTable::Text->value ), true ) && 1 !== (int) $sub['multi'] ) {
				$this->push( $value, $name, (string) $sub['field_key'], $out );
			}
		}
	}

	/**
	 * Add a non-empty string value.
	 *
	 * @param mixed                                                 $value Value.
	 * @param string                                                $name  Top-level field name.
	 * @param string                                                $key   Field key.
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
