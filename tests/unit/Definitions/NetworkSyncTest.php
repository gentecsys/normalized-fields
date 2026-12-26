<?php
/**
 * Tests for pushing definitions to other sites of a network.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Admin\OptionsPageRegistry;
use NF\Definitions\Bundle;
use NF\Definitions\NetworkSync;
use NF\PostTypes\PostTypeRegistry;
use NF\Taxonomies\TaxonomyRegistry;

/**
 * NetworkSync tests.
 */
class NetworkSyncTest extends WP_UnitTestCase {

	/**
	 * Blog ids the factory ran on.
	 *
	 * @var int[]
	 */
	private array $ran = array();

	/**
	 * Service with a recording factory.
	 *
	 * @return NetworkSync
	 */
	private function sync(): NetworkSync {
		$this->ran = array();
		return new NetworkSync(
			function (): Bundle {
				$this->ran[] = get_current_blog_id();
				return new Bundle( new PostTypeRegistry(), new TaxonomyRegistry(), new OptionsPageRegistry() );
			}
		);
	}

	/**
	 * A bundle with nothing in it.
	 *
	 * @return array<string,mixed>
	 */
	private function bundle(): array {
		return array(
			'nf_schema_version' => Bundle::VERSION,
			'collections'       => array(),
		);
	}

	/**
	 * A single site refuses.
	 */
	public function test_single_site_refuses(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site check.' );
		}
		$result = $this->sync()->preview( $this->bundle(), array( 2 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'nf_sync_not_multisite', $result->get_error_code() );
	}

	/**
	 * Only a super admin may push.
	 */
	public function test_requires_network_admin(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$result = $this->sync()->push( $this->bundle(), array( 2 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'nf_sync_forbidden', $result->get_error_code() );
		$this->assertSame( array(), $this->ran );
	}

	/**
	 * No sites, the source site and a missing site never reach the factory.
	 */
	public function test_skips_source_and_missing_sites(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
		$sync = $this->sync();
		$this->assertWPError( $sync->push( $this->bundle(), array() ) );
		$reports = $sync->push( $this->bundle(), array( get_current_blog_id(), 99999 ) );
		$this->assertSame( array( 'skipped', 'skipped' ), array_column( $reports, 'status' ) );
		$this->assertSame( array(), $this->ran );
	}

	/**
	 * A site whose schema is behind is reported and not written; the blog is restored.
	 */
	public function test_site_with_old_schema_is_skipped_and_blog_restored(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
		$here  = get_current_blog_id();
		$other = self::factory()->blog->create();
		$out   = $this->sync()->push( $this->bundle(), array( $other ) );
		$this->assertSame( 'skipped', $out[0]['status'] );
		$this->assertSame( $other, $out[0]['site'] );
		$this->assertSame( $here, get_current_blog_id() );
		$this->assertSame( array(), $this->ran );
	}
}
