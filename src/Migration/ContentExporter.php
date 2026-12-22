<?php
/**
 * Content package export (WP 4.6d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

use NF\Storage\ObjectType;
use NF\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Writes field values and an identity manifest as files in a directory: `manifest.ndjson` (one line per object, with
 * its GUID, slug or login), `values-<type>.ndjson` (one line per object that holds values, keyed by field name, Series
 * rows as lists) and `manifest.json` (version, counts, the fields). Reads only; nothing is written to the site.
 */
final class ContentExporter {

	/**
	 * Package format version.
	 */
	public const VERSION = 1;

	/**
	 * Object types in the package and the file name part of each.
	 */
	public const TYPES = array(
		'post'    => ObjectType::Post,
		'term'    => ObjectType::Term,
		'user'    => ObjectType::User,
		'comment' => ObjectType::Comment,
	);

	/**
	 * Objects per batch.
	 */
	private const BATCH = 200;

	/**
	 * Constructor.
	 *
	 * @param Store    $store  Value store.
	 * @param \Closure $fields Top-level fields: fn(): array, ACF-format arrays with `key`, `name`, `type` and `sub_fields`.
	 * @param \Closure $lister Objects: fn( string $type, int $after, int $limit ): array of `array{id:int, ref:array}`, ascending by ID, IDs above $after.
	 */
	public function __construct( private Store $store, private \Closure $fields, private \Closure $lister ) {}

	/**
	 * Write the package files.
	 *
	 * @param string   $dir   Existing, empty directory.
	 * @param string[] $types Object types to export (keys of TYPES); every type when empty.
	 * @return array<string,mixed> Report: counts per type (`objects`, `with_values`) and `files`.
	 */
	public function export( string $dir, array $types = array() ): array {
		$dir   = rtrim( $dir, '/\\' );
		$types = array() === $types ? array_keys( self::TYPES ) : array_values( array_intersect( array_keys( self::TYPES ), $types ) );
		$defs  = $this->definitions();
		$man   = fopen( $dir . '/manifest.ndjson', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$count = array();
		$files = array( 'manifest.ndjson' );
		foreach ( $types as $type ) {
			$name  = 'values-' . $type . 's.ndjson';
			$vals  = fopen( $dir . '/' . $name, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$after = 0;
			$more  = false;
			$n     = 0;
			$with  = 0;
			do {
				$batch = (array) ( $this->lister )( $type, $after, self::BATCH );
				if ( array() === $batch ) {
					break;
				}
				$ids    = array_map( static fn( array $o ): int => (int) $o['id'], $batch );
				$values = $this->values( self::TYPES[ $type ], $ids, $defs );
				foreach ( $batch as $o ) {
					$id   = (int) $o['id'];
					$head = array(
						't'  => $type,
						'id' => $id,
					);
					fwrite( $man, self::line( $head + (array) $o['ref'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					++$n;
					if ( ! empty( $values[ $id ] ) ) {
						$line = array(
							'id'     => $id,
							'values' => $values[ $id ],
						);
						fwrite( $vals, self::line( $line ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						++$with;
					}
				}
				$after = max( $ids );
				$more  = count( $batch ) >= self::BATCH;
			} while ( $more );
			fclose( $vals ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$count[ $type ] = array(
				'objects'     => $n,
				'with_values' => $with,
			);
			$files[]        = $name;
		}
		fclose( $man ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$fields = array();
		foreach ( $defs as $def ) {
			$fields[] = array(
				'key'  => $def['key'],
				'name' => $def['name'],
				'type' => $def['type'],
			);
		}
		$files[] = 'manifest.json';
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$dir . '/manifest.json',
			(string) wp_json_encode(
				array(
					'nf_content_version' => self::VERSION,
					'exported'           => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'counts'             => $count,
					'fields'             => $fields,
					'files'              => $files,
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);
		return array(
			'counts' => $count,
			'files'  => $files,
		);
	}

	/**
	 * Zip the files of an export directory.
	 *
	 * @param string   $dir   Directory.
	 * @param string   $zip   Zip file to write.
	 * @param string[] $files File names inside the directory.
	 * @return bool
	 */
	public static function zip( string $dir, string $zip, array $files ): bool {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return false;
		}
		$archive = new \ZipArchive();
		if ( true !== $archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return false;
		}
		foreach ( $files as $file ) {
			$archive->addFile( rtrim( $dir, '/\\' ) . '/' . $file, $file );
		}
		return $archive->close();
	}

	/**
	 * One JSON line.
	 *
	 * @param array<string,mixed> $data Data.
	 * @return string
	 */
	public static function line( array $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
	}

	/**
	 * Top-level fields that have a key and a name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function definitions(): array {
		$out = array();
		foreach ( (array) ( $this->fields )() as $field ) {
			if ( is_array( $field ) && ! empty( $field['key'] ) && ! empty( $field['name'] ) ) {
				$out[ (string) $field['key'] ] = array(
					'key'  => (string) $field['key'],
					'name' => (string) $field['name'],
					'type' => (string) ( $field['type'] ?? '' ),
				);
			}
		}
		return array_values( $out );
	}

	/**
	 * Values of a batch of objects by field name: one read per field, whatever the batch size.
	 *
	 * @param ObjectType                      $type Object type.
	 * @param int[]                           $ids  Object IDs.
	 * @param array<int,array<string,string>> $defs Fields.
	 * @return array<int,array<string,mixed>> Per object ID.
	 */
	private function values( ObjectType $type, array $ids, array $defs ): array {
		$out = array();
		foreach ( $defs as $def ) {
			try {
				if ( 'repeater' === $def['type'] ) {
					foreach ( $this->store->getRowsMany( $type, $ids, $def['key'] ) as $id => $rows ) {
						if ( array() !== $rows ) {
							$out[ (int) $id ][ $def['name'] ] = array_values( $rows );
						}
					}
				} else {
					foreach ( $this->store->getMany( $type, $ids, $def['key'] ) as $id => $value ) {
						if ( null !== $value && '' !== $value && array() !== $value ) {
							$out[ (int) $id ][ $def['name'] ] = $value;
						}
					}
				}
			} catch ( \InvalidArgumentException ) {
				continue; // A field the store does not know yet holds no values.
			}
		}
		return $out;
	}
}
