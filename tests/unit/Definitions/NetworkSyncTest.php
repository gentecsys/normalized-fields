<?php
/**
 * Tests for pushing definitions to other sites of a network.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\NetworkSync;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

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
			'nfields_schema_version' => Bundle::VERSION,
			'collections'            => array(),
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
		$this->assertSame( 'nfields_sync_not_multisite', $result->get_error_code() );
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
		$this->assertSame( 'nfields_sync_forbidden', $result->get_error_code() );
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

	/**
	 * A post type the source site stores and registers is pushed to another site: the preview calls it new, the push
	 * stores it there, and the source keeps its own copy.
	 */
	public function test_push_stores_definition_on_target_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
		$here = get_current_blog_id();
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			( new \NFields\Install\Upgrader() )->maybe_upgrade();
		}
		$saved = ( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_src',
				'singular' => 'Source',
				'plural'   => 'Sources',
			)
		);
		$this->assertIsArray( $saved );
		register_post_type( 'nfields_sync_src', array( 'public' => true ) );
		$bundle = ( new Bundle( new PostTypeRegistry(), new TaxonomyRegistry(), new OptionsPageRegistry() ) )->export( array( 'post_types' => array( 'nfields_sync_src' ) ) );
		$other  = self::factory()->blog->create();
		switch_to_blog( $other );
		( new \NFields\Install\Upgrader() )->maybe_upgrade();
		restore_current_blog();

		$pre = $this->sync()->preview( $bundle, array( $other ) );
		$this->assertSame( 'dry_run', $pre[0]['status'] );
		$this->assertTrue( $pre[0]['result']['valid'] );
		$this->assertSame( 'new', $pre[0]['result']['items'][0]['status'] );
		$out = $this->sync()->push( $bundle, array( $other ) );
		$this->assertSame( 'ok', $out[0]['status'] );
		switch_to_blog( $other );
		$there = ( new PostTypeRegistry() )->find( 'nfields_sync_src' );
		restore_current_blog();
		$this->assertSame( 'Sources', $there['plural'] ?? null );
		$this->assertSame( $here, get_current_blog_id() );
		$this->assertNotNull( ( new PostTypeRegistry() )->find( 'nfields_sync_src' ) );
		unregister_post_type( 'nfields_sync_src' );
	}
}
