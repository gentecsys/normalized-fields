<?php
/**
 * Differential check of the compiler on PostgreSQL (WP 5.5d).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,Universal.Files.SeparateFunctionsFromOO,Universal.NamingConventions.NoReservedKeywordParameterNames,WordPress.WP.AlternativeFunctions,WordPress.NamingConventions.PrefixAllGlobals,WordPress.WP.PostsPerPage,WordPress.PHP.NoSilencedErrors,Generic.CodeAnalysis.AssignmentInCondition -- these tests talk to a PostgreSQL server directly, outside WordPress.

use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\PgsqlBackend;
use NFields\Install\Pgsql\PgsqlMigrator;
use NFields\Query\Compiler;
use NFields\Query\Condition;
use NFields\Query\QuerySpec;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;
use PHPUnit\Framework\TestCase;

/**
 * Loads one seeded dataset into a PostgreSQL schema and runs a generated corpus of query specs through the
 * compiler (plain pages, deferred-join pages, counts). Every answer is compared with an independent evaluator
 * written in PHP that follows the contract's semantics (NULL never matches a comparison, NULLs first when
 * ascending and last when descending, ties on the object ID in the sort's direction), which is the answer
 * MySQL gives for the same statements. Needs NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and NFIELDS_PGSQL_PASSWORD.
 */
class PgsqlDifferentialTest extends TestCase {

	private const SCHEMA = 'nfields_test_differential';

	private const PIVOT = 11;

	private const SLOTS = array(
		'i1' => array(
			'name'  => 'rank',
			'table' => DataTable::Int,
		),
		'n1' => array(
			'name'  => 'price',
			'table' => DataTable::Dec,
		),
		't1' => array(
			'name'  => 'starts',
			'table' => DataTable::Date,
		),
	);

	private const FIELD_COLUMN = array(
		'rank'   => 'i1',
		'price'  => 'n1',
		'starts' => 't1',
	);

	private PgsqlBackend $db;

	private ?PDO $pdo = null;

	/** @var array<int,array<string,mixed>> Fixture rows keyed by object ID. */
	private array $rows = array();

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

