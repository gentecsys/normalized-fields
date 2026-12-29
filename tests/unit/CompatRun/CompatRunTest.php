<?php
/**
 * Tests for the compatibility run core.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

use NFields\Tests\Compat\PluginManifest;
use NFields\Tests\Compat\QueryLogAudit;
use NFields\Tests\Compat\ResultTable;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/compat/lib/PluginManifest.php';
require_once dirname( __DIR__, 2 ) . '/compat/lib/QueryLogAudit.php';
require_once dirname( __DIR__, 2 ) . '/compat/lib/ResultTable.php';

/**
 * Compatibility run core.
 */
final class CompatRunTest extends TestCase {

	/**
	 * The manifest lists every plugin of the design table.
	 */
	public function test_manifest_covers_design_table(): void {
		$plugins = PluginManifest::plugins();
		$this->assertCount( 32, $plugins );
		$this->assertTrue( PluginManifest::isFree( 'relevanssi' ) );
		$this->assertFalse( PluginManifest::isFree( 'facetwp' ) );
		$this->assertNotContains( 'wpml', PluginManifest::freeIds() );
	}

	/**
	 * The wp-env harness runs free plugins of the asked areas and leaves out those that need a server.
	 */
	public function test_runnable_filters_by_area_and_service(): void {
		$seo = PluginManifest::runnable( array( 'SEO' ) );
		$this->assertSame( 'wordpress-seo', $seo['yoast-seo'] );
		$this->assertArrayNotHasKey( 'relevanssi', $seo );

		$search = PluginManifest::runnable( array( 'Search and filtering' ) );
		$this->assertSame( array( 'relevanssi' ), array_keys( $search ) );
		$this->assertArrayNotHasKey( 'elasticpress', $search );
		$this->assertArrayNotHasKey( 'facetwp', $search );
	}

	/**
	 * Timber has its own reason (Composer only) and is still left out of the wp-env run.
	 */
	public function test_timber_is_composer_only_and_not_runnable(): void {
		$this->assertContains( 'timber', PluginManifest::COMPOSER_ONLY );
		$this->assertNotContains( 'timber', PluginManifest::NEEDS_SERVICE );
		$this->assertContains( 'timber', PluginManifest::notRunnable() );
		$this->assertArrayNotHasKey( 'timber', PluginManifest::runnable( array( 'Templating and debugging' ) ) );
	}

	/**
	 * The audit flags reads of NF-owned keys only.
	 */
	public function test_audit_flags_nfields_owned_key_reads_only(): void {
		$queries = array(
			"SELECT meta_value FROM wp_postmeta WHERE post_id = 4 AND meta_key = 'subtitle'",
			"SELECT meta_value FROM wp_postmeta WHERE post_id = 4 AND meta_key = '_yoast_wpseo_title'",
			"UPDATE wp_postmeta SET meta_value = 'x' WHERE meta_key = 'subtitle'",
			'SELECT * FROM wp_nfields_str WHERE field_id = 3',
		);
		$this->assertSame( array( $queries[0] ), QueryLogAudit::violations( $queries, array( 'subtitle', '_subtitle' ) ) );
	}

	/**
	 * The results table renders valid rows.
	 */
	public function test_results_table_validates_and_renders(): void {
		$t = new ResultTable();
		$t->add( 'relevanssi', '4.24', 'nfields-only', ResultTable::PASS );
		$t->add( 'relevanssi', '4.24', 'bridge-standalone', ResultTable::PASS );
		$t->add( 'elasticpress', '5.1', 'nfields-only', ResultTable::UNSUPPORTED, 'no adapter | yet' );
		$md = $t->toMarkdown();
		$this->assertStringContainsString( '| Relevanssi | 4.24 | nfields-only | pass |', $md );
		$this->assertStringContainsString( 'no adapter \\| yet', $md );
		$this->assertContains( 'relevanssi:acf-stage', $t->missingFree() );
		$this->assertContains( 'relevanssi:acf-verify', $t->missingFree() );
		$this->assertNotContains( 'relevanssi:nfields-only', $t->missingFree() );
		$this->assertNotContains( 'relevanssi:bridge-standalone', $t->missingFree() );
	}

	/**
	 * The results table refuses invalid rows.
	 *
	 * @dataProvider invalidResults
	 * @param array<int, mixed> $args Arguments for add().
	 */
	public function test_results_table_refuses_invalid( array $args ): void {
		$this->expectException( InvalidArgumentException::class );
		( new ResultTable() )->add( ...$args );
	}

	/**
	 * Invalid argument sets.
	 *
	 * @return array<string, array<int, array<int, mixed>>>
	 */
	public static function invalidResults(): array {
		return array(
			'unknown plugin'   => array( array( 'nope', '1', 'nfields-only', 'pass' ) ),
			'premium in ci'    => array( array( 'facetwp', '4', 'nfields-only', 'pass', '', true ) ),
			'bad scenario'     => array( array( 'relevanssi', '1', 'other', 'pass' ) ),
			'bad status'       => array( array( 'relevanssi', '1', 'nfields-only', 'ok' ) ),
			'no version'       => array( array( 'relevanssi', ' ', 'nfields-only', 'pass' ) ),
			'unsupported bare' => array( array( 'relevanssi', '1', 'nfields-only', 'unsupported' ) ),
		);
	}

	/**
	 * Premium plugins are the complement of the free ones and every scenario is open until a result is added.
	 */
	public function test_premium_ids_and_missing(): void {
		$premium = PluginManifest::premiumIds();
		$this->assertCount( 32, array_merge( $premium, PluginManifest::freeIds() ) );
		$this->assertContains( 'facetwp', $premium );
		$this->assertNotContains( 'relevanssi', $premium );

		$table = new ResultTable();
		$this->assertCount( count( $premium ) * count( PluginManifest::SCENARIOS ), $table->missingPremium() );
		$table->add( 'facetwp', '4.3', 'nfields-only', 'pass' );
		$this->assertNotContains( 'facetwp:nfields-only', $table->missingPremium() );
		$this->assertContains( 'facetwp:acf-stage', $table->missingPremium() );
	}
}
