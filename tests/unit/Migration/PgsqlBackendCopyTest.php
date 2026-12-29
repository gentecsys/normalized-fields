<?php
/**
 * Backend copy between MySQL and a real PostgreSQL, both directions.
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
use NFields\Migration\Backend\BackendCopyJob;
use NFields\Migration\Backend\TableCopier;
use NFields\Migration\Backend\TableSpec;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing,WordPress.DB.PreparedSQL,WordPress.DB.RestrictedClasses -- Fixture SQL with fixed names; the PostgreSQL side is reached with PDO.

/**
 * Seeds every keyed table on MySQL with awkward values (unicode, quotes, long text, JSON key order, extreme numbers,
 * several positions and Series rows), copies them to PostgreSQL in small batches, copies again (a repeat must change
 * nothing), clears MySQL, copies back and compares every row. Needs WordPress with MySQL plus NFIELDS_PGSQL_DSN,
 * NFIELDS_PGSQL_USER and NFIELDS_PGSQL_PASSWORD and the pdo_pgsql extension; skipped otherwise.
 */
class PgsqlBackendCopyTest extends WP_UnitTestCase {

	private const SCHEMA = 'nfields_test_copy';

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

	public function test_keyed_tables_round_trip_through_postgresql_unchanged(): void {
		$this->seed();
		$before = $this->snapshot();
		$this->assertGreaterThan( 20, count( $before['nfields_int'] ), 'Enough rows to page.' );

		$this->copyAll( $this->mysql, $this->pgsql );
		foreach ( $before as $table => $rows ) {
			$this->assertSame( count( $rows ), $this->pgCount( $table ), "{$table} on PostgreSQL" );
		}
		$this->copyAll( $this->mysql, $this->pgsql );
		foreach ( $before as $table => $rows ) {
			$this->assertSame( count( $rows ), $this->pgCount( $table ), "{$table} on PostgreSQL after a repeat" );
		}

		$this->clearMysql();
		$this->assertSame( array(), $this->snapshot()['nfields_str'] );
		$this->copyAll( $this->pgsql, $this->mysql );
		$after = $this->snapshot();
		foreach ( $before as $table => $rows ) {
			$this->assertSame( $rows, $after[ $table ], "{$table} came back from PostgreSQL unchanged" );
		}
	}

	/**
	 * The copy job moves every table both ways and its verifier finds no mismatch between MySQL and PostgreSQL: text
	 * keys that the two databases may order differently, JSON kept as written, slots with bit 63 set, NULL columns.
	 * The state goes through JSON between steps, as the job runner stores it.
	 */
	public function test_copy_job_verifies_both_ways_with_zero_mismatches(): void {
		$this->seed();
		$keys = array( 'group_a', 'group-a', 'groupB', 'Group_c', 'group1', 'gröup_d', 'group a', 'group.e', '_first', '~last', 'Z', 'ä' );
		foreach ( $keys as $i => $key ) {
			$this->mysql->execute(
				'INSERT INTO ' . $this->mysql->table( 'nfields_definitions' ) . ' (kind, def_key, active, settings, updated, updated_by) VALUES (?, ?, 1, ?, ?, 0)',
				array( 'collection', $key, '{"z":1, "a":[2,1]}', '2026-12-26 10:00:' . sprintf( '%02d', $i ) )
			);
		}
		$my = $this->mysql;
		$my->execute( 'INSERT INTO ' . $my->table( 'nfields_fields' ) . ' (field_id, field_key, field_name, parent_id, data_table) VALUES (7, ?, ?, 0, ?)', array( 'field_a', 'a', 'str' ) );
		$my->execute( 'INSERT INTO ' . $my->table( 'nfields_pivot_sets' ) . ' (pivot_id, object_type, subtype) VALUES (3, 1, ?)', array( 'post' ) );
		$my->execute( 'INSERT INTO ' . $my->table( 'nfields_pivot_slots' ) . ' (pivot_id, repeater_id, slot, field_id) VALUES (3, 0, ?, 7), (3, 0, ?, 7), (3, 0, ?, 7)', array( 's10', 's2', 'i1' ) );
		$my->execute( 'INSERT INTO ' . $my->table( 'nfields_pivot' ) . ' (pivot_id, object_id, status, m1, m2) VALUES (3, 40, 1, 18446744073709551615, 9223372036854775808), (3, 41, 1, 5, NULL)' );
		$my->execute( 'INSERT INTO ' . $my->table( 'nfields_count' ) . ' (pivot_id, status, dim, val, day, n) VALUES (3, 1, ?, 5, ?, 2), (3, 1, ?, 5, ?, 1)', array( 'a01', '2026-01-02', 'A_02', '2026-01-02' ) );
		$before = $this->allRows();

		$pair  = array( $this->mysql, $this->pgsql );
		$job   = new BackendCopyJob(
			static function ( string $direction ) use ( $pair ): array {
				return BackendCopyJob::TO_MYSQL === $direction ? array_reverse( $pair ) : $pair;
			}
		);
		$state = $this->runJob( $job, BackendCopyJob::FROM_MYSQL );
		$this->assertSame( array( '', array(), 0 ), array( $state['error'], $state['list'], $state['mismatches'] ), 'MySQL to PostgreSQL' );
		$this->assertSame( count( $keys ) + 2, $this->pgCount( 'nfields_definitions' ) );

		foreach ( BackendCopyJob::tables() as $table ) {
			$my->execute( 'DELETE FROM ' . $my->table( $table ) );
		}
		$state = $this->runJob( $job, BackendCopyJob::TO_MYSQL );
		$this->assertSame( array( '', array(), 0 ), array( $state['error'], $state['list'], $state['mismatches'] ), 'PostgreSQL to MySQL' );
		$this->assertSame( $before, $this->allRows() );
	}

