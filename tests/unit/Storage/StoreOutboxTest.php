<?php
/**
 * Store writes that fall back to the outbox (WP 5.6b).
 *
 * @package NF
 */

use NF\Backend\BackendInterface;
use NF\Backend\DialectInterface;
use NF\Backend\MysqlBackend;
use NF\Backend\Pgsql\PgsqlUnavailableException;
use NF\Install\Upgrader;
use NF\Outbox\OutboxStore;
use NF\Storage\DataTable;
use NF\Storage\FieldMap;
use NF\Storage\ObjectType;
use NF\Storage\Store;

/**
 * A backend that reports itself as PostgreSQL and can be told to fail, wrapping MySQL.
 */
final class FlakyPgsqlBackend implements BackendInterface {

	/**
	 * Whether writes fail.
	 *
	 * @var bool
	 */
	public bool $down = false;

	/**
	 * Whether writes fail with a rejected statement instead of an outage.
	 *
	 * @var bool
	 */
	public bool $reject = false;

	/**
	 * Constructor.
	 *
	 * @param MysqlBackend $inner Real backend.
	 */
	public function __construct( private MysqlBackend $inner ) {}

	/** Name. @return string */
	public function name(): string {
		return 'pgsql';
	}

	/** Dialect. @return DialectInterface */
	public function dialect(): DialectInterface {
		return $this->inner->dialect();
	}

	/**
	 * Table.
	 *
	 * @param string $logical Logical name.
	 * @return string
	 */
	public function table( string $logical ): string {
		return $this->inner->table( $logical );
	}

	/**
	 * Prepare.
	 *
	 * @param string           $sql    SQL.
	 * @param array<int,mixed> $params Params.
	 * @return string
	 */
	public function prepare( string $sql, array $params ): string {
		return $this->inner->prepare( $sql, $params );
	}

	/**
	 * Select.
	 *
	 * @param string           $sql    SQL.
	 * @param array<int,mixed> $params Params.
	 * @return array<int,array<string,mixed>>
	 */
	public function select( string $sql, array $params = array() ): array {
		return $this->inner->select( $sql, $params );
	}

	/**
	 * Execute.
	 *
	 * @param string           $sql    SQL.
	 * @param array<int,mixed> $params Params.
	 * @return int
	 * @throws RuntimeException When down.
	 */
	public function execute( string $sql, array $params = array() ): int {
		if ( $this->reject ) {
			throw new RuntimeException( 'value too long' );
		}
		if ( $this->down ) {
			throw new PgsqlUnavailableException( 'connection refused', false );
		}
		return $this->inner->execute( $sql, $params );
	}

	/** Insert id. @return int */
	public function insertId(): int {
		return $this->inner->insertId();
	}

	/**
	 * Transaction.
	 *
	 * @param callable $fn Work.
	 * @return mixed
	 */
	public function transaction( callable $fn ): mixed {
		return $this->inner->transaction( $fn );
	}

	/** Ping. @return bool */
	public function ping(): bool {
		return ! $this->down;
	}

	/**
	 * Lock.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public function tryLock( string $name ): bool {
		return $this->inner->tryLock( $name );
	}

	/**
	 * Unlock.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public function unlock( string $name ): void {
		$this->inner->unlock( $name );
	}
}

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
		NF\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$mysql = new MysqlBackend();
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nf_outbox' ) );
		$mysql->execute( 'DELETE FROM ' . $mysql->table( 'nf_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t56b%' ) );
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
			'nf/store/changed',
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