		$this->rows = $this->dataset();
		foreach ( $this->rows as $id => $r ) {
			$this->db->execute(
				'INSERT INTO ' . $this->db->table( 'nfields_pivot' ) . ' (pivot_id, object_id, status, published, i1, n1, t1) VALUES (?, ?, ?, ?, ?, ?, ?)',
				array( self::PIVOT, $id, $r['status'], $r['published'], $r['i1'], $r['n1'], $r['t1'] )
			);
		}
	}

	protected function tearDown(): void {
		$this->pdo?->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
	}

	/**
	 * A deterministic dataset with many ties and NULLs: 150 objects, 6 published days, 5 ranks, 12 prices.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function dataset(): array {
		$rows   = array();
		$prices = array( '0', '4.5', '10', '10.5', '19.99', '25', '49.5', '50', '75.25', '99', '120', '999.99' );
		for ( $i = 1; $i <= 150; $i++ ) {
			$id          = 1000 + $i * 3;
			$rows[ $id ] = array(
				'status'    => 0 === $i % 9 ? 2 : 1,
				'published' => sprintf( '2026-02-%02d 10:00:00', 1 + ( $i * 7 ) % 6 ),
				'i1'        => 0 === $i % 11 ? null : ( $i * 3 ) % 5,
				'n1'        => 0 === $i % 7 ? null : $prices[ ( $i * 5 ) % 12 ],
				't1'        => 0 === $i % 13 ? null : sprintf( '2026-%02d-%02d %02d:00:00', 1 + ( $i * 3 ) % 5, 1 + ( $i * 11 ) % 28, ( $i * 7 ) % 24 ),
			);
		}
		return $rows;
	}

	/**
	 * The corpus: [ conditions, orders, limit, offset ].
	 *
	 * @return array<string,array{0:Condition[],1:array<int,array{0:string,1:string}>,2:int,3:int}>
	 */
	public static function corpus(): array {
		$c = array(
			'no filter, default order'     => array( array(), array(), 0, 0 ),
			'default order, page 2'        => array( array(), array(), 10, 10 ),
			'int equals'                   => array( array( new Condition( 'rank', '=', 3 ) ), array(), 0, 0 ),
			'int not equals'               => array( array( new Condition( 'rank', '!=', 3 ) ), array( array( 'rank', 'ASC' ) ), 0, 0 ),
			'int in'                       => array( array( new Condition( 'rank', 'in', array( 1, 4 ) ) ), array( array( 'price', 'DESC' ) ), 0, 0 ),
			'int not in'                   => array( array( new Condition( 'rank', 'not_in', array( 0, 2 ) ) ), array( array( 'price', 'ASC' ) ), 0, 0 ),
			'int range'                    => array( array( new Condition( 'rank', '>=', 2 ), new Condition( 'rank', '<', 4 ) ), array( array( 'starts', 'DESC' ) ), 0, 0 ),
			'dec less than'                => array( array( new Condition( 'price', '<', '50' ) ), array( array( 'price', 'ASC' ) ), 0, 0 ),
			'dec greater or equal'         => array( array( new Condition( 'price', '>=', '49.5' ) ), array( array( 'price', 'DESC' ) ), 0, 0 ),
			'dec between'                  => array( array( new Condition( 'price', 'between', array( '10', '75.25' ) ) ), array( array( 'starts', 'ASC' ) ), 0, 0 ),
			'dec in'                       => array( array( new Condition( 'price', 'in', array( '10.5', '99', '0' ) ) ), array(), 0, 0 ),
			'null price'                   => array( array( new Condition( 'price', 'null' ) ), array(), 0, 0 ),
			'not null starts'              => array( array( new Condition( 'starts', 'not_null' ) ), array( array( 'starts', 'ASC' ) ), 0, 0 ),
			'date after'                   => array( array( new Condition( 'starts', '>', '2026-03-01 00:00:00' ) ), array( array( 'starts', 'DESC' ) ), 0, 0 ),
			'date between days'            => array( array( new Condition( 'starts', 'between', array( '20260201', '20260331' ) ) ), array( array( 'starts', 'ASC' ) ), 0, 0 ),
			'sort nulls first ascending'   => array( array(), array( array( 'starts', 'ASC' ) ), 0, 0 ),
			'sort nulls last descending'   => array( array(), array( array( 'starts', 'DESC' ) ), 0, 0 ),
			'sort dec ties'                => array( array(), array( array( 'price', 'ASC' ) ), 25, 40 ),
			'sort int ties descending'     => array( array(), array( array( 'rank', 'DESC' ) ), 25, 40 ),
			'two filters, sorted'          => array( array( new Condition( 'rank', '=', 1 ), new Condition( 'price', '>', '10' ) ), array( array( 'price', 'DESC' ) ), 0, 0 ),
			'filters, paged'               => array( array( new Condition( 'rank', '!=', 0 ), new Condition( 'starts', 'not_null' ) ), array( array( 'starts', 'DESC' ) ), 7, 14 ),
			'empty in matches nothing'     => array( array( new Condition( 'rank', 'in', array() ) ), array(), 0, 0 ),
			'empty not in matches all'     => array( array( new Condition( 'rank', 'not_in', array() ) ), array(), 0, 0 ),
			'offset past the end'          => array( array(), array( array( 'rank', 'ASC' ) ), 10, 500 ),
		);
		return $c;
	}

	/**
	 * @dataProvider corpus
	 * @param Condition[]                              $conditions Conditions.
	 * @param array<int,array{0:string,1:string}>      $orders     Orders.
	 * @param int                                      $limit      Limit.
	 * @param int                                      $offset     Offset.
	 */
	public function test_postgresql_matches_the_reference( array $conditions, array $orders, int $limit, int $offset ): void {
		$spec     = new QuerySpec( ObjectType::Post, 'event', array(), $conditions, $orders, $limit, $offset );
		$expected = $this->reference( $conditions, $orders );
		$page     = array_slice( $expected, $offset, $limit > 0 ? $limit : null );
		if ( $offset < 500 && ! str_contains( (string) $this->dataName(), 'matches nothing' ) ) {
			$this->assertNotEmpty( $expected, 'the case must select something, or it proves nothing' );
		}

		$this->assertSame( $page, $this->ids( $spec, 5000 ), 'plain page' );
		if ( $limit > 0 ) {
			$this->assertSame( $page, $this->ids( $spec, 0 ), 'deferred-join page' );
		}
		$q = ( new Compiler( $this->db ) )->compile( $spec, self::PIVOT, self::SLOTS );
		$this->assertSame( count( $expected ), (int) $this->db->select( $q->count_sql, $q->count_params )[0]['c'], 'found rows ignore limit and offset' );
	}


	/**
	 * @return int[]
	 */
	private function ids( QuerySpec $spec, int $deferFrom ): array {
		$q = ( new Compiler( $this->db, null, $deferFrom ) )->compile( $spec, self::PIVOT, self::SLOTS );
		return array_map( static fn( array $r ): int => (int) $r['object_id'], $this->db->select( $q->sql, $q->params ) );
	}

	/**
	 * The reference evaluator: published objects that satisfy every condition, in order.
	 *
	 * @param Condition[]                         $conditions Conditions.
	 * @param array<int,array{0:string,1:string}> $orders     Orders.
	 * @return int[]
	 */
	private function reference( array $conditions, array $orders ): array {
		$ids = array();
		foreach ( $this->rows as $id => $r ) {
			if ( 1 !== $r['status'] ) {
				continue;
			}
			foreach ( $conditions as $c ) {
				if ( ! $this->satisfies( $r[ self::FIELD_COLUMN[ $c->field ] ], $c ) ) {
					continue 2;
				}
			}
			$ids[] = $id;
		}
		if ( array() === $orders ) {
			$orders = array( array( '', 'DESC' ) );
		}
		[ $field, $dir ] = $orders[0];
		$col             = '' === $field ? 'published' : self::FIELD_COLUMN[ $field ];
		$sign            = 'ASC' === $dir ? 1 : -1;
		usort(
			$ids,
			function ( int $a, int $b ) use ( $col, $sign ): int {
				$x = $this->rows[ $a ][ $col ];
				$y = $this->rows[ $b ][ $col ];
				if ( $x === $y ) {
					return $sign * ( $a <=> $b );
				}
				if ( null === $x ) {
					return -$sign; // NULLs first ascending, last descending.
				}
				if ( null === $y ) {
					return $sign;
				}
				$cmp = 'n1' === $col ? (int) round( (float) $x * 100 ) <=> (int) round( (float) $y * 100 ) : ( is_int( $x ) ? $x <=> $y : strcmp( (string) $x, (string) $y ) );
				return 0 === $cmp ? $sign * ( $a <=> $b ) : $sign * $cmp;
			}
		);
		return $ids;
	}

	/**
	 * Whether a stored value satisfies a condition (SQL semantics: NULL satisfies only `null`).
	 */
	private function satisfies( mixed $v, Condition $c ): bool {
		if ( 'null' === $c->op ) {
			return null === $v;
		}
		if ( 'not_null' === $c->op ) {
			return null !== $v;
		}
		if ( 'not_in' === $c->op && array() === (array) $c->value ) {
			return true; // An empty NOT IN restricts nothing, even for NULL.
		}
		if ( null === $v ) {
			return false;
		}
		$cmp = fn( mixed $x ): int => $this->compare( $v, $x );
		switch ( $c->op ) {
			case 'in':
				foreach ( (array) $c->value as $x ) {
					if ( 0 === $cmp( $x ) ) {
						return true;
					}
				}
				return false;
			case 'not_in':
				foreach ( (array) $c->value as $x ) {
					if ( 0 === $cmp( $x ) ) {
						return false;
					}
				}
				return true;
			case 'between':
				[ $lo, $hi ] = array_values( (array) $c->value );
				return $cmp( $lo ) >= 0 && $cmp( $hi ) <= 0;
			case '=':
				return 0 === $cmp( $c->value );
			case '!=':
				return 0 !== $cmp( $c->value );
			case '<':
				return $cmp( $c->value ) < 0;
			case '<=':
				return $cmp( $c->value ) <= 0;
			case '>':
				return $cmp( $c->value ) > 0;
			case '>=':
				return $cmp( $c->value ) >= 0;
		}
		$this->fail( 'Unknown operator ' . $c->op );
	}

	/**
	 * Compare a stored value with a condition value of the same kind.
	 */
	private function compare( mixed $stored, mixed $wanted ): int {
		if ( is_int( $stored ) ) {
			return $stored <=> (int) $wanted;
		}
		$stored = (string) $stored;
		$wanted = (string) $wanted;
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} /', $stored ) ) {
			if ( 1 === preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $wanted, $m ) ) {
				$wanted = "{$m[1]}-{$m[2]}-{$m[3]} 00:00:00";
			}
			return strcmp( $stored, $wanted );
		}
		return (int) round( (float) $stored * 100 ) <=> (int) round( (float) $wanted * 100 );
	}
}
