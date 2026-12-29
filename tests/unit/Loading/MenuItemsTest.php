<?php
/**
 * Menu items that hold no NF value load nothing (WP 3.21b).
 *
 * @package NF
 */

use NFields\Loading\FieldLoader;
use NFields\Loading\MenuItems;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * The stored answer, the first write to a menu item, and the queries saved.
 */
class MenuItemsTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Service under test.
	 *
	 * @var MenuItems
	 */
	private MenuItems $menu;

	/**
	 * Menu item IDs.
	 *
	 * @var int[]
	 */
	private array $items = array();

	/**
	 * Tables, one field and three menu items.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		delete_option( MenuItems::OPTION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t321b%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t321b_type', 't321b_type', DataTable::Str );
		$this->store = new Store( $db, $fields );
		$this->menu  = new MenuItems( $this->store );
		$this->items = self::factory()->post->create_many( 3, array( 'post_type' => 'nav_menu_item' ) );
		foreach ( $this->items as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id ); // Post IDs come round again between runs; NF's rows are not rolled back.
		}
		add_action( 'nfields/store/changed', array( $this->menu, 'onStoreChanged' ), 10, 2 );
	}

	/**
	 * Remove stored values.
	 */
	public function tear_down() {
		foreach ( $this->items as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		delete_option( MenuItems::OPTION );
		parent::tear_down();
	}

	/**
	 * Queries run by a callback.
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
	 * A loader for the three items as one result set.
	 *
	 * @return FieldLoader
	 */
	private function loader(): FieldLoader {
		$registry = new ResultSetRegistry();
		$registry->register( $this->items );
		return new FieldLoader( $this->store, $registry );
	}

	/**
	 * Not known: menu items load as any other post, and only menu items are ever skipped.
	 */
	public function test_unknown_or_other_post_types_load(): void {
		$this->assertFalse( MenuItems::holdsNothing( $this->items[0] ) );
		$this->menu->check();
		$this->assertTrue( MenuItems::holdsNothing( $this->items[0] ) );
		$this->assertFalse( MenuItems::holdsNothing( self::factory()->post->create() ) );
	}

	/**
	 * Nothing held: no read of any item runs a query.
	 */
	public function test_no_query_when_nothing_is_held(): void {
		$this->menu->check();
		$loader = $this->loader();
		FieldMap::rows( nfields_db() ); // Read by the first lookup of the request.
		$this->assertNull( $loader->get( $this->items[0], 'field_t321b_type' ) ); // Loads the field map of this store.
		$queries = $this->queries(
			function () use ( $loader ): void {
				foreach ( $this->items as $id ) {
					$this->assertSame( array(), $loader->present( $id ) );
					$this->assertNull( $loader->get( $id, 'field_t321b_type' ) );
				}
			}
		);
		$this->assertSame( 0, $queries );
	}

	/**
	 * The first value written to a menu item makes every item load again, in the same request and later.
	 */
	public function test_first_write_is_seen(): void {
		$this->menu->check();
		$loader = $this->loader();
		$loader->register();
		$this->assertSame( array(), $loader->present( $this->items[1] ) );
		$this->store->set( ObjectType::Post, $this->items[1], 'field_t321b_type', 'mega' );
		$this->assertSame( '1', get_option( MenuItems::OPTION ) );
		$this->assertSame( 'mega', $loader->get( $this->items[1], 'field_t321b_type' ) );
		$this->assertCount( 1, $loader->present( $this->items[1] ) );
		$this->assertSame( 'mega', $this->loader()->get( $this->items[1], 'field_t321b_type' ) );
	}

	/**
	 * Values stored before the check are found by it, and a write that comes before it is not forgotten.
	 */
	public function test_check_finds_existing_values(): void {
		remove_action( 'nfields/store/changed', array( $this->menu, 'onStoreChanged' ) );
		$this->store->set( ObjectType::Post, $this->items[2], 'field_t321b_type', 'x' );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->menu->checkOnce();
		$this->assertSame( '1', get_option( MenuItems::OPTION ) );
		$this->store->deleteObject( ObjectType::Post, $this->items[2] );
		$this->menu->checkOnce();
		$this->assertSame( '1', get_option( MenuItems::OPTION ), 'worked out once' );
		$this->menu->check();
		$this->assertSame( '0', get_option( MenuItems::OPTION ) );
	}

	/**
	 * Posts whose meta core loads together become one result set.
	 */
	public function test_core_meta_batches_are_result_sets(): void {
		$registry = new ResultSetRegistry();
		$watcher  = new NFields\Loading\QueryWatcher( $registry );
		$ids      = self::factory()->post->create_many( 3 );
		$this->assertNull( $watcher->watchMeta( null, array( $ids[0] ) ) );
		$this->assertFalse( $registry->inSet( $ids[0] ) );
		$this->assertNull( $watcher->watchMeta( null, $ids ) );
		$this->assertTrue( $registry->inSet( $ids[0] ) );
		$this->assertEqualsCanonicalizing( $ids, $registry->batchFor( $ids[1], 'any' ) );
	}
}
