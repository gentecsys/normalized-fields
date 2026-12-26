<?php
/**
 * A table the backend copy knows how to move.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration\Backend;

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
	 */
	public function __construct(
		public readonly string $table,
		public readonly array $key
	) {}

	/**
	 * Tables with no identity column and no derived data, copied by key. `nf_meta` (schema version and environment
	 * stamp) is never copied: each database keeps its own. The `nf_user_*` tables sit on the base prefix and need
	 * `site_id = 0` on PostgreSQL, so they are left to a later step.
	 *
	 * Each copy reads and writes the site the backend currently points at; run it once per site.
	 *
	 * @return TableSpec[]
	 */
	public static function keyed(): array {
		$out = array(
			new self( 'nf_archive', array( 'object_type', 'object_id' ) ),
			new self( 'nf_definitions', array( 'kind', 'def_key' ) ),
		);
		foreach ( array( 'int', 'dec', 'date', 'str', 'text', 'json' ) as $type ) {
			$out[] = new self( 'nf_' . $type, self::VALUE_KEY );
		}
		return $out;
	}

	/**
	 * One spec by logical name.
	 *
	 * @param string $table Logical table name.
	 * @return TableSpec|null
	 */
	public static function find( string $table ): ?TableSpec {
		foreach ( self::keyed() as $spec ) {
			if ( $spec->table === $table ) {
				return $spec;
			}
		}
		return null;
	}
}
