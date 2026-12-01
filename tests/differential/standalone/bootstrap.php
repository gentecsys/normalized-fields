<?php
/**
 * Bootstrap for the standalone differential: WordPress test suite + NF only. ACF is never loaded, so NF runs standalone.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

$nf_root      = dirname( __DIR__, 3 );
$nf_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';

if ( ! file_exists( $nf_tests_dir . '/includes/functions.php' ) ) {
	echo "Need the WordPress test suite ({$nf_tests_dir}). Run bin/install-wp-tests.sh.\n"; // phpcs:ignore WordPress.Security.EscapeOutput
	exit( 1 );
}

if ( ! getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) && ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $nf_root . '/vendor/yoast/phpunit-polyfills' );
}

require_once $nf_tests_dir . '/includes/functions.php';
require_once $nf_root . '/tests/differential/bootstrap.php';
require_once $nf_root . '/tests/differential/src/functions.php';
foreach ( array( 'Dataset', 'AcfMeta', 'AcfSchema', 'StoreWriter', 'AcfStore' ) as $nf_bench_class ) {
	require_once $nf_root . '/bench/src/' . $nf_bench_class . '.php';
}

// Timber 2 is not a Composer dependency (2.4+ needs PHP 8.2); CI installs it apart and points here.
$nf_timber_autoload = getenv( 'NF_TIMBER_AUTOLOAD' );
if ( $nf_timber_autoload && file_exists( $nf_timber_autoload ) ) {
	require_once $nf_timber_autoload;
}

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $nf_root ): void {
		require $nf_root . '/normalized-fields.php';
		// NF has no Local JSON loader here: register the bench collection the way a theme would.
		add_action(
			'acf/include_fields',
			static function () use ( $nf_root ): void {
				$group = json_decode( (string) file_get_contents( $nf_root . '/bench/acf-json/group_nfbench_events.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				if ( is_array( $group ) && function_exists( 'acf_add_local_field_group' ) ) {
					acf_add_local_field_group( $group );
				}
			}
		);
	}
);

tests_add_filter(
	'init',
	static function (): void {
		NF\Install\Schema::install();
		update_option( NF\Install\Upgrader::OPTION, NF\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( NF\Bench\Dataset::POST_TYPE, array( 'public' => true ) );
	},
	1
);

require $nf_tests_dir . '/includes/bootstrap.php';
