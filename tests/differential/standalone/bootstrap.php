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

// NF_DIFF_PGSQL=1 keeps WordPress on MySQL but puts NF's own tables on PostgreSQL (the NF_PGSQL_* constants).
$nf_diff_pgsql = '1' === getenv( 'NF_DIFF_PGSQL' );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $nf_root, $nf_diff_pgsql ): void {
		if ( $nf_diff_pgsql ) {
			$env = static fn( string $name, string $default ): string => false !== getenv( $name ) && '' !== getenv( $name ) ? (string) getenv( $name ) : $default;
			define( 'NF_PGSQL_HOST', $env( 'NF_PGSQL_HOST', '127.0.0.1' ) );
			define( 'NF_PGSQL_PORT', (int) $env( 'NF_PGSQL_PORT', '5432' ) );
			define( 'NF_PGSQL_DBNAME', $env( 'NF_PGSQL_DBNAME', 'nftest' ) );
			define( 'NF_PGSQL_USER', $env( 'NF_PGSQL_USER', 'nf' ) );
			define( 'NF_PGSQL_PASSWORD', $env( 'NF_PGSQL_PASSWORD', 'nf' ) );
			define( 'NF_PGSQL_SSLMODE', 'disable' );
		}
		require $nf_root . '/normalized-fields.php';
		if ( $nf_diff_pgsql ) {
			// The same steps the upgrade runs for PostgreSQL, before NF registers on plugins_loaded: until they have run,
			// NF loads only the upgrade. No NF table is created on MySQL.
			$migrator = NF\Backend\BackendFactory::migrator();
			if ( null === $migrator ) {
				throw new RuntimeException( 'NF_DIFF_PGSQL is set but PostgreSQL is not configured.' );
			}
			$migrator->run();
			update_option( NF\Install\Upgrader::PGSQL_OPTION, NF\Backend\BackendFactory::pgsqlFingerprint(), true );
			update_option( NF\Install\Upgrader::PGSQL_LOCATION_OPTION, NF\Backend\BackendFactory::pgsqlLocation(), true );
		}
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
	static function () use ( $nf_diff_pgsql ): void {
		if ( ! $nf_diff_pgsql ) {
			NF\Install\Schema::install();
		}
		update_option( NF\Install\Upgrader::OPTION, NF\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( NF\Bench\Dataset::POST_TYPE, array( 'public' => true ) );
	},
	1
);

require $nf_tests_dir . '/includes/bootstrap.php';