	/**
	 * Run the copy job to the end, two rows a batch.
	 *
	 * @param BackendCopyJob $job       Job.
	 * @param string         $direction Direction.
	 * @return array<string,mixed>
	 */
	private function runJob( BackendCopyJob $job, string $direction ): array {
		$state = $job->init(
			array(
				'direction' => $direction,
				'chunk'     => 2,
			)
		);
		for ( $i = 0; $i < 5000 && ! $state['done']; $i++ ) {
			$state = json_decode( (string) wp_json_encode( $job->step( $state ) ), true );
		}
		$this->assertTrue( $state['done'], 'The copy job never finished.' );
		return $state;
	}

	/**
	 * Every table the copy job moves, on MySQL, in key order.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function allRows(): array {
		$out = array();
		foreach ( BackendCopyJob::tables() as $table ) {
			$spec = TableSpec::find( $table );
			$this->assertNotNull( $spec );
			$out[ $table ] = $this->mysql->select( 'SELECT * FROM ' . $this->mysql->table( $table ) . ' ORDER BY ' . implode( ', ', $spec->key ) );
		}
		return $out;
	}

	/**
	 * Copy every keyed table, three rows a batch so the keyset cursor crosses batches.
	 *
	 * @param NFields\Backend\BackendInterface $from Source.
	 * @param NFields\Backend\BackendInterface $to   Target.
	 */
	private function copyAll( NFields\Backend\BackendInterface $from, NFields\Backend\BackendInterface $to ): void {
		$copier = new TableCopier( $from, $to );
		foreach ( TableSpec::keyed() as $spec ) {
			$cursor = null;
			for ( $i = 0; $i < 1000; $i++ ) {
				$batch  = $copier->copy( $spec, $cursor, 3 );
				$cursor = $batch['cursor'];
				if ( $batch['done'] ) {
					break;
				}
			}
			$this->assertLessThan( 1000, $i, "{$spec->table} never finished" );
		}
	}

