<?php
/**
 * Writes queued during a real PostgreSQL outage replay on the site that queued them.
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
use NFields\Outbox\OutboxReplayer;
use NFields\Outbox\OutboxStore;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/OutboxTableBackend.php';

/**
 * Two sites of a network save the same post ID while PostgreSQL is unreachable (a backend on a closed port), so both
 * writes go to their site's outbox. Each replay must apply its entries as the site that queued them, also when it
 * runs while another site is current: on PostgreSQL the site comes from the current blog (nfields.site_id), and row level
 * security keeps the sites apart. The app connects with a plain role, as a network must (a superuser would ignore the
 * policies and hide a wrong site). In WordPress each site's outbox is its own MySQL table (the site's table prefix);
 * this test runs without WordPress or MySQL, so OutboxTableBackend keeps each site's outbox in a plain
 * PostgreSQL table named with that site's prefix, outside NF's schema.
 * Needs NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and NFIELDS_PGSQL_PASSWORD.
 */
class PgsqlOutboxReplayTest extends TestCase {

	private const SCHEMA = 'nfields_test_outbox';

	private const ROLE = 'nfields_outbox_app';

	private const QUEUE = 'nfields_test_outbox_queue';

	private ?PDO $admin = null;

	private PgsqlBackend $up;

	private PgsqlBackend $down;

	/**
	 * Outbox of each site, by blog ID.
	 *
	 * @var array<int,OutboxStore>
	 */
	private array $outbox = array();

