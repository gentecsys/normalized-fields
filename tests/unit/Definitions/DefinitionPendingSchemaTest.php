<?php
/**
 * Tests for definition reads while the PostgreSQL schema has not been created.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Files.OneObjectStructurePerFile,Generic.CodeAnalysis.UnusedFunctionParameter,WordPress.NamingConventions.ValidVariableName,Universal.Files.SeparateFunctionsFromOO -- the double and the test share one file.

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionReader;
use NF\Definitions\DefinitionStore;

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
		$this->assertFalse( \NF\Install\Upgrader::pgsqlSchemaPending() );
	}
}
