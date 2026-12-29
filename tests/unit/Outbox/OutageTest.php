<?php
/**
 * Fault-injected PostgreSQL outage: no lost write, reconcile reports zero drift (WP 5.6e).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Install\Upgrader;
use NFields\Outbox\OutboxReplayer;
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
 * Writes and deletes made while the database flaps end up exactly as if it had never been down.
 */
class OutageTest extends WP_UnitTestCase {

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
	 * Replayer.
	 *
	 * @var OutboxReplayer
	 */
	private OutboxReplayer $replayer;

	/**
	 * Reconcile job.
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
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t56e%' ) );
		foreach ( array( 'nfields_int', 'nfields_dec', 'nfields_date', 'nfields_str', 'nfields_text', 'nfields_json', 'nfields_rows', 'nfields_pivot', 'nfields_archive' ) as $table ) {
			$mysql->execute( 'DELETE FROM ' . $mysql->table( $table ) );
		}
		$this->db       = new FlakyPgsqlBackend( $mysql );
		$fields         = new FieldMap( $this->db );
		$this->outbox   = new OutboxStore( $mysql );
		$this->store    = new Store( $this->db, $fields, null, $this->outbox );
		$this->replayer = new OutboxReplayer( $this->db, $this->outbox );
		$pivot          = new Pivot( $this->db, $fields, $this->store );
		$this->job      = new ReconcileJob( $this->db, $this->store, $pivot, new Archive( $this->db, $fields, $this->store ), $this->outbox );
		$fields->register( 'field_t56e_title', 'title', DataTable::Str );
		$fields->register( 'field_t56e_n', 'n', DataTable::Int );
		delete_option( OutboxStore::QUEUED_OPTION );
		delete_option( ReconcileJob::RESULT_OPTION );
	}

	/**
	 * Run the reconcile job to its end, removing nothing it should not.
	 *
	 * @return array<string,mixed> Final state.
	 */
	private function reconcile(): array {
		$state = $this->job->init( array( 'fix' => true ) );
		for ( $i = 0; $i < 200 && empty( $state['done'] ); $i++ ) {
			$state = $this->job->step( $state );
		}
		$this->assertTrue( $state['done'] );
		return $state;
	}

	/**
	 * Read the values of a post through a store that has no outbox in the way.
	 *
	 * @param int $id Post ID.
	 * @return array{0:?string,1:?int} Title and number.
	 */
	private function read( int $id ): array {
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$n     = $fresh->get( ObjectType::Post, $id, 'field_t56e_n' );
		return array( $fresh->get( ObjectType::Post, $id, 'field_t56e_title' ), null === $n ? null : (int) $n );
	}

	/**
	 * A seeded run of writes and deletes with the database flapping and replays that fail part-way: after the
	 * last replay every object holds what the last write said, the outbox is empty and reconcile finds nothing.
	 */
	public function test_flapping_outage_loses_no_write_and_leaves_no_drift(): void {
		$seed   = 5601;
		$next   = static function ( int $max ) use ( &$seed ): int {
			$seed = ( $seed * 1103515245 + 12345 ) % 2147483648;
			return intdiv( $seed, 65536 ) % ( $max + 1 );
		};
		$queued = 0;
		add_action(
			'nfields/outbox/queued',
			static function () use ( &$queued ): void {
				++$queued;
			}
		);
		$ids      = self::factory()->post->create_many( 6 );
		$expected = array();
		foreach ( $ids as $id ) {
			$expected[ $id ] = array( null, null );
		}
		for ( $step = 0; $step < 60; $step++ ) {
			$this->db->down = 0 === $next( 2 );
			$id             = $ids[ $next( count( $ids ) - 1 ) ];
			$roll           = $next( 9 );
			if ( $roll < 4 ) {
				$value = 'v' . $step;
				$this->store->set( ObjectType::Post, $id, 'field_t56e_title', $value );
				$expected[ $id ][0] = $value;
			} elseif ( $roll < 8 ) {
				$this->store->set( ObjectType::Post, $id, 'field_t56e_n', $step );
				$expected[ $id ][1] = $step;
			} else {
				$this->store->deleteObject( ObjectType::Post, $id );
				$expected[ $id ] = array( null, null );
			}
			if ( 0 === $step % 7 ) {
				// A replay attempt in the middle of the flapping: it may stop at the first failure.
				$this->replayer->run( 5 );
			}
		}
		$this->db->down = false;
		$this->assertGreaterThan( 0, $queued, 'The outage never queued a write.' );
		for ( $i = 0; $i < 20; $i++ ) {
			if ( 0 === $this->outbox->count() ) {
				break;
			}
			$this->replayer->run( 5 );
		}
		$this->assertSame( 0, $this->outbox->count(), 'The outbox did not drain.' );
		foreach ( $expected as $id => $values ) {
			$this->assertSame( $values, $this->read( $id ), "Post $id lost or changed a write." );
		}
		$state = $this->reconcile();
		$this->assertSame( 0, $state['orphans'], 'Reconcile found drift.' );
		$this->assertSame( 0, $state['failed'] );
		foreach ( $expected as $id => $values ) {
			$this->assertSame( $values, $this->read( $id ), "Reconcile changed post $id." );
		}
	}

	/**
	 * Values written while the database is down for a post that is then deleted from core are removed by the
	 * replay and the reconcile, not left behind.
	 */
	public function test_object_deleted_during_the_outage_leaves_nothing(): void {
		$id             = self::factory()->post->create();
		$this->db->down = true;
		$this->store->set( ObjectType::Post, $id, 'field_t56e_title', 'gone soon' );
		$this->store->deleteObject( ObjectType::Post, $id );
		wp_delete_post( $id, true );
		$this->assertGreaterThanOrEqual( 2, $this->outbox->count() );
		$this->db->down = false;
		$this->replayer->run( 5 );
		$this->assertSame( 0, $this->outbox->count() );
		$this->assertSame( array( null, null ), $this->read( $id ) );
		$state = $this->reconcile();
		$this->assertSame( 0, $state['orphans'] );
	}

	/**
	 * A long outage queues many writes in order; the first replay that meets the outage stops, and a later one
	 * finishes with the last value of every object.
	 */
	public function test_long_outage_then_recovery_keeps_the_last_value(): void {
		$ids            = self::factory()->post->create_many( 4 );
		$this->db->down = true;
		foreach ( range( 1, 5 ) as $round ) {
			foreach ( $ids as $id ) {
				$this->store->set( ObjectType::Post, $id, 'field_t56e_n', $round * 10 + $id );
			}
		}
		$this->assertSame( 20, $this->outbox->count() );
		$stopped = $this->replayer->run( 5 );
		$this->assertSame( 0, $stopped['replayed'] );
		$this->assertSame( 20, $stopped['remaining'] );
		$this->db->down = false;
		$done           = $this->replayer->run( 5 );
		$this->assertSame( 20, $done['replayed'] );
		$this->assertSame( 0, $done['remaining'] );
		foreach ( $ids as $id ) {
			$this->assertSame( array( null, 50 + $id ), $this->read( $id ) );
		}
		$this->assertSame( 0, $this->reconcile()['orphans'] );
	}
}
