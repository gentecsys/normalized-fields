<?php
/**
 * Store writes that fall back to the outbox (WP 5.6b).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Install\Upgrader;
use NFields\Outbox\OutboxStore;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

require_once __DIR__ . '/FlakyPgsqlBackend.php';

/**
 * A failed PostgreSQL write is queued, later writes of the object wait behind it, listeners are not told early.
 */
class StoreOutboxTest extends WP_UnitTestCase {

	/**
	 * Backend.
	 *
	 * @var FlakyPgsqlBackend
	 */
	private FlakyPgsqlBackend $db;

	/**
	 * Store under test.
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
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t56b%' ) );
		$this->db     = new FlakyPgsqlBackend( $mysql );
		$fields       = new FieldMap( $this->db );
		$this->outbox = new OutboxStore( $mysql );
		$this->store  = new Store( $this->db, $fields, null, $this->outbox );
		$fields->register( 'field_t56b_title', 'title', DataTable::Str );
		delete_option( OutboxStore::QUEUED_OPTION );
	}

	/**
	 * A write while the database is down is queued, does not throw, and does not fire the change action.
	 */
	public function test_failed_write_is_queued(): void {
		$fired = 0;
		add_action(
			'nfields/store/changed',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->db->down = true;
		$this->store->set( ObjectType::Post, 5601, 'field_t56b_title', 'queued' );
		$pending = $this->outbox->pending();
		$this->assertCount( 1, $pending );
		$entry = reset( $pending );
		$this->assertSame( 5601, $entry['object_id'] );
		$this->assertSame( 'sql', $entry['op']['kind'] );
		$this->assertNotEmpty( $entry['op']['statements'] );
		$this->assertSame( 1, $entry['attempts'] );
		$this->assertStringContainsString( 'connection refused', $entry['last_error'] );
		$this->assertSame( 0, $fired );
		$this->assertNotEmpty( get_option( OutboxStore::QUEUED_OPTION ) );
	}

	/**
	 * The queued statements, run later, store the value.
	 */
	public function test_queued_statements_replay(): void {
		$this->db->down = true;
		$this->store->set( ObjectType::Post, 5602, 'field_t56b_title', 'later' );
		$this->db->down = false;
		$pending        = $this->outbox->pending();
		$entry          = reset( $pending );
		foreach ( $entry['op']['statements'] as $statement ) {
			$this->db->execute( $statement[0], $statement[1] );
		}
		$this->assertSame( 'later', ( new Store( $this->db, new FieldMap( $this->db ) ) )->get( ObjectType::Post, 5602, 'field_t56b_title' ) );
	}

	/**
	 * With an entry waiting, a later write of the same object queues behind it even when the database is back.
	 */
	public function test_later_write_waits_behind_the_entry(): void {
		$this->db->down = true;
		$this->store->set( ObjectType::Post, 5603, 'field_t56b_title', 'first' );
		$this->db->down = false;
		$this->store->set( ObjectType::Post, 5603, 'field_t56b_title', 'second' );
		$this->assertCount( 2, $this->outbox->pending() );
		$this->assertTrue( $this->outbox->hasPending( ObjectType::Post->value, 5603 ) );
		// Another object is unaffected.
		$this->store->set( ObjectType::Post, 5604, 'field_t56b_title', 'direct' );
		$this->assertSame( 'direct', $this->store->get( ObjectType::Post, 5604, 'field_t56b_title' ) );
		$this->assertCount( 2, $this->outbox->pending() );
	}

	/**
	 * When a write must wait behind an entry and the outbox cannot take it, the save fails loudly: it is neither
	 * dropped nor written ahead of the older entry (whose replay would then restore the older value).
	 */
	public function test_a_write_that_cannot_wait_behind_an_entry_throws(): void {
		$mysql          = new MysqlBackend();
		$queue          = new FlakyPgsqlBackend( $mysql );
		$outbox         = new OutboxStore( $queue );
		$store          = new Store( $this->db, new FieldMap( $this->db ), null, $outbox );
		$this->db->down = true;
		$store->set( ObjectType::Post, 5607, 'field_t56b_title', 'first' );
		$this->db->down = false;
		$queue->reject  = true;
		$thrown         = null;
		try {
			$store->set( ObjectType::Post, 5607, 'field_t56b_title', 'second' );
		} catch ( \NFields\Outbox\OutboxUnavailableException $e ) {
			$thrown = $e;
		}
		$this->assertNotNull( $thrown, 'The write was neither queued nor refused.' );
		$this->assertCount( 1, $outbox->pending() );
		$this->assertNull( ( new Store( $this->db, new FieldMap( $this->db ) ) )->get( ObjectType::Post, 5607, 'field_t56b_title' ), 'Nothing was written ahead of the queued entry.' );
	}

	/**
	 * Deleting an object while the database is down is queued as well.
	 */
	public function test_delete_object_is_queued(): void {
		$this->db->down = true;
		$this->store->deleteObject( ObjectType::Post, 5605 );
		$this->assertCount( 1, $this->outbox->pending() );
	}

	/**
	 * A rejected statement is not an outage: it is thrown and nothing is queued.
	 */
	public function test_rejected_write_throws(): void {
		$this->db->reject = true;
		try {
			$this->store->set( ObjectType::Post, 5607, 'field_t56b_title', 'x' );
			$this->fail( 'Expected an exception.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'value too long', $e->getMessage() );
		}
		$this->assertSame( array(), $this->outbox->pending() );
	}

	/**
	 * A MySQL backend writes directly and never touches the outbox.
	 */
	public function test_mysql_backend_does_not_queue(): void {
		$mysql  = new MysqlBackend();
		$fields = new FieldMap( $mysql );
		$store  = new Store( $mysql, $fields, null, $this->outbox );
		$this->assertSame( 'mysql', $mysql->name() );
		$store->set( ObjectType::Post, 5606, 'field_t56b_title', 'ok' );
		$this->assertSame( array(), $this->outbox->pending() );
	}
}
