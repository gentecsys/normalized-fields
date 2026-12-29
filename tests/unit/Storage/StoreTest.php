<?php
/**
 * Store round-trip tests (WP 1.1): scalar, relationship (multi) and Series.
 *
 * @package NF
 */

use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Write, read, update, delete against the real database.
 */
class StoreTest extends WP_UnitTestCase {

	/**
	 * Store under test.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Field map.
	 *
	 * @var FieldMap
	 */
	private FieldMap $fields;

	/**
	 * Create tables (DDL commits implicitly, so do it before the test transaction matters) and register fields.
	 */
	public function set_up() {
		parent::set_up();
		$this->remove_temporary_table_filters();
		NFields\Install\Schema::install();
		$db           = nfields_db();
		$this->fields = new FieldMap( $db );
		$this->store  = new Store( $db, $this->fields );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t11%' ) );
		$this->fields->flush();
		$this->fields->register( 'field_t11_title', 'title', DataTable::Str );
		$this->fields->register( 'field_t11_price', 'price', DataTable::Dec );
		$this->fields->register( 'field_t11_start', 'start', DataTable::Date );
		$this->fields->register( 'field_t11_cap', 'cap', DataTable::Int );
		$this->fields->register( 'field_t11_body', 'body', DataTable::Text );
		$this->fields->register( 'field_t11_meta', 'meta', DataTable::Json );
		$this->fields->register( 'field_t11_rel', 'related', DataTable::Int, true );
		$s = $this->fields->register( 'field_t11_sessions', 'sessions', DataTable::Rows );
		$this->fields->register( 'field_t11_s_name', 'name', DataTable::Str, false, $s->id );
		$this->fields->register( 'field_t11_s_len', 'length', DataTable::Int, false, $s->id );
		$this->fields->register( 'field_t11_s_spk', 'speakers', DataTable::Int, true, $s->id );
	}

	/**
	 * Remove the temp-table filters so DDL and rows persist across the test (tables are cleaned explicitly).
	 */
	private function remove_temporary_table_filters(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * A store on a site that has only some of the fields.
	 *
	 * @param string[] $keys Keys of the fields it has.
	 * @return Store
	 */
	private function storeWithOnly( array $keys ): Store {
		$db     = clone nfields_db();
		$fields = new FieldMap( $db ); // First: a new map drops the shared rows.
		$rows   = array_filter( FieldMap::rows( $db ), static fn( array $row ): bool => in_array( $row['field_key'], $keys, true ) );
		$shared = new ReflectionProperty( FieldMap::class, 'shared' );
		$map    = $shared->getValue();
		$top    = array();
		foreach ( $rows as $row ) {
			$top[ $row['field_name'] ][] = $row;
		}
		$map[ $db ] = array( $db->table( 'nfields_fields' ) => array( FieldMap::generation(), $rows, $top ) );
		return new Store( $db, $fields );
	}

	/**
	 * The tables primeMany() reads for post 101.
	 *
	 * @param Store $store Store.
	 * @return array<int,string[]> Table names per query.
	 */
	private function primedTables( Store $store ): array {
		$out = array();
		$log = static function ( $query ) use ( &$out ) {
			if ( preg_match_all( '/FROM \S*?(nfields_(?:int|dec|date|str|text|json|rows))\b/', $query, $m ) ) {
				$out[] = $m[1];
			}
			return $query;
		};
		add_filter( 'query', $log );
		$store->primeMany( ObjectType::Post, array( 101 ) );
		remove_filter( 'query', $log );
		return $out;
	}

	/**
	 * Values are primed from the tables the site's fields use, and everything else reads as before.
	 */
	public function test_prime_reads_only_tables_in_use(): void {
		$long = str_repeat( 'long ', 80 );
		$keys = array( 'field_t11_title', 'field_t11_cap', 'field_t11_rel' );
		update_option( Store::OFF_TYPE_OPTION, array() );
		$this->store->forgetSavedEmpty();
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Short' );
		$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 9, 4, 7 ) );

