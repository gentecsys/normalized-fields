<?php
/**
 * Rewrite references after a WordPress (WXR) import.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

use NF\Install\Upgrader;
use NF\Storage\ObjectType;
use NF\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * During a WordPress Importer run the posts get new IDs, so image, file, gallery, relationship and post object values
 * that arrived with the old IDs point at the wrong posts or at nothing. This service records the importer's old-to-new
 * post IDs and, when the import ends, rewrites those values on the imported posts, one batch per field.
 *
 * The values themselves land in NF through the core meta API (the meta interceptor), so nothing here reads wp_postmeta.
 * A reference whose target was not imported stays as it is and is listed (capped) in the `nf_import_unresolved` option
 * and in the `nf/import/remapped` action. User and term references are not remapped yet. Group fields are not
 * remapped yet. Runs only inside an import request; never writes while the schema is behind.
 */
final class ImportRemapper {

	public const UNRESOLVED_OPTION = 'nf_import_unresolved';
	public const LIST_MAX          = 200;

	/**
	 * Field types holding post IDs, as a single value or a list.
	 *
	 * @var string[]
	 */
	private const POST_TYPES = array( 'image', 'file', 'gallery', 'relationship', 'post_object', 'page_link' );

	/**
	 * Old post ID => new post ID for the import in progress.
	 *
	 * @var array<int,int>
	 */
	private array $map = array();

	/**
	 * Old ID of the post the importer is processing now.
	 *
	 * @var int
	 */
	private int $current = 0;

	/**
	 * Constructor.
	 *
	 * @param Store    $store  Value store.
	 * @param \Closure $fields Top-level fields to check: fn(): array<int,array<string,mixed>>, ACF-format arrays with `key`, `name`, `type` and `sub_fields`.
	 */
	public function __construct( private Store $store, private \Closure $fields ) {}

	/**
	 * Add the importer hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'import_start', array( $this, 'reset' ) );
		add_filter( 'wp_import_post_data_raw', array( $this, 'onRawPost' ) );
		add_action( 'wp_insert_post', array( $this, 'onInsert' ), 10, 3 );
		add_action( 'import_end', array( $this, 'onEnd' ) );
	}

	/**
	 * Forget the map (import start, or after the remap).
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->map     = array();
		$this->current = 0;
	}

	/**
	 * Filter `wp_import_post_data_raw`: note the old ID of the post being imported.
	 *
	 * @param mixed $post Importer's post array.
	 * @return mixed Unchanged.
	 */
	public function onRawPost( mixed $post ): mixed {
		$this->current = is_array( $post ) ? absint( $post['post_id'] ?? 0 ) : 0;
		return $post;
	}

	/**
	 * Action `wp_insert_post`: pair the first new post after a raw post with its old ID.
	 *
	 * @param mixed $post_id New post ID.
	 * @param mixed $post    Post object.
	 * @param mixed $update  Whether this updates an existing post.
	 * @return void
	 */
	public function onInsert( mixed $post_id, mixed $post = null, mixed $update = false ): void {
		if ( $this->current <= 0 || $update || isset( $this->map[ $this->current ] ) ) {
			return;
		}
		if ( is_object( $post ) && 'revision' === ( $post->post_type ?? '' ) ) {
			return;
		}
		$this->map[ $this->current ] = absint( $post_id );
		$this->current               = 0;
	}

