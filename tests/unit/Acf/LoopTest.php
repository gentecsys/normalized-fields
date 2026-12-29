<?php
/**
 * ACF Series loop in standalone mode (WP 3.6c).
 *
 * @package NF
 */

use NFields\Acf\FieldNames;
use NFields\Acf\LocalRegistry;
use NFields\Acf\Loop;
use NFields\Acf\Reader;
use NFields\Loading\FieldLoader;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * The loop functions / the_row / get_sub_field over NF-stored Series rows.
 */
class LoopTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Loop under test.
	 *
	 * @var Loop
	 */
	private Loop $loop;

	/**
	 * Reader under test.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Post IDs to clean up.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Install tables, register a Series with two sub-fields.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t36c%' ) );
		$fields->flush();
		$series = $fields->register( 'field_t36c_series', 't36c_sessions', DataTable::Rows );
		$fields->register( 'field_t36c_title', 'title', DataTable::Str, false, $series->id );
		$fields->register( 'field_t36c_mins', 'minutes', DataTable::Int, false, $series->id );
		$this->store = new Store( $db, $fields );
		$local       = new LocalRegistry();
		$local->addGroup(
			array(
				'key'    => 'group_t36c',
				'title'  => 'T36c',
				'fields' => array(
					array(
						'key'        => 'field_t36c_nested',
						'name'       => 't36c_nested',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'  => 'field_t36c_n_title',
								'name' => 'title',
								'type' => 'text',
							),
							array(
								'key'        => 'field_t36c_n_inner',
								'name'       => 'inner',
								'type'       => 'repeater',
								'sub_fields' => array(
									array(
										'key'  => 'field_t36c_n_x',
										'name' => 'x',
										'type' => 'text',
									),
								),
							),
						),
					),
					array(
						'key'        => 'field_t36c_series',
						'name'       => 't36c_sessions',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'  => 'field_t36c_title',
								'name' => 'title',
								'type' => 'text',
							),
							array(
								'key'  => 'field_t36c_mins',
								'name' => 'minutes',
								'type' => 'number',
							),
						),
					),
				),
			)
		);
		$this->reader = new Reader(
			$this->store,
			new FieldLoader( $this->store, new ResultSetRegistry() ),
			new FieldNames( $db, $fields ),
			fn( string $key ) => $local->field( $key )
		);
		$this->loop   = new Loop( $this->reader );
	}

	/**
	 * Remove stored rows.
	 */
	public function tear_down() {
		foreach ( $this->posts as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		parent::tear_down();
	}

	/**
	 * A post with two rows.
	 *
	 * @param int $count Row count.
	 * @return int Post ID.
	 */
	private function post( int $count = 2 ): int {
		$id            = self::factory()->post->create();
		$this->posts[] = $id;
		$rows          = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[] = array(
				'title'   => 'Talk ' . $i,
				'minutes' => 10 * $i,
			);
		}
		if ( $rows ) {
			$this->store->setRows( ObjectType::Post, $id, 'field_t36c_series', $rows );
		}
		return $id;
	}

	/**
	 * The loop walks the rows in order with 1-based indexes, then ends and can start again.
	 */
	public function test_loop_walks_rows(): void {
		$id   = $this->post();
		$seen = array();
		while ( $this->loop->haveRows( 't36c_sessions', $id ) ) {
			$this->loop->theRow();
			$seen[] = array( $this->loop->rowIndex(), $this->loop->getSubField( 'title' ), (int) $this->loop->getSubField( 'minutes' ) );
		}
		$this->assertSame( array( array( 1, 'Talk 1', 10 ), array( 2, 'Talk 2', 20 ) ), $seen );
		$this->assertSame( 0, $this->loop->rowIndex() );
		$this->assertTrue( $this->loop->haveRows( 't36c_sessions', $id ), 'A finished loop starts over.' );
		$this->loop->reset();
		$this->assertTrue( $this->loop->haveRows( 'field_t36c_series', $id ), 'Field keys work.' );
	}

	/**
	 * No rows: have_rows is false. Unknown fields too. get_sub_field outside a loop is false.
	 */
	public function test_empty_and_unknown(): void {
		$id = $this->post( 0 );
		$this->assertFalse( $this->loop->haveRows( 't36c_sessions', $id ) );
		$this->assertFalse( $this->loop->haveRows( 'nope', $id ) );
		$this->assertFalse( $this->loop->getSubField( 'title' ) );
		$this->assertFalse( $this->loop->theRow() );
	}

	/**
	 * The row getter returns key-keyed raw values, or formatted name-keyed values with $format.
	 */
	public function test_get_row_shapes(): void {
		$id = $this->post();
		$this->loop->haveRows( 't36c_sessions', $id );
		$this->loop->theRow();
		$this->assertEquals(
			array(
				'field_t36c_title' => 'Talk 1',
				'field_t36c_mins'  => '10',
			),
			$this->loop->getRow()
		);
		$this->assertSame( 'Talk 1', $this->loop->getRow( true )['title'] );
	}

	/**
	 * A Series read returns formatted name-keyed rows; raw returns key-keyed rows; empty is false.
	 */
	public function test_get_field_returns_rows(): void {
		$id   = $this->post();
		$rows = $this->reader->getField( 't36c_sessions', $id );
		$this->assertSame( 'Talk 2', $rows[1]['title'] );
		$this->assertSame( 'Talk 1', $this->reader->getField( 't36c_sessions', $id, false )[0]['field_t36c_title'] );
		$this->assertEmpty( $this->reader->getField( 't36c_sessions', $this->post( 0 ) ) );
	}

	/**
	 * A loop on another post replaces the active one; get_sub_field_object returns the definition and value.
	 */
	public function test_other_post_resets_and_sub_field_object(): void {
		$a = $this->post( 1 );
		$b = $this->post( 2 );
		$this->assertTrue( $this->loop->haveRows( 't36c_sessions', $a ) );
		$this->assertTrue( $this->loop->haveRows( 't36c_sessions', $b ) );
		$this->loop->theRow();
		$this->assertSame( 'Talk 1', $this->loop->getSubField( 'title' ) );
		$object = $this->loop->subFieldObject( 'title' );
		$this->assertSame( 'text', $object['type'] );
		$this->assertSame( 't36c_sessions_0_title', $object['name'] );
		$this->assertSame( 'Talk 1', $object['value'] );
		$this->assertFalse( $this->loop->getSubField( 'missing' ) );
	}

	/**
	 * The sub-field echo prints the escaped value.
	 */
	public function test_the_sub_field_echoes(): void {
		$id = $this->post( 1 );
		$this->loop->haveRows( 't36c_sessions', $id );
		$this->loop->theRow();
		$this->expectOutputString( 'Talk 1' );
		$this->loop->theSubField( 'title' );
	}

	/**
	 * Nested loops (rows injected through acf/pre_load_value): inner rows restart per outer row, indexes are 1-based
	 * and the outer loop resumes after the inner one ends.
	 */
	public function test_nested_loops(): void {
		$id = $this->post( 0 );
		add_filter(
			'acf/pre_load_value',
			static fn( $value, $post_id, $field ) => 'field_t36c_nested' === ( $field['key'] ?? '' )
				? array(
					array(
						'field_t36c_n_title' => 'A',
						'field_t36c_n_inner' => array(
							array( 'field_t36c_n_x' => 'a1' ),
							array( 'field_t36c_n_x' => 'a2' ),
						),
					),
					array(
						'field_t36c_n_title' => 'B',
						'field_t36c_n_inner' => array(
							array( 'field_t36c_n_x' => 'b1' ),
						),
					),
				)
				: $value,
			10,
			3
		);
		$GLOBALS['post'] = get_post( $id ); // Inner have_rows() without a post ID resolves to the current post.
		$seen            = array();
		while ( $this->loop->haveRows( 'field_t36c_nested', $id ) ) {
			$this->loop->theRow();
			$outer = $this->loop->rowIndex() . $this->loop->getSubField( 'title' );
			while ( $this->loop->haveRows( 'inner' ) ) {
				$this->loop->theRow();
				$seen[] = $outer . '/' . $this->loop->rowIndex() . $this->loop->getSubField( 'x' );
			}
			$seen[] = $outer . ':after:' . $this->loop->rowIndex();
		}
		remove_all_filters( 'acf/pre_load_value' );
		unset( $GLOBALS['post'] );
		$this->assertSame( array( '1A/1a1', '1A/2a2', '1A:after:1', '2B/1b1', '2B:after:2' ), $seen );
		$this->assertSame( 0, $this->loop->rowIndex() );
	}
}
