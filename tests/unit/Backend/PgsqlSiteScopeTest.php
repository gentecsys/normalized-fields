<?php
/**
 * Per-site scoping on PostgreSQL (WP 5.4b2).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- these tests talk to a PostgreSQL server directly.

use NF\Backend\Pgsql\ArrayBreakerStore;
use NF\Backend\Pgsql\CircuitBreaker;
use NF\Backend\Pgsql\PgsqlConfig;
use NF\Backend\Pgsql\PgsqlConnection;
use NF\Backend\PgsqlBackend;
use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionStore;
use NF\Install\Pgsql\PgsqlMigrator;
use NF\Install\Pgsql\PgsqlSchema;
use PHPUnit\Framework\TestCase;

/**
 * Needs NF_PGSQL_DSN with a role that may create roles and schemas (the CI role is a superuser). The migrated schema
 * is used through a plain role, because superusers ignore row level security.
 */
class PgsqlSiteScopeTest extends TestCase {

	private const SCHEMA = 'nf_test_scope';
	private const ROLE   = 'nf_scope_app';

	private int $site = 1;
	private ?PDO $admin = null;
	private ?PgsqlBackend $db = null;

	protected function setUp(): void {
		$dsn = getenv( 'NF_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NF_PGSQL_DSN).' );
		}
		$this->admin = new PDO( $dsn, (string) getenv( 'NF_PGSQL_USER' ), (string) getenv( 'NF_PGSQL_PASSWORD' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->admin->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
		try {
			$this->admin->exec( 'CREATE ROLE ' . self::ROLE . " LOGIN PASSWORD 'scope' NOSUPERUSER NOBYPASSRLS" );
		} catch ( PDOException $e ) {
			unset( $e ); // Exists from an earlier run.
		}
		( new PgsqlMigrator( $this->admin, self::SCHEMA ) )->run();
		$this->admin->exec( 'GRANT USAGE ON SCHEMA ' . self::SCHEMA . ' TO ' . self::ROLE );
		$this->admin->exec( 'GRANT ALL ON ALL TABLES IN SCHEMA ' . self::SCHEMA . ' TO ' . self::ROLE );
		$this->admin->exec( 'GRANT ALL ON ALL SEQUENCES IN SCHEMA ' . self::SCHEMA . ' TO ' . self::ROLE );
		preg_match( '/host=([^;]+)/', (string) $dsn, $h );
		preg_match( '/port=(\d+)/', (string) $dsn, $p );
		preg_match( '/dbname=([^;]+)/', (string) $dsn, $d );
		$config   = new PgsqlConfig( $h[1] ?? '127.0.0.1', $d[1] ?? 'nftest', self::ROLE, 'scope', (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$this->db = new PgsqlBackend( new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), fn(): int => $this->site );
	}

	protected function tearDown(): void {
		$this->admin?->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
	}

	private function addField( string $key ): void {
		$this->db->execute( "INSERT INTO nf_fields (field_key, field_name, data_table) VALUES (?, ?, 'str')", array( $key, $key ) );
	}

	public function test_every_table_has_site_id_and_a_policy(): void {
		$tables = PgsqlSchema::tables();
		$this->assertContains( 'nf_pivot', $tables );
		foreach ( $tables as $table ) {
			$row = $this->admin->query( "SELECT (SELECT count(*) FROM information_schema.columns WHERE table_schema = '" . self::SCHEMA . "' AND table_name = '$table' AND column_name = 'site_id') AS c, c.relforcerowsecurity AS f FROM pg_class c WHERE c.oid = '" . self::SCHEMA . ".$table'::regclass" )->fetch( PDO::FETCH_ASSOC );
			$this->assertSame( 1, (int) $row['c'], "$table has site_id" );
			$this->assertTrue( (bool) $row['f'], "$table forces row level security" );
		}
	}

	public function test_insert_fills_site_id_and_sites_cannot_see_each_other(): void {
		$this->site = 1;
		$this->addField( 'field_a' );
		$this->site = 2;
		$this->addField( 'field_a' ); // The same key on another site is not a conflict.
		$this->addField( 'field_b' );
		$this->assertSame( array( 'field_a', 'field_b' ), array_column( $this->db->select( 'SELECT field_key FROM nf_fields ORDER BY field_key' ), 'field_key' ) );
		$this->site = 1;
		$this->assertSame( array( 'field_a' ), array_column( $this->db->select( 'SELECT field_key FROM nf_fields ORDER BY field_key' ), 'field_key' ) );
		$this->assertSame( '1', $this->db->select( 'SELECT site_id FROM nf_fields' )[0]['site_id'] );
		$this->assertSame( 0, $this->db->execute( 'DELETE FROM nf_fields WHERE field_key = ?', array( 'field_b' ) ), 'Site 1 cannot delete a row of site 2.' );
		$this->assertSame( 0, $this->db->execute( "UPDATE nf_fields SET field_name = 'x' WHERE field_key = ?", array( 'field_b' ) ) );
	}

	public function test_definitions_store_round_trips_and_is_site_scoped(): void {
		$store    = new DefinitionStore( $this->db, fn(): bool => true );
		$settings = array( 'label' => 'Événement', 'by_id' => array( 7 => 'seven', 2 => 'two' ), 'nested' => array( 'a' => array( 'b' => array( 1, 2 ) ) ), 'empty' => array() );
		$this->site = 1;
		$this->assertTrue( $store->put( DefinitionKind::PostType, 'event', $settings, true, 3 ) );
		$this->assertSame( $settings, $store->get( DefinitionKind::PostType, 'event' )['settings'] );
		$this->assertSame( 3, $store->get( DefinitionKind::PostType, 'event' )['updated_by'] );
		$this->assertTrue( $store->put( DefinitionKind::PostType, 'draft', array( 'v' => 1 ), false ) );
		$this->assertSame( array( 'event' ), array_keys( $store->allActive()['post_type'] ) );
		$this->assertSame( array( 'draft', 'event' ), array_keys( $store->all( DefinitionKind::PostType ) ) );
		$one = $store->version();
		$this->assertNotSame( '', $one );

		$this->site = 2;
		$this->assertNull( $store->get( DefinitionKind::PostType, 'event' ), 'Site 2 does not see site 1.' );
		$this->assertSame( '', $store->version() );
		$this->assertTrue( $store->put( DefinitionKind::PostType, 'event', array( 'v' => 2 ) ), 'The same key on another site is not a conflict.' );
		$this->assertFalse( $store->delete( DefinitionKind::PostType, 'draft' ), 'Site 2 cannot delete a row of site 1.' );

		$this->site = 1;
		$this->assertSame( $settings, $store->get( DefinitionKind::PostType, 'event' )['settings'] );
		$this->assertSame( $one, $store->version() );
		$this->assertTrue( $store->delete( DefinitionKind::PostType, 'draft' ) );
		$this->assertNull( $store->get( DefinitionKind::PostType, 'draft' ) );
	}

	public function test_definitions_table_has_site_id_and_a_policy(): void {
		$row = $this->admin->query( "SELECT c.relforcerowsecurity AS f, (SELECT count(*) FROM information_schema.columns WHERE table_schema = '" . self::SCHEMA . "' AND table_name = 'nf_definitions' AND column_name = 'site_id') AS c FROM pg_class c WHERE c.oid = '" . self::SCHEMA . ".nf_definitions'::regclass" )->fetch( PDO::FETCH_ASSOC );
		$this->assertSame( 1, (int) $row['c'] );
		$this->assertTrue( (bool) $row['f'] );
	}

	public function test_upsert_conflicts_only_within_a_site(): void {
		$d   = $this->db->dialect();
		$sql = $d->upsert( 'nf_meta', array( 'meta_key' ), array( 'meta_value' ) );
		$this->assertStringContainsString( 'ON CONFLICT ("site_id", "meta_key")', $sql );
		foreach ( array( 1, 1, 2 ) as $i => $site ) {
			$this->site = $site;
			$this->db->execute( $sql, array( 'k', 'v' . $i ) );
		}
		$this->site = 1;
		$this->assertSame( 'v1', $this->db->select( "SELECT meta_value FROM nf_meta WHERE meta_key = 'k'" )[0]['meta_value'] );
		$this->site = 2;
		$this->assertSame( 'v2', $this->db->select( "SELECT meta_value FROM nf_meta WHERE meta_key = 'k'" )[0]['meta_value'] );
	}

	public function test_a_site_cannot_write_another_sites_row_and_a_missing_scope_fails_closed(): void {
		$this->site = 1;
		try {
			$this->db->execute( "INSERT INTO nf_fields (site_id, field_key, field_name, data_table) VALUES (2, 'x', 'x', 'str')" );
			$this->fail( 'Writing a row of another site must be refused.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'NF database error.', $e->getMessage() );
		}
		$role = new PDO( 'pgsql:' . preg_replace( '/^pgsql:/', '', (string) getenv( 'NF_PGSQL_DSN' ) ), self::ROLE, 'scope', array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$role->exec( 'SET search_path TO ' . self::SCHEMA );
		$this->assertSame( 0, (int) $role->query( 'SELECT count(*) FROM nf_fields' )->fetchColumn(), 'No scope set: no rows.' );
	}

	public function test_scope_follows_switch_blog_inside_a_transaction_and_survives_a_rolled_back_savepoint(): void {
		$this->db->transaction(
			function (): void {
				$this->site = 1;
				$this->addField( 'one' );
				$this->site = 2;
				$this->addField( 'two' );
				try {
					$this->db->transaction(
						function (): void {
							$this->addField( 'gone' );
							throw new LogicException( 'rollback' );
						}
					);
				} catch ( LogicException $e ) {
					unset( $e );
				}
				$this->addField( 'three' ); // The scope setting was rolled back with the savepoint; it is sent again.
			}
		);
		$this->site = 2;
		$this->assertSame( array( 'three', 'two' ), array_column( $this->db->select( 'SELECT field_key FROM nf_fields ORDER BY field_key' ), 'field_key' ) );
		$this->site = 1;
		$this->assertSame( array( 'one' ), array_column( $this->db->select( 'SELECT field_key FROM nf_fields' ), 'field_key' ) );
	}

	public function test_bypassesRls_reports_a_superuser(): void {
		$super = (bool) $this->admin->query( 'SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user' )->fetchColumn();
		$this->assertSame( $super, ( new PgsqlMigrator( $this->admin, self::SCHEMA ) )->bypassesRls() );
	}

	public function test_a_network_refuses_a_role_that_ignores_row_level_security(): void {
		$role = new PDO( (string) getenv( 'NF_PGSQL_DSN' ), self::ROLE, 'scope', array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$plain = new PgsqlMigrator( $role, self::SCHEMA );
		$plain->assertScoped( true ); // A plain role is fine on a network.
		$admin = new PgsqlMigrator( $this->admin, self::SCHEMA );
		$admin->assertScoped( false ); // Any role is fine on a single site.
		if ( ! $admin->bypassesRls() ) {
			$this->markTestSkipped( 'The configured role is not a superuser.' );
		}
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'ignores row level security' );
		$admin->assertScoped( true );
	}
}

// The WordPress functions the definitions store calls, for a run outside WordPress.
// phpcs:disable
if ( ! function_exists( 'do_action' ) ) {
	function do_action( ...$a ) {}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 0;
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $v, $f = 0 ) {
		return json_encode( $v, $f );
	}
}
