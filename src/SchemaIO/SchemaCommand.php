<?php
/**
 * WP-CLI: wp nf schema (WP 4.5d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\SchemaIO;

use NF\Collections\CollectionRepository;
use NF\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Import and export collections.
 */
final class SchemaCommand {

	/**
	 * Import collections from an NF JSON, ACF JSON or single-collection file.
	 *
	 * Collections that pass are written even when another is refused (the command then exits with an error). Only on a site where NF holds the collections (ACF is not active). Field keys are kept as the file has them.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path of the JSON file.
	 *
	 * [--mode=<mode>]
	 * : create (new collections only), update (the file wins where it speaks; the rest stays), replace (the file
	 * wins entirely) or skip. Default: update.
	 *
	 * [--collection=<key>]
	 * : Only this collection (a comma separated list for several).
	 *
	 * [--allow-data-changes]
	 * : Also apply type changes that move stored values. Values saved under the old type are removed, as when an
	 * editor changes a type. Fields moved into or out of a Series or group are always refused.
	 *
	 * [--dry-run]
	 * : Show what would happen; change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nf schema import collections.json --dry-run
	 *     wp nf schema import collections.json --mode=replace --collection=group_events
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 */
	public function import( array $args, array $assoc ): void {
		if ( ! Plugin::standalone() ) {
			\WP_CLI::error( 'ACF holds the collections on this site. Import works when ACF is not active.' );
		}
		$path = (string) ( $args[0] ?? '' );
		if ( '' === $path || ! is_file( $path ) || filesize( $path ) > SchemaReader::MAX_BYTES ) {
			\WP_CLI::error( 'The file is missing or too large.' );
		}
		$read = ( new SchemaReader() )->read( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( $read['errors'] as $error ) {
			\WP_CLI::warning( ( '' !== $error['path'] ? $error['path'] . ': ' : '' ) . $error['message'] );
		}
		foreach ( $read['warnings'] as $warning ) {
			\WP_CLI::warning( $warning['message'] . ( '' !== $warning['path'] ? ' (' . $warning['path'] . ')' : '' ) );
		}
		$collections = $read['collections'];
		if ( isset( $assoc['collection'] ) ) {
			$only        = array_filter( array_map( 'trim', explode( ',', (string) $assoc['collection'] ) ) );
			$collections = array_values( array_filter( $collections, static fn( array $g ): bool => in_array( $g['key'], $only, true ) ) );
		}
		if ( array() === $collections ) {
			\WP_CLI::error( 'Nothing to import.' );
		}
		$dry    = ! empty( $assoc['dry-run'] );
		$result = ( new SchemaApplier( new CollectionRepository(), new StoredValueCounter( nf_db(), Plugin::fields() ) ) )
			->apply( $collections, array(), (string) ( $assoc['mode'] ?? 'update' ), $dry, ! empty( $assoc['allow-data-changes'] ) );
		if ( $result instanceof \WP_Error ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		foreach ( $result['results'] as $r ) {
			\WP_CLI::line( trim( sprintf( '%s  %s  %s', $r['key'], $r['action'], implode( '; ', $r['reasons'] ) ) ) );
		}
		$refused = count( array_filter( $result['results'], static fn( array $r ): bool => 'refused' === $r['action'] ) );
		if ( $refused > 0 || array() !== $read['errors'] ) {
			\WP_CLI::error( sprintf( '%1$d collection(s) refused, %2$d problem(s) in the file.', $refused, count( $read['errors'] ) ) );
		}
		\WP_CLI::success( $dry ? 'Dry run: nothing changed.' : sprintf( 'Wrote %d collection(s).', $result['written'] ) );
	}

	/**
	 * Export collections as NF JSON, ACF JSON or PHP.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : nf, acf or php. Default: nf.
	 *
	 * [--collection=<key>]
	 * : Only these collections (comma separated keys).
	 *
	 * [--file=<path>]
	 * : Write to a file instead of printing.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 */
	public function export( array $args, array $assoc ): void {
		unset( $args );
		$registry = Plugin::localRegistry();
		$groups   = array();
		foreach ( $registry->groups() as $group ) { // The registry keeps fields apart from their group.
			$group['fields'] = $registry->fields( (string) ( $group['key'] ?? '' ) );
			$groups[]        = $group;
		}
		if ( isset( $assoc['collection'] ) ) {
			$only   = array_filter( array_map( 'trim', explode( ',', (string) $assoc['collection'] ) ) );
			$groups = array_values( array_filter( $groups, static fn( array $g ): bool => in_array( $g['key'] ?? '', $only, true ) ) );
		}
		$format = (string) ( $assoc['format'] ?? 'nf' );
		if ( 'php' === $format ) {
			$text = SchemaExporter::php( $groups );
		} elseif ( 'acf' === $format ) {
			$text = SchemaExporter::encode( SchemaExporter::acf( $groups )['groups'] );
		} elseif ( 'nf' === $format ) {
			$text = SchemaExporter::encode( SchemaExporter::nf( $groups ) );
		} else {
			\WP_CLI::error( 'The format must be nf, acf or php.' );
		}
		if ( isset( $assoc['file'] ) ) {
			if ( false === file_put_contents( (string) $assoc['file'], $text ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				\WP_CLI::error( 'The file could not be written.' );
			}
			\WP_CLI::success( sprintf( 'Wrote %d collection(s).', count( $groups ) ) );
			return;
		}
		\WP_CLI::line( rtrim( $text ) );
	}
}
