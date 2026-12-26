<?php
/**
 * Tests for the network sync page.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Admin\NetworkSyncPage;

/**
 * Page tests.
 */
class NetworkSyncPageTest extends WP_UnitTestCase {

	/**
	 * A single site gets no hooks.
	 */
	public function test_single_site_adds_no_hooks(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site check.' );
		}
		$page = new NetworkSyncPage();
		$page->register();
		$this->assertFalse( has_action( 'network_admin_menu', array( $page, 'addMenu' ) ) );
	}

	/**
	 * A network adds the menu and the script hook, and the page needs manage_network.
	 */
	public function test_network_adds_hooks_and_menu(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$page = new NetworkSyncPage();
		$page->register();
		$this->assertNotFalse( has_action( 'network_admin_menu', array( $page, 'addMenu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $page, 'enqueue' ) ) );
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
		set_current_screen( 'dashboard-network' );
		$page->addMenu();
		$caps = array();
		foreach ( (array) ( $submenu['settings.php'] ?? array() ) as $entry ) {
			$caps[ $entry[2] ] = $entry[1];
		}
		$this->assertSame( 'manage_network', $caps[ NetworkSyncPage::SLUG ] ?? null );
	}

	/**
	 * Other admin pages load no script.
	 */
	public function test_other_pages_load_no_script(): void {
		$page = new NetworkSyncPage();
		$page->enqueue( 'toplevel_page_nf' );
		$this->assertFalse( wp_script_is( NetworkSyncPage::HANDLE, 'enqueued' ) );
	}
}
