<?php
/**
 * Saved-empty marker (WP 3.6b2).
 *
 * @package NF
 */

use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * A field saved empty is told apart from one never saved, without a value in the typed table.
 */
class StoreSavedEmptyTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Install tables and register one scalar and one multi-valued field.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t36b2%' ) );
		$fields->flush();
		$fields->register( 'field_t36b2_num', 't36b2_num', DataTable::Dec, false );
		$fields->register( 'field_t36b2_tags', 't36b2_tags', DataTable::Str, true );
		$this->store = new Store( $db, $fields );
	}

	/**
	 * Marker, values and deletes interact as ACF's meta rows do.
	 */
	public function test_marker_lifecycle(): void {
		$id = self::factory()->post->create();
		foreach ( array( 'field_t36b2_num', 'field_t36b2_tags' ) as $key ) {
			$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, $key ), 'never saved' );
			$this->store->setEmpty( ObjectType::Post, $id, $key );
			$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, $key ), 'saved empty' );
		}
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36b2_num' ) );
		$this->assertSame( array(), $this->store->get( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->assertSame( array( $id => null ), $this->store->getMany( ObjectType::Post, array( $id ), 'field_t36b2_num' ) );
		$this->assertSame( array( $id => array() ), $this->store->getMany( ObjectType::Post, array( $id ), 'field_t36b2_tags' ) );

		// A value replaces the marker.
		$this->store->set( ObjectType::Post, $id, 'field_t36b2_num', 4.5 );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36b2_num' ) );
		$this->assertSame( '4.5', rtrim( rtrim( (string) $this->store->get( ObjectType::Post, $id, 'field_t36b2_num' ), '0' ), '.' ) );

		// Saving empty replaces the value; deleting removes the marker.
		$this->store->setEmpty( ObjectType::Post, $id, 'field_t36b2_num' );
		$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36b2_num' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36b2_num' ) );
		$this->store->delete( ObjectType::Post, $id, 'field_t36b2_num' );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36b2_num' ) );

		// A batch read answers the marker from memory, per object.
		$other = self::factory()->post->create();
		$this->store->forgetSavedEmpty();
		$this->store->getMany( ObjectType::Post, array( $id, $other ), 'field_t36b2_tags' );
		$before = get_num_queries();
		$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $other, 'field_t36b2_tags' ) );
		$this->assertSame( $before, get_num_queries(), 'No query after a batch read' );

		// An empty array is told from '', read alone or in a batch; reading values is the same for both.
		$this->assertFalse( $this->store->isSavedEmptyList( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->store->setEmpty( ObjectType::Post, $id, 'field_t36b2_tags', true );
		$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->assertTrue( $this->store->isSavedEmptyList( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->assertSame( array(), $this->store->get( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->store->forgetSavedEmpty();
		$this->store->getMany( ObjectType::Post, array( $id, $other ), 'field_t36b2_tags' );
		$this->assertTrue( $this->store->isSavedEmptyList( ObjectType::Post, $id, 'field_t36b2_tags' ) );
		$this->assertFalse( $this->store->isSavedEmptyList( ObjectType::Post, $other, 'field_t36b2_tags' ) );

		// Deleting the object removes its markers.
		$this->store->deleteObject( ObjectType::Post, $id );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36b2_tags' ) );
	}
}
