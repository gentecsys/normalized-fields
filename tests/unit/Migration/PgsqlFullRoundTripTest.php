<?php
/**
 * Whole-site round trips between MySQL and PostgreSQL: the backend copy and the content package file.
 *
 * @package NF
 */

use NFields\Backend\BackendInterface;
use NFields\Backend\MysqlBackend;
use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\PgsqlBackend;
use NFields\Install\Pgsql\PgsqlMigrator;
use NFields\Install\Upgrader;
use NFields\Migration\Backend\BackendCopyJob;
use NFields\Migration\ContentExporter;
use NFields\Migration\ContentImporter;
use NFields\Migration\ContentObjects;
use NFields\Migration\ContentResolver;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\Store;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing,WordPress.DB.PreparedSQL,WordPress.DB.RestrictedClasses,WordPress.WP.AlternativeFunctions -- Fixture SQL with fixed names; the PostgreSQL side is reached with PDO.

/**
 * Values of every object type (post, term, user, comment, options page) with a Series, written on one backend, moved to
 * the other and back, and compared field by field. Needs WordPress with MySQL plus NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and
 * NFIELDS_PGSQL_PASSWORD and the pdo_pgsql extension; skipped otherwise.
 */
class PgsqlFullRoundTripTest extends WP_UnitTestCase {

	private const SCHEMA = 'nfields_test_full';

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
	 * Direct connection for schema setup.
	 *
	 * @var PDO|null
	 */
	private ?PDO $admin = null;

	/**
	 * Objects that hold values: type name => ID.
	 *
	 * @var array<string,int>
	 */
	private array $objects = array();

	/**
	 * Top-level field definitions, as the exporter and importer take them.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $defs = array(
		array(
			'key'  => 'field_rt_title',
			'name' => 'rt_title',
			'type' => 'text',
		),
		array(
			'key'  => 'field_rt_body',
			'name' => 'rt_body',
			'type' => 'textarea',
		),
		array(
			'key'  => 'field_rt_count',
			'name' => 'rt_count',
			'type' => 'number',
		),
		array(
			'key'        => 'field_rt_rows',
			'name'       => 'rt_rows',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'  => 'field_rt_rows_name',
					'name' => 'name',
					'type' => 'text',
				),
				array(
					'key'  => 'field_rt_rows_n',
					'name' => 'n',
					'type' => 'number',
				),
			),
		),
	);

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
		$this->clearMysql();
		parent::tear_down();
	}

	/**
	 * The backend copy moves every object type to PostgreSQL and back; each value reads the same on both sides.
	 */
	public function test_backend_copy_keeps_every_object_type(): void {
		$mysql  = $this->storeOn( $this->mysql, true );
		$expect = $this->seed( $mysql );

		$pair  = array( $this->mysql, $this->pgsql );
		$job   = new BackendCopyJob( static fn( string $direction ): array => BackendCopyJob::TO_MYSQL === $direction ? array_reverse( $pair ) : $pair );
		$state = $this->runJob( $job, BackendCopyJob::FROM_MYSQL );
		$this->assertSame( array( '', array(), 0 ), array( $state['error'], $state['list'], $state['mismatches'] ), 'MySQL to PostgreSQL' );
		$this->assertSame( $expect, $this->read( $this->storeOn( $this->pgsql, false ) ), 'Values read from PostgreSQL' );

		$this->clearMysql();
		$state = $this->runJob( $job, BackendCopyJob::TO_MYSQL );
		$this->assertSame( array( '', array(), 0 ), array( $state['error'], $state['list'], $state['mismatches'] ), 'PostgreSQL to MySQL' );
		$this->assertSame( $expect, $this->read( $this->storeOn( $this->mysql, false ) ), 'Values read from MySQL after the way back' );
	}

	/**
	 * The content package file written from one backend imports on the other, both ways, with the same values.
	 */
	public function test_package_file_round_trips_on_each_backend(): void {
		$mysql  = $this->storeOn( $this->mysql, true );
		$expect = $this->seed( $mysql );

		$pg     = $this->storeOn( $this->pgsql, true );
		$report = $this->importer( $pg )->import( $this->export( $mysql ) );
		$this->assertSame( 0, $report['unresolved_total'], 'Nothing unresolved importing on PostgreSQL' );
		$this->assertSame( $expect, $this->read( $pg ), 'Values on PostgreSQL after importing the MySQL file' );

		$this->clearMysql();
		$mysql  = $this->storeOn( $this->mysql, true );
		$report = $this->importer( $mysql )->import( $this->export( $pg ) );
		$this->assertSame( 0, $report['unresolved_total'], 'Nothing unresolved importing on MySQL' );
		$this->assertSame( $expect, $this->read( $mysql ), 'Values on MySQL after importing the PostgreSQL file' );
	}

