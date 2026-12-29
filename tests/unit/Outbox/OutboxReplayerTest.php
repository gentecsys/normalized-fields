<?php
/**
 * Outbox replay (WP 5.6c).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Install\Upgrader;
use NFields\Outbox\OutboxReplayer;
use NFields\Outbox\OutboxStore;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

require_once dirname( __DIR__ ) . '/Storage/FlakyPgsqlBackend.php';

/**
 * Replay in id order, stop at the first failure, back off, respect the breaker, announce the change once.
 */
class OutboxReplayerTest extends WP_UnitTestCase {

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
	 * Replayer under test.
	 *
	 * @var OutboxReplayer
	 */
	private OutboxReplayer $replayer;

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
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t56c%' ) );
		$this->db       = new FlakyPgsqlBackend( $mysql );
		$fields         = new FieldMap( $this->db );
		$this->outbox   = new OutboxStore( $mysql );
		$this->store    = new Store( $this->db, $fields, null, $this->outbox );
		$this->replayer = new OutboxReplayer( $this->db, $this->outbox );
		$fields->register( 'field_t56c_title', 'title', DataTable::Str );
		delete_option( OutboxStore::QUEUED_OPTION );
	}

	/**
	 * Queue a write while the database is down, then bring it back.
	 *
	 * @param int    $id    Post ID.
	 * @param string $value Value.
	 */
	private function queueWrite( int $id, string $value ): void {
		$this->db->down = true;
		$this->store->set( ObjectType::Post, $id, 'field_t56c_title', $value );
		$this->db->down = false;
	}

	/**
	 * A queued write lands, the entry goes, the change action fires once and the notice flag clears.
	 */
	public function test_replay_applies_the_write_and_announces_it(): void {
		$this->queueWrite( 5611, 'replayed' );
		$fired = array();
		add_action(
			'nfields/store/changed',
			static function ( $type, $id ) use ( &$fired ): void {
				$fired[] = array( $type, $id );
			},
			10,
			2
		);
		$result = $this->replayer->run( 5 );
		$this->assertSame( 1, $result['replayed'] );
		$this->assertSame( 0, $result['remaining'] );
		$this->assertSame( 0, $result['wait'] );
		$this->assertSame( array( array( ObjectType::Post->value, 5611 ) ), $fired );
		$this->assertSame( 'replayed', ( new Store( $this->db, new FieldMap( $this->db ) ) )->get( ObjectType::Post, 5611, 'field_t56c_title' ) );
		$this->assertFalse( get_option( OutboxStore::QUEUED_OPTION ) );
	}

	/**
	 * Two waiting writes of one object replay in order (the later value wins) and announce the object once.
	 */
	public function test_writes_of_one_object_replay_in_order(): void {
		$this->queueWrite( 5612, 'first' );
		$this->store->set( ObjectType::Post, 5612, 'field_t56c_title', 'second' );
		$fired = 0;
		add_action(
			'nfields/store/changed',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->assertSame( 2, $this->replayer->run( 5 )['replayed'] );
		$this->assertSame( 1, $fired );
		$this->assertSame( 'second', ( new Store( $this->db, new FieldMap( $this->db ) ) )->get( ObjectType::Post, 5612, 'field_t56c_title' ) );
	}

	/**
	 * While PostgreSQL is down the first entry fails, counts an attempt, waits, and nothing behind it runs.
	 */
	public function test_outage_stops_at_the_first_failure(): void {
		$this->queueWrite( 5613, 'a' );
		$this->queueWrite( 5614, 'b' );
		$before         = $this->outbox->pending();
		$first          = reset( $before );
		$this->db->down = true;
		$result         = $this->replayer->run( 5 );
		$this->assertSame( 0, $result['replayed'] );
		$this->assertSame( 2, $result['remaining'] );
		$this->assertSame( OutboxReplayer::delay( $first['attempts'] + 1 ), $result['wait'] );
		$after = $this->outbox->pending();
		$this->assertSame( $first['attempts'] + 1, $after[ $first['id'] ]['attempts'] );
		$ids = array_keys( $after );
		$this->assertSame( 0, $after[ $ids[1] ]['attempts'] - $before[ $ids[1] ]['attempts'], 'The second entry was tried.' );
		$this->assertNotEmpty( get_option( OutboxStore::QUEUED_OPTION ) );
	}

	/**
	 * An open circuit breaker defers the run without counting an attempt.
	 */
	public function test_open_breaker_waits_without_counting(): void {
		$this->queueWrite( 5615, 'a' );
		$before            = $this->outbox->pending();
		$id                = array_key_first( $before );
		$this->db->down    = true;
		$this->db->breaker = true;
		$result            = $this->replayer->run( 5 );
		$this->assertSame( OutboxReplayer::BREAKER_WAIT, $result['wait'] );
		$this->assertSame( $before[ $id ]['attempts'], $this->outbox->pending()[ $id ]['attempts'] );
		$this->assertSame( 1, $result['remaining'] );
	}

	/**
	 * Running an entry's statements twice leaves the same row (replay may repeat after a killed request).
	 */
	public function test_replay_is_idempotent(): void {
		$this->queueWrite( 5616, 'same' );
		$pending = $this->outbox->pending();
		$entry   = reset( $pending );
		foreach ( $entry['op']['statements'] as $statement ) {
			$this->db->execute( $statement[0], $statement[1] );
		}
		$this->replayer->run( 5 );
		$this->assertSame( 'same', ( new Store( $this->db, new FieldMap( $this->db ) ) )->get( ObjectType::Post, 5616, 'field_t56c_title' ) );
		$this->assertSame( 0, $this->outbox->count() );
	}

	/**
	 * The queued entry records the site, so a replay on multisite can switch to it.
	 */
	public function test_entry_records_the_blog(): void {
		$this->queueWrite( 5617, 'x' );
		$pending = $this->outbox->pending();
		$entry   = reset( $pending );
		$this->assertSame( get_current_blog_id(), $entry['op']['blog'] );
	}

	/**
	 * An entry that cannot run for another reason counts an attempt and stays; it is never dropped.
	 */
	public function test_malformed_entry_is_kept_and_counted(): void {
		$id     = $this->outbox->enqueue( array( 'kind' => 'put' ), ObjectType::Post->value, 5618 );
		$result = $this->replayer->run( 5 );
		$this->assertSame( 1, $result['remaining'] );
		$this->assertSame( 1, $this->outbox->pending()[ $id ]['attempts'] );
		$this->assertSame( 60, $result['wait'] );
	}

	/**
	 * Backoff grows over three attempts and then repeats.
	 */
	public function test_backoff_steps(): void {
		$this->assertSame( 60, OutboxReplayer::delay( 1 ) );
		$this->assertSame( 300, OutboxReplayer::delay( 2 ) );
		$this->assertSame( 900, OutboxReplayer::delay( 3 ) );
		$this->assertSame( 900, OutboxReplayer::delay( 9 ) );
	}
}
