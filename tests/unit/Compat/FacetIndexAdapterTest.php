<?php
/**
 * FacetWP adapter.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing, WordPress.DB.SlowDBQuery, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Compat\FacetIndexAdapter;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * NF values reach FacetWP's index, and changed posts are reindexed once.
 *
 * @covers \NFields\Compat\FacetIndexAdapter
 */
class FacetIndexAdapterTest extends WP_UnitTestCase {

	private Store $store;

	private int $post;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t48h%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		$fields->register( 'field_t48hs', 't48h_single', DataTable::Str );
		$fields->register( 'field_t48hm', 't48h_multi', DataTable::Str, true );
		$this->post = self::factory()->post->create();
	}

	private function adapter( ?array &$rows = null, ?array &$reindexed = null ): FacetIndexAdapter {
		$rows      = array();
		$reindexed = array();
		return new FacetIndexAdapter(
			$this->store,
			static fn(): array => FieldMap::rows( nfields_db() ),
			static function ( array $row ) use ( &$rows ): void {
				$rows[] = $row;
			},
			static function ( int $id ) use ( &$reindexed ): void {
				$reindexed[] = $id;
			},
			array( 'facetwp/index.php' )
		);
	}

	private function params( string $source ): array {
		return array(
			'facet'    => array( 'source' => $source ),
			'defaults' => array( 'post_id' => $this->post ),
		);
	}

	public function test_active_only_with_facetwp(): void {
		$this->assertTrue( $this->adapter()->targetActive() );
		$this->assertFalse( ( new FacetIndexAdapter( $this->store, static fn(): array => array(), null, null, array( 'facetwp-extra/x.php' ) ) )->targetActive() );
		$this->assertSame( 'facet-index', $this->adapter()->id() );
	}

	public function test_single_value_is_indexed(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48hs', 'red' );
		$adapter = $this->adapter( $rows );
		$this->assertTrue( $adapter->indexFacet( false, $this->params( 'cf/t48h_single' ) ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'red', $rows[0]['facet_value'] );
		$this->assertSame( 'red', $rows[0]['facet_display_value'] );
		$this->assertSame( $this->post, $rows[0]['post_id'] );
	}

	public function test_every_value_of_a_multi_value_field_is_indexed(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48hm', array( 'a', 'b' ) );
		$adapter = $this->adapter( $rows );
		$this->assertTrue( $adapter->indexFacet( false, $this->params( 'cf/t48h_multi' ) ) );
		$this->assertSame( array( 'a', 'b' ), array_column( $rows, 'facet_value' ) );
	}

	public function test_other_sources_and_missing_values_fall_through(): void {
		$adapter = $this->adapter( $rows );
		$this->assertFalse( $adapter->indexFacet( false, $this->params( 'cf/t48h_single' ) ), 'no NF value' );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48hs', 'red' );
		$this->assertFalse( $adapter->indexFacet( false, $this->params( 'tax/category' ) ) );
		$this->assertFalse( $adapter->indexFacet( false, $this->params( 'cf/other' ) ) );
		$this->assertTrue( $adapter->indexFacet( true, $this->params( 'cf/t48h_single' ) ), 'already handled' );
		$this->assertSame( array(), $rows );
	}

	public function test_changed_posts_are_reindexed_once(): void {
		$adapter = $this->adapter( $rows, $done );
		$adapter->onStoreChanged( ObjectType::Post->value, $this->post );
		$adapter->onStoreChanged( ObjectType::Post->value, $this->post );
		$adapter->onStoreChanged( ObjectType::Term->value, 5 );
		$adapter->flush();
		$adapter->flush();
		$this->assertSame( array( $this->post ), $done );
	}

	public function test_register_adds_the_hooks(): void {
		$this->adapter()->register();
		$this->assertNotFalse( has_filter( 'facetwp_indexer_post_facet' ) );
		$this->assertNotFalse( has_action( 'nfields/store/changed' ) );
	}

	public function test_values_take_acfs_postmeta_form(): void {
		$fields = new FieldMap( nfields_db() );
		$fields->register( 'field_t48hd', 't48h_date', DataTable::Date );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48hd', '20261223' );
		$rows    = array();
		$adapter = new FacetIndexAdapter(
			$this->store,
			static fn(): array => FieldMap::rows( nfields_db() ),
			static function ( array $row ) use ( &$rows ): void {
				$rows[] = $row;
			},
			static function (): void {},
			array( 'facetwp/index.php' ),
			static fn( string $key ): array|false => 'field_t48hd' === $key ? array( 'type' => 'date_picker' ) : false
		);
		$this->assertTrue( $adapter->indexFacet( false, $this->params( 'cf/t48h_date' ) ) );
		$this->assertSame( '20261223', $rows[0]['facet_value'] );
	}
}
