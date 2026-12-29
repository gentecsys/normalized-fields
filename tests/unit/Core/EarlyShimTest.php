<?php
/**
 * Early ACF API (D-07, WP 3.16).
 *
 * @package NF
 */

use NFields\Core\EarlyShim;

/**
 * NF stays first in the plugin lists and loads its ACF API early only when ACF and SCF are not active.
 */
class EarlyShimTest extends WP_UnitTestCase {

	/**
	 * NF's basename in this run.
	 *
	 * @var string
	 */
	private string $me;

	/**
	 * Basename.
	 */
	public function set_up() {
		parent::set_up();
		$this->me = plugin_basename( NFIELDS_FILE );
	}

	/**
	 * Load only with no ACF class and no ACF, ACF PRO or SCF among the active plugins, whatever their folder.
	 */
	public function test_should_load(): void {
		$this->assertTrue( EarlyShim::shouldLoad( array( $this->me, 'importer/importer.php' ), false ) );
		$this->assertFalse( EarlyShim::shouldLoad( array( 'importer/importer.php' ), true ), 'ACF as a must-use plugin.' );
		foreach ( array( 'advanced-custom-fields/acf.php', 'advanced-custom-fields-pro/acf.php', 'acf-pro-6/acf.php', 'secure-custom-fields/secure-custom-fields.php' ) as $acf ) {
			$this->assertFalse( EarlyShim::shouldLoad( array( $this->me, $acf ), false ), $acf );
		}
		$this->assertTrue( EarlyShim::shouldLoad( array( 'acf-extended/acf-extended.php' ), false ), 'An add-on is not ACF.' );
		$this->assertTrue( class_exists( 'ACF', false ) && defined( 'ACF::NFIELDS_SHIM' ), 'NF serves the ACF class in the test run.' );
		$this->assertFalse( EarlyShim::load(), 'Never twice.' );
	}

	/**
	 * Saving the plugin lists puts NF first; other orders are kept.
	 */
	public function test_first_in_lists(): void {
		$this->assertSame( array( $this->me, 'a/a.php', 'z/z.php' ), EarlyShim::first( array( 'a/a.php', $this->me, 'z/z.php' ) ) );
		$this->assertSame( array( 'a/a.php' ), EarlyShim::first( array( 'a/a.php' ) ), 'NF not active.' );
		$this->assertSame(
			array(
				$this->me => 2,
				'a/a.php' => 1,
			),
			EarlyShim::firstSitewide(
				array(
					'a/a.php' => 1,
					$this->me => 2,
				)
			)
		);
		$this->assertFalse( EarlyShim::first( false ) );

		EarlyShim::register();
		update_option( 'active_plugins', array( 'a/a.php', $this->me ) );
		$this->assertSame( array( $this->me, 'a/a.php' ), get_option( 'active_plugins' ) );
	}

	/**
	 * In the admin, a user who manages plugins gets NF moved first on a site that activated it earlier.
	 */
	public function test_repair_in_admin(): void {
		remove_all_filters( 'pre_update_option_active_plugins' );
		update_option( 'active_plugins', array( 'a/a.php', $this->me ) );
		EarlyShim::repair();
		$this->assertSame( array( 'a/a.php', $this->me ), get_option( 'active_plugins' ), 'No user: nothing written.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		EarlyShim::register();
		EarlyShim::repair();
		$this->assertSame( array( $this->me, 'a/a.php' ), get_option( 'active_plugins' ) );
	}
}
