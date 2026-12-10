<?php
/**
 * The field map's shared rows (WP 3.21b).
 *
 * @package NF
 */

use NF\Storage\DataTable;
use NF\Storage\FieldMap;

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
		NF\Install\Schema::install();
		$this->clear();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->clear();
		( new FieldMap( nf_db() ) )->flush();
		parent::tear_down();
	}

	/**
	 * Delete this test's fields behind the field map's back.
	 *
	 * @return void
	 */
	private function clear(): void {
		nf_db()->execute( 'DELETE FROM ' . nf_db()->table( 'nf_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t321bm%' ) );
	}

	/**
	 * Registering a field keeps the shared rows complete without reading the table again.
	 */
	public function test_registered_field_joins_the_shared_rows(): void {
		global $wpdb;
		$db     = nf_db();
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
		$db = nf_db();
		$a  = new FieldMap( $db );
		$b  = new FieldMap( $db );
		$a->byKey( 'field_t321bm_x' );
		$b->byKey( 'field_t321bm_x' );
		$db->execute( 'INSERT INTO ' . $db->table( 'nf_fields' ) . " (field_key, field_name, parent_id, data_table, multi) VALUES ('field_t321bm_x', 't321bm_x', 0, 'str', 0)", array() );
		$this->assertSame( $a->register( 'field_t321bm_x', 't321bm_x', DataTable::Str )->id, $b->register( 'field_t321bm_x', 't321bm_x', DataTable::Str )->id );
		$this->assertCount( 1, FieldMap::topRows( $db )['t321bm_x'] );
	}

	/**
	 * A new map reads the table, so a field whose row is gone is registered again rather than found.
	 */
	public function test_new_map_reads_afresh(): void {
		$db = nf_db();
		$id = ( new FieldMap( $db ) )->register( 'field_t321bm_gone', 't321bm_gone', DataTable::Str )->id;
		$this->assertArrayHasKey( 't321bm_gone', FieldMap::topRows( $db ) );
		$this->clear();
		$fields = new FieldMap( $db );
		$this->assertNull( $fields->byKey( 'field_t321bm_gone' ) );
		$this->assertNotSame( $id, $fields->register( 'field_t321bm_gone', 't321bm_gone', DataTable::Str )->id );
	}
}
