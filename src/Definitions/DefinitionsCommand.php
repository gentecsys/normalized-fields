<?php
/**
 * WP-CLI: wp nfields post-type and wp nfields taxonomy, export and import (WP 4.21e).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Export and import the post types or the taxonomies NF stores, as NF JSON or as PHP for a theme.
 *
 * One object is registered per kind; it reads and writes through the same `Bundle` as the REST routes.
 */
final class DefinitionsCommand {

	/**
	 * Constructor.
	 *
	 * @param string $kind   Bundle kind: `post_types` or `taxonomies`.
	 * @param Bundle $bundle Export and import service.
	 */
	public function __construct( private readonly string $kind, private readonly Bundle $bundle ) {}

	/**
	 * Export post types or taxonomies as NF JSON or as PHP code for a theme.
	 *
	 * ## OPTIONS
	 *
	 * [<key>...]
	 * : Keys to export. Leave out for every stored item.
	 *
	 * [--format=<format>]
	 * : json (default) or php.
	 *
	 * [--file=<file>]
	 * : Write to this file instead of printing. The directory must exist.
	 *
	 * [--text-domain=<domain>]
	 * : Text domain for the translated strings of the PHP output. Default: the active theme's.
	 *
	 * [--function=<name>]
	 * : Name of the function the PHP output hooks on init. Default: nfields_registrations.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields post-type export --file=post-types.json
	 *     wp nfields taxonomy export genre --format=php --text-domain=my-theme
	 *
	 * @param string[]             $args  Keys.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 */
	public function export( array $args, array $assoc ): void {
		$format = (string) ( $assoc['format'] ?? 'json' );
		if ( ! in_array( $format, array( 'json', 'php' ), true ) ) {
			\WP_CLI::error( 'Use --format=json or --format=php.' );
		}
		$keys   = array_values( array_filter( array_map( 'sanitize_key', $args ) ) );
		$bundle = $this->bundle->export( array( $this->kind => $keys ) );
		$have   = array_map( fn( $item ): string => (string) ( $item[ Bundle::KINDS[ $this->kind ] ] ?? '' ), (array) ( $bundle[ $this->kind ] ?? array() ) );
		foreach ( array_diff( $keys, $have ) as $missing ) {
			\WP_CLI::warning( sprintf( 'No stored %s with the key %s.', $this->label(), $missing ) );
		}
		if ( array() === $have ) {
			\WP_CLI::error( sprintf( 'There is no %s to export.', $this->label() ) );
		}
		if ( 'php' === $format ) {
			$domain = PhpExporter::clean( (string) ( $assoc['text-domain'] ?? '' ), PhpExporter::clean( (string) get_stylesheet(), 'default' ) );
			$name   = PhpExporter::clean( (string) ( $assoc['function'] ?? '' ), 'nfields_registrations' );
			$out    = ( new PhpExporter() )->emit( $bundle, $domain, $name );
		} else {
			$out = (string) wp_json_encode( $bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		}
		$file = (string) ( $assoc['file'] ?? '' );
		if ( '' === $file ) {
			\WP_CLI::line( rtrim( $out, "\n" ) );
			return;
		}
		if ( ! is_dir( dirname( $file ) ) || false === file_put_contents( $file, $out ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\WP_CLI::error( 'Cannot write ' . $file . '. Give a file in an existing directory.' );
		}
		\WP_CLI::success( sprintf( 'Wrote %d item(s) to %s.', count( $have ), $file ) );
	}

	/**
	 * Import post types or taxonomies from an NF JSON file.
	 *
	 * Every item is validated before anything is written; one invalid item writes nothing. New items are created.
	 * An item whose key is already stored is skipped unless --on-conflict=replace. Items of the other kinds in the file are left alone.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : JSON file written by wp nfields post-type export or wp nfields taxonomy export.
	 *
	 * [--on-conflict=<action>]
	 * : skip (default) or replace, for items whose key is already stored.
	 *
	 * [--dry-run]
	 * : Say what would happen; write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields post-type import post-types.json --dry-run
	 *     wp nfields taxonomy import taxonomies.json --on-conflict=replace
	 *
	 * @param string[]             $args  File.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 */
	public function import( array $args, array $assoc ): void {
		$file     = (string) ( $args[0] ?? '' );
		$conflict = (string) ( $assoc['on-conflict'] ?? 'skip' );
		$dry      = ! empty( $assoc['dry-run'] );
		if ( ! in_array( $conflict, array( 'skip', 'replace' ), true ) ) {
			\WP_CLI::error( 'Use --on-conflict=skip or --on-conflict=replace.' );
		}
		if ( '' === $file || ! is_readable( $file ) || is_dir( $file ) ) {
			\WP_CLI::error( 'Give a readable JSON file.' );
		}
		if ( ! $dry && ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF database is behind. Run wp nfields upgrade first.' );
		}
		$decoded = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $decoded ) ) {
			\WP_CLI::error( 'The file is not valid JSON.' );
		}
		$bundle = array(
			'nfields_schema_version' => $decoded['nfields_schema_version'] ?? null,
			$this->kind              => $decoded[ $this->kind ] ?? array(),
		);
		$other  = 0;
		foreach ( array_keys( Bundle::KINDS ) as $kind ) {
			if ( $kind !== $this->kind ) {
				$other += is_array( $decoded[ $kind ] ?? null ) ? count( $decoded[ $kind ] ) : 0;
			}
		}
		if ( $other > 0 ) {
			\WP_CLI::warning( sprintf( 'Left %d item(s) of other kinds in the file alone.', $other ) );
		}
		$preview = $this->bundle->preview( $bundle );
		if ( is_wp_error( $preview ) ) {
			\WP_CLI::error( $preview->get_error_message() );
		}
		if ( array() === $preview['items'] ) {
			\WP_CLI::error( sprintf( 'The file holds no %s.', $this->label() ) );
		}
		$choices = array();
		foreach ( $preview['items'] as $row ) {
			\WP_CLI::line( sprintf( '%s  %s', $row['key'], $row['status'] ) );
			foreach ( $row['errors'] as $error ) {
				\WP_CLI::line( '  ' . $error );
			}
			if ( 'replace' === $conflict && in_array( $row['status'], array( 'changed', 'identical' ), true ) ) {
				$choices[ $row['kind'] . ':' . $row['key'] ] = 'replace';
			}
		}
		if ( $dry ) {
			\WP_CLI::success( $preview['valid'] ? 'Dry run: nothing written; the file can be imported.' : 'Dry run: nothing written; fix the items above first.' );
			return;
		}
		$result = $this->bundle->apply( $bundle, $choices );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( array() !== $result['errors'] ) {
			foreach ( $result['errors'] as $id => $messages ) {
				\WP_CLI::warning( $id . ': ' . implode( ' ', $messages ) );
			}
			\WP_CLI::error( 'Import failed.' );
		}
		\WP_CLI::success( sprintf( 'Saved %d, skipped %d.', count( $result['saved'] ), count( $result['skipped'] ) ) );
	}

	/**
	 * Plural name for messages.
	 *
	 * @return string
	 */
	private function label(): string {
		return 'taxonomies' === $this->kind ? 'taxonomy' : 'post type';
	}
}