	private function seed(): void {
		$add   = function ( string $table, array $row ): void {
			$this->mysql->execute(
				'INSERT INTO ' . $this->mysql->table( $table ) . ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $row ), '?' ) ) . ')',
				array_values( $row )
			);
		};
		$value = static fn( int $type, int $object_id, int $field, int $row, int $position, $v ): array => array(
			'object_type' => $type,
			'object_id'   => $object_id,
			'field_id'    => $field,
			'row_id'      => $row,
			'position'    => $position,
			'value'       => $v,
		);
		// Ints: several objects, fields, Series rows and positions, so the five-column cursor moves on every column.
		foreach ( array( 1, 2 ) as $type ) {
			foreach ( array( 10, 11 ) as $object ) {
				foreach ( array( 0, 7 ) as $row ) {
					foreach ( array( 0, 1, 2 ) as $position ) {
						$add( 'nfields_int', $value( $type, $object, 3, $row, $position, $type * 1000 + $object * 10 + $row + $position ) );
					}
				}
			}
		}
		$add( 'nfields_int', $value( 1, 12, 3, 0, 0, '9007199254740993' ) );
		$add( 'nfields_int', $value( 1, 12, 4, 0, 0, '-9223372036854775808' ) );
		foreach ( array( '12.5000000000', '-0.0000000001', '99999999999999.9999999999', '0.0000000000' ) as $i => $v ) {
			$add( 'nfields_dec', $value( 1, 20 + $i, 5, 0, 0, $v ) );
		}
		foreach ( array( '2026-12-26 13:45:00', '1970-01-01 00:00:00', '2038-01-19 03:14:08' ) as $i => $v ) {
			$add( 'nfields_date', $value( 1, 30 + $i, 6, 0, 0, $v ) );
		}
		foreach ( array( 'Ünïcödé — ✓ 日本語', "quote ' and \\ backslash", str_repeat( 'x', 190 ) . 'é', '', '   leading and trailing   ' ) as $i => $v ) {
			$add( 'nfields_str', $value( 1, 40 + $i, 7, 0, 0, $v ) );
		}
		$add( 'nfields_text', $value( 1, 50, 8, 0, 0, str_repeat( "Line with ✓ and \"quotes\"\n", 3000 ) ) );
		$add( 'nfields_text', $value( 1, 51, 8, 0, 0, "tab\tand\r\nwindows newline" ) );
		foreach ( array( '{"b":1,"a":[1,2,{"z":null,"y":"é"}]}', '"plain"', '[]', '{"n":1.50,"big":12345678901234567890}' ) as $i => $v ) {
			$add( 'nfields_json', $value( 1, 60 + $i, 9, 0, 0, $v ) );
		}
		$add(
			'nfields_archive',
			array(
				'object_type' => 1,
				'object_id'   => 70,
				'parent_id'   => 69,
				'snapshot'    => '{"field_x":"before ✓"}',
			)
		);
		$add(
			'nfields_definitions',
			array(
				'kind'       => 'collection',
				'def_key'    => 'group_copy_test',
				'active'     => 1,
				'settings'   => '{"title":"Copy ✓","b":1,"a":2}',
				'updated'    => '2026-12-26 10:00:00',
				'updated_by' => 3,
			)
		);
		$add(
			'nfields_definitions',
			array(
				'kind'       => 'post_type',
				'def_key'    => 'event',
				'active'     => 0,
				'settings'   => '{}',
				'updated'    => '2026-12-25 09:30:15',
				'updated_by' => 0,
			)
		);
	}

	/**
	 * Every keyed table on MySQL, rows in key order, values as strings.
	 *
	 * @return array<string,array<int,array<string,string>>>
	 */
	private function snapshot(): array {
		$out = array();
		foreach ( TableSpec::keyed() as $spec ) {
			$rows                = $this->mysql->select( 'SELECT * FROM ' . $this->mysql->table( $spec->table ) . ' ORDER BY ' . implode( ', ', $spec->key ) );
			$out[ $spec->table ] = array_map( static fn( array $r ): array => array_map( 'strval', $r ), $rows );
		}
		return $out;
	}

	private function pgCount( string $table ): int {
		return (int) $this->admin->query( 'SELECT COUNT(*) FROM ' . self::SCHEMA . '.' . $table )->fetchColumn();
	}

	private function clearMysql(): void {
		foreach ( array_merge( TableSpec::keyed(), TableSpec::structural() ) as $spec ) {
			$this->mysql->execute( 'DELETE FROM ' . $this->mysql->table( $spec->table ) );
		}
	}
}
