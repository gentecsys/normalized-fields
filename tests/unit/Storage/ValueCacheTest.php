<?php
/**
 * Values kept in the persistent object cache, and the change signals (WP 7.10).
 *
 * @package NF
 */

use NFields\Loading\ChangeSignal;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\FieldRetype;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;
use NFields\Storage\ValueCache;

/**
 * The test suite's object cache stands in for a persistent one; a new store stands for a new request.
 */
class ValueCacheTest extends WP_UnitTestCase {

	/**
	 * Whether the suite runs with a persistent object cache.
	 *
	 * @var bool
	 */
	private bool $external = false;

	/**
	 * Post under test.
	 *
	 * @var int
	 */
	private int $post = 0;

	/**
	 * Register fields and turn the cache on.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		add_option( Store::OFF_TYPE_OPTION, array(), '', true );
		add_option( Store::EMPTY_ROWS_OPTION, array(), '', true );
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t710%' ) );
		$fields->flush();
		$fields->register( 'field_t710_title', 't710_title', DataTable::Str );
		$fields->register( 'field_t710_ids', 't710_ids', DataTable::Int, true );
		$series = $fields->register( 'field_t710_rows', 't710_rows', DataTable::Rows );
		$fields->register( 'field_t710_rows_name', 'name', DataTable::Str, false, $series->id );
		$this->post     = self::factory()->post->create();
		$this->external = (bool) wp_using_ext_object_cache();
		wp_using_ext_object_cache( true );
		$this->clear();
	}

	/**
	 * Turn the cache off and remove the values.
	 */
	public function tear_down() {
		$this->request()->deleteObject( ObjectType::Post, $this->post );
		wp_using_ext_object_cache( $this->external );
		remove_all_filters( 'nfields/cache/values' );
		$this->clear();
		parent::tear_down();
	}

	/**
	 * Empty the cache, as when it expired.
	 *
	 * @return void
	 */
	private function clear(): void {
		wp_cache_flush();
		ValueCache::forget();
	}

	/**
	 * The store of a new request.
	 *
	 * @return Store
	 */
	private function request(): Store {
		ValueCache::forget();
		wp_load_alloptions();
		$fields = new FieldMap( nfields_db() );
		$fields->flush();
		return new Store( nfields_db(), $fields );
	}

