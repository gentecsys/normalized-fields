<?php
/**
 * Tests for definition reads while the PostgreSQL schema has not been created.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Files.OneObjectStructurePerFile,Generic.CodeAnalysis.UnusedFunctionParameter,WordPress.NamingConventions.ValidVariableName,Universal.Files.SeparateFunctionsFromOO,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- the double and the test share one file; the settings come from the environment.

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;
use NFields\Definitions\DefinitionStore;

/**
 * A store that fails the test when it is used.
 */
class NfForbiddenStore extends DefinitionStore {

	public function __construct() {}

	public function all( DefinitionKind $kind ): array {
		throw new LogicException( 'The table must not be read.' );
	}

	public function allActive(): array {
		throw new LogicException( 'The table must not be read.' );
	}

	public function version(): string {
		throw new LogicException( 'The table must not be read.' );
	}
}

/**
 * With the schema pending, reads return nothing and touch no table; writes are refused.
 */
class DefinitionPendingSchemaTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
	}

	public function tear_down(): void {
		DefinitionReader::useStore( null );
		DefinitionReader::useSchemaCheck( null );
		$this->tear_down_definitions();
		parent::tear_down();
	}

	public function test_reads_touch_no_table_while_the_schema_is_pending(): void {
		DefinitionReader::useStore( new NfForbiddenStore() );
		DefinitionReader::useSchemaCheck( static fn(): bool => true );
		foreach ( DefinitionKind::cases() as $kind ) {
			$this->assertSame( array(), DefinitionReader::active( $kind ) );
			$this->assertSame( array(), DefinitionReader::all( $kind ) );
		}
		$this->assertFalse( DefinitionReader::put( DefinitionKind::PostType, 'nfpend_book', array( 'singular' => 'Book' ) ) );
		$this->assertFalse( DefinitionReader::replace( DefinitionKind::PostType, array() ) );
		DefinitionReader::refreshSnapshot();
	}

	public function test_reads_work_again_once_the_schema_exists(): void {
		DefinitionReader::useSchemaCheck( static fn(): bool => true );
		$this->assertSame( array(), DefinitionReader::active( DefinitionKind::PostType ) );
		DefinitionReader::useSchemaCheck( static fn(): bool => false );
		$this->assertTrue( DefinitionReader::put( DefinitionKind::PostType, 'nfpend_book', array( 'singular' => 'Book' ) ) );
		DefinitionReader::forget();
		$this->assertArrayHasKey( 'nfpend_book', DefinitionReader::active( DefinitionKind::PostType ) );
	}

	public function test_a_site_without_postgresql_is_never_pending(): void {
		$this->assertFalse( \NFields\Install\Upgrader::pgsqlSchemaPending() );
	}

	public function test_another_database_is_pending_until_it_is_migrated(): void {
		$upgrader = \NFields\Install\Upgrader::class;
		$names    = array( 'NFIELDS_PGSQL_HOST', 'NFIELDS_PGSQL_DBNAME', 'NFIELDS_PGSQL_USER', 'NFIELDS_PGSQL_PASSWORD' );
		try {
			putenv( 'NFIELDS_PGSQL_HOST=127.0.0.1' );
			putenv( 'NFIELDS_PGSQL_USER=nfields' );
			putenv( 'NFIELDS_PGSQL_PASSWORD=nfields' );
			$this->useDatabase( 'nfpend_a' );
			$this->assertTrue( $upgrader::pgsqlSchemaPending(), 'Never migrated' );

			// The migrator finished for database a.
			$up = new \NFields\Install\Upgrader( array(), static fn(): int => 1 );
			update_option( $upgrader::OPTION, $upgrader::SCHEMA_VERSION );
			$this->assertTrue( $up->maybe_upgrade() );
			$this->assertSame( \NFields\Backend\BackendFactory::pgsqlLocation(), get_option( $upgrader::PGSQL_LOCATION_OPTION ) );
			$this->assertFalse( $upgrader::pgsqlSchemaPending(), 'Migrated' );

			// The site now points at database b: its tables do not exist yet.
			$this->useDatabase( 'nfpend_b' );
			$this->assertNotSame( '', (string) get_option( $upgrader::PGSQL_OPTION ), 'The old schema record is still there' );
			$this->assertTrue( $upgrader::pgsqlSchemaPending(), 'Another database is pending' );
			$this->assertTrue( $up->maybe_upgrade() );
			$this->assertFalse( $upgrader::pgsqlSchemaPending(), 'Migrated in turn' );

			// A site migrated before the location was recorded: the upgrade adopts it while the schema record matches.
			delete_option( $upgrader::PGSQL_LOCATION_OPTION );
			$this->assertFalse( $up->maybe_upgrade(), 'Nothing to migrate' );
			$this->assertSame( \NFields\Backend\BackendFactory::pgsqlLocation(), get_option( $upgrader::PGSQL_LOCATION_OPTION ), 'Location adopted' );
			$this->useDatabase( 'nfpend_c' );
			$this->assertTrue( $upgrader::pgsqlSchemaPending(), 'A switch after adoption is pending' );

			// Without a recorded location, only a missing schema record says the tables are missing.
			delete_option( $upgrader::PGSQL_LOCATION_OPTION );
			$this->assertFalse( $upgrader::pgsqlSchemaPending() );
		} finally {
			foreach ( $names as $name ) {
				putenv( $name );
			}
			\NFields\Backend\BackendFactory::reset();
			delete_option( $upgrader::PGSQL_OPTION );
			delete_option( $upgrader::PGSQL_LOCATION_OPTION );
		}
	}

	public function test_only_the_upgrade_loads_while_the_schema_is_pending(): void {
		$names = array( 'NFIELDS_PGSQL_HOST', 'NFIELDS_PGSQL_DBNAME', 'NFIELDS_PGSQL_USER', 'NFIELDS_PGSQL_PASSWORD' );
		try {
			putenv( 'NFIELDS_PGSQL_HOST=127.0.0.1' );
			putenv( 'NFIELDS_PGSQL_USER=nfields' );
			putenv( 'NFIELDS_PGSQL_PASSWORD=nfields' );
			$this->useDatabase( 'nfpend_new' );
			delete_option( \NFields\Install\Upgrader::PGSQL_OPTION );
			delete_option( \NFields\Install\Upgrader::PGSQL_LOCATION_OPTION );
			$this->assertTrue( \NFields\Install\Upgrader::pgsqlSchemaPending() );

			$before = $this->callbacks();
			$loaded = did_action( 'nfields_loaded' );
			$plugin = ( new ReflectionClass( \NFields\Plugin::class ) )->newInstanceWithoutConstructor();
			$plugin->register();
			$added = array_diff_key( $this->callbacks(), $before );
			$this->assertNotEmpty( $added, 'The upgrade registers its notice and button' );
			foreach ( $added as $id => $owner ) {
				$this->assertSame( \NFields\Install\Upgrader::class, $owner, 'Only the upgrade hooks in: ' . $id );
			}
			$this->assertSame( $loaded, did_action( 'nfields_loaded' ), 'NF has not loaded' );
		} finally {
			foreach ( $names as $name ) {
				putenv( $name );
			}
			\NFields\Backend\BackendFactory::reset();
		}
	}

	/**
	 * Every hooked callback that is an object method, by hook, priority and id, with its class.
	 *
	 * @return array<string, string>
	 */
	private function callbacks(): array {
		$out = array();
		foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
			foreach ( $filter->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $id => $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && is_object( $function[0] ) ) {
						$out[ $hook . '|' . $priority . '|' . $id ] = get_class( $function[0] );
					} elseif ( $function instanceof Closure ) {
						$out[ $hook . '|' . $priority . '|' . $id ] = 'Closure';
					}
				}
			}
		}
		return $out;
	}

	private function useDatabase( string $name ): void {
		putenv( 'NFIELDS_PGSQL_DBNAME=' . $name );
		\NFields\Backend\BackendFactory::reset();
	}
}
