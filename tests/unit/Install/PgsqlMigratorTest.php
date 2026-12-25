<?php
/**
 * PostgreSQL schema and migrations (WP 5.2).
 *
 * @package NF
 */

// phpcs:disable WordPress.DB.RestrictedClasses -- these tests talk to a PostgreSQL server directly.

use NF\Install\Pgsql\PgsqlMigrationInterface;
use NF\Install\Pgsql\PgsqlMigrator;
use NF\Install\Pgsql\PgsqlSchema;
use PHPUnit\Framework\TestCase;

/**
 * The generated DDL always runs; the install and upgrade tests need a PostgreSQL server in NF_PGSQL_DSN
 * (for example `pgsql:host=127.0.0.1;dbname=nftest`, with NF_PGSQL_USER and NF_PGSQL_PASSWORD) and are skipped without one.
 */
class PgsqlMigratorTest extends TestCase {

	/**
	 * Connection, when a server is configured.
	 *
	 * @var PDO|null
	 */
	private ?PDO $pdo = null;

	/**
	 * Schema used by the test.
	 *
	 * @var string
	 */
	private string $schema = 'nf_test_mig';

	/**
	 * Connect, and start from an empty schema.
	 */
	protected function setUp(): void {
		$dsn = getenv( 'NF_PGSQL_DSN' );
		if ( $dsn && extension_loaded( 'pdo_pgsql' ) ) {
			$this->pdo = new PDO( $dsn, (string) getenv( 'NF_PGSQL_USER' ), (string) getenv( 'NF_PGSQL_PASSWORD' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
			$this->pdo->exec( "DROP SCHEMA IF EXISTS {$this->schema} CASCADE" );
		}
	}

	/**
	 * Drop the test schema.
	 */
	protected function tearDown(): void {
		$this->pdo?->exec( "DROP SCHEMA IF EXISTS {$this->schema} CASCADE" );
	}

	/**
	 * Skip when there is no server.
	 */
	private function needServer(): PDO {
		if ( null === $this->pdo ) {
			$this->markTestSkipped( 'NF_PGSQL_DSN is not set.' );
		}
		return $this->pdo;
	}

	/**
	 * Every key starts with site_id, and the pivot has its 31 indexes.
	 */
	public function test_site_id_leads_every_key_and_pivot_index_count(): void {
		$pivot_indexes = 0;
		foreach ( PgsqlSchema::statements() as $sql ) {
			preg_match_all( '/(?:PRIMARY KEY|UNIQUE|CREATE INDEX \w+ ON \w+) \(([^)]+)\)/', $sql, $m );
			foreach ( $m[1] as $cols ) {
				$this->assertStringStartsWith( 'site_id', trim( $cols ), $sql );
			}
			if ( str_contains( $sql, ' ON nf_pivot (' ) ) {
				++$pivot_indexes;
			}
		}
		// Primary key is part of the table, so 30 secondary indexes: by_published, by_modified, by_title, by_author and 26 slots.
		$this->assertSame( 30, $pivot_indexes );
	}

	/**
	 * The tables the contract lists for PostgreSQL are there, and nf_outbox (MySQL-side) is not.
	 */
	public function test_table_list(): void {
		$tables = PgsqlSchema::tables();
		foreach ( array( 'nf_meta', 'nf_fields', 'nf_rows', 'nf_int', 'nf_dec', 'nf_date', 'nf_str', 'nf_text', 'nf_json', 'nf_pivot_sets', 'nf_pivot_slots', 'nf_pivot', 'nf_row_pivot', 'nf_count', 'nf_count_cache', 'nf_dict', 'nf_archive', 'nf_options_history', 'nf_terms' ) as $t ) {
			$this->assertContains( $t, $tables );
		}
		$this->assertNotContains( 'nf_outbox', $tables );
	}

	/**
	 * Fresh install creates every table and records the version.
	 */
	public function test_fresh_install(): void {
		$pdo      = $this->needServer();
		$migrator = new PgsqlMigrator( $pdo, $this->schema );
		$this->assertSame( 0, $migrator->installed() );
		$this->assertFalse( $migrator->isCurrent() );
		$this->assertSame( 4, $migrator->run() );
		$this->assertSame( 4, $migrator->installed() );
		$this->assertTrue( $migrator->isCurrent() );
		$found = $pdo->query( "SELECT table_name FROM information_schema.tables WHERE table_schema = '{$this->schema}'" )->fetchAll( PDO::FETCH_COLUMN );
		foreach ( PgsqlSchema::tables() as $t ) {
			$this->assertContains( $t, $found );
		}
		$this->assertSame( 0, $migrator->run(), 'A second run does nothing.' );
	}

	/**
	 * The pivot ends up with 31 indexes (primary key included).
	 */
	public function test_pivot_has_31_indexes(): void {
		$pdo = $this->needServer();
		( new PgsqlMigrator( $pdo, $this->schema ) )->run();
		$n = $pdo->query( "SELECT count(*) FROM pg_indexes WHERE schemaname = '{$this->schema}' AND tablename = 'nf_pivot'" )->fetchColumn();
		$this->assertSame( 31, (int) $n );
	}

	/**
	 * The collation matches MySQL: case- and accent-insensitive, unique keys included, and values keep their spelling.
	 */
	public function test_text_compares_like_mysql(): void {
		$pdo = $this->needServer();
		( new PgsqlMigrator( $pdo, $this->schema ) )->run();
		$pdo->exec( "SET search_path TO {$this->schema}" );
		$pdo->exec( "INSERT INTO nf_str (site_id, object_type, object_id, field_id, value) VALUES (1,1,1,1,'Éclair'), (1,1,2,1,'eclair'), (1,1,3,1,'Zebra')" );
		$this->assertSame( 2, (int) $pdo->query( "SELECT count(*) FROM nf_str WHERE field_id = 1 AND value = 'ECLAIR'" )->fetchColumn() );
		$this->assertSame( array( 'Éclair', 'eclair', 'Zebra' ), $pdo->query( 'SELECT value FROM nf_str ORDER BY value, object_id' )->fetchAll( PDO::FETCH_COLUMN ) );
		$pdo->exec( "INSERT INTO nf_dict (site_id, field_id, value) VALUES (1, 1, 'Red')" );
		$this->expectException( PDOException::class );
		$pdo->exec( "INSERT INTO nf_dict (site_id, field_id, value) VALUES (1, 1, 'red')" );
	}

	/**
	 * Limits: a str value over 191 characters, a negative id and a bad enum are refused.
	 */
	public function test_constraints(): void {
		$pdo = $this->needServer();
		( new PgsqlMigrator( $pdo, $this->schema ) )->run();
		$pdo->exec( "SET search_path TO {$this->schema}" );
		$bad = array(
			"INSERT INTO nf_str (site_id, object_type, object_id, field_id, value) VALUES (1,1,1,1,'" . str_repeat( 'a', 192 ) . "')",
			'INSERT INTO nf_int (site_id, object_type, object_id, field_id, value) VALUES (1,1,-1,1,5)',
			"INSERT INTO nf_fields (site_id, field_key, field_name, data_table) VALUES (1,'field_x','x','nope')",
		);
		foreach ( $bad as $sql ) {
			try {
				$pdo->exec( $sql );
				$this->fail( 'Accepted: ' . $sql );
			} catch ( PDOException $e ) {
				$this->assertSame( '23514', $e->getCode(), $sql );
			}
		}
		$pdo->exec( 'INSERT INTO nf_int (site_id, object_type, object_id, field_id, value) VALUES (0,3,7,1,-5)' );
		$this->assertTrue( true );
	}

	/**
	 * An upgrade runs only the missing steps, in order, and a failing step rolls back and keeps the old version.
	 */
	public function test_upgrade_steps_and_rollback(): void {
		$pdo = $this->needServer();
		( new PgsqlMigrator( $pdo, $this->schema ) )->run();
		$step2 = $this->migration( 5, array( 'ALTER TABLE nf_fields ADD COLUMN note text NULL' ) );
		$bad3  = $this->migration( 6, array( 'ALTER TABLE nf_fields ADD COLUMN other text NULL', 'ALTER TABLE nf_missing ADD COLUMN x int' ) );
		$base  = PgsqlMigrator::defaults();

		$migrator = new PgsqlMigrator( $pdo, $this->schema, array_merge( $base, array( $step2 ) ) );
		$this->assertSame( 4, $migrator->installed() );
		$this->assertSame( 1, $migrator->run() );
		$this->assertSame( 5, $migrator->installed() );

		$failing = new PgsqlMigrator( $pdo, $this->schema, array_merge( $base, array( $step2, $bad3 ) ) );
		try {
			$failing->run();
			$this->fail( 'Step 3 should fail.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'migration 6 failed', $e->getMessage() );
		}
		$this->assertSame( 5, $failing->installed(), 'Version stays at 5.' );
		$cols = $pdo->query( "SELECT column_name FROM information_schema.columns WHERE table_schema = '{$this->schema}' AND table_name = 'nf_fields'" )->fetchAll( PDO::FETCH_COLUMN );
		$this->assertContains( 'note', $cols );
		$this->assertNotContains( 'other', $cols, 'The failed step left nothing behind.' );
	}

	/**
	 * A second run while the lock is held is refused.
	 */
	public function test_lock_is_exclusive(): void {
		$pdo   = $this->needServer();
		$other = new PDO( (string) getenv( 'NF_PGSQL_DSN' ), (string) getenv( 'NF_PGSQL_USER' ), (string) getenv( 'NF_PGSQL_PASSWORD' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$other->query( 'SELECT pg_advisory_lock(1313097799)' );
		try {
			( new PgsqlMigrator( $pdo, $this->schema ) )->run();
			$this->fail( 'Should refuse.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'running', $e->getMessage() );
		} finally {
			$other->query( 'SELECT pg_advisory_unlock(1313097799)' );
		}
		$this->assertSame( 4, ( new PgsqlMigrator( $pdo, $this->schema ) )->run() );
	}

	/**
	 * Bad schema names and gaps in versions are refused before anything runs.
	 */
	public function test_constructor_validation(): void {
		$pdo = new PDO( 'sqlite::memory:' );
		try {
			new PgsqlMigrator( $pdo, 'bad"; DROP' );
			$this->fail( 'Schema name accepted.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'schema name', $e->getMessage() );
		}
		$this->expectException( RuntimeException::class );
		new PgsqlMigrator( $pdo, 'public', array( $this->migration( 2, array() ) ) );
	}

	/**
	 * Build a migration.
	 *
	 * @param int      $version    Version.
	 * @param string[] $statements Statements.
	 */
	private function migration( int $version, array $statements ): PgsqlMigrationInterface {
		return new class( $version, $statements ) implements PgsqlMigrationInterface {
			/**
			 * Constructor.
			 *
			 * @param int      $v  Version.
			 * @param string[] $st Statements.
			 */
			public function __construct( private int $v, private array $st ) {}

			/**
			 * Version.
			 */
			public function version(): int {
				return $this->v;
			}

			/**
			 * Statements.
			 */
			public function statements(): array {
				return $this->st;
			}
		};
	}

	/**
	 * Every statement the migrator prepares is emulated, so no server-side prepared statement is left to a pooler.
	 */
	public function test_prepares_on_the_client_side(): void {
		$this->needServer();
		$pdo      = new class( (string) getenv( 'NF_PGSQL_DSN' ), (string) getenv( 'NF_PGSQL_USER' ), (string) getenv( 'NF_PGSQL_PASSWORD' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) ) extends PDO {
			/**
			 * Whether each prepare() asked for emulation.
			 *
			 * @var bool[]
			 */
			public array $emulated = array();

			/**
			 * Record the options, then prepare.
			 *
			 * @param string $query   Statement.
			 * @param array  $options Driver options.
			 * @return PDOStatement|false
			 */
			public function prepare( string $query, array $options = array() ): PDOStatement|false {
				$this->emulated[] = true === ( $options[ PDO::ATTR_EMULATE_PREPARES ] ?? false );
				return parent::prepare( $query, $options );
			}
		};
		$migrator = new PgsqlMigrator( $pdo, $this->schema );
		$migrator->run();
		$this->assertTrue( $migrator->isCurrent() );
		$this->assertNotEmpty( $pdo->emulated );
		$this->assertNotContains( false, $pdo->emulated );
	}

	/**
	 * A database at version 2 keeps its rows through migrations 3 and 4: slot names lose their padding, JSON values stay
	 * equal, and new JSON values keep their key order.
	 */
	public function test_upgrade_from_version_2_keeps_rows(): void {
		$pdo = $this->needServer();
		$all = PgsqlMigrator::defaults();
		( new PgsqlMigrator( $pdo, $this->schema, array_slice( $all, 0, 2 ) ) )->run();
		$s = $this->schema;
		$pdo->exec( "INSERT INTO {$s}.nf_pivot_slots (site_id, pivot_id, repeater_id, slot, field_id) VALUES (1, 1, 0, 'i1', 7)" );
		$pdo->exec( "INSERT INTO {$s}.nf_json (site_id, object_type, object_id, field_id, value) VALUES (1, 1, 5, 7, '{\"b\": 1, \"a\": [2, 3]}')" );
		$this->assertSame( 'i1 ', $pdo->query( "SELECT slot FROM {$s}.nf_pivot_slots" )->fetchColumn(), 'char(3) pads at version 2.' );

		$this->assertSame( 2, ( new PgsqlMigrator( $pdo, $s ) )->run() );
		$this->assertSame( 'i1', $pdo->query( "SELECT slot FROM {$s}.nf_pivot_slots" )->fetchColumn() );
		$this->assertSame(
			array(
				'a' => array( 2, 3 ),
				'b' => 1,
			),
			json_decode( (string) $pdo->query( "SELECT value FROM {$s}.nf_json" )->fetchColumn(), true )
		);
		$this->assertSame( 'json', $pdo->query( "SELECT data_type FROM information_schema.columns WHERE table_schema = '{$s}' AND table_name = 'nf_json' AND column_name = 'value'" )->fetchColumn() );
		$pdo->exec( "INSERT INTO {$s}.nf_json (site_id, object_type, object_id, field_id, value) VALUES (1, 1, 6, 7, '{\"b\":1,\"a\":2}')" );
		$this->assertSame( '{"b":1,"a":2}', $pdo->query( "SELECT value FROM {$s}.nf_json WHERE object_id = 6" )->fetchColumn() );
	}
}
