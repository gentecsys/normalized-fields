<?php
/**
 * The definitions store on PostgreSQL (WP 4.25e).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,Universal.Files.SeparateFunctionsFromOO,Universal.NamingConventions.NoReservedKeywordParameterNames,WordPress.WP.AlternativeFunctions,WordPress.NamingConventions.PrefixAllGlobals -- talks to a PostgreSQL server directly, outside WordPress.

use NF\Backend\Pgsql\ArrayBreakerStore;
use NF\Backend\Pgsql\CircuitBreaker;
use NF\Backend\Pgsql\PgsqlConfig;
use NF\Backend\Pgsql\PgsqlConnection;
use NF\Backend\Pgsql\PgsqlUnavailableException;
use NF\Backend\PgsqlBackend;
use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionStore;
use NF\Install\Pgsql\PgsqlMigrator;
use PHPUnit\Framework\TestCase;

/**
 * A PostgreSQL-backed site reads its definitions from PostgreSQL; one site never sees another's; an unreachable server
 * raises the exception the reader turns into its last-good copy. Needs NF_PGSQL_DSN, NF_PGSQL_USER and NF_PGSQL_PASSWORD.
 */
class PgsqlDefinitionsTest extends TestCase {

	private const SCHEMA = 'nf_test_defs';

	private ?PDO $pdo = null;

	private string $host = '127.0.0.1';

	private string $dbname = 'nftest';

	private int $port = 5432;

	private string $user = '';

	private string $password = '';

	protected function setUp(): void {
		$dsn = getenv( 'NF_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NF_PGSQL_DSN).' );
		}
		preg_match( '/host=([^;]+)/', $dsn, $h );
		preg_match( '/port=(\d+)/', $dsn, $p );
		preg_match( '/dbname=([^;]+)/', $dsn, $d );
		$this->host     = $h[1] ?? $this->host;
		$this->port     = (int) ( $p[1] ?? $this->port );
		$this->dbname   = $d[1] ?? $this->dbname;
		$this->user     = (string) getenv( 'NF_PGSQL_USER' );
		$this->password = (string) getenv( 'NF_PGSQL_PASSWORD' );
		$this->pdo      = new PDO( $dsn, $this->user, $this->password, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
		( new PgsqlMigrator( $this->pdo, self::SCHEMA ) )->run();
	}

	protected function tearDown(): void {
		$this->pdo?->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
	}

	private function store( int $site, ?int $port = null ): DefinitionStore {
		$config = new PgsqlConfig( $this->host, $this->dbname, $this->user, $this->password, $port ?? $this->port, 'disable', '', 1, 2000, false, self::SCHEMA, 1 );
		$db     = new PgsqlBackend( new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), fn(): int => $site );
		return new DefinitionStore( $db, fn(): bool => true );
	}

	public function test_definitions_round_trip_on_postgresql(): void {
		$store = $this->store( 1 );
		$this->assertTrue( $store->put( DefinitionKind::PostType, 'book', array( 'singular' => 'Book' ), true, 1 ) );
		$this->assertTrue( $store->put( DefinitionKind::Collection, 'group_a', array( 'title' => 'A' ), true, 1 ) );
		$this->assertTrue( $store->put( DefinitionKind::Taxonomy, 'genre', array( 'singular' => 'Genre' ), false, 1 ) );
		$active = $store->allActive();
		$this->assertSame( array( 'book' ), array_keys( $active['post_type'] ) );
		$this->assertSame( array( 'group_a' ), array_keys( $active['collection'] ) );
		$this->assertSame( array(), $active['taxonomy'] );
		$this->assertSame( array( 'genre' ), array_keys( $store->all( DefinitionKind::Taxonomy ) ) );
		$this->assertNotSame( '', $store->version() );
	}

	public function test_one_site_never_sees_another_sites_definitions(): void {
		$one = $this->store( 1 );
		$two = $this->store( 2 );
		$one->put( DefinitionKind::PostType, 'book', array( 'singular' => 'Book' ), true, 1 );
		$two->put( DefinitionKind::PostType, 'film', array( 'singular' => 'Film' ), true, 1 );
		$this->assertSame( array( 'book' ), array_keys( $one->allActive()['post_type'] ) );
		$this->assertSame( array( 'film' ), array_keys( $two->allActive()['post_type'] ) );
		$this->assertNotSame( $one->version(), $two->version() );
		$two->delete( DefinitionKind::PostType, 'film' );
		$this->assertSame( array( 'book' ), array_keys( $one->allActive()['post_type'] ) );
	}

	public function test_unreachable_server_raises_the_outage_exception_and_writes_fail(): void {
		$up = $this->store( 1 );
		$up->put( DefinitionKind::PostType, 'book', array( 'singular' => 'Book' ), true, 1 );
		$this->assertArrayHasKey( 'book', $up->allActive()['post_type'] );
		// The same site after the server went away: nothing listens on port 1.
		$down = $this->store( 1, 1 );
		try {
			$down->allActive();
			$this->fail( 'Expected an outage exception.' );
		} catch ( PgsqlUnavailableException $e ) {
			$this->assertStringNotContainsString( 'password', strtolower( $e->getMessage() ) );
		}
		$this->assertFalse( $down->put( DefinitionKind::PostType, 'film', array( 'singular' => 'Film' ), true, 1 ) );
		// Back up: the earlier definition is intact and the failed write left nothing.
		$this->assertSame( array( 'book' ), array_keys( $up->allActive()['post_type'] ) );
	}
}

// The WordPress functions the store calls, for a run outside WordPress.
if ( ! function_exists( 'get_option' ) ) {
	$GLOBALS['nf_test_options'] = array();
	function get_option( $k, $d = false ) {
		return $GLOBALS['nf_test_options'][ $k ] ?? $d;
	}
	function update_option( $k, $v ) {
		$GLOBALS['nf_test_options'][ $k ] = $v;
		return true;
	}
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( ...$a ) {}
	}
	function apply_filters( $t, $v, ...$a ) {
		return $v;
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $v, $f = 0 ) {
			return json_encode( $v, $f );
		}
	}
	function get_current_user_id() {
		return 1;
	}
	function get_current_blog_id() {
		return 1;
	}
	function is_multisite() {
		return false;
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
