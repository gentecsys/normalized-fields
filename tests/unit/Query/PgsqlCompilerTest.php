<?php
/**
 * The compiler's pivot tier on PostgreSQL (WP 5.5a).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,Universal.Files.SeparateFunctionsFromOO,Universal.NamingConventions.NoReservedKeywordParameterNames,WordPress.WP.AlternativeFunctions,WordPress.NamingConventions.PrefixAllGlobals -- these tests talk to a PostgreSQL server directly, outside WordPress.

use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\PgsqlBackend;
use NFields\Install\Pgsql\PgsqlMigrator;
use NFields\Pivot\Dictionary;
use NFields\Query\Compiler;
use NFields\Query\Condition;
use NFields\Query\MaskCondition;
use NFields\Query\QuerySpec;
use NFields\Query\RowCondition;
use NFields\Storage\DataTable;
use NFields\Storage\FieldDef;
use NFields\Storage\ObjectType;
use NFields\Storage\Status;
use PHPUnit\Framework\TestCase;

/**
 * Compiles pivot-tier queries and runs them on a real PostgreSQL schema; the expected IDs are the ones the same
 * statements give on MySQL (order, NULL placement, paging, counts). Needs NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and NFIELDS_PGSQL_PASSWORD.
 */
class PgsqlCompilerTest extends TestCase {

	private const SCHEMA = 'nfields_test_compiler';

	private const PIVOT = 7;

	private const SLOTS = array(
		'i1' => array(
			'name'  => 'is_featured',
			'table' => DataTable::Int,
		),
		'n1' => array(
			'name'  => 'price',
			'table' => DataTable::Dec,
		),
		't1' => array(
			'name'  => 'start_date',
			'table' => DataTable::Date,
		),
	);

	private PgsqlBackend $db;

	private ?PDO $pdo = null;

	protected function setUp(): void {
		$dsn = getenv( 'NFIELDS_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NFIELDS_PGSQL_DSN).' );
		}
		preg_match( '/host=([^;]+)/', $dsn, $h );
		preg_match( '/port=(\d+)/', $dsn, $p );
		preg_match( '/dbname=([^;]+)/', $dsn, $d );
		$user      = (string) getenv( 'NFIELDS_PGSQL_USER' );
		$password  = (string) getenv( 'NFIELDS_PGSQL_PASSWORD' );
		$this->pdo = new PDO( $dsn, $user, $password, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
		( new PgsqlMigrator( $this->pdo, self::SCHEMA ) )->run();
		$config   = new PgsqlConfig( $h[1] ?? '127.0.0.1', $d[1] ?? 'nftest', $user, $password, (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$this->db = new PgsqlBackend( new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), fn(): int => 1 );

		// id, status, published, i1 (featured), n1 (price), t1 (start), title.
		$rows = array(
			array( 101, 1, '2026-01-05 10:00:00', 1, '10.5', '2026-03-01 09:00:00', 'Alpha' ),
			array( 102, 1, '2026-01-04 10:00:00', 0, '99', null, 'Bravo' ),
			array( 103, 1, '2026-01-03 10:00:00', 1, null, '2026-02-01 09:00:00', 'Charlie' ),
			array( 104, 2, '2026-01-02 10:00:00', 1, '5', '2026-01-01 09:00:00', 'Delta' ),
			array( 105, 1, '2026-01-01 10:00:00', null, '50', '2026-04-01 09:00:00', null ),
			array( 106, 1, '2026-01-06 10:00:00', 1, '10.5', '2026-03-01 09:00:00', 'alpha two' ),
		);
		foreach ( $rows as $r ) {
			$this->db->execute(
				'INSERT INTO ' . $this->db->table( 'nfields_pivot' ) . ' (pivot_id, object_id, status, published, i1, n1, t1, title) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
				array( self::PIVOT, $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6] )
			);
		}
	}

	protected function tearDown(): void {
		$this->pdo?->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
	}

	/**
	 * Compile a spec, run the statement and return the IDs.
	 *
	 * @param QuerySpec $spec      Query.
	 * @param int       $deferFrom Offset above which the deferred join is used.
	 * @return int[]
	 */
	private function ids( QuerySpec $spec, int $deferFrom = 5000 ): array {
		$q = ( new Compiler( $this->db, null, $deferFrom ) )->compile( $spec, self::PIVOT, self::SLOTS );
		return array_map( static fn( array $r ): int => (int) $r['object_id'], $this->db->select( $q->sql, $q->params ) );
	}