	/**
	 * Action `import_end`: rewrite the references of the imported posts.
	 *
	 * @return void
	 */
	public function onEnd(): void {
		$map = $this->map;
		$this->reset();
		if ( array() === $map ) {
			return;
		}
		if ( ! Upgrader::isCurrent() ) {
			// Values of this import could not land in NF; ask for a full re-copy after the upgrade, as the bridge does.
			$flag = get_option( Upgrader::NEEDS_RESYNC );
			if ( false === $flag ) {
				update_option(
					Upgrader::NEEDS_RESYNC,
					array(
						'since'    => time(),
						'objects'  => array(),
						'overflow' => true,
					),
					false
				);
			} elseif ( is_array( $flag ) && empty( $flag['overflow'] ) ) {
				$flag['overflow'] = true;
				update_option( Upgrader::NEEDS_RESYNC, $flag, false );
			}
			do_action( 'nf/import/schema_behind', array_values( $map ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return;
		}
		$report = $this->remap( $map );
		update_option( self::UNRESOLVED_OPTION, $report, false );
		/**
		 * An import's references were rewritten.
		 *
		 * @param array<string,mixed> $report `remapped` count, `unresolved_total` and `unresolved` (capped list of post, field, old ID).
		 */
		do_action( 'nf/import/remapped', $report ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Rewrite every reference field of the posts in the map.
	 *
	 * @param array<int,int> $map Old post ID => new post ID.
	 * @return array<string,mixed> Report: remapped, unresolved_total, unresolved.
	 */
	public function remap( array $map ): array {
		$ids        = array_values( array_unique( array_map( 'intval', array_values( $map ) ) ) );
		$remapped   = 0;
		$unresolved = array();
		$total      = 0;
		foreach ( (array) ( $this->fields )() as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$key  = (string) $field['key'];
			$type = (string) ( $field['type'] ?? '' );
			try {
				if ( in_array( $type, self::POST_TYPES, true ) ) {
					foreach ( $this->store->getMany( ObjectType::Post, $ids, $key ) as $id => $value ) {
						$miss = array();
						$new  = self::mapValue( $value, $map, $miss );
						$this->note( $unresolved, $total, $miss, $id, (string) ( $field['name'] ?? $key ) );
						if ( $new !== $value ) {
							$this->store->set( ObjectType::Post, (int) $id, $key, $new );
							++$remapped;
						}
					}
				} elseif ( 'repeater' === $type ) {
					$subs = array();
					foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
						if ( is_array( $sub ) && in_array( (string) ( $sub['type'] ?? '' ), self::POST_TYPES, true ) && ! empty( $sub['name'] ) ) {
							$subs[] = (string) $sub['name'];
						}
					}
					if ( array() === $subs ) {
						continue;
					}
					foreach ( $this->store->getRowsMany( ObjectType::Post, $ids, $key ) as $id => $rows ) {
						$changed = false;
						foreach ( $rows as $i => $row ) {
							foreach ( $subs as $name ) {
								if ( ! array_key_exists( $name, $row ) ) {
									continue;
								}
								$miss = array();
								$new  = self::mapValue( $row[ $name ], $map, $miss );
								$this->note( $unresolved, $total, $miss, $id, (string) ( $field['name'] ?? $key ) . '.' . $name );
								if ( $new !== $row[ $name ] ) {
									$rows[ $i ][ $name ] = $new;
									$changed             = true;
								}
							}
						}
						if ( $changed ) {
							$this->store->setRows( ObjectType::Post, (int) $id, $key, $rows );
							++$remapped;
						}
					}
				}
			} catch ( \InvalidArgumentException ) {
				continue; // A field the store does not know yet holds no values.
			}
		}
		return array(
			'remapped'         => $remapped,
			'unresolved_total' => $total,
			'unresolved'       => $unresolved,
		);
	}

	/**
	 * Map a value (one ID or a list) through the old-to-new table. Non-numeric entries, such as page link URLs, and
	 * IDs not in the table are kept.
	 *
	 * @param mixed          $value Stored value.
	 * @param array<int,int> $map   Old post ID => new post ID.
	 * @param int[]          $miss  Out: IDs found in the value but not in the table.
	 * @return mixed Same shape as the input.
	 */
	public static function mapValue( mixed $value, array $map, array &$miss = array() ): mixed {
		$miss = array();
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $one ) {
				$out[ $k ] = self::mapOne( $one, $map, $miss );
			}
			return $out;
		}
		return self::mapOne( $value, $map, $miss );
	}

	/**
	 * Map one entry.
	 *
	 * @param mixed          $one  Entry.
	 * @param array<int,int> $map  Old to new.
	 * @param int[]          $miss Misses, appended to.
	 * @return mixed
	 */
	private static function mapOne( mixed $one, array $map, array &$miss ): mixed {
		if ( ! is_int( $one ) && ! ( is_string( $one ) && ctype_digit( $one ) ) ) {
			return $one;
		}
		$old = (int) $one;
		if ( $old <= 0 ) {
			return $one;
		}
		if ( ! isset( $map[ $old ] ) ) {
			$miss[] = $old;
			return $one;
		}
		return is_int( $one ) ? $map[ $old ] : (string) $map[ $old ];
	}

	/**
	 * Add misses to the capped report list.
	 *
	 * @param array<int,array<string,mixed>> $items Report list.
	 * @param int                            $total Running total.
	 * @param int[]                          $miss  IDs not mapped.
	 * @param int|string                     $post  New post ID.
	 * @param string                         $field Field name (Series sub-fields as series.sub).
	 * @return void
	 */
	private function note( array &$items, int &$total, array $miss, int|string $post, string $field ): void {
		foreach ( $miss as $old ) {
			++$total;
			if ( count( $items ) < self::LIST_MAX ) {
				$items[] = array(
					'post'  => (int) $post,
					'field' => $field,
					'old'   => $old,
				);
			}
		}
	}
}
