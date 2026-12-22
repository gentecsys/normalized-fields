<?php
/**
 * WP-CLI: wp nf content (WP 4.6d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

use NF\Plugin;
use NF\SchemaIO\SchemaExporter;

defined( 'ABSPATH' ) || exit;

/**
 * Export field values as a content package.
 */
final class ContentCommand {

	/**
	 * Export field values and the collections as a zip file.
	 *
	 * The zip holds schema.json (NF JSON), manifest.json, manifest.ndjson (GUID, slug or login of every object) and one values-<type>s.ndjson per object type, with values by field name.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Zip file to write.
	 *
	 * [--types=<types>]
	 * : Comma separated: post, term, user, comment. Default: all.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nf content export content.zip --types=post,term
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 */
	public function export( array $args, array $assoc ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_dir( dirname( $file ) ) ) {
			\WP_CLI::error( 'Give a zip file in an existing directory.' );
		}
		if ( ! \NF\Install\Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF database is behind. Run wp nf upgrade first.' );
		}
		$types = isset( $assoc['types'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['types'] ) ) ) : array();
		$dir   = trailingslashit( get_temp_dir() ) . 'nf-content-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			\WP_CLI::error( 'Could not create a working directory.' );
		}
		$report = null;
		$ok     = false;
		$failed = '';
		try {
			$report = Plugin::contentExporter()->export( $dir, $types );
			$groups = Plugin::standalone() ? SchemaExporter::fromRegistry( Plugin::localRegistry(), array() ) : SchemaExporter::fromAcf( array() );
			file_put_contents( $dir . '/schema.json', SchemaExporter::encode( SchemaExporter::nf( $groups ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$ok = ContentExporter::zip( $dir, $file, array_merge( array( 'schema.json' ), $report['files'] ) );
		} catch ( \RuntimeException $e ) {
			$failed = $e->getMessage();
		} finally {
			// The working directory holds only what the export wrote; remove it whatever happened.
			foreach ( (array) glob( $dir . '/*' ) as $path ) {
				wp_delete_file( (string) $path );
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( '' !== $failed ) {
			\WP_CLI::error( $failed );
		}
		if ( ! $ok || null === $report ) {
			\WP_CLI::error( 'Could not write the zip file (is the zip extension loaded?).' );
		}
		foreach ( $report['counts'] as $type => $c ) {
			\WP_CLI::line( sprintf( '%s: %d objects, %d with values', $type, $c['objects'], $c['with_values'] ) );
		}
		\WP_CLI::success( 'Wrote ' . $file );
	}
}
