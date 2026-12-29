<?php
/**
 * Tests for the admin shell.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Admin\AdminPage;

/**
 * Admin shell tests.
 */
class AdminPageTest extends WP_UnitTestCase {

	/**
	 * Register adds hooks.
	 */
	public function test_register_adds_hooks(): void {
		$page = new AdminPage();
		$page->register();
		$this->assertNotFalse( has_action( 'admin_menu', array( $page, 'addMenu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $page, 'enqueue' ) ) );
	}

	/**
	 * Menu needs manage options.
	 */
	public function test_menu_needs_manage_options(): void {
		global $menu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new AdminPage() )->addMenu();
		$found = null;
		foreach ( $menu as $entry ) {
			if ( AdminPage::SLUG === $entry[2] ) {
				$found = $entry;
			}
		}
		$this->assertNotNull( $found );
		$this->assertSame( 'manage_options', $found[1] );
	}

	/**
	 * The menu shows the short name; the page title keeps the full one.
	 *
	 * @return void
	 */
	public function test_menu_uses_short_label(): void {
		global $menu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		( new AdminPage() )->addMenu();
		$found = null;
		foreach ( $menu as $entry ) {
			if ( AdminPage::SLUG === $entry[2] ) {
				$found = $entry;
			}
		}
		$this->assertNotNull( $found );
		$this->assertSame( 'N Fields', $found[0] );
		$this->assertSame( 'Normalized Fields', $found[3] );
	}

	/**
	 * The menu icon is the SVG file, encoded the way WordPress recolours it.
	 *
	 * @return void
	 */
	public function test_menu_icon_matches_svg_file(): void {
		$file = dirname( __DIR__, 3 ) . '/admin/menu-icon.svg';
		$this->assertFileExists( $file );
		$this->assertSame(
			'data:image/svg+xml;base64,' . base64_encode( (string) file_get_contents( $file ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			AdminPage::MENU_ICON
		);
	}

	/**
	 * Other screens enqueue nothing.
	 */
	public function test_other_screens_enqueue_nothing(): void {
		( new AdminPage() )->enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( AdminPage::HANDLE, 'enqueued' ) );
	}

	/**
	 * Render prints mount point for admin.
	 */
	public function test_render_prints_mount_point_for_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new AdminPage() )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="nfields-admin-root"', $html );
		$this->assertStringContainsString( 'id="nfields-admin-nav"', $html );
		$this->assertMatchesRegularExpression( '#</div><hr class="wp-header-end" /><div id="nfields-admin-root">#', $html );
	}

	/**
	 * The heading shows the repository logo, decorative next to the plugin name.
	 *
	 * @return void
	 */
	public function test_render_prints_logo_in_heading(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new AdminPage() )->render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '#<h1 class="nfields-admin-heading"><img [^>]*src="[^"]+/admin/logo\.svg"[^>]* alt="" />Normalized Fields</h1>#', $html );
		$root = dirname( __DIR__, 3 );
		$this->assertFileEquals( $root . '/.github/logo.svg', $root . '/admin/logo.svg' );
	}

	/**
	 * In bridge mode (ACF or SCF loaded) the heading carries a "Bridge mode" badge; otherwise it does not.
	 *
	 * @return void
	 */
	public function test_render_shows_bridge_badge_only_in_bridge_mode(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new AdminPage( static fn(): bool => false ) )->render();
		$bridge = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '#Normalized Fields <span class="nfields-mode-badge">Bridge mode</span></h1>#', $bridge );
		ob_start();
		( new AdminPage( static fn(): bool => true ) )->render();
		$this->assertStringNotContainsString( 'nfields-mode-badge', (string) ob_get_clean() );
	}

	/**
	 * Render prints nothing for subscriber.
	 */
	public function test_render_prints_nothing_for_subscriber(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		( new AdminPage() )->render();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * Enqueue without build hooks notice.
	 */
	public function test_enqueue_without_build_hooks_notice(): void {
		$build = dirname( __DIR__, 3 ) . '/admin/build/index.asset.php';
		if ( is_readable( $build ) ) {
			$this->markTestSkipped( 'Build present.' );
		}
		$page = new AdminPage();
		$page->enqueue( 'toplevel_page_' . AdminPage::SLUG );
		$this->assertNotFalse( has_action( 'admin_notices', array( $page, 'missingBuildNotice' ) ) );
		$this->assertFalse( wp_script_is( AdminPage::HANDLE, 'enqueued' ) );
	}

	/**
	 * Enqueue with build loads script.
	 */
	public function test_enqueue_with_build_loads_script(): void {
		$dir   = dirname( __DIR__, 3 ) . '/admin/build/';
		$asset = $dir . 'index.asset.php';
		if ( is_readable( $asset ) ) {
			$this->markTestSkipped( 'Real build present.' );
		}
		wp_mkdir_p( $dir );
		file_put_contents( $asset, "<?php return array( 'dependencies' => array(), 'version' => 'test' );" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		try {
			( new AdminPage() )->enqueue( 'toplevel_page_' . AdminPage::SLUG );
			$this->assertTrue( wp_script_is( AdminPage::HANDLE, 'enqueued' ) );
		} finally {
			unlink( $asset ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * The script learns whether collections can be edited.
	 */
	public function test_enqueue_tells_script_whether_collections_are_editable(): void {
		$dir   = dirname( __DIR__, 3 ) . '/admin/build/';
		$asset = $dir . 'index.asset.php';
		if ( is_readable( $asset ) ) {
			$this->markTestSkipped( 'Real build present.' );
		}
		wp_mkdir_p( $dir );
		file_put_contents( $asset, "<?php return array( 'dependencies' => array(), 'version' => 'test' );" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		try {
			( new AdminPage( static fn(): bool => true ) )->enqueue( 'toplevel_page_' . AdminPage::SLUG );
			$this->assertStringContainsString( '"collectionsEditable":true', implode( '', (array) wp_scripts()->get_data( AdminPage::HANDLE, 'before' ) ) );
			$this->assertStringContainsString( '"bridge":false', implode( '', (array) wp_scripts()->get_data( AdminPage::HANDLE, 'before' ) ) );
			$before = implode( '', (array) wp_scripts()->get_data( AdminPage::HANDLE, 'before' ) );
			$this->assertStringContainsString( '"postTypes":[', $before );
			$this->assertStringContainsString( '"value":"post"', $before );
			$this->assertStringContainsString( '"value":"administrator"', $before );
			$this->assertStringContainsString( '"comments":[{"value":"comment"', $before );
			$this->assertStringContainsString( '"userForms":[{"value":"all"', $before );
			$this->assertStringContainsString( '"optionsPages":[{"value":"acf-options"', $before );
			wp_dequeue_script( AdminPage::HANDLE );
			wp_scripts()->registered[ AdminPage::HANDLE ]->extra = array();
			wp_deregister_script( AdminPage::HANDLE );
			( new AdminPage() )->enqueue( 'toplevel_page_' . AdminPage::SLUG );
			$this->assertStringContainsString( '"collectionsEditable":false', implode( '', (array) wp_scripts()->get_data( AdminPage::HANDLE, 'before' ) ) );
			$this->assertStringContainsString( '"bridge":false', implode( '', (array) wp_scripts()->get_data( AdminPage::HANDLE, 'before' ) ) );
			wp_dequeue_script( AdminPage::HANDLE );
			wp_scripts()->registered[ AdminPage::HANDLE ]->extra = array();
			wp_deregister_script( AdminPage::HANDLE );
			( new AdminPage( static fn(): bool => false ) )->enqueue( 'toplevel_page_' . AdminPage::SLUG );
			$this->assertStringContainsString( '"bridge":true', implode( '', (array) wp_scripts()->get_data( AdminPage::HANDLE, 'before' ) ) );
		} finally {
			unlink( $asset ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}
}
