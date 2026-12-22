<?php
/**
 * Content package import with ID remap (WP 4.6e).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

use NF\Acf\TypeMap;
use NF\Install\Upgrader;
use NF\Storage\ObjectType;
use NF\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a package directory written by ContentExporter and stores its values on the objects of this site.
 *
 * Objects must already exist here (imported with the WordPress importer, or the same site restored). Each manifest
 * entry is matched to a local object (posts by GUID or slug, terms by slug, users by login, comments by post and
 * date), giving an old-to-new ID table per type. Values are then written by field name; image, file, gallery,
 * relationship, post object and page link values are rewritten through the post table, user fields through the user
 * table and taxonomy fields through the term table, in fields and in Series sub-fields. IDs with no match stay as they
 * are and are listed. Fields this site does not have are counted and skipped. Nothing is created or deleted.
 */
final class ContentImporter {

	/**
	 * Unresolved entries kept in the report.
	 */
	public const LIST_MAX = 200;

	/**
	 * Largest unpacked size of one package file, in bytes.
	 */
	public const ENTRY_MAX = 536870912;

	/**
	 * Field types holding post IDs.
	 *
	 * @var string[]
	 */
	private const POST_REFS = array( 'image', 'file', 'gallery', 'relationship', 'post_object', 'page_link' );

	/**
	 * Constructor.
	 *
	 * @param Store    $store    Value store.
	 * @param \Closure $fields   Top-level fields: fn(): array, ACF-format arrays with `key`, `name`, `type` and `sub_fields`.
	 * @param \Closure $resolver Matcher: fn( string $type, array $ref ): int, the local ID or 0.
	 */
	public function __construct( private Store $store, private \Closure $fields, private \Closure $resolver ) {}

