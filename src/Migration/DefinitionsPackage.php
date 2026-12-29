<?php
/**
 * Post type, taxonomy and options page definitions inside a content package (WP 5.10a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the stored definitions to `definitions.json` in a package directory and applies them from there. The
 * definitions bundle itself (export, preview, apply) is passed in as closures, so this class holds only the file
 * handling and the "replace what changed" choice. The file is plain JSON: it does not depend on the backend that
 * wrote it.
 */
final class DefinitionsPackage {

	/**
	 * File name inside the package.
	 */
	public const FILE = 'definitions.json';

	/**
	 * Constructor.
	 *
	 * @param \Closure $export  fn(): array, the definitions bundle.
	 * @param \Closure $preview fn( array $bundle ): array{items:array<int,array<string,mixed>>,valid:bool}|\WP_Error.
	 * @param \Closure $apply   fn( array $bundle, array $choices ): array{saved:string[],skipped:string[],errors:array<string,string[]>}|\WP_Error.
	 */
	public function __construct( private \Closure $export, private \Closure $preview, private \Closure $apply ) {}

	/**
	 * Write definitions.json when the site holds any definition.
	 *
	 * @param string $dir Package directory.
	 * @return string|null The file name written, or null when there is nothing to write.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	public function write( string $dir ): ?string {
		$bundle = (array) ( $this->export )();
		$count  = 0;
		foreach ( array( 'post_types', 'taxonomies', 'options_pages' ) as $kind ) {
			$count += count( (array) ( $bundle[ $kind ] ?? array() ) );
		}
		if ( 0 === $count ) {
			return null;
		}
		$json = wp_json_encode( $bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || false === file_put_contents( rtrim( $dir, '/\\' ) . '/' . self::FILE, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new \RuntimeException( esc_html( 'Could not write ' . self::FILE . '.' ) );
		}
		return self::FILE;
	}

	/**
	 * Apply definitions.json: new items are created, items that differ are replaced, identical ones are left alone.
	 *
	 * @param string $dir    Package directory.
	 * @param bool   $dryRun Count only; write nothing.
	 * @return array{found:bool,created:int,replaced:int,identical:int,invalid:string[],written:string[]}
	 * @throws \RuntimeException When the file is not valid or an item fails validation (nothing is written then).
	 */
	public function import( string $dir, bool $dryRun = false ): array {
		$report = array(
			'found'     => false,
			'created'   => 0,
			'replaced'  => 0,
			'identical' => 0,
			'invalid'   => array(),
			'written'   => array(),
		);
		$path   = rtrim( $dir, '/\\' ) . '/' . self::FILE;
		if ( ! is_file( $path ) ) {
			return $report;
		}
		$report['found'] = true;
		$bundle          = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $bundle ) ) {
			throw new \RuntimeException( esc_html( self::FILE . ' is not valid JSON.' ) );
		}
		$preview = ( $this->preview )( $bundle );
		if ( is_wp_error( $preview ) ) {
			throw new \RuntimeException( esc_html( $preview->get_error_message() ) );
		}
		$choices = array();
		foreach ( (array) $preview['items'] as $item ) {
			$id = $item['kind'] . ':' . $item['key'];
			if ( 'invalid' === $item['status'] || array() !== $item['errors'] ) {
				$report['invalid'][] = $id;
			} elseif ( 'identical' === $item['status'] ) {
				++$report['identical'];
			} elseif ( 'changed' === $item['status'] ) {
				++$report['replaced'];
				$choices[ $id ] = 'replace';
			} else {
				++$report['created'];
			}
		}
		if ( array() !== $report['invalid'] ) {
			throw new \RuntimeException( esc_html( 'Definitions that are not valid here, nothing was written: ' . implode( ', ', $report['invalid'] ) ) );
		}
		if ( $dryRun ) {
			return $report;
		}
		$result = ( $this->apply )( $bundle, $choices );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}
		if ( array() !== $result['errors'] ) {
			throw new \RuntimeException( esc_html( 'Definitions could not be saved: ' . implode( ', ', array_keys( $result['errors'] ) ) ) );
		}
		$report['written'] = $result['saved'];
		return $report;
	}
}
