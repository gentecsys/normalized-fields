<?php
/**
 * Build a content package zip (WP 4.6d, 4.6f).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Plugin;
use NFields\SchemaIO\SchemaExporter;

defined( 'ABSPATH' ) || exit;

/**
 * One way to write a content package, for `wp nfields content export` and the admin download: the collections as NF JSON
 * (`schema.json`) plus ContentExporter's files, zipped. The working directory is removed whatever happens.
 */
final class ContentPackage {

	/**
	 * Write the package.
	 *
	 * @param string   $zip         Zip file to write (its directory must exist).
	 * @param string[] $types       Object types (keys of ContentExporter::TYPES); every type when empty.
	 * @param string[] $collections Collection keys: only their fields and definitions; every collection when empty.
	 * @return array<string,mixed> ContentExporter's report: `counts` per type and `files`.
	 * @throws \RuntimeException When a file cannot be written or the zip extension is missing.
	 */
	public static function build( string $zip, array $types = array(), array $collections = array() ): array {
		$dir = trailingslashit( get_temp_dir() ) . 'nfields-content-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( 'Could not create a working directory.' );
		}
		try {
			$report = Plugin::contentExporter( $collections )->export( $dir, $types );
			$groups = Plugin::standalone() ? SchemaExporter::fromRegistry( Plugin::localRegistry(), $collections ) : SchemaExporter::fromAcf( $collections );
			file_put_contents( $dir . '/schema.json', SchemaExporter::encode( SchemaExporter::nfields( $groups ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$files = array_merge( array( 'schema.json' ), $report['files'] );
			// Post type, taxonomy and options page definitions travel with a full package (not a one-collection one).
			if ( Plugin::standalone() && array() === $collections ) {
				$definitions = Plugin::definitionsPackage()->write( $dir );
				if ( null !== $definitions ) {
					$files[] = $definitions;
				}
			}
			if ( ! ContentExporter::zip( $dir, $zip, $files ) ) {
				throw new \RuntimeException( 'Could not write the zip file (is the zip extension loaded?).' );
			}
			return $report;
		} finally {
			// The working directory holds only what the export wrote.
			foreach ( (array) glob( $dir . '/*' ) as $path ) {
				wp_delete_file( (string) $path );
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}