	private function total( QuerySpec $spec ): int {
		$q = ( new Compiler( $this->db ) )->compile( $spec, self::PIVOT, self::SLOTS );
		return (int) $this->db->select( $q->count_sql, $q->count_params )[0]['c'];
	}

	private function spec( array $conditions = array(), array $orders = array(), int $limit = 0, int $offset = 0, array $statuses = array() ): QuerySpec {
		return new QuerySpec( ObjectType::Post, 'event', $statuses, $conditions, $orders, $limit, $offset );
	}

	public function test_default_order_is_newest_first_published_only(): void {
		$this->assertSame( array( 106, 101, 102, 103, 105 ), $this->ids( $this->spec() ) );
	}

	public function test_statuses(): void {
		$this->assertSame( array( 106, 101, 102, 103, 104, 105 ), $this->ids( $this->spec( array(), array(), 0, 0, array( Status::Publish, Status::Draft ) ) ) );
	}

	public function test_filters_and_sort_ties_break_on_id_in_the_same_direction(): void {
		$spec = $this->spec( array( new Condition( 'is_featured', '=', true ), new Condition( 'price', '<', '50' ) ), array( array( 'price', 'DESC' ) ) );
		$this->assertSame( array( 106, 101 ), $this->ids( $spec ) );
		$this->assertSame( 2, $this->total( $spec ) );
	}

	public function test_nulls_sort_first_ascending_and_last_descending(): void {
		$this->assertSame( array( 102, 103, 101, 106, 105 ), $this->ids( $this->spec( array(), array( array( 'start_date', 'ASC' ) ) ) ) );
		$this->assertSame( array( 105, 106, 101, 103, 102 ), $this->ids( $this->spec( array(), array( array( 'start_date', 'DESC' ) ) ) ) );
	}

	public function test_null_and_not_null_and_in(): void {
		$this->assertSame( array( 103 ), $this->ids( $this->spec( array( new Condition( 'price', 'null' ) ) ) ) );
		$this->assertSame( array( 106, 101, 102, 105 ), $this->ids( $this->spec( array( new Condition( 'price', 'not_null' ) ) ) ) );
		$this->assertSame( array( 106, 101, 102 ), $this->ids( $this->spec( array( new Condition( 'price', 'in', array( '10.5', '99' ) ) ) ) ) );
	}

	public function test_between_dates(): void {
		$spec = $this->spec( array( new Condition( 'start_date', 'between', array( '20260201', '20260331' ) ) ), array( array( 'start_date', 'ASC' ) ) );
		$this->assertSame( array( 103, 101, 106 ), $this->ids( $spec ) );
	}

	public function test_limit_and_offset_and_count_ignores_them(): void {
		$spec = $this->spec( array(), array( array( 'price', 'ASC' ) ), 2, 1 );
		$this->assertSame( array( 101, 106 ), $this->ids( $spec ) );
		$this->assertSame( 5, $this->total( $spec ) );
	}

	public function test_deferred_join_gives_the_same_page(): void {
		$spec = $this->spec( array(), array( array( 'price', 'ASC' ) ), 2, 1 );
		$this->assertSame( $this->ids( $spec ), $this->ids( $spec, 0 ) );
	}

	public function test_seek_cursor(): void {
		$all = $this->ids( $this->spec( array(), array( array( 'price', 'ASC' ) ) ) );
		$q   = new QuerySpec( ObjectType::Post, 'event', array(), array(), array( array( 'price', 'ASC' ) ), 2, 0, array(), array(), array( '10.5', 101 ) );
		$this->assertSame( array( 106, 105 ), $this->ids( $q ) );
		$this->assertSame( array( 103, 101, 106, 105, 102 ), $all );
	}

	public function test_title_sort(): void {
		$ids = $this->ids( $this->spec( array(), array( array( 'title', 'ASC' ) ) ) );
		$this->assertSame( array( 105, 101, 106, 102, 103 ), $ids, 'No title first, then ties on the lower-case title by id.' );
	}

