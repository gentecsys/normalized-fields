<?php
/**
 * Collections inside a content package (WP 5.10b1).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

use NF\SchemaIO\SchemaReader;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the package's `schema.json` (NF JSON) so the collections exist before values are matched. The schema
 * applier is passed in as a closure, so this class holds only the file reading and the all-or-nothing checks.
 */
final class SchemaPackage {

	/**
	 * File name inside the package.
	 */
	public const FILE = 'schema.json';

	/**
	 * Constructor.
	 *
	 * @param \Closure $apply fn( array $collections, bool $dryRun ): array{results:array<int,array<string,mixed>>,written:int}|\WP_Error.
	 */
	public function __construct( private \Closure $apply ) {}

	/**
	 * Apply schema.json in mode "update": new collections are created, changed ones merged, identical ones left.
	 *
	 * @param string $dir    Package directory.
	 * @param bool   $dryRun Plan only; write nothing.
	 * @return array{found:bool,created:int,updated:int,unchanged:int,written:int}
	 * @throws \RuntimeException When the file has problems or a collection is refused (nothing is written then).
	 */
	public function import( string $dir, bool $dryRun = false ): array {
		$report = array(
			'found'     => false,
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
			'written'   => 0,
		);
		$path   = rtrim( $dir, '/\\' ) . '/' . self::FILE;
		if ( ! is_file( $path ) ) {
			return $report;
		}
		$report['found'] = true;
		$read            = ( new SchemaReader() )->read( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( array() !== $read['errors'] ) {
			$first = $read['errors'][0];
			throw new \RuntimeException( esc_html( 'The collections in ' . self::FILE . ' are not valid, nothing was written: ' . ( '' !== $first['path'] ? $first['path'] . ': ' : '' ) . $first['message'] ) );
		}
		if ( array() === $read['collections'] ) {
			return $report;
		}
		// Always plan first: a refused collection must stop the import before anything is written.
		$plan = ( $this->apply )( $read['collections'], true );
		if ( is_wp_error( $plan ) ) {
			throw new \RuntimeException( esc_html( $plan->get_error_message() ) );
		}
		$refused = array();
		foreach ( $plan['results'] as $r ) {
			if ( 'refused' === $r['action'] ) {
				$refused[] = $r['key'] . ( array() !== $r['reasons'] ? ' (' . implode( '; ', $r['reasons'] ) . ')' : '' );
			} elseif ( 'created' === $r['action'] ) {
				++$report['created'];
			} elseif ( in_array( $r['action'], array( 'updated', 'replaced' ), true ) ) {
				++$report['updated'];
			} elseif ( 'unchanged' === $r['action'] ) {
				++$report['unchanged'];
			}
		}
		if ( array() !== $refused ) {
			throw new \RuntimeException( esc_html( 'Collections refused, nothing was written: ' . implode( ', ', $refused ) ) );
		}
		if ( $dryRun ) {
			return $report;
		}
		$result = ( $this->apply )( $read['collections'], false );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}
		$report['written'] = (int) $result['written'];
		return $report;
	}
}
