<?php
/**
 * Known integrations list. Pure PHP: no WordPress needed.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

declare(strict_types=1);

use NFields\Compat\KnownIntegrations;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/src/Compat/KnownIntegrations.php';

/**
 * Detection by plugin folder.
 *
 * @covers \NFields\Compat\KnownIntegrations
 */
class KnownIntegrationsTest extends TestCase {

	public function test_detects_by_folder(): void {
		$found = KnownIntegrations::detect( array( 'wordpress-seo/wp-seo.php', 'hello-dolly/hello.php' ) );
		$this->assertSame( array( 'yoast' ), array_keys( $found ) );
		$this->assertSame( 'seo-analysis', $found['yoast']['adapter'] );
	}

	public function test_no_match_for_unknown_plugins(): void {
		$this->assertSame( array(), KnownIntegrations::detect( array( 'akismet/akismet.php' ) ) );
	}

	public function test_folder_match_is_case_insensitive_and_ignores_file_name(): void {
		$found = KnownIntegrations::detect( array( 'FacetWP/index.php' ) );
		$this->assertArrayHasKey( 'facetwp', $found );
	}

	public function test_every_entry_is_well_formed(): void {
		foreach ( KnownIntegrations::all() as $key => $entry ) {
			$this->assertNotSame( '', $entry['label'], $key );
			$this->assertNotEmpty( $entry['folders'], $key );
			$this->assertNotEmpty( $entry['cover'], $key );
			$this->assertSame( array(), array_diff( $entry['cover'], array( 'meta', 'shim', 'adapter', 'mirror' ) ), $key );
			if ( in_array( 'adapter', $entry['cover'], true ) ) {
				$this->assertNotSame( '', $entry['adapter'], $key );
			}
		}
	}
}
