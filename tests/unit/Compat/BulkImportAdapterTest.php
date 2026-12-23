<?php
/**
 * Bulk import adapter.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

use NF\Compat\BulkImportAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Detection of WP All Import and the begin / end calls.
 *
 * @covers \NF\Compat\BulkImportAdapter
 */
class BulkImportAdapterTest extends TestCase {

	public function test_inactive_without_wp_all_import(): void {
		$adapter = new BulkImportAdapter( static function (): void {}, static function (): void {}, array( 'wp-all-export/plugin.php' ) );
		$this->assertFalse( $adapter->targetActive() );
		$this->assertSame( 'bulk-import', $adapter->id() );
	}

	public function test_active_for_free_and_pro(): void {
		$noop = static function (): void {};
		$this->assertTrue( ( new BulkImportAdapter( $noop, $noop, array( 'wp-all-import/plugin.php' ) ) )->targetActive() );
		$this->assertTrue( ( new BulkImportAdapter( $noop, $noop, array( 'wp-all-import-pro/plugin.php' ) ) )->targetActive() );
	}

	public function test_start_and_finish_call_the_bulk_path(): void {
		$calls   = array();
		$adapter = new BulkImportAdapter(
			static function () use ( &$calls ): void {
				$calls[] = 'begin';
			},
			static function () use ( &$calls ): void {
				$calls[] = 'end';
			},
			array()
		);
		$adapter->start();
		$adapter->finish();
		$this->assertSame( array( 'begin', 'end' ), $calls );
	}
}
