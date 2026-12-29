<?php
/**
 * Identity, pivot and count tables copied between MySQL and a real PostgreSQL (WP 5.7b).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\PgsqlBackend;
use NFields\Install\Pgsql\PgsqlMigrator;
use NFields\Install\Upgrader;
use NFields\Migration\Backend\TableCopier;
use NFields\Migration\Backend\TableSpec;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing,WordPress.DB.PreparedSQL,WordPress.DB.RestrictedClasses -- Fixture SQL with fixed names; the PostgreSQL side is reached with PDO.

/**
 * Needs NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER, NFIELDS_PGSQL_PASSWORD and pdo_pgsql; skipped otherwise.
 */
class PgsqlStructuralCopyTest extends WP_UnitTestCase {

	private const SCHEMA = 'nfields_test_copy2';

	/**
	 * MySQL side.
	 *
	 * @var MysqlBackend
	 */
	private MysqlBackend $mysql;

	/**
	 * PostgreSQL side.
	 *
	 * @var PgsqlBackend
	 */
	private PgsqlBackend $pgsql;

	/**
	 * Direct connection for schema setup and counts.
	 *
	 * @var PDO|null
	 */
	private ?PDO $admin = null;

	public function set_up() {
		parent::set_up();
		$dsn = getenv( 'NFIELDS_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NFIELDS_PGSQL_DSN) or no pdo_pgsql.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$this->mysql = new MysqlBackend();
		$this->clearMysql();
		$this->admin = new PDO( $dsn, (string) getenv( 'NFIELDS_PGSQL_USER' ), (string) getenv( 'NFIELDS_PGSQL_PASSWORD' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->admin->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
		( new PgsqlMigrator( $this->admin, self::SCHEMA ) )->run();
		preg_match( '/host=([^;]+)/', (string) $dsn, $h );
		preg_match( '/port=(\d+)/', (string) $dsn, $p );
		preg_match( '/dbname=([^;]+)/', (string) $dsn, $d );
		$config      = new PgsqlConfig( $h[1] ?? '127.0.0.1', $d[1] ?? 'nftest', (string) getenv( 'NFIELDS_PGSQL_USER' ), (string) getenv( 'NFIELDS_PGSQL_PASSWORD' ), (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$this->pgsql = new PgsqlBackend( new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), static fn(): int => 1 );
	}

	public function tear_down() {
		$this->admin?->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
		parent::tear_down();
	}

	public function test_ids_slots_and_sequences(): void {
		$my = $this->mysql;
		$t  = fn( string $n ): string => $my->table( $n );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_fields' ) . '` (field_id, field_key, field_name, parent_id, data_table) VALUES (7, ?, ?, 0, ?), (12, ?, ?, 0, ?)', array( 'field_a', 'a', 'str', 'field_b', 'b', 'int' ) );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_rows' ) . '` (row_id, object_type, object_id, field_id, parent_row_id, row_order) VALUES (900, 1, 40, 7, 0, 0)' );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_pivot_sets' ) . '` (pivot_id, object_type, subtype) VALUES (3, 1, ?)', array( 'post' ) );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_pivot_slots' ) . '` (pivot_id, repeater_id, slot, field_id) VALUES (3, 0, ?, 12)', array( 'i1' ) );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_dict' ) . '` (dict_id, field_id, value, bit) VALUES (9, 12, ?, 63)', array( 'red' ) );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_pivot' ) . '` (pivot_id, object_id, status, m1, m2) VALUES (3, 40, 1, 18446744073709551615, 9223372036854775808)' );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_row_pivot' ) . '` (row_id, pivot_id, object_id, field_id, m1) VALUES (900, 3, 40, 7, 9223372036854775809)' );
		$my->execute( 'INSERT INTO `' . $t( 'nfields_count' ) . '` (pivot_id, status, dim, val, day, n) VALUES (3, 1, ?, 5, ?, 2)', array( 'a01', '2026-01-02' ) );
		$snap   = function () use ( $my, $t ): array {
			$out = array();
			foreach ( TableSpec::structural() as $spec ) {
				$out[ $spec->table ] = $my->select( 'SELECT * FROM `' . $t( $spec->table ) . '` ORDER BY ' . implode( ', ', $spec->key ) );
			}
			return $out;
		};
		$before = $snap();
		$this->copyAll( $this->mysql, $this->pgsql );
		$this->copyAll( $this->mysql, $this->pgsql );
		$stmt = $this->admin->query( 'SELECT m1, m2 FROM ' . self::SCHEMA . '.nfields_pivot' );
		$this->assertSame( array( '-1', '-9223372036854775808' ), array_map( 'strval', array_values( $stmt->fetch( PDO::FETCH_NUM ) ) ) );
		$this->assertSame( 1, (int) $this->admin->query( 'SELECT COUNT(*) FROM ' . self::SCHEMA . '.nfields_row_pivot' )->fetchColumn() );
		$this->pgsql->execute( 'INSERT INTO nfields_fields (field_key, field_name, parent_id, data_table) VALUES (?, ?, 0, ?)', array( 'field_c', 'c', 'str' ) );
		$this->assertGreaterThan( 12, (int) $this->pgsql->insertId() );
		foreach ( TableSpec::structural() as $spec ) {
			$my->execute( 'DELETE FROM `' . $t( $spec->table ) . '`' );
		}
		$this->pgsql->execute( 'DELETE FROM nfields_fields WHERE field_key = ?', array( 'field_c' ) );
		$this->copyAll( $this->pgsql, $this->mysql );
		$this->assertSame( $before, $snap() );
	}

	/**
	 * The identity sequence is shared by every site of a network, while row level security shows each site only its
	 * own rows. Copying site 1 into a database where site 2 already used higher IDs must not move the sequence back,
	 * or site 2's next insert would reuse an ID it already has.
	 */
	public function test_sequence_never_moves_back_for_another_site(): void {
		$role = 'nfields_copy_app';
		try {
			$this->admin->exec( 'CREATE ROLE ' . $role . " LOGIN PASSWORD 'copy' NOSUPERUSER NOBYPASSRLS" );
		} catch ( PDOException $e ) {
			unset( $e ); // Exists from an earlier run.
		}
		$this->admin->exec( 'GRANT USAGE ON SCHEMA ' . self::SCHEMA . ' TO ' . $role );
		$this->admin->exec( 'GRANT ALL ON ALL TABLES IN SCHEMA ' . self::SCHEMA . ' TO ' . $role );
		$this->admin->exec( 'GRANT ALL ON ALL SEQUENCES IN SCHEMA ' . self::SCHEMA . ' TO ' . $role );
		$dsn = (string) getenv( 'NFIELDS_PGSQL_DSN' );
		preg_match( '/host=([^;]+)/', $dsn, $h );
		preg_match( '/port=(\d+)/', $dsn, $p );
		preg_match( '/dbname=([^;]+)/', $dsn, $d );
		$site   = 2;
		$config = new PgsqlConfig( $h[1] ?? '127.0.0.1', $d[1] ?? 'nftest', $role, 'copy', (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$pgsql  = new PgsqlBackend(
			new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ),
			static function () use ( &$site ): int {
				return $site;
			}
		);
		// Site 2 already lives on PostgreSQL: fields 1 to 20 from the shared sequence.
		for ( $i = 1; $i <= 20; $i++ ) {
			$pgsql->execute( 'INSERT INTO nfields_fields (field_key, field_name, parent_id, data_table) VALUES (?, ?, 0, ?)', array( 'field_s2_' . $i, 's2_' . $i, 'str' ) );
		}
		$this->assertSame( 20, (int) $pgsql->insertId() );
		// Site 1 moves over from MySQL with fields 7 and 12.
		$my = $this->mysql;
		$my->execute( 'INSERT INTO `' . $my->table( 'nfields_fields' ) . '` (field_id, field_key, field_name, parent_id, data_table) VALUES (7, ?, ?, 0, ?), (12, ?, ?, 0, ?)', array( 'field_a', 'a', 'str', 'field_b', 'b', 'int' ) );
		$site   = 1;
		$copier = new TableCopier( $this->mysql, $pgsql );
		$spec   = TableSpec::find( 'nfields_fields' );
		$this->assertNotNull( $spec );
		$this->assertTrue( $copier->copy( $spec, null, 100 )['done'] );
		$copier->finish( $spec );
		// Both sites add a field: neither may get an ID the site already has.
		foreach ( array( 2, 1 ) as $site ) {
			$pgsql->execute( 'INSERT INTO nfields_fields (field_key, field_name, parent_id, data_table) VALUES (?, ?, 0, ?)', array( 'field_new_' . $site, 'new_' . $site, 'str' ) );
			$this->assertGreaterThan( 20, (int) $pgsql->insertId(), "Site {$site}'s new field reused an ID." );
		}
		$this->assertSame( 2, (int) $this->admin->query( 'SELECT COUNT(*) FROM ' . self::SCHEMA . '.nfields_fields WHERE site_id = 1 AND field_id IN (7, 12)' )->fetchColumn() );
	}

	private function copyAll( NFields\Backend\BackendInterface $from, NFields\Backend\BackendInterface $to ): void {
		$copier = new TableCopier( $from, $to );
		foreach ( TableSpec::structural() as $spec ) {
			$cursor = null;
			do {
				$res    = $copier->copy( $spec, $cursor, 1 );
				$cursor = $res['cursor'];
			} while ( ! $res['done'] );
			$copier->finish( $spec );
		}
	}

	private function clearMysql(): void {
		foreach ( TableSpec::structural() as $spec ) {
			$this->mysql->execute( 'DELETE FROM `' . $this->mysql->table( $spec->table ) . '`' );
		}
	}
}
