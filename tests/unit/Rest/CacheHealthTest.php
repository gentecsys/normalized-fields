<?php
/**
 * Site Health test for the visitor rate limit store.
 *
 * @package NF
 */

use NFields\Rest\CacheHealth;

/**
 * The test is registered and reports a status.
 */
class CacheHealthTest extends WP_UnitTestCase {

	/**
	 * The test is added and reports a status.
	 */
	public function test_registered_and_reports(): void {
		$tests = ( new CacheHealth() )->tests( array( 'direct' => array() ) );
		$this->assertArrayHasKey( 'nfields_rate_limit_store', $tests['direct'] );
		$result = ( new CacheHealth() )->result();
		$this->assertSame( CacheHealth::hasStore() ? 'good' : 'recommended', $result['status'] );
		$this->assertSame( 'nfields_rate_limit_store', $result['test'] );
	}
}
