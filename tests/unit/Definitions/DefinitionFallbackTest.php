<?php
/**
 * Tests for the last-good copy of the definitions when the backend is unreachable.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Files.OneObjectStructurePerFile,Generic.CodeAnalysis.UnusedFunctionParameter,WordPress.NamingConventions.ValidVariableName,Universal.Files.SeparateFunctionsFromOO,WordPress.WP.AlternativeFunctions -- the double and the tests share one file.

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NF\Backend\Pgsql\PgsqlUnavailableException;
use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionReader;
use NF\Definitions\DefinitionSnapshot;
use NF\Definitions\DefinitionStore;
use NF\Definitions\DefinitionsNotice;
use NF\Install\Upgrader;

/**
 * A store whose reads and writes fail like a PostgreSQL outage.
 */
class NfDownStore extends DefinitionStore {

	public function __construct() {}

	public function all( DefinitionKind $kind ): array {
		throw new PgsqlUnavailableException( 'down' );
	}

	public function allActive(): array {
		throw new PgsqlUnavailableException( 'down' );
	}

	public function version(): string {
		throw new PgsqlUnavailableException( 'down' );
	}

	public function put( DefinitionKind $kind, string $key, array $settings, bool $active = true, ?int $updatedBy = null ): bool {
		return false;
	}
}

/**
 * Snapshot on success, fallback on outage, read-only while down.
 */
class DefinitionFallbackTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		DefinitionSnapshot::delete();
	}

	public function tear_down(): void {
		DefinitionReader::useStore( null );
		DefinitionSnapshot::delete();
		$this->tear_down_definitions();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		parent::tear_down();
	}

	private function seed(): void {
		$this->assertTrue( DefinitionReader::put( DefinitionKind::PostType, 'nffb_book', array( 'singular' => 'Book' ) ) );
		$this->assertTrue( DefinitionReader::put( DefinitionKind::Collection, 'group_nffb', array( 'title' => 'Fallback' ) ) );
		DefinitionReader::forget();
	}

	public function test_a_successful_read_leaves_a_private_copy(): void {
		$this->seed();
		$this->assertArrayHasKey( 'nffb_book', DefinitionReader::active( DefinitionKind::PostType ) );
		$path = DefinitionSnapshot::path();
		$this->assertFileExists( $path );
		$this->assertStringStartsWith( '<?php exit; ?>', (string) file_get_contents( $path ) );
		$this->assertFileExists( dirname( $path ) . '/.htaccess' );
		$this->assertFileExists( dirname( $path ) . '/index.php' );
		$this->assertSame( DefinitionReader::STATE_OK, DefinitionReader::state() );
	}

	public function test_outage_uses_the_copy_and_refuses_writes(): void {
		$this->seed();
		DefinitionReader::active( DefinitionKind::PostType );
		wp_cache_flush();
		DefinitionReader::useStore( new NfDownStore() );
		$this->assertArrayHasKey( 'nffb_book', DefinitionReader::active( DefinitionKind::PostType ) );
		$this->assertSame( 'Fallback', DefinitionReader::active( DefinitionKind::Collection )['group_nffb']['title'] );
		$this->assertSame( DefinitionReader::STATE_SNAPSHOT, DefinitionReader::state() );
		$this->assertArrayHasKey( 'group_nffb', DefinitionReader::all( DefinitionKind::Collection ) );
		$this->assertFalse( DefinitionReader::put( DefinitionKind::PostType, 'nffb_film', array( 'singular' => 'Film' ) ) );
		$this->assertFalse( DefinitionReader::remove( DefinitionKind::PostType, 'nffb_book' ) );
		$this->assertFalse( DefinitionReader::replace( DefinitionKind::PostType, array() ) );
		// Back up: nothing was lost or added.
		DefinitionReader::useStore( null );
		$this->assertSame( array( 'nffb_book' ), array_keys( DefinitionReader::active( DefinitionKind::PostType ) ) );
		$this->assertSame( DefinitionReader::STATE_OK, DefinitionReader::state() );
	}

	public function test_outage_without_a_copy_registers_nothing(): void {
		$this->seed();
		DefinitionSnapshot::delete();
		wp_cache_flush();
		DefinitionReader::useStore( new NfDownStore() );
		$this->assertSame( array(), DefinitionReader::active( DefinitionKind::PostType ) );
		$this->assertSame( DefinitionReader::STATE_NONE, DefinitionReader::state() );
	}

	public function test_notice_only_when_degraded_and_for_administrators(): void {
		$notice = new DefinitionsNotice();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$notice->render();
		$this->assertSame( '', ob_get_clean() );
		$this->seed();
		DefinitionReader::active( DefinitionKind::PostType );
		wp_cache_flush();
		DefinitionReader::useStore( new NfDownStore() );
		DefinitionReader::active( DefinitionKind::PostType );
		ob_start();
		$notice->render();
		$this->assertStringContainsString( 'notice-error', (string) ob_get_clean() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$notice->render();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_the_copy_is_not_written_while_the_schema_is_behind(): void {
		$this->seed();
		DefinitionReader::active( DefinitionKind::PostType );
		$before = (string) file_get_contents( DefinitionSnapshot::path() );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		DefinitionReader::forget();
		wp_cache_flush();
		DefinitionReader::active( DefinitionKind::PostType );
		$this->assertSame( $before, (string) file_get_contents( DefinitionSnapshot::path() ) );
	}
}
