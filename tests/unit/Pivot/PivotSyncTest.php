<?php
/**
 * Pivot write-through on value writes and object saves (WP 3.20).
 *
 * @package NF
 */

use NFields\Pivot\Pivot;
use NFields\Pivot\PivotSync;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * A value write or a core save updates the object's pivot row with no rebuild, and the row equals a rebuild's.
 */
class PivotSyncTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_psync_item';

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Pivot.
	 *
	 * @var Pivot
	 */
	private Pivot $pivot;

	/**
	 * Pivot set id.
	 *
	 * @var int
	 */
	private int $pivot_id;

	/**
	 * Whether the request counts as an anonymous read.
	 *
	 * @var bool
	 */
	private bool $anonymous = false;

	/**
	 * Sets queued for a rebuild.
	 *
	 * @var int[]
	 */
	private array $rebuilt = array();

	/**
	 * Fields (seats int, city str, sessions Series with cap int), set, slots and the sync service.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t320%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t320_seats', 'seats', DataTable::Int );
		$fields->register( 'field_t320_city', 'city', DataTable::Str );
		$series = $fields->register( 'field_t320_sessions', 'sessions', DataTable::Rows );
		$fields->register( 'field_t320_cap', 'cap', DataTable::Int, false, $series->id );
		$this->store     = new Store( $db, $fields );
		$this->pivot     = new Pivot( $db, $fields, $this->store );
		$this->pivot_id  = $this->pivot->setId( ObjectType::Post, self::TYPE );
		$this->anonymous = false;
		$this->rebuilt   = array();
		$this->clean();
		$this->pivot->assignSlot( $this->pivot_id, 'field_t320_seats', 'i1' );
		$this->pivot->assignSlot( $this->pivot_id, 'field_t320_city', 's1' );
		$this->pivot->rows()->assignRollup( $this->pivot_id, 'field_t320_sessions', 'field_t320_cap', 'i2', 'max' );
	}

	/**
	 * Remove test data.
	 */
	public function tear_down() {
		$this->clean();
		parent::tear_down();
	}

	/**
	 * Delete pivot rows and slots of the test set.
	 */
	private function clean(): void {
		$db = nfields_db();
		foreach ( array( 'nfields_pivot', 'nfields_row_pivot', 'nfields_pivot_slots' ) as $t ) {
			$db->execute( 'DELETE FROM ' . $db->table( $t ) . ' WHERE pivot_id = ?', array( $this->pivot_id ) );
		}
	}

	/**
	 * A sync service on the hooks, over the test pivot.
	 *
	 * @param int $max Objects synced one by one.
	 * @return PivotSync
	 */
	private function sync( int $max = PivotSync::MAX_OBJECTS ): PivotSync {
		$sync = new PivotSync(
			$this->pivot,
			function ( int $set ): void {
				$this->rebuilt[] = $set;
			},
			fn(): bool => $this->anonymous,
			$max
		);
		$sync->register();
		return $sync;
	}

	/**
	 * The pivot row of an object, or null.
	 *
	 * @param int $id Object id.
	 * @return array<string,mixed>|null
	 */
	private function row( int $id ): ?array {
		$db   = nfields_db();
		$rows = $db->select( 'SELECT status, title, i1, i2, s1 FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ? AND object_id = ?', array( $this->pivot_id, $id ) );
		return $rows ? $rows[0] : null;
	}

	/**
	 * Value writes and core saves reach the row before the next query; the row equals a rebuild's.
	 */
	public function test_writes_and_saves_sync_the_row(): void {
		$sync = $this->sync();
		$id   = self::factory()->post->create(
			array(
				'post_type'  => self::TYPE,
				'post_title' => 'First',
			)
		);
		$this->assertNull( $this->row( $id ), 'Nothing written before the flush.' );
		do_action( 'nfields/query/before', null ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertSame( 'First', $this->row( $id )['title'], 'A new post gets its row.' );
		$this->assertNull( $this->row( $id )['i1'] );

		$this->store->set( ObjectType::Post, $id, 'field_t320_seats', 12 );
		$this->store->set( ObjectType::Post, $id, 'field_t320_city', 'Paris' );
		$this->store->setRows( ObjectType::Post, $id, 'field_t320_sessions', array( array( 'cap' => 3 ), array( 'cap' => 9 ) ) );
		$this->assertSame( 1, $sync->pending(), 'One sync per object.' );
		do_action( 'nfields/query/before', null ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$row = $this->row( $id );
		$this->assertSame( 12, (int) $row['i1'] );
		$this->assertSame( 9, (int) $row['i2'], 'Series rollup.' );
		$this->assertNotNull( $row['s1'], 'Dictionary id.' );

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Renamed',
			)
		);
		$sync->flush(); // Hooked on shutdown; firing shutdown here would close PHPUnit's buffers.
		$this->assertSame( 'Renamed', $this->row( $id )['title'] );

		$live = $this->row( $id );
		$this->pivot->rebuildFromCore( $this->pivot_id );
		$this->assertSame( $live, $this->row( $id ), 'Write-through equals rebuild.' );

		$this->store->delete( ObjectType::Post, $id, 'field_t320_seats' );
		$sync->flush();
		$this->assertNull( $this->row( $id )['i1'], 'A deleted value clears its slot.' );
	}

	/**
	 * Anonymous reads write nothing; other types, other post types and deleted posts are skipped.
	 */
	public function test_anonymous_and_unrelated_objects(): void {
		$sync            = $this->sync();
		$this->anonymous = true;
		$id              = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$sync->flush();
		$this->assertNull( $this->row( $id ), 'D-18: no write on an anonymous read.' );
		$this->assertSame( 0, $sync->pending(), 'Dropped, not carried.' );

		$this->anonymous = false;
		$other           = self::factory()->post->create();
		$gone            = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		wp_delete_post( $gone, true );
		$sync->mark( ObjectType::Option, 1 );
		$this->assertSame( 2, $sync->pending(), 'Options have no set.' );
		$sync->flush();
		$this->assertNull( $this->row( $other ) );
		$this->assertNull( $this->row( $gone ) );
	}

	/**
	 * Past the cap, the set is rebuilt by a job instead.
	 */
	public function test_bulk_writes_queue_a_rebuild(): void {
		$sync = $this->sync( 2 );
		$this->assertSame( 1, has_action( 'shutdown', array( $sync, 'onShutdown' ) ) );
		$ids = self::factory()->post->create_many( 3, array( 'post_type' => self::TYPE ) );
		$sync->flush();
		$this->assertNotNull( $this->row( $ids[0] ) );
		$this->assertNotNull( $this->row( $ids[1] ) );
		$this->assertNull( $this->row( $ids[2] ) );
		$this->assertSame( array( $this->pivot_id ), $this->rebuilt );
	}

	/**
	 * Moved posts rebuild the pivot set of the old and the new type, once per set.
	 */
	public function test_posts_moved_rebuilds_both_sets(): void {
		$this->sync();
		register_post_type( self::TYPE . '_b' );
		$other = $this->pivot->setId( ObjectType::Post, self::TYPE . '_b' );
		do_action( 'nfields/post_types/posts_moved', array( 1, 2 ), self::TYPE, self::TYPE . '_b' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertSame( array( $this->pivot_id, $other ), $this->rebuilt );
		do_action( 'nfields/post_types/posts_moved', array( 3 ), self::TYPE, 'nfields_psync_nosuch' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertSame( array( $this->pivot_id, $other, $this->pivot_id ), $this->rebuilt );
		nfields_db()->execute( 'DELETE FROM ' . nfields_db()->table( 'nfields_pivot_sets' ) . ' WHERE pivot_id = ?', array( $other ) );
	}

	/**
	 * Pivot::syncObject() removes the row of an object that left the set.
	 */
	public function test_sync_object_removes_rows_of_objects_gone(): void {
		$id = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$this->assertTrue( $this->pivot->syncObject( $this->pivot_id, $id ) );
		$this->assertNotNull( $this->row( $id ) );
		set_post_type( $id, 'post' );
		$this->assertFalse( $this->pivot->syncObject( $this->pivot_id, $id ) );
		$this->assertNull( $this->row( $id ) );
	}

	/**
	 * During an import nothing is synced; the end of the import syncs once, and past the cap one rebuild per set.
	 */
	public function test_import_defers_sync_to_import_end(): void {
		$sync = $this->sync( 2 );
		$sync->beginBulk();
		$ids = self::factory()->post->create_many( 3, array( 'post_type' => self::TYPE ) );
		$sync->flush();
		$sync->flush(); // A query in the middle of the import.
		$this->assertNull( $this->row( $ids[0] ), 'Held until the import ends.' );
		$this->assertSame( array(), $this->rebuilt );
		$this->assertGreaterThanOrEqual( 3, $sync->pending() );

		$sync->endBulk();
		$this->assertSame( 0, $sync->pending() );
		$this->assertSame( array( $this->pivot_id ), $this->rebuilt, 'One rebuild for the set.' );
		$this->assertNull( $this->row( $ids[0] ), 'Past the cap no row is synced one by one; the rebuild writes them.' );
	}

	/**
	 * A small import is synced row by row at its end, and an import that stops early is synced at shutdown.
	 */
	public function test_small_import_and_shutdown_sync(): void {
		$sync = $this->sync();
		$sync->beginBulk();
		$a = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$sync->endBulk();
		$this->assertNotNull( $this->row( $a ) );
		$this->assertSame( array(), $this->rebuilt );

		$sync->beginBulk();
		$b = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$sync->flush();
		$this->assertNull( $this->row( $b ) );
		$sync->onShutdown();
		$this->assertNotNull( $this->row( $b ), 'Import never ended: shutdown still syncs.' );
	}
}
