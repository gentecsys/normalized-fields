<?php
/**
 * Rewrite references after a WordPress (WXR) import.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Install\Upgrader;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * During a WordPress Importer run the posts get new IDs, so image, file, gallery, relationship and post object values
 * that arrived with the old IDs point at the wrong posts or at nothing. This service records the importer's old-to-new
 * post IDs and, when the import ends, rewrites those values on the imported posts, one batch per field.
 *
 * The values themselves land in NF through the core meta API (the meta interceptor), so nothing here reads wp_postmeta.
 * A reference whose target was not imported stays as it is and is listed (capped) in the `nfields_import_unresolved` option
 * and in the `nfields/import/remapped` action. A reference to a post the importer skipped because it already exists points
 * at that post; values of skipped posts are left alone. Term and user references go through the importer's own
 * `processed_terms` and `processed_authors` tables, read from the running importer at the end of the import; a user
 * or term ID the importer did not map is listed as unresolved, never kept silently. Runs only inside an import
 * request; never writes while the schema is behind.
 */
final class ImportRemapper {

	public const UNRESOLVED_OPTION = 'nfields_import_unresolved';
	public const LIST_MAX          = 200;

	/**
	 * Old post ID => new post ID for the import in progress.
	 *
	 * @var array<int,int>
	 */
	private array $map = array();

	/**
	 * New IDs of the posts this import created; only their values are rewritten.
	 *
	 * @var array<int,true>
	 */
	private array $created = array();

	/**
	 * Posts the importer skipped because they exist (new ID => true). The importer still adds the file's postmeta to
	 * them, with the file's old IDs; their NF field rows are dropped so the values they have stay as they are.
	 *
	 * @var array<int,true>
	 */
	private array $existing = array();

	/**
	 * Old ID of the post the importer is processing now.
	 *
	 * @var int
	 */
	private int $current = 0;

	/**
	 * Post type of the post the importer is processing now.
	 *
	 * @var string
	 */
	private string $currentType = '';

