<?php
/**
 * Backend copy of identity, pivot and count tables (WP 5.7b).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Migration\Backend\TableCopier;
use NFields\Migration\Backend\TableSpec;

require_once __DIR__ . '/CopyTargetBackend.php';

// phpcs:disable WordPress.DB.PreparedSQL -- Fixture SQL with fixed names.

/**
 * IDs stay the same, so every reference in the copy still points at the right row.
 */
class StructuralCopyTest extends WP_UnitTestCase {

	/**
	 * Source backend.
	 *
	 * @var MysqlBackend
	 */
	private MysqlBackend $source;

	/**
	 * Target backend.
	 *
	 * @var NFIELDS_Test_Copy_Target
	 */
	private NFIELDS_Test_Copy_Target $target;

	/**
	 * Set up: empty copies of the structural tables and some rows.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		$this->source = new MysqlBackend();
		$this->target = new NFIELDS_Test_Copy_Target( $this->source );
		foreach ( TableSpec::structural() as $spec ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $spec->table ) . '`' );
			$this->source->execute( 'CREATE TABLE `' . $this->target->table( $spec->table ) . '` LIKE `' . $this->source->table( $spec->table ) . '`' );
			$this->source->execute( 'DELETE FROM `' . $this->source->table( $spec->table ) . '`' );
		}
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_fields' ) . '` (field_id, field_key, field_name, parent_id, data_table) VALUES (7, ?, ?, 0, ?), (12, ?, ?, 0, ?)', array( 'field_a', 'a', 'str', 'field_b', 'b', 'int' ) );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_pivot_sets' ) . '` (pivot_id, object_type, subtype) VALUES (3, 1, ?)', array( 'post' ) );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_pivot' ) . '` (pivot_id, object_id, status, m1, m2) VALUES (3, 40, 1, 18446744073709551615, 5)' );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_dict' ) . '` (dict_id, field_id, value, bit) VALUES (9, 12, ?, 63)', array( 'red' ) );
	}

	/**
	 * Tear down: remove the copies.
	 */
	public function tear_down() {
		foreach ( TableSpec::structural() as $spec ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $spec->table ) . '`' );
		}
		parent::tear_down();
	}

	/**
	 * Identity values and pivot data arrive unchanged, and a repeat changes nothing.
	 */
	public function test_ids_and_slots_are_kept(): void {
		$copier = new TableCopier( $this->source, $this->target );
		for ( $pass = 0; $pass < 2; $pass++ ) {
			foreach ( TableSpec::structural() as $spec ) {
				$cursor = null;
				do {
					$res    = $copier->copy( $spec, $cursor, 1 );
					$cursor = $res['cursor'];
				} while ( ! $res['done'] );
				$copier->finish( $spec );
			}
		}
		$fields = $this->target->select( 'SELECT field_id, field_key FROM `' . $this->target->table( 'nfields_fields' ) . '` ORDER BY field_id' );
		$this->assertSame( array( '7', '12' ), array_column( $fields, 'field_id' ) );
		$pivot = $this->target->select( 'SELECT m1, m2 FROM `' . $this->target->table( 'nfields_pivot' ) . '`' );
		$this->assertCount( 1, $pivot );
		$this->assertSame( '18446744073709551615', (string) $pivot[0]['m1'] );
		$dict = $this->target->select( 'SELECT dict_id, bit FROM `' . $this->target->table( 'nfields_dict' ) . '`' );
		$this->assertSame( array( '9', '63' ), array( (string) $dict[0]['dict_id'], (string) $dict[0]['bit'] ) );
	}

	/**
	 * Identity tables come before anything that refers to them.
	 */
	public function test_structural_order(): void {
		$names = array_map( static fn( TableSpec $s ): string => $s->table, TableSpec::structural() );
		$this->assertLessThan( array_search( 'nfields_pivot', $names, true ), array_search( 'nfields_pivot_sets', $names, true ) );
		$this->assertNotNull( TableSpec::find( 'nfields_row_pivot' ) );
		$this->assertSame( 'dict_id', TableSpec::find( 'nfields_dict' )->identity );
	}
}
