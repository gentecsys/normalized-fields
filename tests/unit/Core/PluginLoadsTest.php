<?php
/**
 * Plugin load and activation smoke test.
 *
 * @package NF
 */

/**
 * Proves NF loads, autoloads its classes and activates under the WP test bootstrap.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	/**
	 * Constants exist and the autoloader resolves NF classes.
	 */
	public function test_plugin_loaded() {
		$this->assertTrue( defined( 'NFIELDS_VERSION' ) );
		$this->assertTrue( class_exists( 'NFields\Plugin' ) );
		$this->assertTrue( class_exists( 'NFields\Install\Activator' ) );
	}

	/**
	 * Activation runs and records the version.
	 */
	public function test_activation_stores_version() {
		delete_option( 'nfields_version' );
		NFields\Core\Requirements::activate();
		$this->assertSame( NFIELDS_VERSION, get_option( 'nfields_version' ) );
	}

	/**
	 * Activation takes the upgrade lock; DDL may have committed it (see UpgraderTest::clear_lock()).
	 */
	public function tear_down() {
		global $wpdb;
		delete_option( 'nfields_upgrade_lock' );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		parent::tear_down();
	}
}
