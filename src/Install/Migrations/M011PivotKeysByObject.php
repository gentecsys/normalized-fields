<?php
/**
 * Schema 11: the pivot's keys end in object_id.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Migrations;

use NFields\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Adds object_id to the end of nfields_pivot's keys, in one ALTER.
 *
 * NF orders by a value, then by object ID. InnoDB stores the primary key in every secondary key, but the server reads
 * that order from a key only when the key names the column; without it, every list sorted all its matching rows.
 *
 * Runs before dbDelta, which can't change a key. Keys keep their names, so NF's queries work before the upgrade too.
 */
final class M011PivotKeysByObject implements BeforeSchemaInterface {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface|null $db Backend; defaults to nfields_db().
	 */
	public function __construct( private ?BackendInterface $db = null ) {}

	/**
	 * Version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 11;
	}

	/**
	 * Rebuild the keys that don't end in object_id.
	 *
	 * @return void
	 */
	public function up(): void {
		$db = $this->db ?? nfields_db();
		if ( 'mysql' !== $db->name() ) {
			return;
		}
		$table = $db->table( 'nfields_pivot' );
		$keys  = array();
		foreach ( $db->select(
			'SELECT INDEX_NAME AS k, COLUMN_NAME AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			array( $table )
		) as $row ) {
			$keys[ (string) $row['k'] ][] = (string) $row['c'];
		}
		$alter = array();
		foreach ( $keys as $name => $columns ) {
			// NF's own keys alone, as Schema::pivotTable() names them.
			if ( 1 === preg_match( '/^(by_(published|modified|title|author)|[ints]\d)$/', $name ) && ! in_array( 'object_id', $columns, true ) ) {
				$alter[] = "DROP KEY {$name}, ADD KEY {$name} (" . implode( ', ', $columns ) . ', object_id)';
			}
		}
		if ( array() !== $alter ) {
			$db->execute( "ALTER TABLE {$table} " . implode( ', ', $alter ) );
		}
	}
}
