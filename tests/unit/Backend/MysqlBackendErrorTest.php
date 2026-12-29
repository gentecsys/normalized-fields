<?php
/**
 * Database error text stays out of exceptions.
 *
 * @package NF
 */

/**
 * The backend logs the server's error and throws a generic message.
 */
class MysqlBackendErrorTest extends WP_UnitTestCase {

	/**
	 * A failing statement throws without the server's text.
	 */
	public function test_exception_hides_server_error_text(): void {
		global $wpdb;
		$backend = new \NFields\Backend\MysqlBackend();
		$ref     = new ReflectionMethod( $backend, 'check' );
		$ref->setAccessible( true );
		$wpdb->last_error = "Table 'secret_db.wp_nfields_str' doesn't exist";
		$old              = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		try {
			$ref->invoke( $backend );
			$this->fail( 'Expected an exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringNotContainsString( 'secret_db', $e->getMessage() );
		} finally {
			$wpdb->last_error = '';
			ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
	}
}
