<?php
/**
 * Registers `wp nfields-bench`. Use: wp --require=bench/bootstrap.php nfields-bench generate --posts=10000
 *
 * Never loaded by the plugin itself.
 *
 * @package NFields\Bench
 */

declare(strict_types=1);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/src/Dataset.php';
	require_once __DIR__ . '/src/AcfMeta.php';
	require_once __DIR__ . '/src/AcfSchema.php';
	require_once __DIR__ . '/src/StoreWriter.php';
	require_once __DIR__ . '/src/AcfStore.php';
	require_once __DIR__ . '/src/NfLayout.php';
	require_once __DIR__ . '/src/NfStore.php';
	require_once __DIR__ . '/src/SpikeBenchmark.php';
	require_once __DIR__ . '/src/PerfBenchmark.php';
	require_once __DIR__ . '/src/PostTypeBenchmark.php';
	require_once __DIR__ . '/src/PerfReport.php';
	require_once __DIR__ . '/src/DatasetCommand.php';
	WP_CLI::add_command( 'nfields-bench', NFields\Bench\DatasetCommand::class );

	// WP-CLI queues these into $wp_filter before WordPress loads, so they are in place
	// before `init` and before ACF reads Local JSON on `acf/init`.
	WP_CLI::add_wp_hook(
		'init',
		static function (): void {
			register_post_type(
				NFields\Bench\Dataset::POST_TYPE,
				array(
					'label'  => 'NF Bench Events',
					'public' => true,
				)
			);
		}
	);
	// NF without ACF: a theme registers the collection from PHP.
	WP_CLI::add_wp_hook(
		'init',
		static function (): void {
			if ( ! defined( 'ACF_VERSION' ) && function_exists( 'acf_add_local_field_group' ) ) {
				acf_add_local_field_group( NFields\Bench\AcfSchema::group() );
			}
		}
	);
	WP_CLI::add_wp_hook(
		'acf/settings/load_json',
		static function ( array $paths ): array {
			$paths[] = __DIR__ . '/acf-json';
			return $paths;
		}
	);
}
