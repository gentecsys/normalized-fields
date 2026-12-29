<?php
/**
 * Batch read and lazy loader (WP 3.5b).
 *
 * @package NF
 */

use NFields\Loading\FieldLoader;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Store::getMany() matches get(); the loader batches a set in one query per table.
 */
class FieldLoaderTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Set up tables and fields.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		add_option( Store::OFF_TYPE_OPTION, array(), '', true ); // As the installer does.
		add_option( Store::EMPTY_ROWS_OPTION, array(), '', true );
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t35b%' ) );
		$fields->flush();
		$fields->register( 'field_t35b_title', 'title', DataTable::Str );
		$fields->register( 'field_t35b_cap', 'cap', DataTable::Int );
		$fields->register( 'field_t35b_related', 'related', DataTable::Int, true );
		$series = $fields->register( 'field_t35d_rows', 'rows', DataTable::Rows );
		$fields->register( 'field_t35d_rows_name', 'name', DataTable::Str, false, $series->id );
		$fields->register( 'field_t35d_rows_note', 'note', DataTable::Str, false, $series->id );
		$this->store = new Store( $db, $fields );
	}

	/**
	 * Remove this test's rows.
	 */
	public function tear_down() {
		foreach ( array( 9101, 9102, 9103, 9111, 9112, 9113, 9121, 9131, 9132, 9133 ) as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		parent::tear_down();
	}

	/**
	 * Count queries run by a callback.
	 *
	 * @param callable $callback Callback.
	 * @return int
	 */
	private function queries( callable $callback ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		$callback();
		return $wpdb->num_queries - $before;
	}

	/**
	 * The batch read returns what get() returns, including unset fields and long text.
	 *
	 * @return void
	 */
	public function test_get_many_matches_get(): void {
		$long = str_repeat( 'x', 300 );
		$this->store->set( ObjectType::Post, 9101, 'field_t35b_title', 'one' );
		$this->store->set( ObjectType::Post, 9102, 'field_t35b_title', $long );
		$this->store->set( ObjectType::Post, 9101, 'field_t35b_related', array( 5, 6 ) );
		foreach ( array( 'field_t35b_title', 'field_t35b_related', 'field_t35b_cap' ) as $key ) {
			$many = $this->store->getMany( ObjectType::Post, array( 9101, 9102, 9103 ), $key );
			foreach ( array( 9101, 9102, 9103 ) as $id ) {
				$this->assertSame( $this->store->get( ObjectType::Post, $id, $key ), $many[ $id ], "$key $id" );
			}
		}
	}

	/**
	 * Loading a field for a set costs the same queries for 3 posts as for 1.
	 *
	 * @return void
	 */
	public function test_set_loads_in_constant_queries(): void {
		foreach ( array( 9111, 9112, 9113 ) as $id ) {
			$this->store->set( ObjectType::Post, $id, 'field_t35b_cap', $id );
		}
		$registry = new ResultSetRegistry();
		$registry->register( array( 9111, 9112, 9113 ) );
		$loader = new FieldLoader( $this->store, $registry );
		$n      = $this->queries( fn() => $loader->get( 9111, 'field_t35b_cap' ) );
		$this->assertLessThanOrEqual( 2, $n, 'one query for every field of the set, plus the parent map' );
		$this->assertSame( 0, $this->queries( fn() => $loader->get( 9112, 'field_t35b_cap' ) ) );
		$this->assertSame( 9113, $loader->get( 9113, 'field_t35b_cap' ) );
		$this->assertTrue( $registry->isLoaded( 'field_t35b_cap', 9112 ) );
	}

	/**
	 * A post in no set loads alone; forget() reloads.
	 *
	 * @return void
	 */
	public function test_lone_post_and_forget(): void {
		$this->store->set( ObjectType::Post, 9121, 'field_t35b_cap', 1 );
		$loader = new FieldLoader( $this->store, new ResultSetRegistry() );
		$this->assertSame( 1, $loader->get( 9121, 'field_t35b_cap' ) );
		$this->store->set( ObjectType::Post, 9121, 'field_t35b_cap', 2 );
		$this->assertSame( 1, $loader->get( 9121, 'field_t35b_cap' ), 'Held for the request.' );
		$loader->forget( 9121 );
		$this->assertSame( 2, $loader->get( 9121, 'field_t35b_cap' ) );
	}

	/**
	 * A store write drops the held value, so a read after a write in the same request is fresh.
	 *
	 * @return void
	 */
	public function test_write_then_read_returns_the_new_value(): void {
		$this->store->set( ObjectType::Post, 9121, 'field_t35b_cap', 1 );
		$loader = new FieldLoader( $this->store, new ResultSetRegistry() );
		$loader->register();
		$this->assertSame( 1, $loader->get( 9121, 'field_t35b_cap' ) );
		$this->store->set( ObjectType::Post, 9121, 'field_t35b_cap', 2 );
		$this->assertSame( 2, $loader->get( 9121, 'field_t35b_cap' ) );
		$this->store->delete( ObjectType::Post, 9121, 'field_t35b_cap' );
		$this->assertNull( $loader->get( 9121, 'field_t35b_cap' ) );
		$this->store->set( ObjectType::Post, 9121, 'field_t35b_cap', 3 );
		$this->assertSame( 3, $loader->get( 9121, 'field_t35b_cap' ) );
		$this->store->deleteObject( ObjectType::Post, 9121 );
		$this->assertNull( $loader->get( 9121, 'field_t35b_cap' ) );
		remove_action( 'nfields/store/changed', array( $loader, 'onStoreChanged' ), 10 );
		remove_action( 'switch_blog', array( $loader, 'onSwitchBlog' ) );
		remove_action( 'nfields/loading/flush', array( $loader, 'flush' ) );
	}

	/**
	 * Values do not survive a site switch.
	 *
	 * @return void
	 */
	public function test_switch_blog_flushes_values(): void {
		$this->store->set( ObjectType::Post, 9121, 'field_t35b_cap', 1 );
		$loader = new FieldLoader( $this->store, new ResultSetRegistry() );
		$loader->register();
		$loader->get( 9121, 'field_t35b_cap' );
		$this->assertTrue( $loader->has( 9121, 'field_t35b_cap' ) );
		do_action( 'switch_blog', 1, 1 );
		$this->assertFalse( $loader->has( 9121, 'field_t35b_cap' ) );
		remove_action( 'nfields/store/changed', array( $loader, 'onStoreChanged' ), 10 );
		remove_action( 'switch_blog', array( $loader, 'onSwitchBlog' ) );
		remove_action( 'nfields/loading/flush', array( $loader, 'flush' ) );
	}

	/**
	 * An unknown key returns null instead of throwing.
	 *
	 * @return void
	 */
	public function test_unknown_key_returns_null(): void {
		$loader = new FieldLoader( $this->store, new ResultSetRegistry() );
		$this->assertNull( $loader->get( 9121, 'field_t35b_missing' ) );
	}

	/**
	 * Series rows for a set match getRows() (long text included) and cost the same queries for 3 posts as for 1.
	 *
	 * @return void
	 */
	public function test_rows_many_match_get_rows_in_constant_queries(): void {
		$long  = str_repeat( 'y', 300 );
		$row_a = array(
			'name' => 'a',
			'note' => $long,
		);
		$row_b = array(
			'name' => 'b',
			'note' => null,
		);
		$this->store->setRows( ObjectType::Post, 9131, 'field_t35d_rows', array( $row_a, $row_b ) );
		$row = array(
			'name' => 'c',
			'note' => 'n',
		);
		$this->store->setRows( ObjectType::Post, 9132, 'field_t35d_rows', array( $row ) );
		$many = $this->store->getRowsMany( ObjectType::Post, array( 9131, 9132, 9133 ), 'field_t35d_rows' );
		foreach ( array( 9131, 9132, 9133 ) as $id ) {
			$this->assertSame( $this->store->getRows( ObjectType::Post, $id, 'field_t35d_rows' ), $many[ $id ], (string) $id );
		}
		$lone_loader = new FieldLoader( $this->store, new ResultSetRegistry() );
		$lone        = $this->queries( fn() => $lone_loader->rows( 9131, 'field_t35d_rows' ) );
		$registry    = new ResultSetRegistry();
		$registry->register( array( 9131, 9132, 9133 ) );
		$loader = new FieldLoader( $this->store, $registry );
		$first  = $this->queries( fn() => $loader->rows( 9131, 'field_t35d_rows' ) );
		$this->assertLessThanOrEqual( $lone + 1, $first, 'three posts cost about the same queries as one' );
		$this->assertSame( 0, $this->queries( fn() => $loader->rows( 9132, 'field_t35d_rows' ) ) );
		$this->assertSame( 'c', $loader->rows( 9132, 'field_t35d_rows' )[0]['name'] );
		$this->assertSame( array(), $loader->rows( 9133, 'field_t35d_rows' ) );
		$this->assertSame( array(), $loader->rows( 9133, 'field_t35d_missing' ) );
	}

	/**
	 * The first read of any field loads every field and Series row of the whole set in one query; later reads of
	 * other fields cost nothing, and the values equal the unprimed reads.
	 *
	 * @return void
	 */
	public function test_first_read_loads_every_field_of_the_set(): void {
		$ids = array( 9111, 9112, 9113 );
		foreach ( $ids as $id ) {
			$this->store->set( ObjectType::Post, $id, 'field_t35b_title', 'title ' . $id );
			$this->store->set( ObjectType::Post, $id, 'field_t35b_cap', $id );
			$this->store->set( ObjectType::Post, $id, 'field_t35b_related', array( $id + 1, $id + 2 ) );
			$this->store->setRows(
				ObjectType::Post,
				$id,
				'field_t35d_rows',
				array(
					array(
						'name' => 'n' . $id,
						'note' => str_repeat( 'z', 250 ),
					),
				)
			);
		}
		$keys     = array( 'field_t35b_title', 'field_t35b_cap', 'field_t35b_related' );
		$expected = array();
		foreach ( $ids as $id ) {
			foreach ( $keys as $key ) {
				$expected[ $id ][ $key ] = $this->store->get( ObjectType::Post, $id, $key );
			}
			$expected[ $id ]['rows'] = $this->store->getRows( ObjectType::Post, $id, 'field_t35d_rows' );
		}
		// A new store: nothing primed, and the field map loads once.
		$store    = new Store( nfields_db(), new FieldMap( nfields_db() ) );
		$registry = new ResultSetRegistry();
		$registry->register( $ids );
		$loader = new FieldLoader( $store, $registry );
		$n      = $this->queries( fn() => $loader->get( 9111, 'field_t35b_title' ) );
		$this->assertLessThanOrEqual( 3, $n, 'field map plus one value query' );
		$rest = $this->queries(
			function () use ( $loader, $ids, $keys, $expected ): void {
				foreach ( $ids as $id ) {
					foreach ( $keys as $key ) {
						$this->assertSame( $expected[ $id ][ $key ], $loader->get( $id, $key ), $key . ' ' . $id );
					}
					$this->assertSame( $expected[ $id ]['rows'], $loader->rows( $id, 'field_t35d_rows' ), 'rows ' . $id );
				}
			}
		);
		$this->assertSame( 0, $rest, 'every other field of the set is already loaded' );
		$this->assertTrue( $store->isPrimed( ObjectType::Post, 9112 ) );
		// A write keeps the object primed, with the new value.
		$store->set( ObjectType::Post, 9112, 'field_t35b_cap', 77 );
		$this->assertTrue( $store->isPrimed( ObjectType::Post, 9112 ) );
		$this->assertSame( 77, $store->get( ObjectType::Post, 9112, 'field_t35b_cap' ) );
		$this->assertTrue( $store->isPrimed( ObjectType::Post, 9111 ) );
	}

	/**
	 * A write drops the held Series rows.
	 *
	 * @return void
	 */
	public function test_rows_are_fresh_after_a_write(): void {
		$loader = new FieldLoader( $this->store, new ResultSetRegistry() );
		$loader->register();
		$row = array(
			'name' => 'a',
			'note' => null,
		);
		$this->store->setRows( ObjectType::Post, 9131, 'field_t35d_rows', array( $row ) );
		$this->assertSame( 'a', $loader->rows( 9131, 'field_t35d_rows' )[0]['name'] );
		$row = array(
			'name' => 'z',
			'note' => null,
		);
		$this->store->setRows( ObjectType::Post, 9131, 'field_t35d_rows', array( $row ) );
		$this->assertSame( 'z', $loader->rows( 9131, 'field_t35d_rows' )[0]['name'] );
		remove_action( 'nfields/store/changed', array( $loader, 'onStoreChanged' ), 10 );
		remove_action( 'switch_blog', array( $loader, 'onSwitchBlog' ) );
		remove_action( 'nfields/loading/flush', array( $loader, 'flush' ) );
	}
}
