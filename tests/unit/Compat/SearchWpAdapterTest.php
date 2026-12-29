<?php
/**
 * SearchWP adapter and the shared text collector.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, WordPress.DB.SlowDBQuery, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Compat\SearchWpAdapter;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * NF text reaches SearchWP for the meta keys an engine lists, including text inside groups and Series rows.
 *
 * @covers \NFields\Compat\SearchWpAdapter
 * @covers \NFields\Compat\SearchableText
 */
class SearchWpAdapterTest extends WP_UnitTestCase {

	private Store $store;

	private int $post;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t48w%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		$fields->register( 'field_t48wt', 't48w_text', DataTable::Str );
		$series = $fields->register( 'field_t48wr', 't48w_rows', DataTable::Rows );
		$fields->register( 'field_t48wrs', 'title', DataTable::Str, false, $series->id );
		$fields->register( 'field_t48wrn', 'count', DataTable::Int, false, $series->id );
		$fields->register( 'field_t48wrm', 'tags', DataTable::Str, true, $series->id );
		$this->post = self::factory()->post->create();
	}

	private function adapter(): SearchWpAdapter {
		return new SearchWpAdapter( $this->store, static fn(): array => FieldMap::rows( nfields_db() ), array( 'searchwp/searchwp.php' ) );
	}

	public function test_active_only_with_searchwp(): void {
		$this->assertTrue( $this->adapter()->targetActive() );
		$this->assertFalse( ( new SearchWpAdapter( $this->store, static fn(): array => array(), array( 'searchwp-x/x.php' ) ) )->targetActive() );
		$this->assertSame( 'searchwp-index', $this->adapter()->id() );
	}

	public function test_listed_key_gets_the_nfields_text(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48wt', '<i>Hello</i> there' );
		$args = array(
			'post'     => get_post( $this->post ),
			'meta_key' => 't48w_text',
		);
		$this->assertSame( 'Hello there', $this->adapter()->meta( '', $args ) );
	}

	public function test_postmeta_value_and_unknown_keys_are_left_alone(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48wt', 'Hello' );
		$adapter = $this->adapter();
		$this->assertSame( 'kept', $adapter->meta( 'kept', array( 'post' => $this->post, 'meta_key' => 't48w_text' ) ) );
		$this->assertSame( '', $adapter->meta( '', array( 'post' => $this->post, 'meta_key' => 'other' ) ) );
		$this->assertSame( '', $adapter->meta( '', array( 'post' => 0, 'meta_key' => 't48w_text' ) ) );
	}

	public function test_series_row_text_is_found_under_the_series_name(): void {
		$this->store->setRows(
			ObjectType::Post,
			$this->post,
			'field_t48wr',
			array(
				array( 'title' => 'First' ),
				array( 'title' => 'Second' ),
			)
		);
		$this->assertSame( 'First Second', $this->adapter()->meta( '', array( 'post' => $this->post, 'meta_key' => 't48w_rows' ) ) );
	}

	public function test_series_rows_skip_numbers_and_multi_value_sub_fields(): void {
		$this->store->setRows(
			ObjectType::Post,
			$this->post,
			'field_t48wr',
			array(
				array(
					'title' => 'Only',
					'count' => 7,
					'tags'  => array( 'x', 'y' ),
				),
			)
		);
		$this->assertSame( 'Only', $this->adapter()->meta( '', array( 'post' => $this->post, 'meta_key' => 't48w_rows' ) ) );
	}

	public function test_register_adds_the_filter(): void {
		$this->adapter()->register();
		$this->assertNotFalse( has_filter( 'searchwp\source\post\attributes\meta' ) );
	}
}
