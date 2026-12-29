<?php
/**
 * Reconcile job (WP 5.6d).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Install\Upgrader;
use NFields\Outbox\OutboxStore;
use NFields\Outbox\ReconcileJob;
use NFields\Pivot\Pivot;
use NFields\Storage\Archive;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

require_once dirname( __DIR__ ) . '/Storage/FlakyPgsqlBackend.php';

/**
 * Values and pivot rows of deleted objects are found and removed; live objects and queued writes are left alone.
 */
class ReconcileJobTest extends WP_UnitTestCase {

	/**
	 * Backend.
	 *
	 * @var FlakyPgsqlBackend
	 */
	private FlakyPgsqlBackend $db;

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Outbox.
	 *
	 * @var OutboxStore
	 */
	private OutboxStore $outbox;

	/**
	 * Pivot.
	 *
	 * @var Pivot
	 */
	private Pivot $pivot;

	/**
	 * Job under test.
	 *
	 * @var ReconcileJob
	 */
	private ReconcileJob $job;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$mysql = new MysqlBackend();
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nfields_outbox' ) );
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t56d%' ) );
		foreach ( array( 'nfields_int', 'nfields_dec', 'nfields_date', 'nfields_str', 'nfields_text', 'nfields_json', 'nfields_rows', 'nfields_pivot', 'nfields_archive' ) as $table ) {
			$mysql->execute( 'DELETE FROM ' . $mysql->table( $table ) );
		}
		$this->db     = new FlakyPgsqlBackend( $mysql );
		$fields       = new FieldMap( $this->db );
		$this->outbox = new OutboxStore( $mysql );
		$this->store  = new Store( $this->db, $fields, null, $this->outbox );
		$this->pivot  = new Pivot( $this->db, $fields, $this->store );
		$this->job    = new ReconcileJob( $this->db, $this->store, $this->pivot, new Archive( $this->db, $fields, $this->store ), $this->outbox );
		$fields->register( 'field_t56d_title', 'title', DataTable::Str );
		$fields->register( 'field_t56d_n', 'n', DataTable::Int );
		delete_option( ReconcileJob::RESULT_OPTION );
	}

	/**
	 * Run the job to its end.
	 *
	 * @param bool $fix Remove what is found.
	 * @return array<string,mixed> Final state.
	 */
	private function runAll( bool $fix = true ): array {
		$state = $this->job->init( array( 'fix' => $fix ) );
		for ( $i = 0; $i < 200 && empty( $state['done'] ); $i++ ) {
			$state = $this->job->step( $state );
		}
		$this->assertTrue( $state['done'] );
		return $state;
	}

	/**
	 * A deleted post's values go; a live post's stay.
	 */
	public function test_values_of_a_deleted_post_are_removed(): void {
		$live = self::factory()->post->create();
		$this->store->set( ObjectType::Post, $live, 'field_t56d_title', 'kept' );
		$this->store->set( ObjectType::Post, 9990001, 'field_t56d_title', 'orphan' );
		$this->store->set( ObjectType::Post, 9990001, 'field_t56d_n', 7 );
		$state = $this->runAll();
		$this->assertSame( 1, $state['orphans'] );
		$this->assertSame( 1, $state['removed'] );
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$this->assertSame( 'kept', $fresh->get( ObjectType::Post, $live, 'field_t56d_title' ) );
		$this->assertNull( $fresh->get( ObjectType::Post, 9990001, 'field_t56d_title' ) );
		$this->assertSame( array(), $this->db->select( 'SELECT object_id FROM ' . $this->db->table( 'nfields_int' ) . ' WHERE object_id = ?', array( 9990001 ) ) );
		$result = get_option( ReconcileJob::RESULT_OPTION );
		$this->assertSame( 1, $result['orphans'] );
		$this->assertSame( 0, $result['failed'] );
	}

	/**
	 * Without `fix` it counts and removes nothing.
	 */
	public function test_report_only_removes_nothing(): void {
		$this->store->set( ObjectType::Post, 9990002, 'field_t56d_title', 'orphan' );
		$state = $this->runAll( false );
		$this->assertSame( 1, $state['orphans'] );
		$this->assertSame( 0, $state['removed'] );
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$this->assertSame( 'orphan', $fresh->get( ObjectType::Post, 9990002, 'field_t56d_title' ) );
	}

	/**
	 * An object with a write waiting in the outbox is not touched, because the delete may be the thing waiting.
	 */
	public function test_object_with_a_queued_write_is_skipped(): void {
		$this->store->set( ObjectType::Post, 9990003, 'field_t56d_title', 'old' );
		$this->db->down = true;
		$this->store->set( ObjectType::Post, 9990003, 'field_t56d_title', 'queued' );
		$this->db->down = false;
		$this->assertTrue( $this->outbox->hasPending( ObjectType::Post->value, 9990003 ) );
		$state = $this->runAll();
		$this->assertSame( 0, $state['orphans'] );
		$this->assertSame( 1, $state['waiting'] );
	}

	/**
	 * Pivot rows of deleted posts are removed from their set; live rows stay.
	 */
	public function test_pivot_rows_of_a_deleted_post_are_removed(): void {
		$live = self::factory()->post->create();
		$set  = $this->pivot->setId( ObjectType::Post, 'post' );
		$core = array(
			'status'     => 1,
			'author_id'  => 1,
			'parent_id'  => 0,
			'published'  => null,
			'modified'   => null,
			'menu_order' => 0,
			'title'      => 't',
		);
		$this->pivot->sync( $set, $live, $core );
		$this->pivot->sync( $set, 9990004, $core );
		$state = $this->runAll();
		$this->assertSame( 1, $state['removed'] );
		$left = array_map( 'intval', array_column( $this->db->select( 'SELECT object_id FROM ' . $this->db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $set ) ), 'object_id' ) );
		$this->assertSame( array( $live ), $left );
	}

	/**
	 * More objects than one batch are all visited.
	 */
	public function test_more_than_one_batch(): void {
		$count = ReconcileJob::BATCH + 20;
		for ( $i = 0; $i < $count; $i++ ) {
			$this->db->execute( 'INSERT INTO ' . $this->db->table( 'nfields_int' ) . ' (object_type, object_id, field_id, row_id, position, value) SELECT ?, ?, field_id, 0, 0, 1 FROM ' . $this->db->table( 'nfields_fields' ) . ' WHERE field_key = ?', array( ObjectType::Post->value, 9991000 + $i, 'field_t56d_n' ) );
		}
		$state = $this->runAll();
		$this->assertSame( $count, $state['removed'] );
		$this->assertSame( 0, $state['failed'] );
	}

	/**
	 * A failure to remove is counted, not thrown, so one bad object does not stop the walk.
	 */
	public function test_failed_removal_is_counted(): void {
		$this->store->set( ObjectType::Post, 9990005, 'field_t56d_title', 'orphan' );
		$this->db->reject = true;
		$state            = $this->runAll();
		$this->db->reject = false;
		$this->assertSame( 1, $state['orphans'] );
		$this->assertSame( 1, $state['failed'] );
		$this->assertSame( 0, $state['removed'] );
	}

	/**
	 * While the schema is behind nothing is deleted and no result is recorded.
	 */
	public function test_schema_behind_deletes_nothing(): void {
		$this->store->set( ObjectType::Post, 9990006, 'field_t56d_title', 'orphan' );
		$state = $this->job->init( array() );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$state = $this->job->step( $state );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$this->assertTrue( $state['done'] );
		$this->assertSame( 0, $state['removed'] );
		$this->assertFalse( get_option( ReconcileJob::RESULT_OPTION ) );
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$this->assertSame( 'orphan', $fresh->get( ObjectType::Post, 9990006, 'field_t56d_title' ) );
	}
}
