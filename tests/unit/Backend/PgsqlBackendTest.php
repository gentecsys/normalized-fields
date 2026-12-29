<?php
/**
 * PostgreSQL dialect and backend adapter (WP 5.4a).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- these tests talk to a PostgreSQL server directly.

use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\PgsqlBackend;
use NFields\Backend\PgsqlDialect;
use PHPUnit\Framework\TestCase;

/**
 * Dialect tests always run; the backend tests need NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and NFIELDS_PGSQL_PASSWORD.
 */
class PgsqlBackendTest extends TestCase {

	private function backend(): PgsqlBackend {
		$dsn = getenv( 'NFIELDS_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NFIELDS_PGSQL_DSN).' );
		}
		preg_match( '/host=([^;]+)/', $dsn, $h );
		preg_match( '/port=(\d+)/', $dsn, $p );
		preg_match( '/dbname=([^;]+)/', $dsn, $d );
		$config = new PgsqlConfig( $h[1] ?? '127.0.0.1', $d[1] ?? 'nftest', (string) getenv( 'NFIELDS_PGSQL_USER' ), (string) getenv( 'NFIELDS_PGSQL_PASSWORD' ), (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, 'nfields_probe', 1 );
		$conn   = new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) );
		$db     = new PgsqlBackend( $conn, fn(): int => 7 );
		$pdo    = new PDO( 'pgsql:host=' . ( $h[1] ?? '127.0.0.1' ) . ';port=' . ( $p[1] ?? 5432 ) . ';dbname=' . ( $d[1] ?? 'nftest' ), (string) getenv( 'NFIELDS_PGSQL_USER' ), (string) getenv( 'NFIELDS_PGSQL_PASSWORD' ) );
		$pdo->exec( 'CREATE SCHEMA IF NOT EXISTS nfields_probe' ); // A schema of its own: the table borrows the name of a real one to get its identity column.
		$db->execute( 'DROP TABLE IF EXISTS nfields_fields' );
		$db->execute( 'CREATE TABLE nfields_fields (field_id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY, site_id integer NOT NULL, k varchar(20) NOT NULL, v text, n bigint, UNIQUE (site_id, k))' );
		return $db;
	}

	public function test_delete_limited_removes_at_most_the_limit_on_postgresql(): void {
		$db = $this->backend();
		for ( $i = 1; $i <= 12; $i++ ) {
			$db->execute( 'INSERT INTO nfields_fields (site_id, k, n) VALUES (?, ?, ?)', array( 7, 'k' . $i, $i % 3 ) );
		}
		$sql = $db->dialect()->deleteLimited( 'nfields_fields', 'n IN (?, ?)', 3 );
		$this->assertSame( 3, $db->execute( $sql, array( 1, 2 ) ) );
		$this->assertSame( 3, $db->execute( $sql, array( 1, 2 ) ) );
		$this->assertSame( 2, $db->execute( $sql, array( 1, 2 ) ) ); // 8 rows matched: 3 + 3 + 2.
		$this->assertSame( 0, $db->execute( $sql, array( 1, 2 ) ) );
		$this->assertSame( '4', (string) $db->select( 'SELECT COUNT(*) AS c FROM nfields_fields' )[0]['c'] );
	}

	public function test_upsert_uses_on_conflict(): void {
		$d = new PgsqlDialect();
		$this->assertSame( 'INSERT INTO "t" ("a", "b", "c") VALUES (?, ?, ?) ON CONFLICT ("a", "b") DO UPDATE SET "c" = EXCLUDED."c"', $d->upsert( 't', array( 'a', 'b' ), array( 'c' ) ) );
		$this->assertStringEndsWith( 'ON CONFLICT ("a") DO NOTHING', $d->upsert( 't', array( 'a' ), array() ) );
	}

	public function test_sql_pieces_are_explicit(): void {
		$d = new PgsqlDialect();
		$this->assertSame( '"x" DESC NULLS LAST', $d->nullsOrder( 'x', 'desc', 'last' ) );
		$this->assertSame( '"x" ASC NULLS FIRST', $d->nullsOrder( 'x', 'ASC', 'FIRST' ) );
		$this->assertSame( '', $d->indexHint( 't', 'i' ) );
		$this->assertSame( 'CAST(c AS bigint)', $d->cast( 'c', 'int' ) );
		$this->assertSame( 'SELECT 1', $d->statementTimeout( 'SELECT 1', 100 ) );
		$this->assertSame( 'LIMIT 10 OFFSET 20', $d->limit( 10, 20 ) );
		$this->assertStringContainsString( '<> 0', $d->mask( 'm', 5, 'any' ) );
		$this->assertStringContainsString( '= 0', $d->mask( 'm', 5, 'none' ) );
		$this->expectException( InvalidArgumentException::class );
		$d->quoteIdentifier( 'a"b' );
	}

	public function test_prepare_binds_values_as_literals(): void {
		$db = new PgsqlBackend( new PgsqlConnection( new PgsqlConfig( '127.0.0.1', 'x', 'x', 'x', 5432, 'disable' ), new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), fn(): int => 1 );
		$this->assertSame( "a = 5 AND b = 'it''s' AND c IS NOT NULL AND d = NULL AND e = 1.5", $db->prepare( 'a = ? AND b = ? AND c IS NOT NULL AND d = ? AND e = ?', array( 5, "it's", null, 1.5 ) ) );
		$this->assertSame( 'x', $db->prepare( 'x', array() ) );
	}

	public function test_unknown_cast_and_mode_throw(): void {
		$d = new PgsqlDialect();
		$this->expectException( InvalidArgumentException::class );
		$d->cast( 'c', 'blob' );
	}

	public function test_round_trip_and_insert_id(): void {
		$db = $this->backend();
		$this->assertSame( 'pgsql', $db->name() );
		$this->assertSame( 7, $db->siteId() );
		$this->assertSame( 1, $db->execute( 'INSERT INTO nfields_fields (site_id, k, v, n) VALUES (?, ?, ?, ?)', array( 7, 'a', 'x', 5 ) ) );
		$first = $db->insertId();
		$this->assertGreaterThan( 0, $first );
		$db->execute( 'INSERT INTO nfields_fields (site_id, k, v, n) VALUES (?, ?, ?, ?), (?, ?, ?, ?)', array( 7, 'b', null, 1, 7, 'c', 'z', 2 ) );
		$this->assertSame( $first + 1, $db->insertId(), 'first ID of a multi-row insert, like MySQL' );
		$rows = $db->select( 'SELECT k, v, n FROM nfields_fields WHERE site_id = ? ORDER BY ' . $db->dialect()->nullsOrder( 'v', 'ASC', 'FIRST' ) . ', k', array( 7 ) );
		$this->assertSame( array( 'b', 'a', 'c' ), array_column( $rows, 'k' ) );
		$this->assertNull( $rows[0]['v'] );
		$this->assertSame( 1, $db->execute( 'UPDATE nfields_fields SET v = ? WHERE k = ?', array( 'new', 'a' ) ) );
		$this->assertSame( 1, $db->execute( 'DELETE FROM nfields_fields WHERE k = ?', array( 'a' ) ) );
	}

	/**
	 * select() returns what MySQL returns through $wpdb for the same values: strings, booleans as '1' / '0', NULL kept.
	 */
	public function test_select_returns_mysql_value_types(): void {
		$row = $this->backend()->select( "SELECT 5::bigint AS i, 3::smallint AS s, 12.5::numeric(24,10) AS d, TIMESTAMP '2026-12-25 10:00:00' AS t, true AS yes, false AS no, 'x'::text AS str, NULL::int AS n" );
		$this->assertSame(
			array(
				array(
					'i'   => '5',
					's'   => '3',
					'd'   => '12.5000000000',
					't'   => '2026-12-25 10:00:00',
					'yes' => '1',
					'no'  => '0',
					'str' => 'x',
					'n'   => null,
				),
			),
			$row
		);
	}

	public function test_upsert_round_trip(): void {
		$db = $this->backend();
		$d  = $db->dialect();
		$db->execute( $d->upsert( 'nfields_fields', array( 'site_id', 'k' ), array( 'v' ) ), array( 7, 'u', 'one' ) );
		$db->execute( $d->upsert( 'nfields_fields', array( 'site_id', 'k' ), array( 'v' ) ), array( 7, 'u', 'two' ) );
		$this->assertSame( array( array( 'v' => 'two' ) ), $db->select( 'SELECT v FROM nfields_fields WHERE k = ?', array( 'u' ) ) );
	}

	public function test_bit_63_and_masks(): void {
		$db = $this->backend();
		$db->execute( 'INSERT INTO nfields_fields (site_id, k, n) VALUES (?, ?, ?)', array( 7, 'm', PHP_INT_MIN | 4 ) );
		$d = $db->dialect();
		$this->assertCount( 1, $db->select( 'SELECT k FROM nfields_fields WHERE ' . $d->bit( 'n', 63 ) ) );
		$this->assertCount( 1, $db->select( 'SELECT k FROM nfields_fields WHERE ' . $d->bit( 'n', 2 ) ) );
		$this->assertCount( 0, $db->select( 'SELECT k FROM nfields_fields WHERE ' . $d->bit( 'n', 1 ) ) );
		$this->assertCount( 1, $db->select( 'SELECT k FROM nfields_fields WHERE ' . $d->mask( 'n', 5, 'any' ) ) );
		$this->assertCount( 0, $db->select( 'SELECT k FROM nfields_fields WHERE ' . $d->mask( 'n', 5, 'all' ) ) );
	}

	public function test_transaction_commits_rolls_back_and_nests(): void {
		$db = $this->backend();
		$db->transaction(
			function () use ( $db ): void {
				$db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'tx' ) );
				$db->transaction( fn() => $db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'inner' ) ) );
			}
		);
		$this->assertCount( 2, $db->select( 'SELECT 1 FROM nfields_fields WHERE k IN (?, ?)', array( 'tx', 'inner' ) ) );
		try {
			$db->transaction(
				function () use ( $db ): void {
					$db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'gone' ) );
					throw new LogicException( 'boom' );
				}
			);
			$this->fail( 'Expected the exception.' );
		} catch ( LogicException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertCount( 0, $db->select( 'SELECT 1 FROM nfields_fields WHERE k = ?', array( 'gone' ) ) );
	}

	public function test_sql_error_hides_server_text_and_keeps_working(): void {
		$db = $this->backend();
		$db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'dup' ) );
		try {
			$db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'dup' ) );
			$this->fail( 'Expected an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'NF database error.', $e->getMessage() );
		}
		$this->assertTrue( $db->ping() );
		$this->assertCount( 1, $db->select( 'SELECT 1 FROM nfields_fields WHERE k = ?', array( 'dup' ) ) );
	}

	public function test_statement_timeout_is_reported_as_timeout(): void {
		$db = $this->backend();
		$this->expectException( NFields\Backend\Pgsql\PgsqlUnavailableException::class );
		$db->select( 'SELECT pg_sleep(10)' );
	}

	public function test_advisory_lock(): void {
		$db = $this->backend();
		$this->assertTrue( $db->tryLock( 'slot' ) );
		$db->unlock( 'slot' );
		$this->assertTrue( $db->tryLock( 'slot' ) );
		$db->unlock( 'slot' );
		$this->assertSame( 'nfields_fields', $db->table( 'nfields_fields' ) );
	}

	public function test_collation_statement_runs(): void {
		$db   = $this->backend();
		$rows = $db->select( $db->dialect()->columnCollationSql( 'nfields_fields', 'k' ) );
		$this->assertCount( 1, $rows );
		$this->assertArrayHasKey( 'Collation', $rows[0] );
	}

	public function test_caught_error_inside_transaction_keeps_it_usable(): void {
		$db = $this->backend();
		$db->transaction(
			function () use ( $db ): void {
				$db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'd' ) );
				try {
					$db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'd' ) );
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'NF database error.', $e->getMessage() );
				}
				try {
					$db->transaction( fn() => $db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'd' ) ) );
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'NF database error.', $e->getMessage() );
				}
				$db->transaction( fn() => $db->execute( 'INSERT INTO nfields_fields (site_id, k) VALUES (?, ?)', array( 7, 'e' ) ) );
			}
		);
		$this->assertCount( 2, $db->select( 'SELECT 1 FROM nfields_fields WHERE k IN (?, ?)', array( 'd', 'e' ) ) );
	}

	public function test_timeout_inside_transaction_is_an_outage_and_backend_recovers(): void {
		$db = $this->backend();
		try {
			$db->transaction( fn() => $db->select( 'SELECT pg_sleep(10)' ) );
			$this->fail( 'Expected an outage.' );
		} catch ( NFields\Backend\Pgsql\PgsqlUnavailableException $e ) {
			$this->assertStringContainsString( 'not available', $e->getMessage() );
		}
		$this->assertCount( 1, $db->select( 'SELECT 1 AS x' ) );
	}

	public function test_lost_link_inside_transaction_is_an_outage_and_backend_recovers(): void {
		$db = $this->backend();
		try {
			$db->transaction(
				function () use ( $db ): void {
					$pid = $db->select( 'SELECT pg_backend_pid() AS pid' )[0]['pid'];
					$db->select( 'SELECT pg_terminate_backend(?)', array( $pid ) );
					$db->select( 'SELECT 1' );
				}
			);
			$this->fail( 'Expected an outage.' );
		} catch ( NFields\Backend\Pgsql\PgsqlUnavailableException $e ) {
			$this->assertStringContainsString( 'not available', $e->getMessage() );
		}
		$this->assertTrue( $db->ping() );
		$this->assertCount( 1, $db->select( 'SELECT 1 AS x' ) );
	}
}