	/**
	 * Bitmask tests: any, all and none on bits 0 to 2 (bit 63 is covered by PgsqlBackendTest).
	 */
	public function test_bitmask_any_all_none(): void {
		$dict  = new Dictionary( $this->db );
		$field = 9;
		$bits  = array();
		foreach ( array( 'rock', 'jazz', 'folk' ) as $v ) {
			$bits[ $v ] = $dict->findBit( $field, $v ) ?? $dict->bit( $field, $v );
		}
		$this->assertSame( array( 0, 1, 2 ), array_values( $bits ) );
		$masks = array(
			101 => array( 'rock', 'jazz' ),
			102 => array( 'jazz' ),
			103 => array(),
			106 => array( 'folk', 'rock' ),
		);
		foreach ( $masks as $id => $vals ) {
			$m = 0;
			foreach ( $vals as $v ) {
				$m |= 1 << $bits[ $v ];
			}
			$this->db->execute( 'UPDATE ' . $this->db->table( 'nfields_pivot' ) . ' SET m1 = ? WHERE pivot_id = ? AND object_id = ?', array( $m, self::PIVOT, $id ) );
		}
		$slots = self::SLOTS + array(
			'm1' => array(
				'name'  => 'genres',
				'table' => DataTable::Str,
				'id'    => $field,
			),
		);
		$run   = function ( string $mode, array $values ) use ( $slots, $dict ): array {
			$spec = new QuerySpec( ObjectType::Post, 'event', array(), array(), array( array( 'ID', 'ASC' ) ), 0, 0, array( new MaskCondition( 'genres', $mode, $values ) ) );
			$q    = ( new Compiler( $this->db, $dict ) )->compile( $spec, self::PIVOT, $slots );
			return array_map( static fn( array $r ): int => (int) $r['object_id'], $this->db->select( $q->sql, $q->params ) );
		};
		$this->assertSame( array( 101, 102, 106 ), $run( 'any', array( 'rock', 'jazz' ) ) );
		$this->assertSame( array( 101 ), $run( 'all', array( 'rock', 'jazz' ) ) );
		$this->assertSame( array( 103, 105 ), $run( 'none', array( 'rock', 'jazz' ) ) );
	}

	/**
	 * One Series row must satisfy every condition (EXISTS on nfields_row_pivot).
	 */
	public function test_same_row_condition(): void {
		$rows = array(
			array( 1, 101, 20, '5' ),
			array( 2, 101, 90, '9' ),
			array( 3, 102, 90, '5' ),
		);
		foreach ( $rows as $r ) {
			$this->db->execute( 'INSERT INTO ' . $this->db->table( 'nfields_row_pivot' ) . ' (row_id, pivot_id, object_id, field_id, i1, n1) VALUES (?, ?, ?, ?, ?, ?)', array( $r[0], self::PIVOT, $r[1], 5, $r[2], $r[3] ) );
		}
		$rowSlots = array(
			'sessions' => array(
				'id'    => 5,
				'slots' => array(
					'i1' => array(
						'name'  => 'length',
						'table' => DataTable::Int,
						'id'    => 6,
					),
					'n1' => array(
						'name'  => 'rating',
						'table' => DataTable::Dec,
						'id'    => 7,
					),
				),
			),
		);
		$spec     = new QuerySpec( ObjectType::Post, 'event', array(), array(), array( array( 'ID', 'ASC' ) ), 0, 0, array(), array( new RowCondition( 'sessions', array( new Condition( 'length', '>', 60 ), new Condition( 'rating', '>=', '9' ) ) ) ) );
		$q        = ( new Compiler( $this->db ) )->compile( $spec, self::PIVOT, self::SLOTS, array(), $rowSlots );
		$ids      = array_map( static fn( array $r ): int => (int) $r['object_id'], $this->db->select( $q->sql, $q->params ) );
		$this->assertSame( array( 101 ), $ids );
		$this->assertSame( 1, (int) $this->db->select( $q->count_sql, $q->count_params )[0]['c'] );
	}

	/**
	 * Typed-table rows: tagline (str, field 12) on 101, 102, 106; venue (int, multi, field 11) on 101 and 102; a
	 * saved-empty marker (nfields_json, row 0) for tagline on 103.
	 */
	private function seedTyped(): void {
		$str = $this->db->table( 'nfields_str' );
		foreach ( array( array( 101, 'Éclair night' ), array( 102, 'zebra' ), array( 106, 'eclair day' ), array( 103, '50%_ off' ), array( 104, '50 x' ), array( 105, '50' ) ) as $r ) {
			$this->db->execute( "INSERT INTO {$str} (object_type, object_id, field_id, row_id, position, value) VALUES (1, ?, 12, 0, 0, ?)", array( $r[0], $r[1] ) );
		}
		$int = $this->db->table( 'nfields_int' );
		foreach ( array( array( 101, 0, 5 ), array( 101, 1, 6 ), array( 102, 0, 6 ) ) as $r ) {
			$this->db->execute( "INSERT INTO {$int} (object_type, object_id, field_id, row_id, position, value) VALUES (1, ?, 11, 0, ?, ?)", array( $r[0], $r[1], $r[2] ) );
		}
		$this->db->execute( 'INSERT INTO ' . $this->db->table( 'nfields_json' ) . " (object_type, object_id, field_id, row_id, position, value) VALUES (1, 103, 12, 0, 0, '\"\"')" );
	}

