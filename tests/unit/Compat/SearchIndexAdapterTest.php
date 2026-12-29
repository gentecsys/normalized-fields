<?php
/**
 * Search index adapter.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

use NFields\Compat\SearchIndexAdapter;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * NF text values reach the indexed content, and changed posts are reindexed once.
 *
 * @covers \NFields\Compat\SearchIndexAdapter
 */
class SearchIndexAdapterTest extends WP_UnitTestCase {

	/**
	 * Value store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Post under test.
	 *
	 * @var int
	 */
	private int $post;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t48g%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		$fields->register( 'field_t48gt', 't48g_text', DataTable::Str );
		$fields->register( 'field_t48gn', 't48g_num', DataTable::Int );
		$fields->register( 'field_t48gm', 't48g_multi', DataTable::Str, true );
		$this->post = self::factory()->post->create();
		update_option( 'relevanssi_index_fields', 'all' );
	}

	public function tear_down() {
		delete_option( 'relevanssi_index_fields' );
		parent::tear_down();
	}

	private function adapter( ?array &$reindexed = null ): SearchIndexAdapter {
		$reindexed = array();
		return new SearchIndexAdapter(
			$this->store,
			static fn(): array => FieldMap::rows( nfields_db() ),
			static function ( int $id ) use ( &$reindexed ): void {
				$reindexed[] = $id;
			},
			array( 'relevanssi/relevanssi.php' )
		);
	}

	public function test_active_only_with_relevanssi(): void {
		$this->assertTrue( $this->adapter()->targetActive() );
		$other = new SearchIndexAdapter( $this->store, static fn(): array => array(), null, array( 'relevanssi-extras/x.php' ) );
		$this->assertFalse( $other->targetActive() );
	}

	public function test_text_values_are_appended_and_numbers_are_not(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48gt', '<b>Hello</b> world' );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48gn', 42 );
		$post = get_post( $this->post );
		$this->assertSame( 'Body Hello world', $this->adapter()->content( 'Body', $post ) );
	}

	public function test_content_unchanged_without_nfields_values(): void {
		$this->assertSame( 'Body', $this->adapter()->content( 'Body', get_post( $this->post ) ) );
	}

	public function test_changed_posts_are_reindexed_once(): void {
		$adapter = $this->adapter( $done );
		$adapter->onStoreChanged( ObjectType::Post->value, $this->post );
		$adapter->onStoreChanged( ObjectType::Post->value, $this->post );
		$adapter->onStoreChanged( ObjectType::Term->value, 5 );
		$adapter->flush();
		$adapter->flush();
		$this->assertSame( array( $this->post ), $done );
	}

	public function test_register_adds_the_hooks(): void {
		$this->adapter()->register();
		$this->assertNotFalse( has_filter( 'relevanssi_content_to_index' ) );
		$this->assertNotFalse( has_action( 'nfields/store/changed' ) );
	}

	public function test_reindex_is_capped_per_request(): void {
		$adapter = $this->adapter( $done );
		for ( $i = 1; $i <= 80; $i++ ) {
			$adapter->onStoreChanged( ObjectType::Post->value, $i );
		}
		$adapter->flush();
		$this->assertCount( 50, $done );
	}

	public function test_follows_relevanssis_custom_field_setting(): void {
		$fields = new FieldMap( nfields_db() );
		$fields->register( 'field_t48gs', 't48g_second', DataTable::Str );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48gt', 'Alpha' );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48gs', 'Beta' );
		$post = get_post( $this->post );
		update_option( 'relevanssi_index_fields', '' );
		$this->assertSame( 'Body', $this->adapter()->content( 'Body', $post ), 'none: nothing added' );
		update_option( 'relevanssi_index_fields', 'visible' );
		$this->assertSame( 'Body Alpha Beta', $this->adapter()->content( 'Body', $post ) );
		update_option( 'relevanssi_index_fields', 'other, t48g_second' );
		$this->assertSame( 'Body Beta', $this->adapter()->content( 'Body', $post ), 'list: only the named fields' );
	}
}
