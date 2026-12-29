<?php
/**
 * ACF write API in standalone mode (WP 3.6d).
 *
 * @package NF
 */

use NFields\Acf\FieldNames;
use NFields\Acf\LocalRegistry;
use NFields\Acf\Loop;
use NFields\Acf\Reader;
use NFields\Acf\Writer;
use NFields\Loading\FieldLoader;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Writes with update_field, delete_field and the row functions over the Store, and core meta when NF does not own the field.
 */
class WriterTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Reader.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Loop.
	 *
	 * @var Loop
	 */
	private Loop $loop;

	/**
	 * Writer under test.
	 *
	 * @var Writer
	 */
	private Writer $writer;

	/**
	 * Post IDs to clean up.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Install tables, register scalar fields and a Series.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t36d%' ) );
		$fields->flush();
		$fields->register( 'field_t36d_title', 't36d_title', DataTable::Str );
		$fields->register( 'field_t36d_tags', 't36d_tags', DataTable::Str, true );
		$link = $fields->register( 'field_t36d_link', 't36d_link', DataTable::None );
		foreach ( array( 'url', 'title', 'target' ) as $part ) {
			$fields->register( 'field_t36d_link__' . $part, $part, DataTable::Str, false, $link->id );
		}
		$series = $fields->register( 'field_t36d_series', 't36d_sessions', DataTable::Rows );
		$fields->register( 'field_t36d_stitle', 'title', DataTable::Str, false, $series->id );
		$fields->register( 'field_t36d_mins', 'minutes', DataTable::Int, false, $series->id );
		$this->store = new Store( $db, $fields );
		$local       = new LocalRegistry();
		$local->addGroup(
			array(
				'key'    => 'group_t36d',
				'title'  => 'T36d',
				'fields' => array(
					array(
						'key'  => 'field_t36d_title',
						'name' => 't36d_title',
						'type' => 'text',
					),
					array(
						'key'     => 'field_t36d_tags',
						'name'    => 't36d_tags',
						'type'    => 'checkbox',
						'choices' => array(
							'a' => 'A',
							'b' => 'B',
						),
					),
					array(
						'key'  => 'field_t36d_link',
						'name' => 't36d_link',
						'type' => 'link',
					),
					array(
						'key'        => 'field_t36d_series',
						'name'       => 't36d_sessions',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'  => 'field_t36d_stitle',
								'name' => 'title',
								'type' => 'text',
							),
							array(
								'key'  => 'field_t36d_mins',
								'name' => 'minutes',
								'type' => 'number',
							),
						),
					),
				),
			)
		);
		$names        = new FieldNames( $db, $fields );
		$loader       = new FieldLoader( $this->store, new ResultSetRegistry() );
		$this->reader = new Reader( $this->store, $loader, $names, fn( string $key ) => $local->field( $key ) );
		$this->loop   = new Loop( $this->reader );
		$loader->register();
		$this->writer = new Writer( $this->store, $this->reader, $names, $this->loop );
	}

	/**
	 * Remove stored values.
	 */
	public function tear_down() {
		foreach ( $this->posts as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		parent::tear_down();
	}

	/**
	 * A Series row.
	 *
	 * @param string $title   Title.
	 * @param int    $minutes Minutes.
	 * @return array<string,mixed>
	 */
	private function r( string $title, int $minutes ): array {
		return array(
			'title'   => $title,
			'minutes' => $minutes,
		);
	}

	/**
	 * A post.
	 *
	 * @return int
	 */
	private function post(): int {
		$id            = self::factory()->post->create();
		$this->posts[] = $id;
		return $id;
	}

	/**
	 * A scalar goes to the typed table (not postmeta) and reads back; null and delete_field remove it.
	 */
	public function test_update_and_delete_scalar(): void {
		$id = $this->post();
		$this->assertTrue( $this->writer->updateField( 't36d_title', 'Hello', $id ) );
		$this->assertSame( 'Hello', $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		$this->assertSame( 'Hello', $this->reader->getField( 't36d_title', $id ) );
		$this->assertSame( '', (string) get_post_meta( $id, 't36d_title', true ), 'Nothing in postmeta.' );
		$this->assertTrue( $this->writer->updateField( 'field_t36d_title', 'Again', $id ), 'Field keys work.' );
		$this->assertSame( 'Again', $this->reader->getField( 't36d_title', $id ) );
		$this->assertTrue( $this->writer->updateField( 't36d_title', null, $id ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		$this->writer->updateField( 't36d_title', 'Back', $id );
		$this->assertTrue( $this->writer->deleteField( 't36d_title', $id ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
	}

	/**
	 * A local field is found by name on an object with no stored reference: update_field() writes through NF.
	 * get_field() stays strict, as ACF's does (no reference, no field).
	 */
	public function test_update_field_finds_local_field_by_name(): void {
		$id = $this->post();
		$this->assertSame( '', (string) get_post_meta( $id, '_t36d_title', true ), 'No stored reference yet.' );
		$this->assertTrue( $this->writer->updateField( 't36d_title', 'ByName', $id ) );
		$this->assertSame( 'ByName', $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		$this->assertSame( '', (string) get_post_meta( $id, 't36d_title', true ), 'Nothing in postmeta.' );
		$this->assertSame( 'ByName', $this->reader->getField( 't36d_title', $id ) );
	}

	/**
	 * An empty string is a saved empty value; a single value in a multi-valued field becomes a list.
	 */
	public function test_saved_empty_and_multi(): void {
		$id = $this->post();
		$this->writer->updateField( 't36d_title', '', $id );
		$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36d_title' ) );
		$this->writer->updateField( 't36d_tags', 'a', $id );
		$this->assertSame( array( 'a' ), $this->store->get( ObjectType::Post, $id, 'field_t36d_tags' ) );
		$this->writer->updateField( 't36d_tags', array( 'a', 'b' ), $id );
		$this->assertSame( array( 'a', 'b' ), $this->reader->getField( 't36d_tags', $id ) );
	}

	/**
	 * Fields NF does not own are written to core meta with their reference, and deleted from there.
	 */
	public function test_unknown_field_uses_core_meta(): void {
		$id = $this->post();
		$this->assertTrue( $this->writer->updateField( 't36d_plain', 'x', $id ) );
		$this->assertSame( 'x', get_post_meta( $id, 't36d_plain', true ) );
		$this->assertSame( 'x', $this->reader->getField( 't36d_plain', $id ) );
		$this->assertTrue( $this->writer->deleteValue( $id, array( 'name' => 't36d_plain' ) ) );
		$this->assertSame( '', get_post_meta( $id, 't36d_plain', true ) );
		$this->assertTrue( $this->writer->updateField( 't36d_opt', 'o', 'options' ) );
		$this->assertSame( 'o', get_option( 'options_t36d_opt' ) );
		$this->writer->deleteValue( 'options', array( 'name' => 't36d_opt' ) );
		$this->assertFalse( get_option( 'options_t36d_opt' ) );
	}

	/**
	 * `acf/pre_update_value` short-circuits, `acf/update_value` filters, `acf/delete_value` fires.
	 */
	public function test_hooks(): void {
		$id = $this->post();
		add_filter( 'acf/update_value/name=t36d_title', fn( $v ) => strtoupper( (string) $v ) );
		$this->writer->updateField( 't36d_title', 'abc', $id );
		$this->assertSame( 'ABC', $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		$fired = 0;
		add_action(
			'acf/delete_value',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		$this->writer->deleteField( 't36d_title', $id );
		$this->assertSame( 1, $fired );
		add_filter( 'acf/pre_update_value', fn() => true );
		$this->assertTrue( $this->writer->updateField( 't36d_title', 'zzz', $id ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		remove_all_filters( 'acf/pre_update_value' );
		remove_all_filters( 'acf/update_value/name=t36d_title' );
		remove_all_actions( 'acf/delete_value' );
	}

	/**
	 * The row functions on a Series, by name or key, with sub-fields by name or key.
	 */
	public function test_row_functions(): void {
		$id = $this->post();
		$this->assertSame( 1, $this->writer->addRow( 'field_t36d_series', $this->r( 'A', 5 ), $id ) );
		$by_key = array(
			'field_t36d_stitle' => 'B',
			'field_t36d_mins'   => '7',
		);
		$this->assertSame( 2, $this->writer->addRow( 'field_t36d_series', $by_key, $id ) );
		$this->assertSame(
			array(
				$this->r( 'A', 5 ),
				$this->r( 'B', 7 ),
			),
			$this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' )
		);
		$this->assertTrue( $this->writer->updateRow( 't36d_sessions', 1, array( 'minutes' => 9 ), $id ) );
		$this->assertTrue( $this->writer->updateRow( 't36d_sessions', 3, array( 'title' => 'C' ), $id ), 'One past the end appends.' );
		$this->assertFalse( $this->writer->updateRow( 't36d_sessions', 9, array( 'title' => 'D' ), $id ) );
		$this->assertFalse( $this->writer->updateRow( 't36d_sessions', 1, array( 'nope' => 'D' ), $id ), 'Unknown sub-field.' );
		$rows = $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' );
		$this->assertCount( 3, $rows );
		$this->assertSame( 'A', $rows[0]['title'] );
		$this->assertSame( 9, $rows[0]['minutes'] );
		$this->assertTrue( $this->writer->deleteRow( 't36d_sessions', 1, $id ) );
		$this->assertSame( 'B', $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' )[0]['title'] );
		$this->assertFalse( $this->writer->deleteRow( 't36d_sessions', 9, $id ) );
		$this->assertFalse( $this->writer->addRow( 't36d_title', array( 'x' => 1 ), $id ), 'Not a Series.' );
		$this->assertFalse( $this->writer->addSubRow( array( 't36d_sessions', 1, 'inner' ), array(), $id ) );
	}

	/**
	 * A list of rows given to update_field replaces the Series; an empty value clears it; the reader sees the change.
	 */
	public function test_update_series_value(): void {
		$id = $this->post();
		$this->assertTrue( $this->writer->updateField( 't36d_sessions', array( $this->r( 'A', 1 ), $this->r( 'B', 2 ) ), $id ) );
		$this->assertCount( 2, $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' ) );
		$this->assertCount( 2, $this->reader->getField( 't36d_sessions', $id ) );
		$this->assertTrue( $this->writer->updateField( 't36d_sessions', '', $id ) );
		$this->assertSame( array(), $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' ) );
		$this->assertFalse( $this->writer->updateField( 't36d_sessions', 'junk', $id ) );
	}

	/**
	 * Writing the stored value again returns false, as ACF's meta update does; a Series compares its row count.
	 */
	public function test_unchanged_write_returns_false(): void {
		$id = $this->post();
		$this->assertTrue( $this->writer->updateField( 't36d_title', 'A', $id ) );
		$this->assertFalse( $this->writer->updateField( 't36d_title', 'A', $id ) );
		$this->assertTrue( $this->writer->updateField( 't36d_title', 'B', $id ) );
		$this->assertTrue( $this->writer->updateField( 't36d_title', '', $id ) );
		$this->assertFalse( $this->writer->updateField( 't36d_title', '', $id ), 'Saved empty twice.' );
		$this->assertTrue( $this->writer->updateField( 't36d_tags', array( 'a', 'b' ), $id ) );
		$this->assertFalse( $this->writer->updateField( 't36d_tags', array( 'a', 'b' ), $id ) );

		$two = array( $this->r( 'A', 1 ), $this->r( 'B', 2 ) );
		$this->assertTrue( $this->writer->updateField( 't36d_sessions', $two, $id ) );
		$this->assertFalse( $this->writer->updateField( 't36d_sessions', $two, $id ) );
		$this->assertFalse( $this->writer->updateField( 't36d_sessions', array( $this->r( 'C', 3 ), $this->r( 'D', 4 ) ), $id ), 'Same row count.' );
		$this->assertSame( 'C', $this->reader->getField( 't36d_sessions', $id )[0]['title'], 'The rows are still written.' );
		$this->assertTrue( $this->writer->updateField( 't36d_sessions', array(), $id ) );
		$this->assertFalse( $this->writer->updateField( 't36d_sessions', array(), $id ) );
		$this->writer->deleteField( 't36d_sessions', $id );
		$this->assertTrue( $this->writer->updateField( 't36d_sessions', array(), $id ), 'Empty after delete is a change.' );
	}

	/**
	 * The plugin's own hooks leave the return value alone: without ACF the bridge must not save the value first.
	 */
	public function test_update_field_reports_changes_through_the_plugin(): void {
		$this->assertTrue( NFields\Plugin::standalone() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) ); // The bridge skips logged-out page views.
		NFields\Plugin::fields()->flush();
		acf_add_local_field_group(
			array(
				'key'    => 'group_t36d_plugin',
				'title'  => 'T36d plugin',
				'fields' => array(
					array(
						'key'  => 'field_t36d_plugin',
						'name' => 't36d_plugin',
						'type' => 'text',
					),
				),
			)
		);
		$id = $this->post();
		$this->assertTrue( update_field( 'field_t36d_plugin', 'A', $id ) );
		$this->assertTrue( update_field( 'field_t36d_plugin', 'B', $id ) );
		$this->assertFalse( update_field( 'field_t36d_plugin', 'B', $id ) );
		$this->assertSame( 'B', get_field( 't36d_plugin', $id ) );
	}

	/**
	 * A Series saved with no rows reads false (ACF keeps its reference); delete_field also removes ACF's own meta copy,
	 * so a value left in postmeta by a port does not come back.
	 */
	public function test_empty_series_and_leftover_core_meta(): void {
		$id = $this->post();
		foreach ( array(
			't36d_sessions' => '5',
			't36d_title'    => 'old',
		) as $name => $value ) {
			add_post_meta( $id, $name, $value );
			add_post_meta( $id, '_' . $name, 't36d_sessions' === $name ? 'field_t36d_series' : 'field_t36d_title' );
		}

		$this->assertTrue( $this->writer->updateField( 't36d_sessions', array(), $id ) );
		$this->assertTrue( $this->store->hasEmptyRows( ObjectType::Post, $id, 'field_t36d_series' ) );
		$this->assertFalse( $this->reader->getField( 't36d_sessions', $id ) );
		$this->assertFalse( $this->reader->getField( 't36d_sessions', $id, false ) );
		$this->assertTrue( $this->writer->addRow( 't36d_sessions', $this->r( 'A', 1 ), $id ) > 0 );
		$this->assertFalse( $this->store->hasEmptyRows( ObjectType::Post, $id, 'field_t36d_series' ), 'A row clears the marker.' );

		$this->writer->updateField( 't36d_title', 'ported', $id );
		$this->assertSame( 'old', get_post_meta( $id, 't36d_title', true ), 'NF writes leave the core copy alone.' );
		$this->assertTrue( $this->writer->deleteField( 't36d_sessions', $id ) );
		$this->assertTrue( $this->writer->deleteField( 't36d_title', $id ) );
		$this->assertNull( $this->reader->getField( 't36d_sessions', $id ) );
		$this->assertNull( $this->reader->getField( 't36d_title', $id ) );
		$this->assertSame( array(), get_post_meta( $id, 't36d_sessions', false ) );
		$this->assertSame( array(), get_post_meta( $id, '_t36d_title', false ) );
		$fields = (array) $this->reader->getFields( $id );
		$this->assertArrayNotHasKey( 't36d_sessions', $fields );
		$this->assertArrayNotHasKey( 't36d_title', $fields );
	}

	/**
	 * The sub-field writer changes the current loop row, or an explicit row by path.
	 */
	public function test_update_sub_field(): void {
		$id = $this->post();
		$this->writer->addRow( 'field_t36d_series', $this->r( 'A', 1 ), $id );
		$this->writer->addRow( 'field_t36d_series', $this->r( 'B', 2 ), $id );
		$this->assertFalse( $this->writer->updateSubField( 'title', 'X', $id ), 'Outside a loop.' );
		$this->loop->haveRows( 't36d_sessions', $id );
		$this->loop->theRow();
		$this->loop->theRow();
		$this->assertTrue( $this->writer->updateSubField( 'title', 'B2' ) );
		$this->assertTrue( $this->writer->updateSubField( array( 't36d_sessions', 1, 'minutes' ), 11, $id ) );
		$rows = $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' );
		$this->assertSame( 'B2', $rows[1]['title'] );
		$this->assertSame( 11, $rows[0]['minutes'] );
		$this->assertSame( 'A', $rows[0]['title'] );
		$this->loop->reset();
	}

	/**
	 * The global functions take ACF's argument order.
	 */
	public function test_global_row_functions_signature(): void {
		$id = $this->post();
		$this->writer->addRow( 'field_t36d_series', $this->r( 'A', 1 ), $id );
		$rows = new ReflectionFunction( 'update_row' );
		$this->assertSame( array( 'selector', 'i', 'row', 'post_id' ), array_map( fn( $p ) => $p->getName(), $rows->getParameters() ) );
		$del = new ReflectionFunction( 'delete_row' );
		$this->assertSame( array( 'selector', 'i', 'post_id' ), array_map( fn( $p ) => $p->getName(), $del->getParameters() ) );
		$this->assertTrue( $this->writer->updateRow( 't36d_sessions', 1, array( 'minutes' => 9 ), $id ) );
		$this->assertTrue( $this->writer->deleteRow( 't36d_sessions', 1, $id ) );
	}

	/**
	 * While the schema is behind, nothing touches NF tables: the value goes to core meta and a re-copy is requested.
	 */
	public function test_schema_behind_writes_core_meta(): void {
		$id = $this->post();
		delete_option( NFields\Install\Upgrader::NEEDS_RESYNC );
		update_option( NFields\Install\Upgrader::OPTION, 1 );
		$this->assertTrue( $this->writer->updateField( 't36d_title', 'late', $id ) );
		$this->assertSame( 'late', get_post_meta( $id, 't36d_title', true ) );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
		delete_option( NFields\Install\Upgrader::NEEDS_RESYNC );
		$fired = 0;
		add_action(
			'nfields/acf/write_deferred',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		$this->assertFalse( $this->writer->addRow( 'field_t36d_series', $this->r( 'A', 1 ), $id ) );
		$this->assertTrue( $this->writer->deleteValue( $id, array( 'name' => 't36d_title' ) ) );
		$this->assertSame( 2, $fired );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
		remove_all_actions( 'nfields/acf/write_deferred' );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		$this->assertSame( array(), $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' ) );
		delete_option( NFields\Install\Upgrader::NEEDS_RESYNC );
	}

	/**
	 * Values are unslashed once, as ACF's save through update_metadata() does.
	 */
	public function test_values_are_unslashed(): void {
		$id = $this->post();
		$this->writer->updateField( 't36d_title', 'O\\\'Neil \\"q\\" \\\\ C:\\dir', $id );
		$this->assertSame( 'O\'Neil "q" \\ C:dir', $this->store->get( ObjectType::Post, $id, 'field_t36d_title' ) );
		$this->writer->updateField( 't36d_tags', array( 'a\\"', 'b' ), $id );
		$this->assertSame( array( 'a"', 'b' ), $this->store->get( ObjectType::Post, $id, 'field_t36d_tags' ) );
		$this->writer->updateField( 't36d_sessions', array( $this->r( 'x\\"', 1 ) ), $id );
		$this->writer->addRow( 't36d_sessions', $this->r( 'y\\"', 2 ), $id );
		$this->assertSame( array( 'x"', 'y"' ), array_column( $this->store->getRows( ObjectType::Post, $id, 'field_t36d_series' ), 'title' ) );
		$this->writer->updateField( 't36d_unknown', 'z\\"', $id );
		$this->assertSame( 'z"', get_post_meta( $id, 't36d_unknown', true ) );
	}

	/**
	 * A link saved empty reads as '' and keeps its reference; deleted, it is gone.
	 */
	public function test_link_saved_empty(): void {
		$id  = $this->post();
		$url = array(
			'title'  => 'T',
			'url'    => '/x',
			'target' => '',
		);
		$this->writer->updateField( 't36d_link', $url, $id );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36d_link' ) );
		$this->writer->updateField( 't36d_link', '', $id );
		$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36d_link' ) );
		$this->assertSame( '', $this->reader->getField( 't36d_link', $id, false ) );
		$this->assertSame( 'field_t36d_link', $this->reader->reference( 't36d_link', $id ) );
		$this->writer->updateField( 't36d_link', $url, $id );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36d_link' ) );
		$this->assertSame( '/x', $this->reader->getField( 't36d_link', $id, false )['url'] );
		foreach ( array( null, array( 'title' => 'No URL' ) ) as $empty ) {
			$this->assertTrue( $this->writer->updateField( 't36d_link', $empty, $id ) );
			$this->assertTrue( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36d_link' ), 'Null and a link without a URL are saved empty.' );
			$this->assertFalse( $this->writer->updateField( 't36d_link', $empty, $id ) );
			$this->writer->updateField( 't36d_link', $url, $id );
		}
		$this->writer->updateField( 't36d_link', '', $id );
		$this->writer->deleteField( 't36d_link', $id );
		$this->assertFalse( $this->store->isSavedEmpty( ObjectType::Post, $id, 'field_t36d_link' ) );
		$this->assertNull( $this->reader->getField( 't36d_link', $id, false ) );
	}
}
