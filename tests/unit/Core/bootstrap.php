<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite and NF.
 *
 * @package NF
 */

$nfields_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $nfields_tests_dir ) {
	$nfields_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $nfields_tests_dir . '/includes/functions.php' ) ) {
	echo "WordPress test suite not found in {$nfields_tests_dir}. Run bin/install-wp-tests.sh first.\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	exit( 1 );
}

if ( ! getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) && ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 3 ) . '/vendor/yoast/phpunit-polyfills' );
}

require_once $nfields_tests_dir . '/includes/functions.php';

// WordPress treats an unset environment as production, where NF locks its definition editors.
if ( ! defined( 'WP_ENVIRONMENT_TYPE' ) ) {
	define( 'WP_ENVIRONMENT_TYPE', 'local' );
}

// Timber 2 is not a Composer dependency (2.4+ needs PHP 8.2); CI installs it apart and points here.
$nfields_timber_autoload = getenv( 'NFIELDS_TIMBER_AUTOLOAD' );
if ( $nfields_timber_autoload && file_exists( $nfields_timber_autoload ) ) {
	require_once $nfields_timber_autoload;
}

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 3 ) . '/normalized-fields.php';
	}
);

require $nfields_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/CleanDefinitionsHook.php';

/*
 * Each test runs in one transaction that is rolled back at the end. MySQL ends an open transaction when another starts,
 * so a definitions write (DefinitionStore, through MysqlBackend::transaction) or a grouped save (Store::together()) would
 * commit what the test wrote before it, and the clean-up after it would be rolled back. Inside the tests, those transactions are savepoints in the test's
 * transaction instead. Other NF transactions are left as they are.
 */
add_filter(
	'query',
	static function ( $sql ) {
		static $open = null, $committed = false;
		if ( 'START TRANSACTION' === $sql ) {
			$trace     = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$open      = in_array( 'NFields\\Definitions\\DefinitionStore', array_column( $trace, 'class' ), true ) || in_array( 'sendPostponed', array_column( $trace, 'function' ), true );
			$committed = false;
			return $open ? 'SAVEPOINT nfields_test_tx' : $sql;
		}
		if ( null !== $open && ( 'COMMIT' === $sql || 'ROLLBACK' === $sql ) ) {
			$savepoint = $open && ! $committed;
			$open      = null;
			if ( $savepoint ) {
				return 'COMMIT' === $sql ? 'RELEASE SAVEPOINT nfields_test_tx' : 'ROLLBACK TO SAVEPOINT nfields_test_tx';
			}
			return $sql;
		}
		// DDL on a real table commits the open transaction and with it the savepoint, as it would in production.
		if ( $open && preg_match( '/^\\s*(CREATE|ALTER|DROP|TRUNCATE|RENAME)\\s/i', $sql ) && ! preg_match( '/^\\s*(CREATE|DROP)\\s+TEMPORARY\\s/i', $sql ) ) {
			$committed = true;
		}
		return $sql;
	},
	100 // After the test case turns CREATE TABLE into CREATE TEMPORARY TABLE.
);
