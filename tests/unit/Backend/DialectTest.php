<?php
/**
 * SQL dialects on the server the tests run on (WP 3.26).
 *
 * @package NF
 */

use NF\Backend\MariaDbDialect;
use NF\Backend\MysqlDialect;
use NF\Query\ColdWork;

/**
 * Every dialect method, run against MySQL or MariaDB.
 */
class DialectTest extends WP_UnitTestCase {

	/**
	 * Table used by the test.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Create a table.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->table = $wpdb->prefix . 'nf_dialect_test';
		nf_db()->execute( "CREATE TEMPORARY TABLE {$this->table} (id BIGINT NOT NULL PRIMARY KEY, n INT NULL, flags BIGINT UNSIGNED NOT NULL DEFAULT 0, name VARCHAR(20) NULL, KEY by_n (n))" );
		nf_db()->execute( "INSERT INTO {$this->table} (id, n, flags, name) VALUES (1, 20, 1, 'a'), (2, NULL, 3, '2026-03-01'), (3, 10, 9223372036854775808, '12.5')" );
	}

	/**
	 * Drop it.
	 */
	public function tear_down() {
		nf_db()->execute( "DROP TEMPORARY TABLE IF EXISTS {$this->table}" );
		parent::tear_down();
	}

	/**
	 * Row IDs a condition and an order give.
	 *
	 * @param string $rest SQL after the table name.
	 * @return int[]
	 */
	private function ids( string $rest ): array {
		return array_map( 'intval', array_column( nf_db()->select( "SELECT id FROM {$this->table} {$rest}" ), 'id' ) );
	}

	/**
	 * The dialect is the connected server's.
	 */
	public function test_dialect_of_the_server(): void {
		$version = (string) nf_db()->select( 'SELECT VERSION() AS v' )[0]['v'];
		$this->assertInstanceOf( MysqlDialect::class, nf_db()->dialect() );
		$this->assertSame( str_contains( $version, 'MariaDB' ), nf_db()->dialect() instanceof MariaDbDialect );
	}

	/**
	 * Null placement, limits, index hints, bits and masks.
	 */
	public function test_conditions_and_orders(): void {
		$d = nf_db()->dialect();
		$this->assertSame( array( 2, 3, 1 ), $this->ids( 'ORDER BY ' . $d->nullsOrder( 'n', 'ASC', 'FIRST' ) ) );
		$this->assertSame( array( 3, 1, 2 ), $this->ids( 'ORDER BY ' . $d->nullsOrder( 'n', 'ASC', 'LAST' ) ) );
		$this->assertSame( array( 2, 1, 3 ), $this->ids( 'ORDER BY ' . $d->nullsOrder( 'n', 'DESC', 'FIRST' ) ) );
		$this->assertSame( array( 1, 3, 2 ), $this->ids( 'ORDER BY ' . $d->nullsOrder( 'n', 'DESC', 'LAST' ) ) );
		$this->assertSame( array( 2, 3 ), $this->ids( 'ORDER BY id ' . $d->limit( 5, 1 ) ) );
		$this->assertSame( array( 3, 1 ), $this->ids( $d->indexHint( $this->table, 'by_n' ) . ' WHERE n > 0 ORDER BY n' ) );
		$this->assertSame( array( 1, 2 ), $this->ids( 'WHERE ' . $d->bit( 'flags', 0 ) . ' ORDER BY id' ) );
		$this->assertSame( array( 2 ), $this->ids( 'WHERE ' . $d->bit( 'flags', 1 ) ) );
		$this->assertSame( array( 3 ), $this->ids( 'WHERE ' . $d->bit( 'flags', 63 ) ) );
		$this->assertSame( array( 1, 2 ), $this->ids( 'WHERE ' . $d->mask( 'flags', 3, 'any' ) . ' ORDER BY id' ) );
		$this->assertSame( array( 2 ), $this->ids( 'WHERE ' . $d->mask( 'flags', 3, 'all' ) ) );
		$this->assertSame( array( 3 ), $this->ids( 'WHERE ' . $d->mask( 'flags', 3, 'none' ) ) );
	}

	/**
	 * Casts, and the date a text that is none compares as.
	 */
	public function test_casts(): void {
		$d   = nf_db()->dialect();
		$row = nf_db()->select( 'SELECT ' . $d->cast( "'12.5'", 'dec' ) . ' AS number, ' . $d->cast( "'7'", 'int' ) . ' AS whole, ' . $d->cast( "'2026-03-01'", 'date' ) . ' AS day, ' . $d->cast( '12', 'str' ) . ' AS text' )[0];
		$this->assertSame( array( '12.5000000000', '7', '2026-03-01 00:00:00', '12' ), array_map( 'strval', array_values( $row ) ) );
		$this->assertSame( $d->zeroDates() ? array( 1, 3 ) : array(), $this->ids( 'WHERE ' . $d->cast( 'name', 'date' ) . " < '1000-01-01' AND id <> 2 ORDER BY id" ) );
	}