	/**
	 * A store on a backend, with the test fields registered on it when asked.
	 *
	 * @param BackendInterface $db       Backend.
	 * @param bool             $register Register the test fields.
	 * @return Store
	 */
	private function storeOn( BackendInterface $db, bool $register ): Store {
		$fields = new FieldMap( $db );
		if ( $register ) {
			$fields->register( 'field_rt_title', 'rt_title', DataTable::Str );
			$fields->register( 'field_rt_body', 'rt_body', DataTable::Text );
			$fields->register( 'field_rt_count', 'rt_count', DataTable::Int );
			$rows = $fields->register( 'field_rt_rows', 'rt_rows', DataTable::Rows );
			$fields->register( 'field_rt_rows_name', 'name', DataTable::Str, false, $rows->id );
			$fields->register( 'field_rt_rows_n', 'n', DataTable::Int, false, $rows->id );
		}
		return new Store( $db, $fields );
	}

	/**
	 * Create one object of each type and write values (with awkward text and a Series) on the store.
	 *
	 * @param Store $store Store to write to.
	 * @return array<string,array<string,mixed>> What `read()` must return on any backend.
	 */
	private function seed( Store $store ): array {
		$term = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'rt term ' . wp_generate_password( 6, false ),
			)
		);

		$this->objects = array(
			'post'   => self::factory()->post->create( array( 'post_title' => 'rt post' ) ),
			'term'   => $term,
			'user'   => self::factory()->user->create( array( 'user_login' => 'rt_user_' . wp_generate_password( 6, false ) ) ),
			'option' => 0,
		);

		$this->objects['comment'] = self::factory()->comment->create( array( 'comment_post_ID' => $this->objects['post'] ) );

		$n = 0;
		foreach ( ContentExporter::TYPES as $name => $type ) {
			++$n;
			$id = $this->objects[ $name ];
			$store->set( $type, $id, 'field_rt_title', "Ünï ✓ {$name} 'quoted' \\ back" );
			$store->set( $type, $id, 'field_rt_body', str_repeat( "line {$n} \"x\"\n", 400 ) );
			$store->set( $type, $id, 'field_rt_count', 1000 + $n );
			$store->setRows(
				$type,
				$id,
				'field_rt_rows',
				array(
					array(
						'name' => 'first',
						'n'    => $n,
					),
					array(
						'name' => 'second ✓',
						'n'    => -$n,
					),
					array(
						'name' => '',
						'n'    => 0,
					),
				)
			);
		}
		$expect = $this->read( $store );
		$this->assertCount( 5, $expect );
		$this->assertCount( 3, $expect['post']['field_rt_rows'], 'The Series has its three rows.' );
		return $expect;
	}

	/**
	 * Every seeded value of every object, by object type name.
	 *
	 * @param Store $store Store to read from.
	 * @return array<string,array<string,mixed>>
	 */
	private function read( Store $store ): array {
		$out = array();
		foreach ( ContentExporter::TYPES as $name => $type ) {
			$id = $this->objects[ $name ];
			foreach ( array( 'field_rt_title', 'field_rt_body', 'field_rt_count' ) as $key ) {
				$out[ $name ][ $key ] = $store->get( $type, $id, $key );
			}
			$out[ $name ]['field_rt_rows'] = $store->getRows( $type, $id, 'field_rt_rows' );
		}
		return $out;
	}

	/**
	 * Export the objects the test created from a store into a new directory.
	 *
	 * @param Store $store Store to read from.
	 * @return string Directory.
	 */
	private function export( Store $store ): string {
		$dir = get_temp_dir() . 'nfields-rt-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$ids    = $this->objects;
		$lister = static function ( string $type, int $after, int $limit ) use ( $ids ): array {
			return array_values( array_filter( ContentObjects::list( $type, $after, max( $limit, 5000 ) ), static fn( array $o ): bool => $o['id'] === $ids[ $type ] || 'option' === $type ) );
		};
		( new ContentExporter( $store, fn(): array => $this->defs, $lister ) )->export( $dir );
		return $dir;
	}

	/**
	 * Importer on a store.
	 *
	 * @param Store $store Store to write to.
	 * @return ContentImporter
	 */
	private function importer( Store $store ): ContentImporter {
		return new ContentImporter( $store, fn(): array => $this->defs, ContentResolver::find( ... ) );
	}

	/**
	 * Run the copy job to the end, a few rows a batch, the state going through JSON between steps.
	 *
	 * @param BackendCopyJob $job       Job.
	 * @param string         $direction Direction.
	 * @return array<string,mixed>
	 */
	private function runJob( BackendCopyJob $job, string $direction ): array {
		$state = $job->init(
			array(
				'direction' => $direction,
				'chunk'     => 3,
			)
		);
		for ( $i = 0; $i < 5000 && ! $state['done']; $i++ ) {
			$state = json_decode( (string) wp_json_encode( $job->step( $state ) ), true );
		}
		$this->assertTrue( $state['done'], 'The copy job never finished.' );
		return $state;
	}

	private function clearMysql(): void {
		foreach ( BackendCopyJob::tables() as $table ) {
			$this->mysql->execute( 'DELETE FROM ' . $this->mysql->table( $table ) );
		}
	}
}
