<?php
/**
 * Backend copy engine (WP 5.7a).
 *
 * @package NF
 */

use NF\Backend\BackendInterface;
use NF\Backend\DialectInterface;
use NF\Backend\MysqlBackend;
use NF\Migration\Backend\TableCopier;
use NF\Migration\Backend\TableSpec;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing,WordPress.DB.PreparedSQL -- Test double and fixture SQL with fixed names.

/**
 * The same MySQL, with every NF table named with a different prefix: a second backend for the copy.
 */
final class NF_Test_Copy_Target implements BackendInterface {

	public function __construct( private MysqlBackend $inner ) {}

	public function name(): string {
		return $this->inner->name();
	}

	public function dialect(): DialectInterface {
		return $this->inner->dialect();
	}

	public function table( string $logical ): string {
		return 'nfcp_' . $logical;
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
		return true;
	}

	public function tryLock( string $name ): bool {
		return $this->inner->tryLock( $name );
	}

	public function unlock( string $name ): void {
		$this->inner->unlock( $name );
	}
}

/**
 * Rows move in batches, by key, and a repeat or a restart changes nothing.
 */
class TableCopierTest extends WP_UnitTestCase {

	/**
	 * Source backend.
	 *
	 * @var MysqlBackend
	 */
	private MysqlBackend $source;

	/**
	 * Target backend.
	 *
	 * @var NF_Test_Copy_Target
	 */
	private NF_Test_Copy_Target $target;

	/**
	 * Set up: fresh target tables shaped like the source, and some rows.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NF\Install\Schema::install();
		$this->source = new MysqlBackend();
		$this->target = new NF_Test_Copy_Target( $this->source );
		foreach ( array( 'nf_int', 'nf_str', 'nf_dec' ) as $table ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $table ) . '`' );
			$this->source->execute( 'CREATE TABLE `' . $this->target->table( $table ) . '` LIKE `' . $this->source->table( $table ) . '`' );
			$this->source->execute( 'DELETE FROM `' . $this->source->table( $table ) . '`' );
		}
		for ( $i = 1; $i <= 7; $i++ ) {
			$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nf_int' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (1, ?, 3, 0, 0, ?)', array( $i * 10, $i * 100 ) );
		}
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nf_str' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (1, 5, 4, 2, 1, ?)', array( 'hello' ) );
		// Trailing key columns differ, and a lower trailing value follows a higher leading one.
		$int = 'INSERT INTO `' . $this->source->table( 'nf_int' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, ?, ?, 1)';
		foreach ( array( array( 1, 10, 3, 5, 2 ), array( 1, 10, 4, 0, 0 ), array( 1, 20, 1, 0, 0 ), array( 1, 20, 3, 0, 7 ) ) as $k ) {
			$this->source->execute( $int, $k );
		}
	}

	/**
	 * Tear down: remove the copies.
	 */
	public function tear_down() {
		foreach ( array( 'nf_int', 'nf_str', 'nf_dec' ) as $table ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $table ) . '`' );
		}
		parent::tear_down();
	}

	/**
	 * Copy a whole table in batches.
	 *
	 * @param string   $table Logical name.
	 * @param int      $limit Batch size.
	 * @param int|null $stop  Stop after this many batches.
	 * @return array<string,scalar>|null Cursor at the stop.
	 */
	private function copy_all( string $table, int $limit, ?int $stop = null ): ?array {
		$spec   = TableSpec::find( $table );
		$copier = new TableCopier( $this->source, $this->target );
		$cursor = null;
		$n      = 0;
		do {
			$res    = $copier->copy( $spec, $cursor, $limit );
			$cursor = $res['cursor'];
			++$n;
		} while ( ! $res['done'] && ( null === $stop || $n < $stop ) );
		return $cursor;
	}

	/**
	 * Rows of a table on one side, in key order.
	 *
	 * @param BackendInterface $db    Backend.
	 * @param string           $table Logical name.
	 * @return array<int,array<string,scalar|null>>
	 */
	private function rows( BackendInterface $db, string $table ): array {
		return $db->select( 'SELECT * FROM `' . $db->table( $table ) . '` ORDER BY 1, 2, 3, 4, 5' );
	}

	/**
	 * Every row arrives, across several batches.
	 */
	public function test_copies_all_rows_in_batches(): void {
		$this->copy_all( 'nf_int', 3 );
		$this->assertCount( 11, $this->rows( $this->target, 'nf_int' ) );
		$this->assertSame( $this->rows( $this->source, 'nf_int' ), $this->rows( $this->target, 'nf_int' ) );
	}

	/**
	 * A copy that runs again, or restarts from an earlier cursor, leaves the same rows.
	 */
	public function test_repeat_and_restart_are_harmless(): void {
		$this->copy_all( 'nf_int', 3, 1 );
		$this->copy_all( 'nf_int', 3 );
		$this->copy_all( 'nf_int', 5 );
		$this->assertSame( $this->rows( $this->source, 'nf_int' ), $this->rows( $this->target, 'nf_int' ) );
	}

	/**
	 * A changed row is overwritten, and its value kept as the source has it.
	 */
	public function test_existing_target_row_is_overwritten(): void {
		$this->source->execute( 'INSERT INTO `' . $this->target->table( 'nf_int' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (1, 10, 3, 0, 0, 999)' );
		$this->copy_all( 'nf_int', 10 );
		$rows = $this->rows( $this->target, 'nf_int' );
		$this->assertSame( '100', $rows[0]['value'] );
	}

	/**
	 * Text keys and several tables.
	 */
	public function test_string_key_and_text_tables(): void {
		$this->copy_all( 'nf_str', 10 );
		$this->assertSame( $this->rows( $this->source, 'nf_str' ), $this->rows( $this->target, 'nf_str' ) );
	}

	/**
	 * A cursor from one call resumes the next; an incomplete one is refused.
	 */
	public function test_resume_from_cursor(): void {
		$spec   = TableSpec::find( 'nf_int' );
		$copier = new TableCopier( $this->source, $this->target );
		$first  = $copier->copy( $spec, null, 4 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 4, $this->rows( $this->target, 'nf_int' ) );
		$second = $copier->copy( $spec, $first['cursor'], 100 );
		$this->assertSame( 7, $second['copied'] );
		$this->assertTrue( $second['done'] );
		$this->assertSame( $this->rows( $this->source, 'nf_int' ), $this->rows( $this->target, 'nf_int' ) );
		$this->expectException( InvalidArgumentException::class );
		$copier->copy( $spec, array( 'object_type' => 1 ), 4 );
	}

	/**
	 * An empty table finishes at once.
	 */
	public function test_empty_table_is_done(): void {
		$res = ( new TableCopier( $this->source, $this->target ) )->copy( TableSpec::find( 'nf_dec' ), null );
		$this->assertTrue( $res['done'] );
		$this->assertSame( 0, $res['copied'] );
	}

	/**
	 * The spec list names only tables the copy can do by key.
	 */
	public function test_specs(): void {
		$names = array_map( fn( TableSpec $s ): string => $s->table, TableSpec::keyed() );
		$this->assertContains( 'nf_json', $names );
		$this->assertNotContains( 'nf_meta', $names );
		$this->assertNotContains( 'nf_user_json', $names );
		$this->assertNotContains( 'nf_fields', $names );
		$this->assertNull( TableSpec::find( 'nf_pivot' ) );
	}
}
