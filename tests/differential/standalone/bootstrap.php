<?php
/**
 * Bootstrap for the standalone differential: WordPress test suite + NF only. ACF is never loaded, so NF runs standalone.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

$nfields_root      = dirname( __DIR__, 3 );
$nfields_tests_dir = getenv( 'WP_TESTS_DIR' ) ? getenv( 'WP_TESTS_DIR' ) : rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';

if ( ! file_exists( $nfields_tests_dir . '/includes/functions.php' ) ) {
	echo "Need the WordPress test suite ({$nfields_tests_dir}). Run bin/install-wp-tests.sh.\n"; // phpcs:ignore WordPress.Security.EscapeOutput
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

// NFIELDS_DIFF_PGSQL=1 keeps WordPress on MySQL but puts NF's own tables on PostgreSQL (the NFIELDS_PGSQL_* constants).
$nfields_diff_pgsql = '1' === getenv( 'NFIELDS_DIFF_PGSQL' );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $nfields_root, $nfields_diff_pgsql ): void {
		if ( $nfields_diff_pgsql ) {
			$env = static fn( string $name, string $default ): string => false !== getenv( $name ) && '' !== getenv( $name ) ? (string) getenv( $name ) : $default;
			define( 'NFIELDS_PGSQL_HOST', $env( 'NFIELDS_PGSQL_HOST', '127.0.0.1' ) );
			define( 'NFIELDS_PGSQL_PORT', (int) $env( 'NFIELDS_PGSQL_PORT', '5432' ) );
			define( 'NFIELDS_PGSQL_DBNAME', $env( 'NFIELDS_PGSQL_DBNAME', 'nftest' ) );
			define( 'NFIELDS_PGSQL_USER', $env( 'NFIELDS_PGSQL_USER', 'nfields' ) );
			define( 'NFIELDS_PGSQL_PASSWORD', $env( 'NFIELDS_PGSQL_PASSWORD', 'nfields' ) );
			define( 'NFIELDS_PGSQL_SSLMODE', 'disable' );
		}
		require $nfields_root . '/normalized-fields.php';
		if ( $nfields_diff_pgsql ) {
			// The same steps the upgrade runs for PostgreSQL, before NF registers on plugins_loaded: until they have run,
			// NF loads only the upgrade. No NF table is created on MySQL.
			$migrator = NFields\Backend\BackendFactory::migrator();
			if ( null === $migrator ) {
				throw new RuntimeException( 'NFIELDS_DIFF_PGSQL is set but PostgreSQL is not configured.' );
			}
			$migrator->run();
			update_option( NFields\Install\Upgrader::PGSQL_OPTION, NFields\Backend\BackendFactory::pgsqlFingerprint(), true );
			update_option( NFields\Install\Upgrader::PGSQL_LOCATION_OPTION, NFields\Backend\BackendFactory::pgsqlLocation(), true );
		}
		// NF has no Local JSON loader here: register the bench collection the way a theme would.
		add_action(
			'acf/include_fields',
			static function () use ( $nfields_root ): void {
				$group = json_decode( (string) file_get_contents( $nfields_root . '/bench/acf-json/group_nfbench_events.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				if ( is_array( $group ) && function_exists( 'acf_add_local_field_group' ) ) {
					acf_add_local_field_group( $group );
				}
			}
		);
	}
);

tests_add_filter(
	'init',
	static function () use ( $nfields_diff_pgsql ): void {
		if ( ! $nfields_diff_pgsql ) {
			NFields\Install\Schema::install();
		}
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( NFields\Bench\Dataset::POST_TYPE, array( 'public' => true ) );
	},
	1
);

require $nfields_tests_dir . '/includes/bootstrap.php';