	/**
	 * The title as a new request reads it.
	 *
	 * @param string[]|null $sql Filled with the statements on NF's tables.
	 * @return mixed
	 */
	private function title( ?array &$sql = null ): mixed {
		$store = $this->request();
		$sql   = array();
		$log   = static function ( $query ) use ( &$sql ) {
			if ( str_contains( $query, '_nfields_' ) ) {
				$sql[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $log );
		$store->primeMany( ObjectType::Post, array( $this->post ) );
		$value = $store->get( ObjectType::Post, $this->post, 'field_t710_title' );
		remove_filter( 'query', $log );
		return $value;
	}

	/**
	 * Save a title, and let the time pass in which nothing is added after a write.
	 *
	 * @param string $title Title.
	 * @return void
	 */
	private function save( string $title ): void {
		$this->request()->set( ObjectType::Post, $this->post, 'field_t710_title', $title );
		$this->clear();
	}

	/**
	 * The second request reads values and fields without a query, with the same result for every kind of value.
	 */
	public function test_second_request_needs_no_query(): void {
		$store = $this->request();
		$store->set( ObjectType::Post, $this->post, 'field_t710_ids', array( 9, 3, 5 ) );
		$store->setRows( ObjectType::Post, $this->post, 'field_t710_rows', array( array( 'name' => 'Ünïcode "x"' ), array( 'name' => '' ) ) );
		$long = str_repeat( 'long ', 80 );
		$this->save( $long );
		$this->assertSame( $long, $this->title( $sql ) );
		$this->assertNotEmpty( $sql );
		$this->assertSame( $long, $this->title( $sql ) );
		$this->assertSame( array(), $sql );

		$cached = $this->request();
		$cached->primeMany( ObjectType::Post, array( $this->post ) );
		$direct = $this->request();
		$direct->primeMany( ObjectType::Post, array( $this->post ), false );
		foreach ( array( 'field_t710_title', 'field_t710_ids' ) as $key ) {
			$this->assertSame( $direct->get( ObjectType::Post, $this->post, $key ), $cached->get( ObjectType::Post, $this->post, $key ) );
		}
		$this->assertSame( $direct->getRows( ObjectType::Post, $this->post, 'field_t710_rows' ), $cached->getRows( ObjectType::Post, $this->post, 'field_t710_rows' ) );
		$this->assertEquals( $direct->topLevelWithValues( ObjectType::Post, $this->post ), $cached->topLevelWithValues( ObjectType::Post, $this->post ) );
	}

	/**
	 * Nothing is kept without a persistent object cache, or when the filter says so.
	 */
	public function test_off_without_a_persistent_cache(): void {
		$this->save( 'One' );
		add_filter( 'nfields/cache/values', '__return_false' );
		$this->title();
		$this->title( $sql );
		$this->assertNotEmpty( $sql );
		remove_all_filters( 'nfields/cache/values' );
		wp_using_ext_object_cache( false );
		$this->title();
		$this->title( $sql );
		$this->assertNotEmpty( $sql );
	}

	/**
	 * Every kind of write shows in the next request.
	 */
	public function test_writes_show_in_the_next_request(): void {
		$this->save( 'One' );
		$this->title();
		$this->request()->set( ObjectType::Post, $this->post, 'field_t710_title', 'Two' );
		$this->assertSame( 'Two', $this->title() );
		$this->clear();
		$this->title();
		$this->request()->delete( ObjectType::Post, $this->post, 'field_t710_title' );
		$this->assertNull( $this->title() );
		$this->clear();
		$this->title();
		$this->request()->setRows( ObjectType::Post, $this->post, 'field_t710_rows', array( array( 'name' => 'Row' ) ) );
		$this->assertSame( array( array( 'name' => 'Row' ) ), $this->request()->getRows( ObjectType::Post, $this->post, 'field_t710_rows' ) );
		$this->clear();
		$this->title();
		$this->request()->deleteObject( ObjectType::Post, $this->post );
		$store = $this->request();
		$store->primeMany( ObjectType::Post, array( $this->post ) );
		$this->assertSame( array(), $store->topLevelWithValues( ObjectType::Post, $this->post ) );
	}

	/**
	 * A request that read the old value before the write cannot put it back after it.
	 */
	public function test_a_slow_reader_does_not_restore_the_old_value(): void {
		$this->save( 'Old' );
		$slow = nfields_db()->select( 'SELECT field_id, value FROM ' . nfields_db()->table( 'nfields_str' ) . ' WHERE object_type = 1 AND object_id = ?', array( $this->post ) );
		$rows = array( 'nfields_str' => array( (int) $slow[0]['field_id'] => array( array( 'row_id' => 0, 'position' => 0, 'value' => $slow[0]['value'] ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->request()->set( ObjectType::Post, $this->post, 'field_t710_title', 'New' );
		ValueCache::keepValues( nfields_db(), ObjectType::Post, $this->post, $rows );
		$this->assertSame( 'New', $this->title() );
	}

	/**
	 * A save compares with the database, not with a cached value: here the cached one is out of date.
	 */
	public function test_a_save_does_not_trust_the_cache(): void {
		$this->save( 'Cached' );
		$this->title();
		nfields_db()->execute( 'UPDATE ' . nfields_db()->table( 'nfields_str' ) . ' SET value = ? WHERE object_type = 1 AND object_id = ?', array( 'Behind NF', $this->post ) );
		$store = $this->request();
		$store->primeMany( ObjectType::Post, array( $this->post ) );
		$store->set( ObjectType::Post, $this->post, 'field_t710_title', 'Cached' );
		$this->clear();
		$this->assertSame( 'Cached', $this->title(), 'Written, though the cache said nothing changed.' );
	}

	/**
	 * A new, renamed or retyped field shows in the next request, and a retype drops every object's entry.
	 */
	public function test_field_changes_show_in_the_next_request(): void {
		$this->save( 'One' );
		$this->title();
		$fields = new FieldMap( nfields_db() );
		$fields->register( 'field_t710_new', 't710_new', DataTable::Dec );
		$this->request();
		$this->assertArrayHasKey( 't710_new', FieldMap::topRows( nfields_db() ) );
		$this->clear();
		$this->title();
		$fields->rename( 'field_t710_new', 't710_renamed' );
		$this->request();
		$this->assertArrayHasKey( 't710_renamed', FieldMap::topRows( nfields_db() ) );

		$this->clear();
		$this->title();
		$resets = did_action( 'nfields/cache/reset' );
		$def    = $fields->byKey( 'field_t710_ids' );
		$store  = $this->request();
		$store->set( ObjectType::Post, $this->post, 'field_t710_ids', array( 4, 5 ) );
		$this->clear();
		$this->title();
		( new FieldRetype( nfields_db(), $fields ) )->retype( $def, DataTable::Int, false );
		$this->assertGreaterThan( $resets, did_action( 'nfields/cache/reset' ) );
		$this->title( $sql );
		$this->assertNotEmpty( $sql, 'The old entry has another version.' );
		$store = $this->request();
		$store->primeMany( ObjectType::Post, array( $this->post ) );
		$this->assertSame( 4, $store->get( ObjectType::Post, $this->post, 'field_t710_ids' ) );
	}

	/**
	 * Core's signal goes out once per object after its writes, for each kind of object, with NF's own action.
	 */
	public function test_changes_are_announced_once(): void {
		$term   = self::factory()->term->create();
		$user   = self::factory()->user->create();
		$signal = new ChangeSignal( nfields_db() );
		$seen   = array();
		foreach ( array( 'post', 'term', 'user' ) as $kind ) {
			add_action(
				"clean_{$kind}_cache",
				static function ( $id ) use ( &$seen, $kind ) {
					$seen[] = $kind . ' ' . implode( ',', (array) $id );
				}
			);
		}
		add_action(
			'nfields/cache/changed',
			static function ( $type, $id ) use ( &$seen ) {
				$seen[] = "nfields {$type} {$id}";
			},
			10,
			2
		);
		$signal->onStoreChanged( ObjectType::Post->value, $this->post );
		$signal->onStoreChanged( ObjectType::Post->value, $this->post );
		$signal->onStoreChanged( ObjectType::Term->value, $term );
		$signal->onStoreChanged( ObjectType::User->value, $user );
		$signal->onStoreChanged( ObjectType::Option->value, 0 );
		$signal->muted( fn() => $signal->onStoreChanged( ObjectType::Post->value, $this->post + 1 ) );
		$this->assertSame( array(), $seen );
		$before = wp_cache_get_last_changed( 'posts' );
		$signal->flush();
		$signal->flush();
		$this->assertSame( array( "post {$this->post}", "nfields post {$this->post}", "term {$term}", "nfields term {$term}", "user {$user}", "nfields user {$user}", 'nfields option 0' ), $seen );
		$this->assertNotSame( $before, wp_cache_get_last_changed( 'posts' ) );
		remove_all_actions( 'nfields/cache/changed' );
	}

	/**
	 * Another plugin cleaning a post's cache drops NF's entry too.
	 */
	public function test_core_signal_drops_the_entry(): void {
		$this->save( 'One' );
		$this->title();
		nfields_db()->execute( 'UPDATE ' . nfields_db()->table( 'nfields_str' ) . ' SET value = ? WHERE object_type = 1 AND object_id = ?', array( 'Behind NF', $this->post ) );
		$this->assertSame( 'One', $this->title() );
		clean_post_cache( $this->post );
		$this->assertSame( 'Behind NF', $this->title() );
	}
}
