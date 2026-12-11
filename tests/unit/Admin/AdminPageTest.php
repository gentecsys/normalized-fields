<?php
/**
 * Tests for the admin shell.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Admin\AdminPage;

/**
 * Admin shell tests.
 */
class AdminPageTest extends WP_UnitTestCase {

	public function test_register_adds_hooks(): void {
		$page = new AdminPage();
		$page->register();
		$this->assertNotFalse( has_action( 'admin_menu', array( $page, 'addMenu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $page, 'enqueue' ) ) );
	}

	public function test_menu_needs_manage_options(): void {
		global $menu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new AdminPage() )->addMenu();
		$slugs = array_column( $menu, 2 );
		$this->assertContains( AdminPage::SLUG, $slugs );
		$this->assertSame( 'manage_options', AdminPage::CAPABILITY );
	}

	public function test_other_screens_enqueue_nothing(): void {
		( new AdminPage() )->enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( AdminPage::HANDLE, 'enqueued' ) );
	}

	public function test_render_prints_mount_point_for_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new AdminPage() )->render();
		$this->assertStringContainsString( 'id="nf-admin-root"', (string) ob_get_clean() );
	}

	public function test_render_prints_nothing_for_subscriber(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		( new AdminPage() )->render();
		$this->assertSame( '', ob_get_clean() );
	}
}
