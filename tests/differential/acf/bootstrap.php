<?php
/**
 * Bootstrap for the real-ACF differential baseline: WordPress test suite + SCF (or ACF) + bench fixtures.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

$nfields_root      = dirname( __DIR__, 3 );
$nfields_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
$nfields_acf_main  = getenv( 'NFIELDS_ACF_PLUGIN' ) ? getenv( 'NFIELDS_ACF_PLUGIN' ) : rtrim( sys_get_temp_dir(), '/\\' ) . '/nfields-acf/secure-custom-fields/secure-custom-fields.php';

if ( ! file_exists( $nfields_tests_dir . '/includes/functions.php' ) || ! file_exists( $nfields_acf_main ) ) {
	echo "Need the WordPress test suite ({$nfields_tests_dir}) and SCF/ACF ({$nfields_acf_main}). Run bin/install-wp-tests.sh and bin/install-scf.sh.\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	exit( 1 );
}

if ( ! getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) && ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $nfields_root . '/vendor/yoast/phpunit-polyfills' );
}

require_once $nfields_tests_dir . '/includes/functions.php';
require_once $nfields_root . '/tests/differential/bootstrap.php';
require_once $nfields_root . '/tests/differential/src/functions.php';
foreach ( array( 'Dataset', 'AcfMeta', 'AcfSchema', 'StoreWriter', 'AcfStore' ) as $nfields_bench_class ) {
	require_once $nfields_root . '/bench/src/' . $nfields_bench_class . '.php';
}

// Timber 2 is not a Composer dependency (2.4+ needs PHP 8.2); CI installs it apart and points here.
$nfields_timber_autoload = getenv( 'NFIELDS_TIMBER_AUTOLOAD' );
if ( $nfields_timber_autoload && file_exists( $nfields_timber_autoload ) ) {
	require_once $nfields_timber_autoload;
}

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $nfields_acf_main, $nfields_root ): void {
		require $nfields_acf_main;
		// NF in bridge mode (WP 1.4): ACF writes are mirrored into the NF tables, which the NF-vs-ACF check reads back.
		require $nfields_root . '/normalized-fields.php';
		add_filter(
			'acf/settings/load_json',
			static function ( array $paths ) use ( $nfields_root ): array {
				$paths[] = $nfields_root . '/bench/acf-json';
				return $paths;
			}
		);
	}
);

tests_add_filter(
	'init',
	static function (): void {
		global $wpdb;
		// The test suite gives posts the same ids on every run; values a job stored for them last time must not stay.
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'nfields_' ) . '%' ) ) as $nfields_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $nfields_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		NFields\Install\Schema::install();
		// The bridge writes only when the schema version is current (normally set by the upgrade).
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
	},
	1
);

tests_add_filter(
	'init',
	static function (): void {
		register_post_type( NFields\Bench\Dataset::POST_TYPE, array( 'public' => true ) );
	},
	0
);

require $nfields_tests_dir . '/includes/bootstrap.php';
