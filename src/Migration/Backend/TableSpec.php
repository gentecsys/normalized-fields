<?php
/**
 * A table the backend copy knows how to move.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration\Backend;

defined( 'ABSPATH' ) || exit;

/**
 * Logical table name and the columns that make a row unique, in the order the copy walks them.
 */
final class TableSpec {

	/**
	 * Typed value tables keep one row per object, field, row and position.
	 */
	private const VALUE_KEY = array( 'object_type', 'object_id', 'field_id', 'row_id', 'position' );

	/**
	 * Constructor.
	 *
	 * @param string   $table Logical table name (contracts/schema.sql, without prefix).
	 * @param string[] $key   Columns that make a row unique, in walk order.
	 * @param string   $identity Auto-increment column that keeps its value in the copy ('' for none).
	 * @param string[] $unsigned BIGINT UNSIGNED columns (MySQL) that are signed BIGINT on PostgreSQL.
	 */
	public function __construct(
		public readonly string $table,
		public readonly array $key,
		public readonly string $identity = '',
		public readonly array $unsigned = array()
	) {}

	/**
	 * Tables with no identity column and no derived data, copied by key. `nfields_meta` (schema version and environment
	 * stamp) is never copied: each database keeps its own. The `nfields_user_*` tables sit on the base prefix and need
	 * `site_id = 0` on PostgreSQL, so they are left to a later step.
	 *
	 * Each copy reads and writes the site the backend currently points at; run it once per site.
	 *
	 * @return TableSpec[]
	 */
	public static function keyed(): array {
		$out = array(
			new self( 'nfields_archive', array( 'object_type', 'object_id' ) ),
			new self( 'nfields_definitions', array( 'kind', 'def_key' ) ),
		);
		foreach ( array( 'int', 'dec', 'date', 'str', 'text', 'json' ) as $type ) {
			$out[] = new self( 'nfields_' . $type, self::VALUE_KEY );
		}
		return $out;
	}

	/**
	 * Per-site tables with IDs that other rows point at, then the pivots, dictionary slots and counts, in copy order
	 * (an ID table always before a table that refers to it). Identity values are kept, so every reference stays valid.
	 * `nfields_count_cache` is derived and rebuilt, so it is not copied. The target must be empty: a row whose unique value
	 * (field key, pivot set, dictionary value) already sits under another ID is a conflict the verify step reports.
	 *
	 * @return TableSpec[]
	 */
	public static function structural(): array {
		return array(
			new self( 'nfields_fields', array( 'field_id' ), 'field_id' ),
			new self( 'nfields_rows', array( 'row_id' ), 'row_id' ),
			new self( 'nfields_pivot_sets', array( 'pivot_id' ), 'pivot_id' ),
			new self( 'nfields_dict', array( 'dict_id' ), 'dict_id' ),
			new self( 'nfields_pivot_slots', array( 'pivot_id', 'repeater_id', 'slot' ) ),
			new self( 'nfields_pivot', array( 'pivot_id', 'object_id' ), '', array( 'm1', 'm2', 'm3', 'm4' ) ),
			new self( 'nfields_row_pivot', array( 'row_id' ), '', array( 'm1' ) ),
			new self( 'nfields_count', array( 'pivot_id', 'status', 'dim', 'val', 'day' ) ),
		);
	}

	/**
	 * One spec by logical name.
	 *
	 * @param string $table Logical table name.
	 * @return TableSpec|null
	 */
	public static function find( string $table ): ?TableSpec {
		foreach ( array_merge( self::keyed(), self::structural() ) as $spec ) {
			if ( $spec->table === $table ) {
				return $spec;
			}
		}
		return null;
	}
}
