<?php
/**
 * WP-CLI: wp nfields content (WP 4.6d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Export and import field values as a content package.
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
	 * : Comma separated: post, term, user, comment, option. Default: all.
	 *
	 * [--collections=<keys>]
	 * : Comma separated collection keys: only their values and definitions. Default: all.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields content export content.zip --types=post,term
	 *     wp nfields content export books.zip --collections=group_books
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
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF database is behind. Run wp nfields upgrade first.' );
		}
		$types = isset( $assoc['types'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['types'] ) ) ) : array();
		try {
			$keys   = isset( $assoc['collections'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['collections'] ) ) ) ) : array();
			$report = ContentPackage::build( $file, $types, $keys );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		foreach ( $report['counts'] as $type => $c ) {
			\WP_CLI::line( sprintf( '%s: %d objects, %d with values', $type, $c['objects'], $c['with_values'] ) );
		}
		\WP_CLI::success( 'Wrote ' . $file );
	}

	/**
	 * Import field values from a content package onto objects already on this site.
	 *
	 * Posts are matched by GUID or slug, terms by slug, users by login, comments by post and date, and options-page values go to the site's options. Image, file, relationship, post object, user and taxonomy values are rewritten to the local IDs; IDs with no match are kept and listed. Import the content with the WordPress importer first.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Zip file written by wp nfields content export.
	 *
	 * [--types=<types>]
	 * : Comma separated: post, term, user, comment, option. Default: all.
	 *
	 * [--definitions]
	 * : Also create or update the collections (schema.json) and create or replace the post types, taxonomies and options pages (definitions.json) in the package before the values are matched. Standalone sites only.
	 *
	 * [--dry-run]
	 * : Match and count; write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields content import content.zip --dry-run
	 *     wp nfields content import full.zip --definitions
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 * @throws \RuntimeException Caught here and reported as a command error.
	 */
	public function import( array $args, array $assoc ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			\WP_CLI::error( 'Give a readable zip file.' );
		}
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF database is behind. Run wp nfields upgrade first.' );
		}
		$types = isset( $assoc['types'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc['types'] ) ) ) : array();
		$bad   = array_diff( $types, array_keys( ContentExporter::TYPES ) );
		if ( array() !== $bad ) {
			\WP_CLI::error( 'Unknown type: ' . implode( ', ', $bad ) );
		}
		$dir = trailingslashit( get_temp_dir() ) . 'nfields-content-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			\WP_CLI::error( 'Could not create a working directory.' );
		}
		$report = null;
		$failed = '';
		try {
			if ( ! ContentImporter::unzip( $file, $dir ) ) {
				throw new \RuntimeException( 'Could not read the zip file (is the zip extension loaded?).' );
			}
			if ( isset( $assoc['definitions'] ) ) {
				if ( ! Plugin::standalone() ) {
					throw new \RuntimeException( 'Definitions are imported only while NF runs without ACF.' );
				}
				if ( ! isset( $assoc['dry-run'] ) ) {
					Plugin::definitionsPackage()->import( $dir, true ); // Check the definitions before any collection is written.
				}
				$cols = Plugin::schemaPackage()->import( $dir, isset( $assoc['dry-run'] ) );
				if ( $cols['found'] ) {
					\WP_CLI::line( sprintf( 'collections: %d new, %d changed, %d identical%s', $cols['created'], $cols['updated'], $cols['unchanged'], isset( $assoc['dry-run'] ) ? ' (dry run)' : '' ) );
				}
				$defs = Plugin::definitionsPackage()->import( $dir, isset( $assoc['dry-run'] ) );
				if ( $defs['found'] ) {
					\WP_CLI::line( sprintf( 'definitions: %d new, %d changed, %d identical%s', $defs['created'], $defs['replaced'], $defs['identical'], isset( $assoc['dry-run'] ) ? ' (dry run)' : '' ) );
				}
			}
			$report = Plugin::contentImporter()->import( $dir, $types, isset( $assoc['dry-run'] ) );
		} catch ( \RuntimeException $e ) {
			$failed = $e->getMessage();
		} finally {
			foreach ( (array) glob( $dir . '/*' ) as $path ) {
				wp_delete_file( (string) $path );
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( '' !== $failed || null === $report ) {
			\WP_CLI::error( '' !== $failed ? $failed : 'Import failed.' );
		}
		foreach ( $report['matched'] as $type => $n ) {
			\WP_CLI::line( sprintf( '%s: %d matched, %d not found here', $type, $n, $report['unmatched'][ $type ] ) );
		}
		if ( array() !== $report['skipped_fields'] ) {
			\WP_CLI::warning( 'Fields not on this site, or a name several fields here share, skipped: ' . implode( ', ', $report['skipped_fields'] ) );
		}
		foreach ( $report['unresolved'] as $u ) {
			\WP_CLI::line( sprintf( 'unresolved: %s %d field %s, old ID %d', $u['type'], $u['id'], $u['field'], $u['old'] ) );
		}
		\WP_CLI::success( sprintf( '%s %d values; %d references had no match.', $report['dry_run'] ? 'Would write' : 'Wrote', $report['written'], $report['unresolved_total'] ) );
	}
}