	/**
	 * @return array<string,FieldDef>
	 */
	private function typedFields(): array {
		return array(
			'venue'   => new FieldDef( 11, 'field_venue', 'venue', 0, DataTable::Int, true ),
			'tagline' => new FieldDef( 12, 'field_tagline', 'tagline', 0, DataTable::Str, false ),
		);
	}

	private function typedIds( QuerySpec $spec ): array {
		$q = ( new Compiler( $this->db ) )->compile( $spec, self::PIVOT, self::SLOTS, $this->typedFields() );
		return array_map( static fn( array $r ): int => (int) $r['object_id'], $this->db->select( $q->sql, $q->params ) );
	}

	public function test_prefix_on_a_string_field_ignores_case_and_accents(): void {
		$this->seedTyped();
		$this->assertSame( array( 106, 101 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'prefix', 'ECLAIR' ) ) ) ) );
		$this->assertSame( array( 106, 101 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'prefix', 'éc' ) ) ) ) );
		$this->assertSame( array( 103 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'prefix', '50%_' ) ) ) ), 'Wildcards in the value are literal.' );
		$this->assertSame( array( 102 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'prefix', 'zebra' ) ) ) ) );
	}

	public function test_typed_table_probes(): void {
		$this->seedTyped();
		$this->assertSame( array( 102 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', '=', 'ZEBRA' ) ) ) ), 'Equality uses the case-insensitive collation.' );
		$this->assertSame( array( 101, 102 ), $this->typedIds( $this->spec( array( new Condition( 'venue', 'in', array( 6, 7 ) ) ) ) ) );
		$this->assertSame( array( 101 ), $this->typedIds( $this->spec( array( new Condition( 'venue', '=', 5 ) ) ) ) );
		$this->assertSame( array( 106, 103, 105 ), $this->typedIds( $this->spec( array( new Condition( 'venue', 'null' ) ) ) ), 'No row at all.' );
		$this->assertSame( array( 106, 103, 105 ), $this->typedIds( $this->spec( array( new Condition( 'venue', '!=', 6 ) ) ) ), 'None of the values is 6.' );
	}

	public function test_empty_and_not_empty_read_the_saved_empty_marker(): void {
		$this->seedTyped();
		$this->assertSame( array( 103 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'empty' ) ) ) ) );
		$this->assertSame( array( 106, 101, 102, 105 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'not_empty' ) ) ) ) );
	}

	public function test_text_sort_uses_the_column_collation(): void {
		$this->seedTyped();
		$this->assertSame( array( 105, 103, 106, 101, 102 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'not_null' ) ), array( array( 'tagline', 'ASC' ) ) ) ), 'Accent and case are ignored; ties by id.' );
		$this->assertSame( array( 102, 101, 106, 103, 105 ), $this->typedIds( $this->spec( array( new Condition( 'tagline', 'not_null' ) ), array( array( 'tagline', 'DESC' ) ) ) ) );
	}

	public function test_a_postgresql_timeout_message_is_recognised(): void {
		$this->assertTrue( \NFields\Query\ColdWork::isTimeout( 'SQLSTATE[57014]: Query canceled: 7 ERROR: canceling statement due to statement timeout' ) );
		$this->assertFalse( \NFields\Query\ColdWork::isTimeout( 'syntax error' ) );
	}

	public function test_facet_counts_and_the_count_cache_run_on_postgresql(): void {
		$facets = new \NFields\Query\Facets( $this->db );
		$this->assertSame( array( 0 => 1, 1 => 4 ), $facets->fromIds( self::PIVOT, array( 101, 102, 103, 104, 105, 106 ), 'i1' ), 'Grouped by slot value; NULL slots are left out.' );

		$t = $this->db->table( 'nfields_count' );
		foreach ( array( array( 1, 'i1', 7, 3 ), array( 1, 'i1', 7, 2 ), array( 2, 'i1', 7, 9 ), array( 1, 'i1', 8, 1 ) ) as $i => $r ) {
			$this->db->execute( "INSERT INTO {$t} (pivot_id, status, dim, val, day, n) VALUES (?, ?, ?, ?, ?, ?)", array( self::PIVOT, $r[0], $r[1], $r[2], '2026-01-0' . ( $i + 1 ), $r[3] ) );
		}
		$this->assertSame( array( 7 => 5, 8 => 1 ), $facets->fromRollup( self::PIVOT, array( 1 ), 'i1' ), 'Rollup sums across days for the chosen statuses.' );

		$d = $this->db->table( 'nfields_dict' );
		$this->db->execute( "INSERT INTO {$d} (field_id, value) VALUES (?, ?)", array( 5, 'Beta' ) );
		$this->db->execute( "INSERT INTO {$d} (field_id, value) VALUES (?, ?)", array( 5, 'alpha' ) );
		$ids = array_column( $this->db->select( "SELECT dict_id, value FROM {$d} WHERE field_id = ?", array( 5 ) ), 'dict_id', 'value' );
		$out = $facets->decode( 5, 's1', array( (int) $ids['Beta'] => 2, (int) $ids['alpha'] => 2 ) );
		$this->assertSame( array( 'Beta', 'alpha' ), array_column( $out, 'value' ), 'Equal counts sort by value in PHP byte order, as on MySQL.' );

		$c   = $this->db->table( 'nfields_count_cache' );
		$sql = $this->db->dialect()->upsert( $c, array( 'cache_key' ), array( 'pivot_id', 'version', 'n', 'expires' ) );
		$this->db->execute( $sql, array( sha1( 'k' ), self::PIVOT, 1, 10, '2999-01-01 00:00:00' ) );
		$this->db->execute( $sql, array( sha1( 'k' ), self::PIVOT, 2, 12, '2999-01-01 00:00:00' ) );
		$rows = $this->db->select( "SELECT n FROM {$c} WHERE cache_key = ? AND pivot_id = ? AND version = ? AND expires > ?", array( sha1( 'k' ), self::PIVOT, 2, gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertSame( 12, (int) $rows[0]['n'], 'The upsert replaces the row for the key.' );
	}

	public function test_the_count_rollup_rebuilds_and_updates_on_postgresql(): void {
		$this->db->execute( 'UPDATE ' . $this->db->table( 'nfields_pivot' ) . ' SET m1 = ? WHERE pivot_id = ? AND object_id IN (?, ?)', array( 5, self::PIVOT, 101, 102 ) );
		$counts = new \NFields\Pivot\Counts( $this->db );
		$counts->rebuild( self::PIVOT, array( 'i1', 'm1' ) );
		$this->assertSame( 5, $counts->count( self::PIVOT, array( 1 ), '*' ), 'Total of the published rows.' );
		$this->assertSame( 6, $counts->count( self::PIVOT, array( 1, 2 ), '*' ) );
		$this->assertSame( 3, $counts->count( self::PIVOT, array( 1 ), 'i1', 1 ) );
		$this->assertSame( 1, $counts->count( self::PIVOT, array( 1 ), 'i1', 0 ) );
		$this->assertSame( 2, $counts->count( self::PIVOT, array( 1 ), 'm1', 2 ), 'One cell per set bit.' );
		$this->assertSame( 0, $counts->count( self::PIVOT, array( 1 ), 'm1', 1 ) );
		$this->assertSame( 2, $counts->count( self::PIVOT, array( 1 ), '*', 0, '2026-01-04', '2026-01-05' ), 'Day range.' );

		$counts->apply( self::PIVOT, null, array( 'status' => 1, 'published' => '2026-01-07 10:00:00', 'i1' => 1, 'm1' => 0 ), array( 'i1', 'm1' ) );
		$counts->apply( self::PIVOT, null, array( 'status' => 1, 'published' => null, 'i1' => 0, 'm1' => 0 ), array( 'i1', 'm1' ) );
		$this->assertSame( 7, $counts->count( self::PIVOT, array( 1 ), '*' ) );
		$this->assertSame( 1, $counts->count( self::PIVOT, array( 1 ), '*', 0, \NFields\Pivot\Counts::NO_DAY, \NFields\Pivot\Counts::NO_DAY ), 'A row without a date counts on the no-day bucket.' );
		$counts->apply( self::PIVOT, array( 'status' => 1, 'published' => '2026-01-07 10:00:00', 'i1' => 1, 'm1' => 0 ), array( 'status' => 1, 'published' => '2026-01-07 10:00:00', 'i1' => 0, 'm1' => 0 ), array( 'i1', 'm1' ) );
		$this->assertSame( 3, $counts->count( self::PIVOT, array( 1 ), 'i1', 1 ) );
		$this->assertSame( 3, $counts->count( self::PIVOT, array( 1 ), 'i1', 0 ) );
	}
}