		$store = $this->storeWithOnly( $keys );
		$this->assertSame( array( array( 'nfields_int', 'nfields_str' ) ), $this->primedTables( $store ) );
		$this->assertSame( 'Short', $store->getMany( ObjectType::Post, array( 101 ), 'field_t11_title' )[101] );
		$this->assertSame( array( 9, 4, 7 ), $store->getMany( ObjectType::Post, array( 101 ), 'field_t11_rel' )[101] );
		$this->assertNull( $store->getMany( ObjectType::Post, array( 101 ), 'field_t11_cap' )[101] );

		// A string too long for its table is completed from nfields_text.
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', $long );
		$store = $this->storeWithOnly( $keys );
		$this->assertSame( array( array( 'nfields_int', 'nfields_str' ), array( 'nfields_text' ) ), $this->primedTables( $store ) );
		$this->assertSame( $long, $store->getMany( ObjectType::Post, array( 101 ), 'field_t11_title' )[101] );
		$this->assertSame( $long, $store->get( ObjectType::Post, 101, 'field_t11_title' ) );

		// A value kept outside its table brings nfields_json back.
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', array( 'off' => 'type' ) );
		$store = $this->storeWithOnly( $keys );
		$this->assertSame( array( array( 'nfields_int', 'nfields_str', 'nfields_json' ) ), $this->primedTables( $store ) );
		$this->assertSame( array( 'off' => 'type' ), $store->getMany( ObjectType::Post, array( 101 ), 'field_t11_title' )[101] );

