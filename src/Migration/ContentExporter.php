<?php
/**
 * Content package export (WP 4.6d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Acf\TypeMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Writes field values and an identity manifest as files in a directory: `manifest.ndjson` (one line per object, with
 * its GUID, slug or login), `values-<type>s.ndjson` (one line per object that holds values, keyed by field name, Series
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
		'option'  => ObjectType::Option,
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
	 * @throws \RuntimeException When a package file cannot be written.
	 */
	public function export( string $dir, array $types = array() ): array {
		$dir   = rtrim( $dir, '/\\' );
		$types = array() === $types ? array_keys( self::TYPES ) : array_values( array_intersect( array_keys( self::TYPES ), $types ) );
		$defs  = $this->definitions();
		$man   = self::open( $dir . '/manifest.ndjson' );
		$count = array();
		$files = array( 'manifest.ndjson' );
		foreach ( $types as $type ) {
			$name  = 'values-' . $type . 's.ndjson';
			$vals  = self::open( $dir . '/' . $name );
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
				$keys   = array();
				$values = $this->values( self::TYPES[ $type ], $ids, $defs, $keys );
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
						if ( ! empty( $keys[ $id ] ) ) {
							$line['keys'] = $keys[ $id ]; // Which field a shared name came from.
						}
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
					'nfields_content_version' => self::VERSION,
					'exported'                => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'counts'                  => $count,
					'fields'                  => $fields,
					'files'                   => $files,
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
	 * Open a package file for writing.
	 *
	 * @param string $path File.
	 * @return resource
	 * @throws \RuntimeException When the file cannot be written.
	 */
	private static function open( string $path ) {
		$handle = fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			throw new \RuntimeException( 'Could not write ' . esc_html( basename( $path ) ) );
		}
		return $handle;
	}

	/**
	 * Whether a value holds anything: a link, map or group whose parts are all empty does not.
	 *
	 * @param mixed $value Value as the store returns it.
	 * @return bool
	 */
	private static function filled( mixed $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $part ) {
				if ( self::filled( $part ) ) {
					return true;
				}
			}
			return false;
		}
		return null !== $value && '' !== $value;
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
	 * Top-level fields that have a key and a name. A seamless clone has no value of its own: the fields it adds at
	 * its level take its place, under the keys and names their values are stored by.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function definitions(): array {
		$out = array();
		$this->collect( (array) ( $this->fields )(), $out );
		return array_values( $out );
	}

	/**
	 * Add fields to the definitions, expanding seamless clones.
	 *
	 * @param array<int|string,mixed>            $fields ACF-format fields.
	 * @param array<string,array<string,string>> $out    Definitions by key.
	 * @param int                                $depth  Clone nesting so far.
	 * @return void
	 */
	private function collect( array $fields, array &$out, int $depth = 0 ): void {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$seamless = TypeMap::seamlessFields( $field );
			if ( array() !== $seamless ) {
				if ( $depth < 5 ) {
					$this->collect( $seamless, $out, $depth + 1 );
				}
				continue;
			}
			if ( empty( $field['name'] ) ) {
				continue;
			}
			$out[ (string) $field['key'] ] = array(
				'key'  => (string) $field['key'],
				'name' => (string) $field['name'],
				'type' => (string) ( $field['type'] ?? '' ),
			);
		}
	}

	/**
	 * Values of a batch of objects by field name: one read per field, whatever the batch size.
	 *
	 * A name used by more than one field (say `subtitle` on posts and on pages) is not enough to find the field on
	 * import, so for those names the field key is recorded per object in `$keys`. An object keeps the first value
	 * found under a name.
	 *
	 * @param ObjectType                      $type Object type.
	 * @param int[]                           $ids  Object IDs.
	 * @param array<int,array<string,string>> $defs Fields.
	 * @param array<int,array<string,string>> $keys Out: per object ID, field key by name, for shared names only.
	 * @return array<int,array<string,mixed>> Per object ID.
	 */
	private function values( ObjectType $type, array $ids, array $defs, array &$keys ): array {
		$out    = array();
		$shared = array_filter( array_count_values( array_column( $defs, 'name' ) ), static fn( int $n ): bool => $n > 1 );
		$put    = static function ( int $id, array $def, mixed $value ) use ( &$out, &$keys, $shared ): void {
			if ( isset( $out[ $id ][ $def['name'] ] ) ) {
				return;
			}
			$out[ $id ][ $def['name'] ] = $value;
			if ( isset( $shared[ $def['name'] ] ) ) {
				$keys[ $id ][ $def['name'] ] = $def['key'];
			}
		};
		foreach ( $defs as $def ) {
			try {
				if ( 'repeater' === $def['type'] ) {
					foreach ( $this->store->getRowsMany( $type, $ids, $def['key'] ) as $id => $rows ) {
						if ( array() !== $rows ) {
							$put( (int) $id, $def, array_values( $rows ) );
						}
					}
				} else {
					foreach ( $this->store->getMany( $type, $ids, $def['key'] ) as $id => $value ) {
						if ( self::filled( $value ) ) {
							$put( (int) $id, $def, $value );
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
