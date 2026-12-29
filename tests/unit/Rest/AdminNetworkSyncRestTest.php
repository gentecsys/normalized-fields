<?php
/**
 * Tests for the network sync REST routes.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\NetworkSync;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Rest\AdminNetworkSyncController;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * Route tests.
 */
class AdminNetworkSyncRestTest extends WP_UnitTestCase {

	/**
	 * Register the routes on a fresh server.
	 */
	public function set_up(): void {
		parent::set_up();
		// An earlier test may have dropped the NF tables (DDL is not rolled back); the source site needs them.
		if ( is_multisite() && ! \NFields\Install\Upgrader::isCurrent() ) {
			( new \NFields\Install\Upgrader() )->maybe_upgrade();
		}
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$make           = static fn(): Bundle => new Bundle( new PostTypeRegistry(), new TaxonomyRegistry(), new OptionsPageRegistry() );
		( new AdminNetworkSyncController( $make(), new NetworkSync( $make ) ) )->register();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route under nfields/v1/admin/network-sync.
	 * @param array<string,mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/network-sync' . $route );
		$request->set_body_params( $body );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Make the current user a network administrator.
	 */
	private function become_super_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
	}

	/**
	 * Skip on a single site.
	 */
	private function need_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
	}

	/**
	 * A single site answers 401 or 403: the routes are for a network.
	 */
	public function test_single_site_is_refused(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site check.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertContains( $this->call( 'GET', '' )->get_status(), array( 401, 403 ) );
	}

	/**
	 * A site administrator who is not a network administrator is refused.
	 */
	public function test_site_admin_is_refused(): void {
		$this->need_multisite();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertContains( $this->call( 'GET', '' )->get_status(), array( 401, 403 ) );
		$body = array(
			'selection' => array( 'post_types' => array( 'x' ) ),
			'sites'     => array( 2 ),
		);
		$this->assertContains( $this->call( 'POST', '/push', $body )->get_status(), array( 401, 403 ) );
	}

	/**
	 * The overview lists stored items and the other sites, with their schema state, and never caches.
	 */
	public function test_overview_lists_items_and_sites(): void {
		$this->need_multisite();
		$this->become_super_admin();
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_rest',
				'singular' => 'Rest',
				'plural'   => 'Rests',
			)
		);
		$other = self::factory()->blog->create();
		$data  = $this->call( 'GET', '' );
		$this->assertSame( 200, $data->get_status() );
		$this->assertSame( 'private, no-store', $data->get_headers()['Cache-Control'] );
		$body = $data->get_data();
		$this->assertSame( get_current_blog_id(), $body['source']['id'] );
		$this->assertContains( 'nfields_sync_rest', array_column( $body['items'], 'key' ) );
		$ids = array_column( $body['sites'], 'id' );
		$this->assertContains( $other, $ids );
		$this->assertNotContains( get_current_blog_id(), $ids );
		$this->assertArrayHasKey( 'current', $body['sites'][0] );
	}

	/**
	 * An empty choice is refused, and an empty list for a kind does not mean every item of the kind.
	 */
	public function test_empty_selection_is_refused(): void {
		$this->need_multisite();
		$this->become_super_admin();
		$this->assertSame( 400, $this->call( 'POST', '/preview', array( 'sites' => array( 2 ) ) )->get_status() );
		$response = $this->call(
			'POST',
			'/push',
			array(
				'selection' => array( 'post_types' => array() ),
				'sites'     => array( 2 ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'nfields_selection_required', $response->as_error()->get_error_code() );
	}

	/**
	 * No site chosen and a bad conflict choice are refused.
	 */
	public function test_sites_and_conflict_are_checked(): void {
		$this->need_multisite();
		$this->become_super_admin();
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_rest2',
				'singular' => 'Rest',
				'plural'   => 'Rests',
			)
		);
		$selection = array( 'post_types' => array( 'nfields_sync_rest2' ) );
		$this->assertSame( 'nfields_sync_no_sites', $this->call( 'POST', '/preview', array( 'selection' => $selection ) )->as_error()->get_error_code() );
		$this->assertSame(
			'nfields_sync_bad_conflict',
			$this->call(
				'POST',
				'/push',
				array(
					'selection'   => $selection,
					'sites'       => array( 2 ),
					'on_conflict' => 'merge',
				)
			)->as_error()->get_error_code()
		);
	}

	/**
	 * Preview writes nothing; push creates the type on the other site; replace overwrites a changed copy.
	 */
	public function test_preview_then_push_then_replace(): void {
		$this->need_multisite();
		$this->become_super_admin();
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			( new \NFields\Install\Upgrader() )->maybe_upgrade();
		}
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_rest3',
				'singular' => 'Rest',
				'plural'   => 'Rests',
			)
		);
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		( new \NFields\Install\Upgrader() )->maybe_upgrade();
		restore_current_blog();
		$body = array(
			'selection' => array( 'post_types' => array( 'nfields_sync_rest3' ) ),
			'sites'     => array( $other ),
		);

		$preview = $this->call( 'POST', '/preview', $body )->get_data()['reports'][0];
		$this->assertSame( 'dry_run', $preview['status'] );
		switch_to_blog( $other );
		$this->assertNull( ( new PostTypeRegistry() )->find( 'nfields_sync_rest3' ) );
		restore_current_blog();

		$push = $this->call( 'POST', '/push', $body )->get_data()['reports'][0];
		$this->assertSame( 'ok', $push['status'] );
		switch_to_blog( $other );
		$this->assertNotNull( ( new PostTypeRegistry() )->find( 'nfields_sync_rest3' ) );
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_rest3',
				'singular' => 'Changed',
				'plural'   => 'Changeds',
			)
		);
		restore_current_blog();

		$kept = $this->call( 'POST', '/push', $body )->get_data()['reports'][0];
		$this->assertSame( array( 'post_types:nfields_sync_rest3' ), $kept['result']['skipped'] );
		$replaced = $this->call( 'POST', '/push', $body + array( 'on_conflict' => 'replace' ) )->get_data()['reports'][0];
		$this->assertSame( 'ok', $replaced['status'] );
		switch_to_blog( $other );
		$this->assertSame( 'Rest', ( new PostTypeRegistry() )->find( 'nfields_sync_rest3' )['singular'] );
		restore_current_blog();
	}
}
