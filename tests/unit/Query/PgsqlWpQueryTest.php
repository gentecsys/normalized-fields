<?php
/**
 * WP_Query integration on a PostgreSQL-named backend (WP 5.5c): nothing joins NF tables to core tables, and core-side collation lookups are skipped.
 *
 * @package NF
 */

// phpcs:disable Generic.Commenting,Squiz.Commenting.FunctionComment,Universal.Files.SeparateFunctionsFromOO,Generic.Files.OneObjectStructurePerFile -- a one-file test double.

use NF\Backend\BackendInterface;
use NF\Backend\DialectInterface;
use NF\Pivot\Pivot;
use NF\Query\QueryContext;
use NF\Query\QuerySpec;
use NF\Query\UnsupportedQueryException;
use NF\Storage\DataTable;
use NF\Storage\FieldMap;
use NF\Storage\ObjectType;
use NF\Storage\Store;

/**
 * Delegates to the MySQL backend but reports itself as PostgreSQL, so the code paths that branch on the backend name run.
 */
class NF_Test_Pgsql_Named_Backend implements BackendInterface {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $inner Real backend.
	 */
	public function __construct( private BackendInterface $inner ) {}

	public function name(): string {
		return 'pgsql';
	}

	public function dialect(): DialectInterface {
		return $this->inner->dialect();
	}

	public function table( string $logical ): string {
		return $this->inner->table( $logical );
	}

	public function prepare( string $sql, array $params ): string {
		return $this->inner->prepare( $sql, $params );
	}

	public function select( string $sql, array $params = array() ): array {
		return $this->inner->select( $sql, $params );
	}

	public function execute( string $sql, array $params = array() ): int {
		return $this->inner->execute( $sql, $params );
	}

	public function insertId(): int {
		return $this->inner->insertId();
	}

	public function transaction( callable $fn ): mixed {
		return $this->inner->transaction( $fn );
	}

	public function ping(): bool {
		return $this->inner->ping();
	}

	public function tryLock( string $name ): bool {
		return $this->inner->tryLock( $name );
	}

	public function unlock( string $name ): void {
		$this->inner->unlock( $name );
	}
}

/**
 * The query context never hands core an NF join, and never asks the core database for NF's collation, on a non-MySQL backend.
 */
class PgsqlWpQueryTest extends WP_UnitTestCase {

	private const TYPE = 'nf_pgwq_event';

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
	 * Context under test.
	 *
	 * @var QueryContext
	 */
	private QueryContext $context;

	/**
	 * Post IDs created.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * One slotted field, a pivot set and a context on the PostgreSQL-named backend.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NF\Install\Schema::install();
		register_post_type( self::TYPE );
		$db = nf_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nf_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t55c%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t55c_price', 'pgwqprice', DataTable::Int );
		$this->store    = new Store( $db, $fields );
		$this->pivot    = new Pivot( $db, $fields, $this->store );
		$this->pivot_id = $this->pivot->setId( ObjectType::Post, self::TYPE );
		$this->pivot->assignSlot( $this->pivot_id, 'field_t55c_price', 'i1' );
		$this->context = new QueryContext( new NF_Test_Pgsql_Named_Backend( $db ), $this->pivot, $this->pivot->dictionary() );
	}

	/**
	 * Remove test data.
	 */
	public function tear_down() {
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		$db = nf_db();
		foreach ( array( 'nf_pivot', 'nf_row_pivot', 'nf_pivot_slots' ) as $t ) {
			$db->execute( 'DELETE FROM ' . $db->table( $t ) . ' WHERE pivot_id = ?', array( $this->pivot_id ) );
		}
		parent::tear_down();
	}

	/**
	 * Create an object with a price and a pivot row.
	 *
	 * @param int    $price Price.
	 * @param string $title Title.
	 * @return int
	 */
	private function make( int $price, string $title ): int {
		$id          = self::factory()->post->create(
			array(
				'post_type'  => self::TYPE,
				'post_title' => $title,
			)
		);
		$this->ids[] = $id;
		$this->store->set( ObjectType::Post, $id, 'field_t55c_price', $price );
		$this->pivot->sync( $this->pivot_id, $id, array( 'status' => 1 ) );
		return $id;
	}

	/**
	 * A spec on the type, ordered as given.
	 *
	 * @param array<int,array{0:string,1:string}> $orders Orders.
	 * @return QuerySpec
	 */
	private function spec( array $orders ): QuerySpec {
		return new QuerySpec( ObjectType::Post, self::TYPE, array(), array(), $orders, 0, 0 );
	}

	/**
	 * Core's query is not given a join on the NF pivot table.
	 */
	public function test_no_sort_join_into_core_sql(): void {
		$this->make( 10, 'A' );
		$this->assertNull( $this->context->clauses( $this->spec( array( array( 'pgwqprice', 'ASC' ) ) ) ) );
	}

	/**
	 * Ids come from the NF side alone, in order.
	 */
	public function test_ids_in_order_through_the_backend(): void {
		$a = $this->make( 30, 'A' );
		$b = $this->make( 10, 'B' );
		$c = $this->make( 20, 'C' );
		$this->assertSame( array( $b, $c, $a ), $this->context->idsStrict( $this->spec( array( array( 'pgwqprice', 'ASC' ) ) ) ) );
	}

	/**
	 * A title sort is left to core: core's collation cannot be compared with PostgreSQL's, and `SHOW FULL COLUMNS` is not asked of the core database.
	 */
	public function test_title_sort_is_left_to_core(): void {
		$this->make( 10, 'A' );
		$this->expectException( UnsupportedQueryException::class );
		$this->context->idsStrict( $this->spec( array( array( 'post_title', 'ASC' ) ) ) );
	}
}