		// A site without fields reads nothing.
		update_option( Store::OFF_TYPE_OPTION, array() );
		$this->assertSame( array(), $this->primedTables( $this->storeWithOnly( array() ) ) );
	}

	/**
	 * Clean up this test's rows.
	 */
	public function tear_down() {
		$this->store->deleteObject( ObjectType::Post, 101 );
		$this->store->deleteObject( ObjectType::Post, 102 );
		$this->store->deleteObject( ObjectType::Term, 101 );
		parent::tear_down();
	}

	/**
	 * Every scalar type round-trips, updates and deletes.
	 */
	public function test_scalar_round_trip() {
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Hello' );
		$this->store->set( ObjectType::Post, 101, 'field_t11_price', '12.5' );
		$this->store->set( ObjectType::Post, 101, 'field_t11_start', '2026-03-01 10:00:00' );
		$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 42 );
		$this->store->set( ObjectType::Post, 101, 'field_t11_body', str_repeat( 'x', 1000 ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_meta', array( 'a' => array( 1, 2 ) ) );

		$this->assertSame( 'Hello', $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		$this->assertEquals( 12.5, $this->store->get( ObjectType::Post, 101, 'field_t11_price' ) );
		$this->assertSame( '2026-03-01 10:00:00', $this->store->get( ObjectType::Post, 101, 'field_t11_start' ) );
		$this->assertSame( 42, $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
		$this->assertSame( 1000, strlen( $this->store->get( ObjectType::Post, 101, 'field_t11_body' ) ) );
		$this->assertSame( array( 'a' => array( 1, 2 ) ), $this->store->get( ObjectType::Post, 101, 'field_t11_meta' ) );

		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Changed' );
		$this->assertSame( 'Changed', $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );

		$this->store->delete( ObjectType::Post, 101, 'field_t11_title' );
		$this->assertNull( $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		$this->assertSame( 42, $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
	}

	/**
	 * An array in a scalar field (an importer writing arrays into an ACF text field) is kept as is in nfields_json,
	 * read back unchanged, replaced by a scalar again, and deleted with its Series row.
	 */
	public function test_off_type_values_round_trip() {
		$websites = array(
			array(
				'business' => 'https://example.com/',
				'booking'  => '',
			),
		);
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', $websites );
		$this->store->set( ObjectType::Post, 101, 'field_t11_price', array( array() ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_cap', array( 'id' => '2' ) );
		$this->assertSame( $websites, $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		$this->assertSame( array( array() ), $this->store->get( ObjectType::Post, 101, 'field_t11_price' ) );
		$this->assertSame( array( 'id' => '2' ), $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
		$title = $this->fields->byKey( 'field_t11_title' );
		$this->assertContains( $title->id, array_map( 'intval', (array) get_option( Store::OFF_TYPE_OPTION ) ) );

		// Back to a scalar: the nfields_json value goes.
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Plain' );
		$this->assertSame( 'Plain', $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		$db = nfields_db();
		$this->assertSame( array(), $db->select( 'SELECT value FROM ' . $db->table( 'nfields_json' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ?', array( ObjectType::Post->value, 101, $title->id ) ) );

		// A new Store (another request) still finds the value; delete removes it.
		$fresh = new Store( $db, $this->fields );
		$this->assertSame( array( array() ), $fresh->get( ObjectType::Post, 101, 'field_t11_price' ) );
		$fresh->delete( ObjectType::Post, 101, 'field_t11_price' );
		$this->assertNull( $fresh->get( ObjectType::Post, 101, 'field_t11_price' ) );

		// Inside a Series.
		$this->store->setRows(
			ObjectType::Post,
			102,
			'field_t11_sessions',
			array(
				array(
					'name'   => array( 'en' => 'Talk' ),
					'length' => 30,
				),
			)
		);
		$rows = $this->store->getRows( ObjectType::Post, 102, 'field_t11_sessions' );
		$this->assertSame( array( 'en' => 'Talk' ), $rows[0]['name'] );
		$this->store->delete( ObjectType::Post, 102, 'field_t11_sessions' );
		$this->assertSame( array(), $db->select( 'SELECT value FROM ' . $db->table( 'nfields_json' ) . ' WHERE object_type = ? AND object_id = ?', array( ObjectType::Post->value, 102 ) ) );
	}

	/**
	 * Values are isolated per object and object type.
	 */
	public function test_isolation() {
		$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 1 );
		$this->store->set( ObjectType::Post, 102, 'field_t11_cap', 2 );
		$this->store->set( ObjectType::Term, 101, 'field_t11_cap', 3 );
		$this->assertSame( 1, $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
		$this->assertSame( 2, $this->store->get( ObjectType::Post, 102, 'field_t11_cap' ) );
		$this->assertSame( 3, $this->store->get( ObjectType::Term, 101, 'field_t11_cap' ) );
		$this->store->deleteObject( ObjectType::Post, 101 );
		$this->assertNull( $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
		$this->assertSame( 2, $this->store->get( ObjectType::Post, 102, 'field_t11_cap' ) );
	}

	/**
	 * A relationship keeps order and duplicates; update replaces; empty clears.
	 */
	public function test_relationship_order() {
		$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 9, 3, 7, 3 ) );
		$this->assertSame( array( 9, 3, 7, 3 ), $this->store->get( ObjectType::Post, 101, 'field_t11_rel' ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 5 ) );
		$this->assertSame( array( 5 ), $this->store->get( ObjectType::Post, 101, 'field_t11_rel' ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array() );
		$this->assertSame( array(), $this->store->get( ObjectType::Post, 101, 'field_t11_rel' ) );
	}

	/**
	 * Series rows keep order, sub-field values and multi sub-fields; update replaces; delete cleans values.
	 */
	public function test_series_round_trip() {
		$rows = array(
			array(
				'name'     => 'Keynote',
				'length'   => 60,
				'speakers' => array( 4, 2 ),
			),
			array(
				'name'     => 'Panel',
				'length'   => 45,
				'speakers' => array(),
			),
			array(
				'name'     => 'Break',
				'length'   => null,
				'speakers' => array( 8 ),
			),
		);
		$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', $rows );
		$this->assertSame( $rows, $this->store->getRows( ObjectType::Post, 101, 'field_t11_sessions' ) );

		$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', array_reverse( $rows ) );
		$got = $this->store->getRows( ObjectType::Post, 101, 'field_t11_sessions' );
		$this->assertSame( 'Break', $got[0]['name'] );
		$this->assertCount( 3, $got );

		$db = nfields_db();
		$this->store->delete( ObjectType::Post, 101, 'field_t11_sessions' );
		$this->assertSame( array(), $this->store->getRows( ObjectType::Post, 101, 'field_t11_sessions' ) );
		foreach ( array( 'nfields_rows', 'nfields_str', 'nfields_int' ) as $t ) {
			$n = $db->select( 'SELECT COUNT(*) AS n FROM ' . $db->table( $t ) . ' WHERE object_type = ? AND object_id = ?', array( 1, 101 ) );
			$this->assertSame( '0', (string) $n[0]['n'], $t );
		}
	}

	/**
	 * A failed write rolls the whole Series back.
	 */
	public function test_series_write_is_atomic() {
		$this->store->setRows(
			ObjectType::Post,
			101,
			'field_t11_sessions',
			array(
				array(
					'name'     => 'Keep',
					'length'   => 1,
					'speakers' => array(),
				),
			)
		);
		try {
			$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', array( array( 'name' => 'New' ), array( 'nope' => 1 ) ) );
			$this->fail( 'Expected an exception.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'Unknown Series sub-field', $e->getMessage() );
		}
		$got = $this->store->getRows( ObjectType::Post, 101, 'field_t11_sessions' );
		$this->assertSame( 'Keep', $got[0]['name'] );
	}

	/**
	 * Bad values and unknown fields are refused.
	 */
	public function test_validation() {
		$this->expectException( InvalidArgumentException::class );
		$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 'not a number' );
	}

	/**
	 * A value over 191 chars keeps a prefix in nfields_str and the full value in nfields_text; update and delete clean both.
	 */
	public function test_long_string_spills_to_text() {
		$db   = nfields_db();
		$long = str_repeat( 'é', 300 );
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', $long );
		$this->assertSame( $long, $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		$prefix = $db->select( 'SELECT value FROM ' . $db->table( 'nfields_str' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ?', array( ObjectType::Post->value, 101, $this->fields->byKey( 'field_t11_title' )->id ) );
		$this->assertSame( str_repeat( 'é', 191 ), $prefix[0]['value'] );

		$exact = str_repeat( 'x', 191 );
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', $exact );
		$this->assertSame( $exact, $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		$this->assertSame( 0, $this->textRows( 101 ) );

		$this->store->set( ObjectType::Post, 101, 'field_t11_title', $long );
		$this->assertSame( 1, $this->textRows( 101 ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'short' );
		$this->assertSame( 0, $this->textRows( 101 ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', $long );
		$this->store->deleteObject( ObjectType::Post, 101 );
		$this->assertSame( 0, $this->textRows( 101 ) );
	}

	/**
	 * A long string inside a Series row spills too, and is removed with the Series.
	 */
	public function test_long_string_in_series_row() {
		$long = str_repeat( 'z', 250 );
		$this->store->setRows(
			ObjectType::Post,
			101,
			'field_t11_sessions',
			array(
				array(
					'name'   => $long,
					'length' => 5,
				),
			)
		);
		$rows = $this->store->getRows( ObjectType::Post, 101, 'field_t11_sessions' );
		$this->assertSame( $long, $rows[0]['name'] );
		$this->assertSame( 1, $this->textRows( 101 ) );
		$this->store->delete( ObjectType::Post, 101, 'field_t11_sessions' );
		$this->assertSame( 0, $this->textRows( 101 ) );
	}

	/**
	 * Count nfields_text rows of a post.
	 *
	 * @param int $id Post ID.
	 * @return int
	 */
	private function textRows( int $id ): int {
		$db  = nfields_db();
		$row = $db->select( 'SELECT COUNT(*) AS c FROM ' . $db->table( 'nfields_text' ) . ' WHERE object_type = ? AND object_id = ?', array( ObjectType::Post->value, $id ) );
		return (int) $row[0]['c'];
	}

	/**
	 * A value that cannot be JSON-encoded is refused, not stored as an empty string.
	 */
	public function test_json_encode_failure_throws() {
		$this->expectException( InvalidArgumentException::class );
		$this->store->set( ObjectType::Post, 101, 'field_t11_meta', NAN );
	}

	/**
	 * Dialect output is explicit.
	 */
	public function test_dialect() {
		$d = nfields_db()->dialect();
		$this->assertSame( 'LIMIT 10 OFFSET 20', $d->limit( 10, 20 ) );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $d->upsert( 'wp_nfields_int', array( 'object_id' ), array( 'value' ) ) );
		$this->assertSame( '`c` DESC', $d->nullsOrder( 'c', 'DESC', 'LAST' ), 'Where the database puts them anyway: an index can give the order.' );
		$this->assertSame( '`c` ASC', $d->nullsOrder( 'c', 'ASC', 'FIRST' ) );
		$this->assertSame( '`c` IS NULL DESC, `c` DESC', $d->nullsOrder( 'c', 'DESC', 'FIRST' ) );
		$this->assertSame( '`c` IS NULL ASC, `c` ASC', $d->nullsOrder( 'c', 'ASC', 'LAST' ) );
	}

	/**
	 * Multi-valued strings (checkbox, multi-select) keep order; oEmbed-style text round-trips.
	 */
	public function test_multi_str_and_text_round_trip() {
		$this->fields->register( 'field_t11_chk', 'chk', DataTable::Str, true );
		$this->fields->register( 'field_t11_embed', 'embed', DataTable::Text );
		$this->store->set( ObjectType::Post, 101, 'field_t11_chk', array( 'b', 'a', 'c' ) );
		$this->assertSame( array( 'b', 'a', 'c' ), $this->store->get( ObjectType::Post, 101, 'field_t11_chk' ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_chk', array( 'z' ) );
		$this->assertSame( array( 'z' ), $this->store->get( ObjectType::Post, 101, 'field_t11_chk' ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_chk', null );
		$this->assertSame( array(), $this->store->get( ObjectType::Post, 101, 'field_t11_chk' ) );
		$url = 'https://www.youtube.com/watch?v=' . str_repeat( 'x', 300 );
		$this->store->set( ObjectType::Post, 101, 'field_t11_embed', $url );
		$this->assertSame( $url, $this->store->get( ObjectType::Post, 101, 'field_t11_embed' ) );
	}

	/**
	 * A link (pseudo sub-fields on a `none` parent) round-trips, updates and deletes; a nested group works too.
	 */
	public function test_group_like_round_trip() {
		$link = $this->fields->register( 'field_t11_link', 'link', DataTable::None );
		$this->fields->register( 'field_t11_link__url', 'url', DataTable::Str, false, $link->id );
		$this->fields->register( 'field_t11_link__title', 'title', DataTable::Str, false, $link->id );
		$inner = $this->fields->register( 'field_t11_inner', 'inner', DataTable::None, false, $link->id );
		$this->fields->register( 'field_t11_inner_n', 'n', DataTable::Int, false, $inner->id );

		$full = array(
			'url'   => 'https://a.test',
			'title' => 'A',
			'inner' => array( 'n' => 5 ),
		);
		$this->store->set( ObjectType::Post, 101, 'field_t11_link', $full );
		$this->assertSame( $full, $this->store->get( ObjectType::Post, 101, 'field_t11_link' ) );

		$empty = array(
			'url'   => null,
			'title' => null,
			'inner' => array( 'n' => null ),
		);
		$this->store->set( ObjectType::Post, 101, 'field_t11_link', array( 'url' => 'https://b.test' ) );
		$this->assertSame( array_merge( $empty, array( 'url' => 'https://b.test' ) ), $this->store->get( ObjectType::Post, 101, 'field_t11_link' ) );

		$this->store->delete( ObjectType::Post, 101, 'field_t11_link' );
		$this->assertSame( $empty, $this->store->get( ObjectType::Post, 101, 'field_t11_link' ) );
	}

	/**
	 * After any write to an object held in memory, reads without a query match the database: every value after every
	 * other, for each kind of field.
	 */
	public function test_held_values_match_the_database_after_writes(): void {
		$link = $this->fields->register( 'field_t11_link', 'link', DataTable::None );
		$this->fields->register( 'field_t11_l_url', 'url', DataTable::Str, false, $link->id );
		$this->fields->register( 'field_t11_l_tags', 'tags', DataTable::Str, true, $link->id );
		$this->fields->register( 'field_t11_tags', 'tags', DataTable::Str, true );
		$long   = str_repeat( 'é', 300 );
		$off    = array( 'a' => 1 );
		$empty  = new stdClass(); // Saved empty.
		$clear  = new stdClass(); // Deleted.
		$values = array(
			'field_t11_title' => array( 'One', 'one', ' one ', $long, $long . '!', str_repeat( 'x', 191 ), '', $off, $empty, $clear, null ),
			'field_t11_price' => array( '12.5', '12.50', 12, -3, '-0.00', '.5', '1e3', '007', '0.12345678901', $empty, $clear ),
			'field_t11_start' => array( '2026-03-01 10:00:00', '2026-03-02 00:00:00', $empty, $clear ),
			'field_t11_cap'   => array( 42, '42', 0, true, '7.9', $off, $empty, $clear ),
			'field_t11_body'  => array( 'short', $long, '50% "quoted" \\ \' %s', $empty, $clear ),
			'field_t11_meta'  => array( array( 'a' => 'é' ), array( 'a' => array( 1 ) ), 'text', $empty, $clear, null ),
			'field_t11_rel'   => array( array( 3, 1, 2 ), array( 1 ), 5, array( 1, 2 ), array(), $empty, $clear ),
			'field_t11_tags'  => array( array( 'a', $long ), array( $long, 'a', 'b' ), array( 'b' ), array(), $empty, $clear ),
			'field_t11_link'  => array(
				array(
					'url'  => 'https://example.com/',
					'tags' => array( 'a', 'b' ),
				),
				array( 'url' => $long ),
				$empty,
				$clear,
			),
		);
		$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', array( array( 'name' => 'Keynote' ) ) );
		$write = function ( string $key, $value ) use ( $empty, $clear ): void {
			match ( $value ) {
				$empty  => $this->store->setEmpty( ObjectType::Post, 101, $key ),
				$clear  => $this->store->delete( ObjectType::Post, 101, $key ),
				default => $this->store->set( ObjectType::Post, 101, $key, $value ),
			};
		};
		foreach ( $values as $key => $list ) {
			foreach ( $list as $from => $first ) {
				foreach ( $list as $to => $second ) {
					$this->store->primeMany( ObjectType::Post, array( 101 ) );
					$write( $key, $first );
					$this->store->primeMany( ObjectType::Post, array( 101 ) );
					$write( $key, $second );
					$fresh = new Store( nfields_db(), $this->fields );
					$label = "{$key}: {$from} then {$to}";
					$this->assertSame( $fresh->get( ObjectType::Post, 101, $key ), $this->store->get( ObjectType::Post, 101, $key ), $label );
					$this->assertSame( $fresh->isSavedEmpty( ObjectType::Post, 101, $key ), $this->store->isSavedEmpty( ObjectType::Post, 101, $key ), $label );
					$this->assertEquals( $fresh->topLevelWithValues( ObjectType::Post, 101 ), $this->store->topLevelWithValues( ObjectType::Post, 101 ), $label );
					$this->assertSame( array( 'Keynote' ), array_column( $this->store->getRows( ObjectType::Post, 101, 'field_t11_sessions' ), 'name' ), $label );
				}
			}
		}

		// The same value again costs nothing, and a changed one a single statement.
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'One' );
		$this->store->set( ObjectType::Post, 101, 'field_t11_price', '12.5' );
		$this->store->primeMany( ObjectType::Post, array( 101 ) );
		$sql = array();
		$log = static function ( $query ) use ( &$sql ) {
			if ( str_contains( $query, '_nfields_' ) || 1 === preg_match( '/^(START|COMMIT)/', $query ) ) {
				$sql[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $log );
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'One' );
		$this->store->set( ObjectType::Post, 101, 'field_t11_price', 12.5 );
		$this->assertSame( array(), $sql );
		$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Two' );
		$this->assertSame( 'Two', $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
		remove_filter( 'query', $log );
		$this->assertCount( 1, $sql, implode( "\n", $sql ) );
	}

	/**
	 * The same for a Series: every list of rows after every other, and an unchanged one is not written again.
	 */
	public function test_held_rows_match_the_database_after_writes(): void {
		$long  = str_repeat( 'é', 300 );
		$lists = array(
			array(),
			array( array( 'name' => 'One' ) ),
			array( array( 'name' => 'one' ) ),
			array(
				array(
					'name'     => 'One',
					'length'   => 30,
					'speakers' => array( 3, 1 ),
				),
				array(
					'name'     => $long,
					'speakers' => array(),
				),
				array( 'length' => '45' ),
			),
			array(
				array( 'name' => $long ),
				array(
					'name'     => array( 'off' => 'type' ),
					'speakers' => array( 3, 1, 2 ),
				),
				array(),
			),
		);
		$read  = static fn( Store $store ): array => array( $store->getRows( ObjectType::Post, 101, 'field_t11_sessions' ), $store->hasEmptyRows( ObjectType::Post, 101, 'field_t11_sessions' ), $store->topLevelWithValues( ObjectType::Post, 101 ) );
		$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 7 );
		foreach ( $lists as $from => $first ) {
			foreach ( $lists as $to => $second ) {
				$this->store->primeMany( ObjectType::Post, array( 101 ) );
				$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', $first );
				$this->store->primeMany( ObjectType::Post, array( 101 ) );
				$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', $second );
				$this->assertEquals( $read( new Store( nfields_db(), $this->fields ) ), $read( $this->store ), "{$from} then {$to}" );
				$this->assertSame( 7, $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
			}
		}
		$ids = static fn(): array => array_column( nfields_db()->select( 'SELECT row_id FROM ' . nfields_db()->table( 'nfields_rows' ) . ' WHERE object_type = 1 AND object_id = ? ORDER BY row_id', array( 101 ) ), 'row_id' );
		foreach ( $lists as $n => $list ) {
			$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', $list );
			$this->store->primeMany( ObjectType::Post, array( 101 ) );
			$had = $ids();
			$this->store->setRows( ObjectType::Post, 101, 'field_t11_sessions', $list );
			$this->assertSame( $had, $ids(), "list {$n} again" );
		}
	}

	/**
	 * A write that fails leaves the object as it was, in memory too.
	 */
	public function test_held_values_after_a_failed_write(): void {
		$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 1, 2 ) );
		$this->store->primeMany( ObjectType::Post, array( 101 ) );
		try {
			$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 5, 'nope' ) );
			$this->fail( 'A value that is no number was accepted.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertSame( array( 1, 2 ), $this->store->get( ObjectType::Post, 101, 'field_t11_rel' ) );
		}
		$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 9 );
		$this->assertSame( array( 1, 2 ), $this->store->get( ObjectType::Post, 101, 'field_t11_rel' ) );
		$this->assertSame( 9, $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
	}

	/**
	 * A flush by another FieldMap instance (fields deleted and registered again) drops this instance's cache too.
	 */
	public function test_field_map_sees_other_instances_flush(): void {
		$db  = nfields_db();
		$old = $this->fields->byKey( 'field_t11_cap' );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key = ?', array( 'field_t11_cap' ) );
		$other = new FieldMap( $db );
		$other->flush();
		$new = $other->register( 'field_t11_cap', 'cap', DataTable::Int );
		$this->assertNotSame( $old->id, $new->id );
		$this->assertSame( $new->id, $this->fields->byKey( 'field_t11_cap' )->id );
	}

	/**
	 * Statements that change NF's tables while a closure runs.
	 *
	 * @param \Closure $work Work.
	 * @return string[]
	 */
	private function changesDuring( \Closure $work ): array {
		$out = array();
		$log = static function ( $query ) use ( &$out ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE)\b.*nfields_(int|dec|date|str|text|json|rows)\b/is', $query ) ) {
				$out[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $log );
		try {
			$work();
		} finally {
			remove_filter( 'query', $log );
		}
		return $out;
	}

	/**
	 * What the database holds, read by a store that remembers nothing.
	 *
	 * @param string $key Field key.
	 * @param int    $id  Object ID.
	 * @return mixed
	 */
	private function inDatabase( string $key, int $id = 101 ): mixed {
		return ( new Store( nfields_db(), $this->fields ) )->get( ObjectType::Post, $id, $key );
	}

	/**
	 * Fields saved together reach the database with one statement per table, and read right before and after.
	 */
	public function test_together_sends_one_statement_per_table(): void {
		$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 1, 2, 3 ) );
		$sent = $this->changesDuring(
			function (): void {
				$result = $this->store->together(
					ObjectType::Post,
					101,
					function (): string {
						$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'First' );
						$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Second' );
						$this->store->set( ObjectType::Post, 101, 'field_t11_price', 12.5 );
						$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 7 );
						$this->store->set( ObjectType::Post, 101, 'field_t11_rel', array( 9 ) );
						$this->assertSame( 'Second', $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
						$this->assertSame( array( 9 ), $this->store->get( ObjectType::Post, 101, 'field_t11_rel' ) );
						$this->assertNull( $this->inDatabase( 'field_t11_title' ) );
						return 'done';
					}
				);
				$this->assertSame( 'done', $result );
			}
		);
		$this->assertCount( 4, $sent, implode( "\n", $sent ) ); // The old rows of the list, then int, dec and str.
		$this->assertSame( 'Second', $this->inDatabase( 'field_t11_title' ) );
		$this->assertSame( 7, $this->inDatabase( 'field_t11_cap' ) );
		$this->assertSame( array( 9 ), $this->inDatabase( 'field_t11_rel' ) );
		$this->assertEquals( $this->store->get( ObjectType::Post, 101, 'field_t11_price' ), $this->inDatabase( 'field_t11_price' ) );
	}

	/**
	 * A query, a delete of the object and an error send or drop what is held back in the right order.
	 */
	public function test_together_sends_early_when_the_database_is_read(): void {
		$this->store->together(
			ObjectType::Post,
			101,
			function (): void {
				$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 1 );
				do_action( 'nfields/query/before', null ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				$this->assertSame( 1, $this->inDatabase( 'field_t11_cap' ) );
				$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 2 );
				$this->store->deleteObject( ObjectType::Post, 101 );
				$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'After' );
			}
		);
		$this->assertNull( $this->inDatabase( 'field_t11_cap' ) );
		$this->assertSame( 'After', $this->inDatabase( 'field_t11_title' ) );
		try {
			$this->store->together(
				ObjectType::Post,
				101,
				function (): void {
					$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 3 );
					throw new RuntimeException( 'Stop.' );
				}
			);
			$this->fail( 'The error was swallowed.' );
		} catch ( RuntimeException ) {
			$this->assertSame( 3, $this->inDatabase( 'field_t11_cap' ) ); // Saved before the error, as without grouping.
		}
	}

	/**
	 * Values held back when the request switches to another site are written to the site they were saved on.
	 */
	public function test_together_keeps_to_its_site(): void {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$sent   = $this->changesDuring(
			function () use ( $wpdb, $prefix ): void {
				$this->store->together(
					ObjectType::Post,
					101,
					function () use ( $wpdb, $prefix ): void {
						$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 5 );
						$wpdb->prefix = $prefix . '9_'; // As switch_to_blog() does before the action.
						try {
							do_action( 'switch_blog', 9, 1, 'switch' );
						} finally {
							$wpdb->prefix = $prefix;
						}
					}
				);
			}
		);
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( $prefix . 'nfields_int', $sent[0] );
		$this->assertStringNotContainsString( $prefix . '9_', $sent[0] );
		$this->assertSame( 5, $this->inDatabase( 'field_t11_cap' ) );
	}

	/**
	 * Values held back survive the store dropping what it remembers to save memory.
	 */
	public function test_together_survives_the_memory_cap(): void {
		$cap = (int) ( new ReflectionClassConstant( Store::class, 'PRIMED_CAP' ) )->getValue();
		$this->store->together(
			ObjectType::Post,
			101,
			function () use ( $cap ): void {
				$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 6 );
				$this->store->primeMany( ObjectType::Post, range( 900001, 900001 + $cap ) );
				$this->assertSame( 6, $this->store->get( ObjectType::Post, 101, 'field_t11_cap' ) );
			}
		);
		$this->assertSame( 6, $this->inDatabase( 'field_t11_cap' ) );
	}

	/**
	 * One value the database refuses is reported and doesn't take the others with it.
	 */
	public function test_together_writes_the_rest_when_one_value_is_refused(): void {
		global $wpdb;
		$errors = array();
		$note   = static function ( $error, $name ) use ( &$errors ): void {
			$errors[] = $name;
		};
		$refuse = static fn( $query ) => preg_match( '/^INSERT.*nfields_str/s', $query ) ? 'INSERT INTO nfields_no_such_table VALUES (1)' : $query;
		add_action( 'nfields/meta/error', $note, 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'query', $refuse, 200 );
		$shown = $wpdb->suppress_errors( true );
		try {
			$this->store->together(
				ObjectType::Post,
				101,
				function (): void {
					$this->store->set( ObjectType::Post, 101, 'field_t11_title', 'Refused' );
					$this->store->set( ObjectType::Post, 101, 'field_t11_cap', 8 );
				}
			);
		} finally {
			remove_filter( 'query', $refuse, 200 );
			remove_action( 'nfields/meta/error', $note );
			$wpdb->suppress_errors( $shown );
		}
		$this->assertSame( array( 'title' ), $errors );
		$this->assertSame( 8, $this->inDatabase( 'field_t11_cap' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, 101, 'field_t11_title' ) );
	}
}