	/**
	 * The running WordPress Importer, whose public mapping tables hold the term and author maps.
	 *
	 * @var object|null
	 */
	private ?object $importer = null;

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
		add_action( 'import_start', array( $this, 'start' ) );
		add_filter( 'wp_import_post_data_raw', array( $this, 'onRawPost' ) );
		add_filter( 'wp_import_existing_post', array( $this, 'onExisting' ), 10, 2 );
		add_action( 'wp_insert_post', array( $this, 'onInsert' ), 10, 3 );
		add_action( 'add_attachment', array( $this, 'onAttachment' ) );
		add_action( 'wp_import_insert_post', array( $this, 'onImported' ), 10, 2 );
		add_action( 'import_end', array( $this, 'onEnd' ) );
		add_filter( 'add_post_metadata', array( $this, 'onMetaAdd' ), 1, 3 );
	}

	/**
	 * Filter `add_post_metadata` (before NF's own): an NF field row the importer adds to a post it skipped is dropped.
	 *
	 * Rewriting such rows after the import cannot be done safely: a field the add left unchanged already holds new IDs,
	 * and a new ID can equal another post's old ID in the file. Rows of other plugins pass.
	 *
	 * @param mixed $check Short-circuit value.
	 * @param mixed $post  Post ID.
	 * @param mixed $key   Meta key.
	 * @return mixed True to skip the row, else unchanged.
	 */
	public function onMetaAdd( mixed $check, mixed $post = 0, mixed $key = '' ): mixed {
		$id = is_numeric( $post ) ? (int) $post : 0;
		if ( null !== $check || ! isset( $this->existing[ $id ] ) || ! is_string( $key ) || '' === $key ) {
			return $check;
		}
		return $this->isFieldRow( $key ) ? true : $check;
	}

	/**
	 * Whether a meta key is a row of an NF field: its name, its `_name` reference row, or a sub-field row of a Group or
	 * Series (`name_…`).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private function isFieldRow( string $key ): bool {
		$name = '_' === $key[0] ? substr( $key, 1 ) : $key;
		foreach ( (array) ( $this->fields )() as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) ) {
				continue;
			}
			$own = (string) $field['name'];
			if ( $own === $name ) {
				return true;
			}
			if ( ! empty( $field['sub_fields'] ) && str_starts_with( $name, $own . '_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Action `import_start`: reset, and keep the importer object that fired it (the action passes nothing).
	 *
	 * @return void
	 */
	public function start(): void {
		$this->reset();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 12 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$object = $frame['object'] ?? null;
			if ( is_object( $object ) && property_exists( $object, 'processed_terms' ) && property_exists( $object, 'processed_authors' ) ) {
				$this->importer = $object;
				break;
			}
		}
	}

	/**
	 * Old-to-new IDs from one of the importer's public tables.
	 *
	 * @param string $property `processed_terms` or `processed_authors`.
	 * @return array<int,int>|null Null when no importer is known.
	 */
	private function importerMap( string $property ): ?array {
		if ( null === $this->importer || ! isset( $this->importer->$property ) || ! is_array( $this->importer->$property ) ) {
			return null;
		}
		$out = array();
		foreach ( $this->importer->$property as $old => $new ) {
			if ( is_numeric( $old ) && is_numeric( $new ) && (int) $old > 0 && (int) $new > 0 ) {
				$out[ (int) $old ] = (int) $new;
			}
		}
		return $out;
	}

	/**
	 * Forget the map (import start, or after the remap).
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->map         = array();
		$this->created     = array();
		$this->existing    = array();
		$this->current     = 0;
		$this->currentType = '';
		$this->importer    = null;
	}

	/**
	 * Filter `wp_import_post_data_raw`: note the old ID of the post being imported.
	 *
	 * @param mixed $post Importer's post array.
	 * @return mixed Unchanged.
	 */
	public function onRawPost( mixed $post ): mixed {
		$this->current     = is_array( $post ) ? absint( $post['post_id'] ?? 0 ) : 0;
		$this->currentType = is_array( $post ) ? (string) ( $post['post_type'] ?? '' ) : '';
		return $post;
	}

	/**
	 * Filter `wp_import_existing_post`: a post already on the site is skipped by the importer, so references to its old
	 * ID point at the existing post. Its own values are not rewritten.
	 *
	 * @param mixed $existing Existing post ID, or 0.
	 * @param mixed $post     Importer's post array.
	 * @return mixed Unchanged.
	 */
	public function onExisting( mixed $existing, mixed $post = null ): mixed {
		$id  = is_numeric( $existing ) ? (int) $existing : 0;
		$old = is_array( $post ) ? absint( $post['post_id'] ?? 0 ) : 0;
		if ( $id > 0 && $old > 0 && get_post_type( $id ) === (string) ( $post['post_type'] ?? '' ) ) {
			$this->map[ $old ]     = $id;
			$this->existing[ $id ] = true; // The importer skips this post only when the types match, as checked here.
		}
		return $existing;
	}

	/**
	 * Action `wp_import_insert_post`: the importer's own pairing of a new post (not attachments) with its old ID.
	 *
	 * @param mixed $post_id New post ID, or a WP_Error.
	 * @param mixed $old     Old post ID.
	 * @return void
	 */
	public function onImported( mixed $post_id, mixed $old = 0 ): void {
		$id  = is_numeric( $post_id ) ? (int) $post_id : 0;
		$old = absint( $old );
		if ( $id <= 0 || $old <= 0 ) {
			return;
		}
		$was = $this->map[ $old ] ?? 0;
		if ( $was > 0 && $was !== $id ) {
			unset( $this->created[ $was ] ); // Another post was inserted first (by a hook) and paired by mistake.
		}
		$this->map[ $old ]    = $id;
		$this->created[ $id ] = true;
		$this->current        = 0;
	}

	/**
	 * Action `add_attachment`: core fires no `wp_insert_post` for attachments, and the importer no
	 * `wp_import_insert_post`, so a new attachment is paired here with the old ID of the attachment being imported.
	 *
	 * @param mixed $post_id New attachment ID.
	 * @return void
	 */
	public function onAttachment( mixed $post_id ): void {
		if ( 'attachment' !== $this->currentType ) {
			return;
		}
		$this->onInsert( $post_id, (object) array( 'post_type' => 'attachment' ), false );
	}

	/**
	 * Action `wp_insert_post`: pair the first new post of the same type after a raw post with its old ID (menu items
	 * get no `wp_import_insert_post`; for other posts that hook then confirms the pair).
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
		$type = is_object( $post ) ? (string) ( $post->post_type ?? '' ) : '';
		if ( 'revision' === $type || ( '' !== $this->currentType && '' !== $type && $type !== $this->currentType ) ) {
			return;
		}
		$id = absint( $post_id );
		if ( $id <= 0 ) {
			return;
		}
		$this->map[ $this->current ] = $id;
		$this->created[ $id ]        = true;
		$this->current               = 0;
	}

	/**
	 * Action `import_end`: rewrite the references of the imported posts.
	 *
	 * @return void
	 */
	public function onEnd(): void {
		$map     = $this->map;
		$created = array_keys( $this->created );
		$extra   = array();
		$terms   = $this->importerMap( 'processed_terms' );
		$users   = $this->importerMap( 'processed_authors' );
		if ( null !== $terms ) {
			$extra['term'] = $terms;
		}
		if ( null !== $users ) {
			$extra['user'] = $users;
		}
		$this->reset();
		if ( array() === $map || array() === $created ) {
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
			do_action( 'nfields/import/schema_behind', $created ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return;
		}
		$report = $this->remap( $map, $created, $extra );
		update_option( self::UNRESOLVED_OPTION, $report, false );
		/**
		 * An import's references were rewritten.
		 *
		 * @param array<string,mixed> $report `remapped` count, `unresolved_total` and `unresolved` (capped list of post, field, old ID).
		 */
		do_action( 'nfields/import/remapped', $report ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Rewrite every reference field of the given posts.
	 *
	 * @param array<int,int>               $map   Old post ID => new post ID.
	 * @param int[]|null                   $ids   Posts to rewrite; null for every new ID in the map.
	 * @param array<string,array<int,int>> $extra Old to new IDs of other kinds: `term`, `user`; a kind left out is not mapped.
	 * @return array<string,mixed> Report: remapped, unresolved_total, unresolved.
	 */
	public function remap( array $map, ?array $ids = null, array $extra = array() ): array {
		$ids        = array_values( array_unique( array_map( 'intval', $ids ?? array_values( $map ) ) ) );
		$remapped   = 0;
		$unresolved = array();
		$total      = 0;
		$maps       = array( 'post' => $map ) + $extra;
		$kinds      = array_keys( $maps );
		foreach ( (array) ( $this->fields )() as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$key = (string) $field['key'];
			if ( ! ReferenceMap::holds( $field, $kinds ) ) {
				continue;
			}
			$name = (string) ( $field['name'] ?? $key );
			try {
				if ( 'repeater' === ( $field['type'] ?? '' ) ) {
					foreach ( $this->store->getRowsMany( ObjectType::Post, $ids, $key ) as $id => $rows ) {
						$miss = array();
						$new  = ReferenceMap::value( $field, $rows, $maps, $miss );
						$this->notePaths( $unresolved, $total, $miss, $id, $name );
						if ( $new !== $rows ) {
							$this->store->setRows( ObjectType::Post, (int) $id, $key, $new );
							++$remapped;
						}
					}
				} else {
					foreach ( $this->store->getMany( ObjectType::Post, $ids, $key ) as $id => $value ) {
						$miss = array();
						$new  = ReferenceMap::value( $field, $value, $maps, $miss );
						$this->notePaths( $unresolved, $total, $miss, $id, $name );
						if ( $new !== $value ) {
							$this->store->set( ObjectType::Post, (int) $id, $key, $new );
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
	 * @param int[]|null     $miss  Out: IDs found in the value but not in the table.
	 * @param-out int[]      $miss
	 * @return mixed Same shape as the input.
	 */
	public static function mapValue( mixed $value, array $map, ?array &$miss = null ): mixed {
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
	 * Note misses with their sub-field paths ({@see ReferenceMap::value()}).
	 *
	 * @param array<int,array<string,mixed>>       $items Report list.
	 * @param int                                  $total Running total.
	 * @param array<int,array{old:int,sub:string}> $miss  IDs not mapped, with the path below the field.
	 * @param int|string                           $post  New post ID.
	 * @param string                               $field Field name.
	 * @return void
	 */
	private function notePaths( array &$items, int &$total, array $miss, int|string $post, string $field ): void {
		foreach ( $miss as $one ) {
			$this->note( $items, $total, array( $one['old'] ), $post, $field . ( '' !== $one['sub'] ? '.' . $one['sub'] : '' ) );
		}
	}

	/**
	 * Note misses of one field.
	 *
	 * @param array<int,array<string,mixed>> $items Capped list, appended to.
	 * @param int                            $total Running total.
	 * @param int[]                          $miss  Old IDs with no match.
	 * @param int|string                     $post  Post being rewritten.
	 * @param string                         $field Field name, with the sub-field path.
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
