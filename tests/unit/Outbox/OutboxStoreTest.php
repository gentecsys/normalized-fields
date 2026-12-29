<?php
/**
 * Outbox store (WP 5.6a), on the MySQL backend.
 *
 * @package NF
 */

use NFields\Install\Upgrader;
use NFields\Outbox\OutboxStore;

/**
 * Enqueue, order, per-object check, failure count, delete and the schema-behind guard.
 */
class OutboxStoreTest extends WP_UnitTestCase {

	/**
	 * Store under test.
	 *
	 * @var OutboxStore
	 */
	private OutboxStore $store;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$db = new \NFields\Backend\MysqlBackend();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_outbox' ) );
		$this->store = new OutboxStore( $db );
	}

	/**
	 * Entries come back in the order they were queued, with their operation intact.
	 */
	public function test_enqueue_and_pending_in_order(): void {
		$value = array(
			3 => 'x',
			1 => array( 'n' => 2 ),
		);
		$a     = $this->store->enqueue(
			array(
				'kind'  => 'put',
				'value' => $value,
			),
			1,
			10
		);
		$b     = $this->store->enqueue( array( 'kind' => 'delete' ), 1, 11 );
		$this->assertGreaterThan( 0, $a );
		$this->assertGreaterThan( $a, $b );
		$pending = $this->store->pending();
		$this->assertSame( array( $a, $b ), array_keys( $pending ) );
		$this->assertSame( $value, $pending[ $a ]['op']['value'] );
		$this->assertSame( 0, $pending[ $a ]['attempts'] );
		$this->assertSame( 2, $this->store->count() );
	}

	/**
	 * Only the object with a queued write reports pending.
	 */
	public function test_has_pending_is_per_object(): void {
		$this->store->enqueue( array( 'kind' => 'put' ), 1, 10 );
		$this->assertTrue( $this->store->hasPending( 1, 10 ) );
		$this->assertFalse( $this->store->hasPending( 1, 11 ) );
		$this->assertFalse( $this->store->hasPending( 2, 10 ) );
	}

	/**
	 * A failure is counted and its error kept, shortened.
	 */
	public function test_record_failure_counts_attempts(): void {
		$id = $this->store->enqueue( array( 'kind' => 'put' ), 1, 10 );
		$this->assertTrue( $this->store->recordFailure( $id, 'timeout' ) );
		$this->assertTrue( $this->store->recordFailure( $id, str_repeat( 'e', 5000 ) ) );
		$row = $this->store->pending()[ $id ];
		$this->assertSame( 2, $row['attempts'] );
		$this->assertSame( 1000, strlen( $row['last_error'] ) );
		$this->assertFalse( $this->store->recordFailure( $id + 1000, 'x' ) );

		// A cut never splits a character: 'é' is two bytes, so 1000 bytes would end inside one at an odd start.
		$this->assertTrue( $this->store->recordFailure( $id, 'x' . str_repeat( 'é', 800 ) ) );
		$kept = $this->store->pending()[ $id ]['last_error'];
		$this->assertTrue( mb_check_encoding( $kept, 'UTF-8' ) );
		$this->assertLessThanOrEqual( 1000, strlen( $kept ) );
		$this->assertStringStartsWith( 'xé', $kept );
	}

	/**
	 * A replayed entry is removed.
	 */
	public function test_delete_removes_the_entry(): void {
		$id = $this->store->enqueue( array( 'kind' => 'put' ), 1, 10 );
		$this->assertTrue( $this->store->delete( $id ) );
		$this->assertFalse( $this->store->delete( $id ) );
		$this->assertSame( array(), $this->store->pending() );
		$this->assertFalse( $this->store->hasPending( 1, 10 ) );
	}

	/**
	 * While the schema is behind nothing is written or read; the resync flag is set and the action fires.
	 */
	public function test_schema_behind_skips_and_flags(): void {
		$on = $this->store->enqueue( array( 'kind' => 'put' ), 1, 10 );
		$this->assertGreaterThan( 0, $on );
		delete_option( Upgrader::NEEDS_RESYNC );
		$fired = 0;
		$cb    = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'nfields/outbox/write_skipped', $cb );
		$behind = new OutboxStore( new \NFields\Backend\MysqlBackend(), static fn(): bool => false );
		$this->assertSame( 0, $behind->enqueue( array( 'kind' => 'put' ), 1, 12 ) );
		$this->assertSame( 1, $fired );
		$this->assertNotEmpty( get_option( Upgrader::NEEDS_RESYNC ) );
		$this->assertSame( array(), $behind->pending() );
		$this->assertFalse( $behind->hasPending( 1, 10 ) );
		$this->assertSame( 0, $behind->count() );
		$this->assertFalse( $behind->delete( $on ) );
		$this->assertFalse( $behind->recordFailure( $on, 'x' ) );
		$this->assertSame( 1, $this->store->count() ); // Nothing was touched.
		remove_action( 'nfields/outbox/write_skipped', $cb );
	}
}