	protected function setUp(): void {
		$dsn = getenv( 'NFIELDS_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NFIELDS_PGSQL_DSN).' );
		}
		if ( function_exists( 'wp_insert_post' ) ) {
			$this->markTestSkipped( 'Runs outside WordPress (it stands in for switch_to_blog).' );
		}
		$this->admin = new PDO( $dsn, (string) getenv( 'NFIELDS_PGSQL_USER' ), (string) getenv( 'NFIELDS_PGSQL_PASSWORD' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->dropSchemas();
		try {
			$this->admin->exec( 'CREATE ROLE ' . self::ROLE . " LOGIN PASSWORD 'outbox' NOSUPERUSER NOBYPASSRLS" );
		} catch ( PDOException $e ) {
			unset( $e ); // Exists from an earlier run.
		}
		( new PgsqlMigrator( $this->admin, self::SCHEMA ) )->run();
		$this->admin->exec( 'GRANT USAGE ON SCHEMA ' . self::SCHEMA . ' TO ' . self::ROLE );
		$this->admin->exec( 'GRANT ALL ON ALL TABLES IN SCHEMA ' . self::SCHEMA . ' TO ' . self::ROLE );
		$this->admin->exec( 'GRANT ALL ON ALL SEQUENCES IN SCHEMA ' . self::SCHEMA . ' TO ' . self::ROLE );
		$this->admin->exec( 'CREATE SCHEMA ' . self::QUEUE );
		foreach ( array( 1, 2 ) as $blog ) {
			$this->admin->exec( 'CREATE TABLE ' . self::QUEUE . '.wp' . $blog . "_nfields_outbox (outbox_id BIGSERIAL PRIMARY KEY, op TEXT NOT NULL, object_type SMALLINT NOT NULL, object_id BIGINT NOT NULL, created TIMESTAMP NOT NULL, attempts INT NOT NULL DEFAULT 0, last_error TEXT NOT NULL DEFAULT '')" );
		}
		preg_match( '/host=([^;]+)/', (string) $dsn, $h );
		preg_match( '/port=(\d+)/', (string) $dsn, $p );
		preg_match( '/dbname=([^;]+)/', (string) $dsn, $d );
		$host                     = $h[1] ?? '127.0.0.1';
		$GLOBALS['nfields_test_blog']  = 1;
		$GLOBALS['nfields_test_stack'] = array();
		$GLOBALS['nfields_test_fired'] = array();
		$site                     = static fn(): int => (int) get_current_blog_id();
		$up                       = new PgsqlConfig( $host, $d[1] ?? 'nftest', self::ROLE, 'outbox', (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$closed                   = new PgsqlConfig( $host, $d[1] ?? 'nftest', self::ROLE, 'outbox', 1, 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$this->up                 = new PgsqlBackend( new PgsqlConnection( $up, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), $site );
		$this->down               = new PgsqlBackend( new PgsqlConnection( $closed, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), $site );
		foreach ( array( 1, 2 ) as $blog ) {
			$this->outbox[ $blog ] = new OutboxStore( new OutboxTableBackend( $this->admin, self::QUEUE . '.wp' . $blog . '_' ), static fn(): bool => true );
		}
	}

	protected function tearDown(): void {
		$this->dropSchemas();
	}

	private function dropSchemas(): void {
		foreach ( array( self::SCHEMA, self::QUEUE ) as $schema ) {
			$this->admin?->exec( 'DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE' );
		}
	}

	/**
	 * Register the title field on the current site; each site has its own nfields_fields rows.
	 */
	private function fields(): FieldMap {
		$fields = new FieldMap( $this->up );
		$fields->register( 'field_t_title', 'title', DataTable::Str );
		return $fields;
	}

	public function test_each_site_replays_its_own_entries_on_its_own_site(): void {
		$fields = array();
		foreach ( array( 1, 2 ) as $blog ) {
			$GLOBALS['nfields_test_blog'] = $blog;
			$fields[ $blog ]         = $this->fields();
		}
		// PostgreSQL is unreachable: the same post ID is saved on both sites, site 2 first.
		foreach ( array( 2 => 'site two', 1 => 'site one' ) as $blog => $value ) {
			$GLOBALS['nfields_test_blog'] = $blog;
			( new Store( $this->down, $fields[ $blog ], null, $this->outbox[ $blog ] ) )->set( ObjectType::Post, 7001, 'field_t_title', $value );
			$this->assertSame( 1, $this->outbox[ $blog ]->count(), "Site {$blog}'s save was queued." );
		}
		$this->assertSame( array(), $this->values(), 'Nothing reached PostgreSQL during the outage.' );

		// The connection is back. Site 1's cron replays site 1's outbox; site 2's entry is not touched.
		$GLOBALS['nfields_test_blog'] = 1;
		$first                   = ( new OutboxReplayer( $this->up, $this->outbox[1] ) )->run( 10 );
		$this->assertSame( 1, $first['replayed'], $first['error'] );
		$this->assertSame( array( array( 1, 'site one' ) ), $this->values() );
		$this->assertSame( 1, $this->outbox[2]->count() );

		// Site 2's outbox replayed while site 1 is current (as from a network-wide runner): the entry recorded site 2.
		$second = ( new OutboxReplayer( $this->up, $this->outbox[2] ) )->run( 10 );
		$this->assertSame( 1, $second['replayed'], $second['error'] );
		$this->assertSame( 0, $second['remaining'] );
		$this->assertSame( 1, get_current_blog_id(), 'The replay restored the current site.' );
		$this->assertSame( array( array( 1, 'site one' ), array( 2, 'site two' ) ), $this->values(), 'Each value landed on the site that saved it, and neither overwrote the other.' );
		foreach ( array( 1 => 'site one', 2 => 'site two' ) as $blog => $value ) {
			$GLOBALS['nfields_test_blog'] = $blog;
			$this->assertSame( $value, ( new Store( $this->up, $fields[ $blog ] ) )->get( ObjectType::Post, 7001, 'field_t_title' ) );
		}
		$this->assertSame( array( array( 'nfields/store/changed', 1, 7001 ), array( 'nfields/store/changed', 2, 7001 ) ), $GLOBALS['nfields_test_fired'], 'Each site heard about its object, as that site.' );
	}

	/**
	 * Stored titles of post 7001 on every site, as [site_id, value], read past row level security.
	 *
	 * @return array<int,array{0:int,1:string}>
	 */
	private function values(): array {
		$rows = $this->admin->query( 'SELECT site_id, value FROM ' . self::SCHEMA . '.nfields_str WHERE object_id = 7001 ORDER BY site_id' )->fetchAll( PDO::FETCH_NUM );
		return array_map( static fn( array $r ): array => array( (int) $r[0], (string) $r[1] ), $rows );
	}
}

// phpcs:disable -- WordPress stand-ins, used only when the test runs outside WordPress.
if ( ! function_exists( 'get_option' ) ) {
	$GLOBALS['nfields_test_options'] = array();
	function get_option( $k, $d = false ) {
		return $GLOBALS['nfields_test_options'][ $k ] ?? $d;
	}
	function update_option( $k, $v, $a = null ) {
		$GLOBALS['nfields_test_options'][ $k ] = $v;
		return true;
	}
	function delete_option( $k ) {
		unset( $GLOBALS['nfields_test_options'][ $k ] );
		return true;
	}
	function do_action( $hook, ...$a ) {
		if ( 'nfields/store/changed' === $hook ) {
			$GLOBALS['nfields_test_fired'][] = array( $hook, get_current_blog_id(), (int) ( $a[1] ?? 0 ) );
		}
	}
	function apply_filters( $t, $v, ...$a ) {
		return $v;
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $v, $f = 0 ) {
			return json_encode( $v, $f );
		}
	}
	function get_post_type( $i = 0 ) {
		return 'event';
	}
	function get_current_blog_id() {
		return (int) ( $GLOBALS['nfields_test_blog'] ?? 1 );
	}
	function is_multisite() {
		return true;
	}
	function switch_to_blog( $id ) {
		$GLOBALS['nfields_test_stack'][] = get_current_blog_id();
		$GLOBALS['nfields_test_blog']    = (int) $id;
		return true;
	}
	function restore_current_blog() {
		$GLOBALS['nfields_test_blog'] = (int) array_pop( $GLOBALS['nfields_test_stack'] );
		return true;
	}
	function wp_next_scheduled( ...$a ) {
		return false;
	}
	function wp_schedule_single_event( ...$a ) {
		return true;
	}
	function wp_cache_get( ...$a ) {
		return false;
	}
	function wp_cache_set( ...$a ) {
		return true;
	}
	function wp_cache_delete( ...$a ) {
		return true;
	}
	function wp_cache_get_last_changed( ...$a ) {
		return '1';
	}
	function wp_using_ext_object_cache() {
		return false;
	}
}