	/**
	 * An upsert inserts, then updates.
	 */
	public function test_upsert(): void {
		$sql = nf_db()->dialect()->upsert( $this->table, array( 'id' ), array( 'n', 'name' ) );
		nf_db()->execute( $sql, array( 9, 1, 'new' ) );
		nf_db()->execute( $sql, array( 9, 2, 'newer' ) );
		$rows = nf_db()->select( "SELECT n, name FROM {$this->table} WHERE id = 9" );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '2', 'newer' ), array_map( 'strval', array_values( $rows[0] ) ) );
	}

	/**
	 * An upsert with only key columns inserts once and leaves an existing row alone.
	 */
	public function test_upsert_without_value_columns(): void {
		$sql = nf_db()->dialect()->upsert( $this->table, array( 'id' ), array() );
		$this->assertSame( 1, nf_db()->execute( $sql, array( 8 ) ) );
		$this->assertSame( 0, nf_db()->execute( $sql, array( 8 ) ) );
		$this->assertCount( 1, nf_db()->select( "SELECT id FROM {$this->table} WHERE id = 8" ) );
	}

	/**
	 * A SELECT with a time limit runs as before, and one that takes longer is stopped with an error NF knows.
	 */
	public function test_statement_timeout(): void {
		global $wpdb;
		$d = nf_db()->dialect();
		$this->assertSame( '1', (string) nf_db()->select( $d->statementTimeout( 'SELECT ? AS n', 2500 ), array( 1 ) )[0]['n'] );
		$o      = $wpdb->options;
		$slow   = "SELECT COUNT(*) AS n FROM {$o} a, {$o} b, {$o} c, {$o} d, {$o} e WHERE CONCAT(a.option_name, b.option_name, c.option_name, d.option_name, e.option_name) LIKE '%#%'";
		$before = microtime( true );
		$quiet  = $wpdb->suppress_errors();
		try {
			nf_db()->select( $d->statementTimeout( $slow, 100 ) );
			$this->fail( 'The query was not stopped.' );
		} catch ( \RuntimeException $e ) {
			$this->assertTrue( ColdWork::isTimeout( $e->getMessage() ), $e->getMessage() );
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
		$this->assertLessThan( 5, microtime( true ) - $before );
		$this->assertNotSame( array(), nf_db()->select( 'SELECT 1 AS n' ), 'The limit is gone for the next one.' );
	}

	/**
	 * The collation statement returns a row with a `Collation` key, and refuses a column that is not an identifier.
	 */
	public function test_column_collation_sql(): void {
		$d   = nf_db()->dialect();
		$sql = $d->columnCollationSql( nf_db()->table( 'nf_pivot' ), 'title' );
		$row = nf_db()->select( $sql );
		$this->assertCount( 1, $row );
		$this->assertNotSame( '', (string) $row[0]['Collation'] );
		$this->expectException( \InvalidArgumentException::class );
		$d->columnCollationSql( nf_db()->table( 'nf_pivot' ), "title' OR 1" );
	}

	/**
	 * A prefix test binds its parameters and treats wildcards in the value as literal text.
	 */
	public function test_prefix_match(): void {
		nf_db()->execute( "INSERT INTO {$this->table} (id, n, flags, name) VALUES (4, 1, 0, '50%_abc'), (5, 1, 0, '50xyabc'), (6, 1, 0, 'ABC!')" );
		$d      = nf_db()->dialect();
		$params = array();
		$sql    = $d->prefixMatch( $d->quoteIdentifier( 'name' ), '50%_', $params );
		$this->assertSame( substr_count( $sql, '?' ), count( $params ) );
		$this->assertSame( array( 4 ), array_map( 'intval', array_column( nf_db()->select( "SELECT id FROM {$this->table} WHERE {$sql}", $params ), 'id' ) ) );
		$params = array();
		$sql    = $d->prefixMatch( $d->quoteIdentifier( 'name' ), 'abc!', $params );
		$this->assertSame( array( 6 ), array_map( 'intval', array_column( nf_db()->select( "SELECT id FROM {$this->table} WHERE {$sql}", $params ), 'id' ) ) );
	}

	/**
	 * A capped delete removes at most the limit and only matching rows; the PostgreSQL form selects by ctid.
	 */
	public function test_delete_limited(): void {
		nf_db()->execute( "INSERT INTO {$this->table} (id, n, flags, name) VALUES (7, 5, 0, 'x'), (8, 5, 0, 'x'), (9, 5, 0, 'x')" );
		$sql  = nf_db()->dialect()->deleteLimited( $this->table, 'n IN (?)', 2 );
		$gone = nf_db()->execute( $sql, array( 5 ) );
		$this->assertSame( 2, $gone );
		$this->assertSame( 4, (int) nf_db()->select( "SELECT COUNT(*) AS c FROM {$this->table}" )[0]['c'] );
		$pg = ( new \NF\Backend\PgsqlDialect() )->deleteLimited( 't', 'a = ?', 3 );
		$this->assertSame( 'DELETE FROM t WHERE ctid IN (SELECT ctid FROM t WHERE a = ? LIMIT 3)', $pg );
		$this->assertStringNotContainsString( 'LIMIT 3 LIMIT', $pg );
	}
}
