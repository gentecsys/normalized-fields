<?php
/**
 * Integration scanner report.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Compat\IntegrationScanner;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/src/Compat/KnownIntegrations.php';
require_once dirname( __DIR__, 3 ) . '/src/Compat/IntegrationScanner.php';

/**
 * Suggested configuration from the active plugins.
 */
class IntegrationScannerTest extends TestCase {

	/**
	 * Detected plugins carry their cover and adapter state.
	 */
	public function test_report_lists_active_known_plugins(): void {
		$report = IntegrationScanner::report(
			array( 'wordpress-seo/wp-seo.php', 'facetwp/index.php', 'unknown/unknown.php' ),
			array( 'seo-analysis', 'facet-index' ),
			array( 'facet-index' ),
			array( 'field_a', 'field_a', 'field_b' )
		);
		$by_key = array_column( $report['plugins'], null, 'key' );
		$this->assertSame( array( 'yoast', 'facetwp' ), array_keys( $by_key ) );
		$this->assertTrue( $by_key['yoast']['enabled'] );
		$this->assertTrue( $by_key['facetwp']['available'] );
		$this->assertFalse( $by_key['facetwp']['enabled'] );
		$this->assertSame( array( 'facet-index' ), $report['suggested']['adapters_enable'] );
		$this->assertSame( array( 'field_a', 'field_b' ), $report['suggested']['mirror_fields'] );
		$this->assertFalse( $report['suggested']['shim'] );
	}

	/**
	 * A plugin that needs the ACF identity asks for the shim; one without a shipped adapter is listed as unsupported.
	 */
	public function test_shim_and_unsupported(): void {
		$report = IntegrationScanner::report( array( 'elementor-pro/elementor-pro.php', 'elasticpress/elasticpress.php' ), array(), array() );
		$this->assertTrue( $report['suggested']['shim'] );
		$this->assertSame( array( 'elasticpress' ), $report['suggested']['unsupported'] );
	}

	/**
	 * Approving removes only the named adapters from the disabled list.
	 */
	public function test_approve(): void {
		$this->assertSame( array( 'b' ), IntegrationScanner::approve( array( 'a', 'b' ), array( 'a' ) ) );
	}
}
