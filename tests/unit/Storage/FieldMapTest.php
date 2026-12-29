<?php
/**
 * The field map's shared rows (WP 3.21b).
 *
 * @package NF
 */

use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;

/**
 * One read per request, new fields added to it, and a fresh read by a new map.
 */
class FieldMapTest extends WP_UnitTestCase {

	/**
	 * Tables.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		$this->clear();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->clear();
		( new FieldMap( nfields_db() ) )->flush();
		parent::tear_down();
	}

	/**
	 * Delete this test's fields behind the field map's back.
	 *
	 * @return void
	 */
	private function clear(): void {
		nfields_db()->execute( 'DELETE FROM ' . nfields_db()->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t321bm%' ) );
	}

	/**
	 * Registering a field keeps the shared rows complete without reading the table again.
	 */
	public function test_registered_field_joins_the_shared_rows(): void {
		global $wpdb;
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		FieldMap::rows( $db );
		$parent = $fields->register( 'field_t321bm_rows', 't321bm_rows', DataTable::Rows );
		$child  = $fields->register( 'field_t321bm_sub', 't321bm_sub', DataTable::Str, false, $parent->id );
		$before = $wpdb->num_queries;
		$rows   = FieldMap::rows( $db );
		$top    = FieldMap::topRows( $db );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertSame( 'field_t321bm_sub', $rows[ $child->id ]['field_key'] );
		$this->assertSame( array( $parent->id ), array_map( 'intval', array_column( $top['t321bm_rows'], 'field_id' ) ) );
		$this->assertArrayNotHasKey( 't321bm_sub', $top );
		$this->assertSame( array( $child->id ), array_map( static fn( $d ): int => $d->id, $fields->children( $parent->id ) ) );
	}

	/**
	 * A field another request added is found by register(), and is listed once however many maps find it.
	 */
	public function test_field_added_elsewhere_is_listed_once(): void {
		$db = nfields_db();
		$a  = new FieldMap( $db );
		$b  = new FieldMap( $db );
		$a->byKey( 'field_t321bm_x' );
		$b->byKey( 'field_t321bm_x' );
		$db->execute( 'INSERT INTO ' . $db->table( 'nfields_fields' ) . " (field_key, field_name, parent_id, data_table, multi) VALUES ('field_t321bm_x', 't321bm_x', 0, 'str', 0)", array() );
		$this->assertSame( $a->register( 'field_t321bm_x', 't321bm_x', DataTable::Str )->id, $b->register( 'field_t321bm_x', 't321bm_x', DataTable::Str )->id );
		$this->assertCount( 1, FieldMap::topRows( $db )['t321bm_x'] );
	}

	/**
	 * Another request registers the same key between register()'s lookup and its insert: its row is used.
	 */
	public function test_key_registered_by_another_request_meanwhile(): void {
		global $wpdb;
		$fields = new FieldMap( nfields_db() );
		$first  = $this->insertFirst();
		$log    = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$quiet  = $wpdb->suppress_errors( true );
		try {
			$def = $fields->register( 'field_t321bm_race', 't321bm_race', DataTable::Str );
		} finally {
			$wpdb->suppress_errors( $quiet );
			ini_set( 'error_log', (string) $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
		$this->assertSame( 1, $first->runs );
		$rows = nfields_db()->select( 'SELECT field_id FROM ' . nfields_db()->table( 'nfields_fields' ) . " WHERE field_key = 'field_t321bm_race'" );
		$this->assertSame( array( $def->id ), array_map( 'intval', array_column( $rows, 'field_id' ) ) );
		$this->assertSame( $def->id, $fields->byKey( 'field_t321bm_race' )->id );
	}

	/**
	 * Run the next insert into the field table twice, as if another request had sent it first.
	 *
	 * @return object{runs:int} How often it was doubled.
	 */
	private function insertFirst(): object {
		$state  = (object) array( 'runs' => 0 );
		$double = static function ( string $sql ) use ( &$double, $state ): string {
			global $wpdb;
			if ( str_starts_with( $sql, 'INSERT INTO ' . nfields_db()->table( 'nfields_fields' ) ) ) {
				remove_filter( 'query', $double );
				++$state->runs;
				$wpdb->query( $sql ); // phpcs:ignore WordPress.DB
			}
			return $sql;
		};
		add_filter( 'query', $double );
		return $state;
	}

	/**
	 * A new map reads the table, so a field whose row is gone is registered again rather than found.
	 */
	public function test_new_map_reads_afresh(): void {
		$db = nfields_db();
		$id = ( new FieldMap( $db ) )->register( 'field_t321bm_gone', 't321bm_gone', DataTable::Str )->id;
		$this->assertArrayHasKey( 't321bm_gone', FieldMap::topRows( $db ) );
		$this->clear();
		$fields = new FieldMap( $db );
		$this->assertNull( $fields->byKey( 'field_t321bm_gone' ) );
		$this->assertNotSame( $id, $fields->register( 'field_t321bm_gone', 't321bm_gone', DataTable::Str )->id );
	}
}