	/**
	 * Import a package directory.
	 *
	 * @param string   $dir    Directory holding manifest.ndjson and values-<type>s.ndjson files.
	 * @param string[] $types  Types to import (post, term, user, comment, option); every type when empty.
	 * @param bool     $dryRun Count only; write nothing.
	 * @return array<string,mixed> Report: `matched`, `unmatched` (per type), `written`, `skipped_fields`, `unresolved_total`, `unresolved`.
	 * @throws \RuntimeException When the package is missing or from a newer format, or the schema is behind (dry runs too).
	 */
	public function import( string $dir, array $types = array(), bool $dryRun = false ): array {
		if ( ! Upgrader::isCurrent() ) {
			throw new \RuntimeException( 'The Normalized Fields database needs updating before a package can be imported.' );
		}
		$dir  = rtrim( $dir, '/\\' );
		$meta = json_decode( (string) @file_get_contents( $dir . '/manifest.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $meta ) || ! isset( $meta['nf_content_version'] ) ) {
			throw new \RuntimeException( 'This is not a Normalized Fields content package (its manifest.json is missing). Export one on the other site (Normalized Fields › Tools, or wp nf content export).' );
		}
		if ( (int) $meta['nf_content_version'] > ContentExporter::VERSION ) {
			throw new \RuntimeException( 'This package is from a newer version of the plugin.' );
		}
		$types = array() === $types ? array_keys( ContentExporter::TYPES ) : array_values( array_intersect( array_keys( ContentExporter::TYPES ), $types ) );
		$defs  = $this->definitions();

		// Pass 1: old ID => local ID for every type, posts first so comments can find their post.
		$maps      = array();
		$matched   = array();
		$unmatched = array();
		$lost      = array();
		$taken     = array();
		foreach ( array_keys( ContentExporter::TYPES ) as $type ) {
			$taken[ $type ]     = array();
			$maps[ $type ]      = array();
			$matched[ $type ]   = 0;
			$unmatched[ $type ] = 0;
		}
		$all = array( 'post', 'term', 'user', 'comment', 'option' );
		foreach ( $all as $type ) {
			foreach ( self::read( $dir . '/manifest.ndjson' ) as $line ) {
				if ( ( $line['t'] ?? '' ) !== $type ) {
					continue;
				}
				if ( 'option' === $type ) {
					// The options object has the same ID (0) on every site: no lookup.
					$maps['option'][0] = 0;
					++$matched['option'];
					continue;
				}
				$old = absint( $line['id'] ?? 0 );
				if ( 'comment' === $type ) {
					$line['post'] = $maps['post'][ absint( $line['post'] ?? 0 ) ] ?? 0;
				}
				$new = $old > 0 ? (int) ( $this->resolver )( $type, $line ) : 0;
				if ( $new > 0 && isset( $taken[ $type ][ $new ] ) && $taken[ $type ][ $new ] !== $old ) {
					// Two old IDs resolve to one local object: keep the first, never let the second overwrite it.
					++$unmatched[ $type ];
					$lost[] = array(
						'type'      => $type,
						'old'       => $old,
						'ambiguous' => $taken[ $type ][ $new ],
					);
				} elseif ( $new > 0 ) {
					$taken[ $type ][ $new ] = $old;
					$maps[ $type ][ $old ]  = $new;
					++$matched[ $type ];
				} else {
					++$unmatched[ $type ];
					$lost[] = array(
						'type' => $type,
						'old'  => $old,
					);
				}
			}
		}

		// Pass 2: values.
		$written = 0;

		$skipped = array();

		$unresolved = array();
		$total      = 0;
		foreach ( $types as $type ) {
			$file = $dir . '/values-' . $type . 's.ndjson';
			if ( ! is_readable( $file ) ) {
				continue;
			}
			$object = ContentExporter::TYPES[ $type ];
			foreach ( self::read( $file ) as $line ) {
				$new = $maps[ $type ][ absint( $line['id'] ?? 0 ) ] ?? 0;
				if ( ( $new <= 0 && 'option' !== $type ) || ! isset( $maps[ $type ][ absint( $line['id'] ?? 0 ) ] ) || ! is_array( $line['values'] ?? null ) ) {
					continue;
				}
				$keys = is_array( $line['keys'] ?? null ) ? $line['keys'] : array();
				foreach ( $line['values'] as $name => $value ) {
					$def = $this->pick( $defs, (string) $name, (string) ( $keys[ $name ] ?? '' ) );
					if ( null === $def ) {
						$skipped[ (string) $name ] = true;
						continue;
					}
					if ( 'repeater' === $def['type'] && ! is_array( $value ) ) {
						$skipped[ (string) $name ] = true; // A non-array value would wipe the rows.
						continue;
					}
					$miss = array();
					try {
						$out = $this->remap( $def, $value, $maps, $miss );
					} catch ( \Throwable ) {
						$skipped[ (string) $name ] = true;
						continue;
					}
					foreach ( $miss as $ref ) {
						++$total;
						if ( count( $unresolved ) < self::LIST_MAX ) {
							$unresolved[] = array(
								'type'  => $type,
								'id'    => $new,
								'field' => (string) $name . ( '' !== $ref['sub'] ? '.' . $ref['sub'] : '' ),
								'old'   => $ref['old'],
							);
						}
					}
					if ( $dryRun ) {
						++$written;
						continue;
					}
					try {
						if ( 'repeater' === $def['type'] ) {
							$this->store->setRows( $object, $new, $def['key'], is_array( $out ) ? array_values( $out ) : array() );
						} else {
							$this->store->set( $object, $new, $def['key'], $out );
						}
						++$written;
					} catch ( \Throwable ) {
						$skipped[ (string) $name ] = true; // The store does not know the field, or rejected this value; the rest go on.
					}
				}
			}
		}
		return array(
			'matched'          => $matched,
			'unmatched'        => $unmatched,
			'unmatched_list'   => array_slice( $lost, 0, self::LIST_MAX ),
			'written'          => $written,
			'skipped_fields'   => array_keys( $skipped ),
			'unresolved_total' => $total,
			'unresolved'       => $unresolved,
			'dry_run'          => $dryRun,
		);
	}

	/**
	 * The local field a package value goes to: the field key the package recorded for a shared name when this site
	 * has it, else the only field with that name. A name several fields here share, with no key to tell them apart,
	 * is skipped rather than written to a field that may belong to another post type or object.
	 *
	 * @param array<string,array<string,array<string,mixed>>> $defs Fields by name, then by key.
	 * @param string                                          $name Field name in the package.
	 * @param string                                          $key  Field key the package recorded, or ''.
	 * @return array<string,mixed>|null
	 */
	private function pick( array $defs, string $name, string $key ): ?array {
		$same = $defs[ $name ] ?? array();
		if ( '' !== $key && isset( $same[ $key ] ) ) {
			return $same[ $key ];
		}
		return 1 === count( $same ) ? reset( $same ) : null;
	}

	/**
	 * Rewrite the references of one field value.
	 *
	 * @param array<string,mixed>                  $def   Field definition from definitions().
	 * @param mixed                                $value Exported value.
	 * @param array<string,array<int,int>>         $maps  Old to local IDs per object type.
	 * @param array<int,array{old:int,sub:string}> $miss  Out: references with no match.
	 * @return mixed
	 */
	private function remap( array $def, mixed $value, array $maps, array &$miss ): mixed {
		if ( 'repeater' === $def['type'] ) {
			if ( ! is_array( $value ) ) {
				return $value;
			}
			foreach ( $value as $i => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				foreach ( $def['subs'] as $name => $sub ) {
					if ( ! array_key_exists( $name, $row ) ) {
						continue;
					}
					$value[ $i ][ $name ] = $this->mapField( (string) $sub['type'], $row[ $name ], $maps, $miss, $name );
				}
			}
			return $value;
		}
		return $this->mapField( (string) $def['type'], $value, $maps, $miss, '' );
	}

	/**
	 * Map one value by its field type.
	 *
	 * @param string                               $type  Field type.
	 * @param mixed                                $value Value.
	 * @param array<string,array<int,int>>         $maps  Old to local IDs.
	 * @param array<int,array{old:int,sub:string}> $miss  Misses, appended to.
	 * @param string                               $sub   Sub-field name for the report.
	 * @return mixed
	 */
	private function mapField( string $type, mixed $value, array $maps, array &$miss, string $sub ): mixed {
		$key = null;
		if ( in_array( $type, self::POST_REFS, true ) ) {
			$key = 'post';
		} elseif ( 'user' === $type ) {
			$key = 'user';
		} elseif ( 'taxonomy' === $type ) {
			$key = 'term';
		}
		if ( null === $key ) {
			return $value;
		}
		$lost = array();
		$out  = ImportRemapper::mapValue( $value, $maps[ $key ], $lost );
		foreach ( $lost as $old ) {
			$miss[] = array(
				'old' => $old,
				'sub' => $sub,
			);
		}
		return $out;
	}

	/**
	 * Fields by name, then by key, with Series sub-fields; seamless clones are replaced by the fields they add.
	 *
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private function definitions(): array {
		$out = array();
		$this->collect( (array) ( $this->fields )(), $out );
		return $out;
	}

	/**
	 * Add fields, expanding seamless clones.
	 *
	 * @param array<int|string,mixed>                         $fields ACF-format fields.
	 * @param array<string,array<string,array<string,mixed>>> $out    Definitions by name, then by key.
	 * @param int                                             $depth  Clone nesting so far.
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
			$subs = array();
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				if ( is_array( $sub ) && ! empty( $sub['name'] ) ) {
					$subs[ (string) $sub['name'] ] = array( 'type' => (string) ( $sub['type'] ?? '' ) );
				}
			}
			$out[ (string) $field['name'] ][ (string) $field['key'] ] = array(
				'key'  => (string) $field['key'],
				'type' => (string) ( $field['type'] ?? '' ),
				'subs' => $subs,
			);
		}
	}

	/**
	 * Lines of an NDJSON file, decoded; bad lines are skipped.
	 *
	 * @param string $path File.
	 * @return \Generator<int,array<string,mixed>>
	 */
	private static function read( string $path ): \Generator {
		$handle = is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return;
		}
		while ( ! feof( $handle ) ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$data = json_decode( trim( $line ), true );
			if ( is_array( $data ) ) {
				yield $data;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Unpack a package zip into a new directory.
	 *
	 * @param string $zip Zip file.
	 * @param string $dir Existing empty directory.
	 * @return bool
	 */
	public static function unzip( string $zip, string $dir ): bool {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return false;
		}
		$archive = new \ZipArchive();
		if ( true !== $archive->open( $zip ) ) {
			return false;
		}
		// Only the known flat package files are extracted, never a path from the archive.
		$allowed = array( 'manifest.json', 'manifest.ndjson', 'schema.json' );
		foreach ( array_keys( ContentExporter::TYPES ) as $type ) {
			$allowed[] = 'values-' . $type . 's.ndjson';
		}
		$ok = true;
		foreach ( $allowed as $name ) {
			$stat = $archive->statName( $name );
			if ( false === $stat ) {
				continue;
			}
			if ( $stat['size'] > self::ENTRY_MAX ) {
				$ok = false;
				continue;
			}
			$in  = $archive->getStream( $name );
			$out = fopen( rtrim( $dir, '/\\' ) . '/' . $name, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $in || false === $out ) {
				$ok = false;
				if ( false !== $out ) {
					fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				continue;
			}
			// Copy in chunks and stop at the cap, whatever size the archive header claims.
			$bytes = 0;
			while ( ! feof( $in ) ) {
				$chunk = fread( $in, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				$bytes += strlen( $chunk );
				if ( $bytes > self::ENTRY_MAX ) {
					$ok = false;
					break;
				}
				if ( strlen( $chunk ) !== fwrite( $out, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					$ok = false;
					break;
				}
			}
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( ! $ok ) {
				wp_delete_file( rtrim( $dir, '/\\' ) . '/' . $name ); // A partial file is never left behind.
			}
		}
		$archive->close();
		return $ok;
	}
}
