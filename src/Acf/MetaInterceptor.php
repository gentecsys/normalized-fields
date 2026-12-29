<?php
/**
 * Layer 1 compatibility: answer the core meta API for NF-managed keys.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Backend\BackendInterface;
use NFields\Core\Ownership;
use NFields\Install\Upgrader;
use NFields\Loading\FieldLoader;
use NFields\Pivot\FieldScope;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Routes get/add/update/delete_{type}_metadata for NF-managed field names to the NF store.
 *
 * Only active in standalone mode (ACF absent), where NF owns the values; with ACF active the Bridge
 * mirrors ACF's own postmeta writes instead. Top-level scalar and multi-valued fields are covered.
 * Series and Group raw meta reads (count, `rows_0_name`, `group_sub`, nested groups and the `_` reference rows)
 * are answered; Series raw writes (count, scalar sub-fields, their `_` rows and deletes) go to NF rows; Group raw writes are not intercepted yet and fall through to core.
 *
 * Write-both (bridge sites, Ownership::writesBoth()): a write or delete NF makes for a read-nf collection is passed on
 * to core as well, `_` reference rows included, so ACF's rows stay current and the collection can be handed back.
 *
 * While the schema is behind, writes and deletes of NF-managed names are refused (owner, 2026-11-13): they
 * must not land in wp_postmeta, where NF would never see them. Reads fall through to core until the upgrade.
 */
final class MetaInterceptor {

	/**
	 * Meta types handled, mapped to NF object types.
	 *
	 * @var array<string,ObjectType>
	 */
	private const TYPES = array(
		'post'    => ObjectType::Post,
		'term'    => ObjectType::Term,
		'user'    => ObjectType::User,
		'comment' => ObjectType::Comment,
	);

	/**
	 * Top-level fields by name for the current table prefix (null = not a managed name).
	 *
	 * @var array<string,array{key:string,table:DataTable,multi:bool,name?:string}|null>
	 */
	private array $names = array();

	/**
	 * Top-level field rows of a name on a post type: those attached to it in field group order, then the others.
	 *
	 * @var array<string,array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>}>
	 */
	private array $sameName = array();

	/**
	 * Field map generation the top-level rows were loaded at.
	 *
	 * @var int
	 */
	private int $generation = -1;

	/**
	 * Memo of overlay(), per table prefix, object type and ID.
	 *
	 * @var array<string,array<string,array<int,mixed>>>
	 */
	private array $overlays = array();

	/**
	 * Top-level group-like field names by table prefix (nfields_fields table => name => true).
	 *
	 * @var array<string,array<string,bool>>
	 */
	private array $groupNames = array();

	/**
	 * Managed-name lookups made while the schema is behind.
	 *
	 * @var array<string,bool>
	 */
	private array $managed = array();

	/**
	 * Re-entrancy guard for the full-array read.
	 *
	 * @var bool
	 */
	private bool $reading = false;

	/**
	 * Set while a write-both call passes the same write on to core: every filter here stands aside.
	 *
	 * @var bool
	 */
	private bool $passing = false;

	/**
	 * Default ceiling on the rows one raw meta write may create in a Series.
	 */
	private const SERIES_ROW_CEILING = 10000;

	/**
	 * Memo of Ownership::writesBoth() per field key.
	 *
	 * @var array<string,bool>
	 */
	private array $both = array();

	/**
	 * Constructor.
	 *
	 * @param Store            $store  Store.
	 * @param BackendInterface $db     Backend.
	 * @param \Closure|null    $active Whether interception is on: fn(): bool. Defaults to "ACF is not loaded".
	 * @param \Closure|null    $typeOf ACF type of a field key: fn( string ): string. Defaults to acf_get_field() when present.
	 * @param Ownership|null   $owner  Field ownership: only NF-owned fields are answered. Without it, interception is on while ACF is absent.
	 * @param FieldLoader|null $loader Post reads through the batched loader (one query per field per result set).
	 */
	public function __construct( private Store $store, private BackendInterface $db, private ?\Closure $active = null, private ?\Closure $typeOf = null, private ?Ownership $owner = null, private ?FieldLoader $loader = null ) {}

	/**
	 * A stored value, through the loader for posts.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Field key (a value field).
	 * @return mixed
	 */
	private function value( ObjectType $type, int $id, string $key ): mixed {
		return null !== $this->loader && ObjectType::Post === $type && $id > 0 ? $this->loader->get( $id, $key ) : $this->store->get( $type, $id, $key );
	}

	/**
	 * A Series' rows, through the loader for posts.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Series field key.
	 * @return array<int,array<string,mixed>>
	 */
	private function rowsOf( ObjectType $type, int $id, string $key ): array {
		return null !== $this->loader && ObjectType::Post === $type && $id > 0 ? $this->loader->rows( $id, $key ) : $this->store->getRows( $type, $id, $key );
	}

	/**
	 * Top-level fields an object holds anything for, through the loader for posts.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array<int,true>
	 */
	private function present( ObjectType $type, int $id ): array {
		return null !== $this->loader && ObjectType::Post === $type ? $this->loader->present( $id ) : $this->store->topLevelWithValues( $type, $id );
	}

	/**
	 * ACF type of a field key, empty when unknown.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function acfType( string $key ): string {
		if ( isset( $this->acfTypes[ $key ] ) ) {
			return $this->acfTypes[ $key ];
		}
		if ( null !== $this->typeOf ) {
			return (string) ( $this->typeOf )( $key );
		}
		$f                      = \NFields\Plugin::registeredField( $key );
		$type                   = is_array( $f ) ? (string) ( $f['type'] ?? '' ) : '';
		$this->acfTypes[ $key ] = $type;
		return $type;
	}

	/**
	 * ACF field types by key (memo of acfType()).
	 *
	 * @var array<string,string>
	 */
	private array $acfTypes = array();

	/**
	 * Whether NF owns a field key (always, without a stored mode or an ownership service). Memoised per key.
	 *
	 * @param string $key Field key.
	 * @return bool
	 */
	private function ownsKey( string $key ): bool {
		if ( null === $this->owner || null === $this->owner->mode() ) {
			return true;
		}
		return $this->owned[ $key ] ??= $this->owner->owns( $key );
	}

	/**
	 * Memo of ownsKey().
	 *
	 * @var array<string,bool>
	 */
	private array $owned = array();

	/**
	 * Raw meta value of a stored field.
	 *
	 * @param mixed                                        $stored Store value.
	 * @param array{key:string,table:DataTable,multi:bool} $def    Field.
	 * @return mixed
	 */
	private function toMeta( mixed $stored, array $def ): mixed {
		return TypeMap::fieldMeta( $stored, $this->acfType( $def['key'] ), $def['table'], $def['multi'] );
	}

	/**
	 * Add the four filters for every supported meta type.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( array_keys( self::TYPES ) as $type ) {
			add_filter( "get_{$type}_metadata", array( $this, 'get' ), 10, 5 );
			add_filter( "add_{$type}_metadata", array( $this, 'add' ), 10, 5 );
			add_filter( "update_{$type}_metadata", array( $this, 'update' ), 10, 5 );
			add_filter( "delete_{$type}_metadata", array( $this, 'delete' ), 10, 5 );
		}
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'nfields/ownership/changed', array( $this, 'onOwnershipChanged' ), 10, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * A collection's stage changed: drop every memo that depends on ownership.
	 *
	 * @return void
	 */
	public function onOwnershipChanged(): void {
		$this->owned    = array();
		$this->both     = array();
		$this->names    = array();
		$this->overlays = array();
	}

	/**
	 * Whether a write to an owned field also goes to wp_postmeta (Ownership::writesBoth()), memoised per key.
	 *
	 * @param string $key Field key.
	 * @return bool
	 */
	private function writesBoth( string $key ): bool {
		if ( null === $this->owner ) {
			return false;
		}
		return $this->both[ $key ] ??= $this->owner->writesBoth( $key );
	}

	/**
	 * Write-both: pass a write NF has made on to core as well, with every filter here standing aside.
	 * The filter got the key and value unslashed; core unslashes again, so they are slashed back.
	 *
	 * @param string $op    add, update or delete.
	 * @param int    $id    Object ID.
	 * @param string $key   Meta key.
	 * @param mixed  $value Value (delete: the value to match, '' for any).
	 * @param mixed  $extra add: unique flag; update: previous value.
	 * @param bool   $exact Return core's result as it is (a write NF did not make).
	 * @return mixed Core's result; true when core changed nothing (its row already held the value), unless exact.
	 */
	private function alsoCore( string $op, int $id, string $key, mixed $value, mixed $extra = null, bool $exact = false ): mixed {
		$meta = array_search( $this->typeOfFilter(), self::TYPES, true );
		if ( false === $meta ) {
			return true;
		}
		$this->passing = true;
		try {
			$result = match ( $op ) {
				'add'    => add_metadata( $meta, $id, wp_slash( $key ), wp_slash( $value ), (bool) $extra ),
				'update' => update_metadata( $meta, $id, wp_slash( $key ), wp_slash( $value ), $extra ),
				default  => delete_metadata( $meta, $id, wp_slash( $key ), wp_slash( $value ) ),
			};
		} finally {
			$this->passing = false;
		}
		return false === $result && ! $exact ? true : $result;
	}

	/**
	 * Whether interception is on.
	 *
	 * @return bool
	 */
	private function isActive(): bool {
		if ( null !== $this->active ) {
			return (bool) ( $this->active )();
		}
		$mode = $this->owner?->mode();
		if ( null !== $mode ) {
			return $this->owner->anyOwnedIn( $mode );
		}
		return ! defined( 'ACF_VERSION' ); // No stored mode (not detected yet): the old gate.
	}

	/**
	 * Resolve a meta key: a managed field name, or an ACF reference row (`_name`).
	 *
	 * @param string          $key  Meta key.
	 * @param ObjectType|null $type Object type of the call.
	 * @param int             $id   Object id of the call.
	 * @return array{0:array{key:string,table:DataTable,multi:bool},1:bool}|null Field and "is reference".
	 */
	private function resolve( string $key, ?ObjectType $type = null, int $id = 0 ): ?array {
		if ( '' === $key ) {
			return null;
		}
		$ref  = '_' === $key[0];
		$name = $ref ? substr( $key, 1 ) : $key;
		$def  = $this->field( $name, $type, $id );
		if ( null === $def || ( ! $ref && DataTable::Rows === $def['table'] ) || DataTable::None === $def['table'] ) {
			return null;
		}
		return array( $def, $ref );
	}

	/**
	 * Look up a top-level field by name, within the collections attached to the object's post type when several define it.
	 *
	 * @param string          $name Field name.
	 * @param ObjectType|null $type Object type of the call.
	 * @param int             $id   Object id of the call.
	 * @return array{key:string,table:DataTable,multi:bool}|null
	 */
	private function field( string $name, ?ObjectType $type = null, int $id = 0 ): ?array {
		$type    = $type ?? ObjectType::Post;
		$subtype = ObjectType::Post === $type && $id > 0 ? (string) get_post_type( $id ) : '';
		if ( ObjectType::Term === $type && count( FieldMap::topRows( $this->db )[ $name ] ?? array() ) > 1 ) {
			$term    = get_term( $id ); // Only a name several fields share needs the taxonomy.
			$subtype = $term instanceof \WP_Term ? $term->taxonomy : '';
		}
		$memo = $this->db->table( 'nfields_fields' ) . '|' . $type->value . '|' . $name . '|' . $subtype;
		if ( FieldMap::generation() !== $this->generation ) {
			// Fields were registered or flushed since the caches were filled.
			$this->names      = array();
			$this->sameName   = array();
			$this->groupNames = array();
			$this->generation = FieldMap::generation();
		}
		if ( array_key_exists( $memo, $this->names ) ) {
			return $this->names[ $memo ];
		}
		if ( ! isset( $this->sameName[ $memo ] ) ) {
			$rows  = FieldMap::topRows( $this->db )[ $name ] ?? array(); // Most meta keys read are not NF fields at all.
			$scope = new FieldScope();
			if ( ObjectType::Post === $type && '' !== $subtype && array() !== $rows && $scope->knowsAttachments() ) {
				// A post answers for the fields of the collections attached to its type; any other same-name field only
				// where the object already holds an NF value. A post type with no collection keeps its meta in core.
				$hits = $scope->attachedRows( $rows, $subtype );
			} else {
				$hits = $scope->candidates( $rows, $type, $subtype );
			}
			$this->sameName[ $memo ] = array( $hits, FieldScope::others( $rows, $hits ) );
		}
		[ $hits, $others ] = $this->sameName[ $memo ];
		$holds             = fn( array $r ): bool => $this->holds( $type, $id, $r );
		// Several fields share the name (ACF allows it, and reads the meta row by name): pick per object, unmemoised.
		$row = FieldScope::pick( $hits, $holds, $others );
		$def = null;
		if ( null !== $row && ( null === $this->owner || null === $this->owner->mode() || $this->owner->owns( (string) $row['field_key'] ) ) ) {
			$def = array(
				'key'   => (string) $row['field_key'],
				'table' => DataTable::from( (string) $row['data_table'] ),
				'multi' => 1 === (int) $row['multi'],
			);
		}
		if ( count( $hits ) < 2 && array() === $others ) {
			$this->names[ $memo ] = $def;
		}
		return $def;
	}

	/**
	 * Whether an object holds anything (a value, rows or a saved-empty marker) for a top-level field row.
	 *
	 * @param ObjectType          $type Object type.
	 * @param int                 $id   Object ID.
	 * @param array<string,mixed> $row  Field row with `field_id`.
	 * @return bool
	 */
	private function holds( ObjectType $type, int $id, array $row ): bool {
		return $id > 0 && isset( $this->present( $type, $id )[ (int) $row['field_id'] ] );
	}

	/**
	 * Filter get_{type}_metadata.
	 *
	 * @param mixed  $check     Short-circuit value.
	 * @param int    $object_id Object ID.
	 * @param string $meta_key  Key ('' for all).
	 * @param bool   $single    Single value.
	 * @param string $meta_type Meta type.
	 * @return mixed
	 */
	public function get( mixed $check, $object_id, $meta_key, $single, $meta_type = '' ): mixed {
		$type = self::TYPES[ $meta_type ] ?? null;
		if ( null !== $check || null === $type || self::$aside || $this->reading || $this->passing || ! $this->isActive() || ! Upgrader::isCurrent() ) {
			return $check;
		}
		$id = (int) $object_id;
		if ( '' === (string) $meta_key ) {
			return $this->all( $type, $id, $meta_type );
		}
		$series = $this->seriesGet( (string) $meta_key, $type, $id );
		if ( null !== $series ) {
			return array() === $series && $single ? '' : $series;
		}
		$empty = false;
		$held  = false;
		$group = $this->groupGet( (string) $meta_key, $type, $id, $empty, $held );
		if ( null !== $group ) {
			if ( $empty || '' !== $group[0] ) {
				return $group;
			}
			return $single ? ( $held ? $group : '' ) : array();
		}
		$hit = $this->resolve( (string) $meta_key, $type, $id );
		if ( null === $hit ) {
			return $check;
		}
		[ $def, $ref ] = $hit;
		if ( DataTable::Rows === $def['table'] ) {
			return $check; // A Series count was answered above; anything else is not a managed key.
		}
		if ( $ref ) {
			$stored = $this->value( $type, $id, $def['key'] );
			$value  = ( ( null === $stored || array() === $stored ) && ! $this->store->isSavedEmpty( $type, $id, $def['key'] ) ) ? '' : $def['key'];
		} else {
			$stored = $this->value( $type, $id, $def['key'] );
			$value  = $this->toMeta( $stored, $def );
			if ( $def['multi'] ) {
				$value = is_array( $value ) ? $value : array();
				if ( array() === $value ) {
					$value = '';
				}
			}
			if ( '' === $value && ( null === $stored || array() === $stored ) && $this->store->isSavedEmptyList( $type, $id, $def['key'] ) ) {
				$value = array();
			}
			if ( '' === $value && ( ( null !== $stored && array() !== $stored ) || $this->store->isSavedEmpty( $type, $id, $def['key'] ) ) ) {
				// Saved empty: core has a row holding '' (ACF then skips the field's default value).
				return array( '' );
			}
		}
		// Core takes element 0 of an array for single reads, and metadata_exists() any array with an element for a row.
		return '' !== $value ? array( $value ) : ( $single ? '' : array() );
	}

	/**
	 * Raw meta of a top-level Series: the row count (`name`), the field key (`_name`), a scalar sub-field
	 * (`name_0_sub`) and its field key (`_name_0_sub`). Nested Series and Group sub-fields fall through.
	 *
	 * @param string     $key  Meta key.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array{0?:mixed}|null One-element list as core expects, empty when there is no such row, or null when the key is not a Series key.
	 */
	private function seriesGet( string $key, ObjectType $type, int $id ): ?array {
		if ( '' === $key ) {
			return null;
		}
		$ref  = '_' === $key[0];
		$name = $ref ? substr( $key, 1 ) : $key;
		// The Series name itself: count or field key.
		$def = $this->field( $name, $type, $id );
		if ( null !== $def && DataTable::Rows === $def['table'] ) {
			if ( $ref ) {
				return $this->hasSeries( $type, $id, $def['key'] ) ? array( $def['key'] ) : array();
			}
			if ( ! $this->hasSeries( $type, $id, $def['key'] ) ) {
				return array();
			}
			return array( self::rowCount( $this->rowsOf( $type, $id, $def['key'] ) ) );
		}
		// A sub-field: `<series>_<n>_<sub>`; the split is ambiguous, so try each `_<digits>_`.
		if ( 1 > preg_match_all( '/_(\d+)_/', $name, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $m[0] as $i => $hit ) {
			$series = $this->field( substr( $name, 0, (int) $hit[1] ), $type, $id );
			if ( null === $series || DataTable::Rows !== $series['table'] ) {
				continue;
			}
			$sub = $this->subField( $series['key'], substr( $name, (int) $hit[1] + strlen( $hit[0] ) ) );
			if ( null === $sub || DataTable::Rows === $sub['table'] || DataTable::None === $sub['table'] ) {
				return null;
			}
			$index = (int) $m[1][ $i ][0];
			$rows  = $this->rowsOf( $type, $id, $series['key'] );
			if ( ! isset( $rows[ $index ] ) || ! array_key_exists( $sub['name'], $rows[ $index ] ) ) {
				return array();
			}
			if ( $ref ) {
				return array( $sub['key'] );
			}
			$value = $this->toMeta( $rows[ $index ][ $sub['name'] ], $sub );
			return array( null === $value ? '' : $value );
		}
		return null;
	}

	/**
	 * Names of top-level group-like fields (data table `none`), loaded once per table prefix.
	 *
	 * @return array<string,bool>
	 */
	private function groupNames(): array {
		$table = $this->db->table( 'nfields_fields' );
		if ( ! isset( $this->groupNames[ $table ] ) ) {
			$this->groupNames[ $table ] = array();
			foreach ( FieldMap::topRows( $this->db ) as $name => $rows ) {
				if ( in_array( DataTable::None->value, array_column( $rows, 'data_table' ), true ) ) {
					$this->groupNames[ $table ][ (string) $name ] = true;
				}
			}
		}
		return $this->groupNames[ $table ];
	}

	/**
	 * Whether a field is a plain Group: link and Google Map parents keep ACF's single serialised value, and
	 * their children carry the pseudo key `<parent>__<name>`.
	 *
	 * @param string $parentKey Parent field key.
	 * @param string $childKey  Child field key.
	 * @param string $childName Child field name.
	 * @return bool
	 */
	private static function isGroupChild( string $parentKey, string $childKey, string $childName ): bool {
		return $childKey !== $parentKey . '__' . $childName;
	}

	/**
	 * Raw meta of a top-level Group: `group_sub`, nested `group_inner_sub` and their `_` reference rows. The
	 * group's own row is ''; a Link or Google Map row is its serialised array. Group-in-Series keys fall through.
	 *
	 * @param string     $key  Meta key.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param bool       $saved_empty Set to true when the key is a link or Google Map saved empty (core has a '' row).
	 * @param bool       $held        Set to true when the group holds any value.
	 * @return array{0:mixed}|null One-element list as core expects, or null when the key is not a Group key.
	 */
	private function groupGet( string $key, ObjectType $type, int $id, bool &$saved_empty = false, bool &$held = false ): ?array {
		if ( '' === $key ) {
			return null;
		}
		$ref   = '_' === $key[0];
		$name  = $ref ? substr( $key, 1 ) : $key;
		$names = $this->groupNames();
		if ( array() === $names ) {
			return null;
		}
		$offset = 0;
		while ( true ) {
			$cut    = strpos( $name, '_', $offset );
			$prefix = false === $cut ? $name : substr( $name, 0, $cut );
			if ( isset( $names[ $prefix ] ) ) {
				$top = $this->field( $prefix, $type, $id );
				if ( null !== $top && DataTable::None === $top['table'] ) {
					$hit = $this->groupLeaf( $top['key'], false === $cut ? '' : substr( $name, $cut + 1 ), array(), $ref );
					if ( null !== $hit ) {
						if ( $hit['key'] === $top['key'] && $this->store->isSavedEmpty( $type, $id, $top['key'] ) ) {
							$saved_empty = true;
							return array( $ref ? $top['key'] : '' );
						}
						$value = $this->store->get( $type, $id, $top['key'] );
						$held  = self::holdsValue( $value );
						return array( $this->groupValue( $hit, $value, $ref ) );
					}
				}
			}
			if ( false === $cut ) {
				return null;
			}
			$offset = $cut + 1;
		}
	}

	/**
	 * Raw write of a Group key (`group_sub`, nested `group_inner_sub`, and the `_` reference rows): the leaf lands in
	 * the group's NF value, the group's own row and the reference rows are not stored (NF holds the field keys).
	 * Link and Google Map parents and Group-in-Series keys are not handled.
	 *
	 * @param string     $key    Meta key.
	 * @param ObjectType $type   Object type.
	 * @param int        $id     Object ID.
	 * @param mixed      $value  Value.
	 * @param bool       $unique Unique flag of an add.
	 * @param bool       $isAdd  Called from add.
	 * @param mixed      $prev   Previous value of an update.
	 * @return mixed Result for the filter, or null when the key is not a Group key NF handles.
	 */
	private function groupWrite( string $key, ObjectType $type, int $id, mixed $value, bool $unique, bool $isAdd, mixed $prev ): mixed {
		if ( '' === $key || array() === $this->groupNames() ) {
			return null;
		}
		$ref    = '_' === $key[0];
		$name   = $ref ? substr( $key, 1 ) : $key;
		$offset = 0;
		$top    = null;
		$leaf   = null;
		while ( true ) {
			$cut    = strpos( $name, '_', $offset );
			$prefix = false === $cut ? $name : substr( $name, 0, $cut );
			if ( isset( $this->groupNames()[ $prefix ] ) ) {
				$found = $this->field( $prefix, $type, $id );
				if ( null !== $found && DataTable::None === $found['table'] ) {
					$hit = $this->groupLeaf( $found['key'], false === $cut ? '' : substr( $name, $cut + 1 ), array(), $ref );
					if ( null !== $hit ) {
						$top  = $found;
						$leaf = $hit;
						break;
					}
				}
			}
			if ( false === $cut ) {
				return null;
			}
			$offset = $cut + 1;
		}
		if ( in_array( $this->acfType( $top['key'] ), array( 'link', 'google_map' ), true ) ) {
			return null;
		}
		$op   = $isAdd ? 'add' : 'update';
		$both = $this->writesBoth( $top['key'] );
		if ( $ref || DataTable::None === $leaf['table'] ) {
			return $both ? $this->alsoCore( $op, $id, $key, $value, $isAdd ? $unique : $prev, true ) : true;
		}
		$list = $value;
		if ( $leaf['multi'] && ! is_array( $value ) ) {
			$list = '' === $value || null === $value ? array() : array( $value );
		}
		try {
			$normal = TypeMap::normalize( $list, $leaf['table'], $leaf['multi'] );
			$whole  = $this->store->get( $type, $id, $top['key'] );
			$whole  = is_array( $whole ) ? $whole : array();
			$whole  = self::setPath( $whole, $leaf['path'], ( null === $normal || array() === $normal ) ? null : $normal );
			$this->store->set( $type, $id, $top['key'], $whole );
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, $key, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		return $both ? $this->alsoCore( $op, $id, $key, $value, $isAdd ? $unique : $prev, true ) : true;
	}

	/**
	 * Put a value at a nested path of a group value.
	 *
	 * @param array<string,mixed> $whole Group value.
	 * @param string[]            $path  Child names, outermost first.
	 * @param mixed               $value Value for the last child.
	 * @return array<string,mixed>
	 */
	private static function setPath( array $whole, array $path, mixed $value ): array {
		$head = (string) array_shift( $path );
		if ( array() === $path ) {
			$whole[ $head ] = $value;
			return $whole;
		}
		$inner          = isset( $whole[ $head ] ) && is_array( $whole[ $head ] ) ? $whole[ $head ] : array();
		$whole[ $head ] = self::setPath( $inner, $path, $value );
		return $whole;
	}

	/**
	 * Whether a group's value holds anything: an unsaved group reads as its sub-fields without values.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function holdsValue( mixed $value ): bool {
		return is_array( $value ) ? array() !== array_filter( $value, self::holdsValue( ... ) ) : null !== $value;
	}

	/**
	 * Resolve the part of a raw key below a group to a leaf definition.
	 *
	 * @param string   $parentKey Group field key.
	 * @param string   $rest      Remaining name below the group ('' for the group itself).
	 * @param string[] $path      Child names walked so far.
	 * @param bool     $ref       Whether this is a `_` reference row.
	 * @return array{key:string,table:DataTable,multi:bool,path:string[]}|null
	 */
	private function groupLeaf( string $parentKey, string $rest, array $path, bool $ref ): ?array {
		if ( '' === $rest ) {
			return array(
				'key'   => $parentKey,
				'table' => DataTable::None,
				'multi' => false,
				'path'  => $path,
			);
		}
		$offset = 0;
		while ( true ) {
			$cut = strpos( $rest, '_', $offset );
			$sub = $this->subField( $parentKey, false === $cut ? $rest : substr( $rest, 0, $cut ) );
			if ( null !== $sub && self::isGroupChild( $parentKey, $sub['key'], $sub['name'] ) && DataTable::Rows !== $sub['table'] ) {
				$next = array( ...$path, $sub['name'] );
				if ( false === $cut ) {
					return array(
						'key'   => $sub['key'],
						'table' => $sub['table'],
						'multi' => $sub['multi'],
						'path'  => $next,
					);
				}
				if ( DataTable::None === $sub['table'] ) {
					$hit = $this->groupLeaf( $sub['key'], substr( $rest, $cut + 1 ), $next, $ref );
					if ( null !== $hit ) {
						return $hit;
					}
				}
			}
			if ( false === $cut ) {
				return null;
			}
			$offset = $cut + 1;
		}
	}

	/**
	 * Raw meta value of a group leaf.
	 *
	 * @param array{key:string,table:DataTable,multi:bool,path:string[]} $leaf  Leaf.
	 * @param mixed                                                      $value Whole group value from the store.
	 * @param bool                                                       $ref   Reference row.
	 * @return mixed
	 */
	private function groupValue( array $leaf, mixed $value, bool $ref ): mixed {
		if ( $ref ) {
			return self::anySet( $value ) ? $leaf['key'] : '';
		}
		foreach ( $leaf['path'] as $step ) {
			$value = is_array( $value ) ? ( $value[ $step ] ?? null ) : null;
		}
		if ( DataTable::None === $leaf['table'] ) {
			if ( ! in_array( $this->acfType( $leaf['key'] ), array( 'link', 'google_map' ), true ) ) {
				return ''; // A group's own row is empty in ACF.
			}
			// Link and Google Map keep one serialised array, as ACF saves it.
			if ( ! self::anySet( $value ) ) {
				return '';
			}
			if ( 'link' === $this->acfType( $leaf['key'] ) ) {
				$link = array_merge( array_fill_keys( array( 'title', 'url', 'target' ), null ), (array) $value );
				foreach ( array( 'type', 'post_id' ) as $part ) {
					if ( null === ( $link[ $part ] ?? null ) || '' === $link[ $part ] ) {
						unset( $link[ $part ] ); // An external link mirrors as ACF's three parts.
					}
				}
				return TypeMap::raw( $link );
			}
			return TypeMap::raw( (array) $value );
		}
		$raw = $this->toMeta( $value, $leaf );
		return ( null === $raw || ( $leaf['multi'] && array() === $raw ) ) ? '' : $raw;
	}

	/**
	 * Whether a group value holds anything.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function anySet( mixed $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				if ( self::anySet( $v ) ) {
					return true;
				}
			}
			return false;
		}
		return null !== $value;
	}

	/**
	 * Add a group's leaves to a full-array read, as `<prefix>_<sub>` and `_<prefix>_<sub>`.
	 *
	 * @param array<string,array<int,mixed>> $core      Meta being built.
	 * @param string                         $prefix    Raw name of the group.
	 * @param string                         $parentKey Group field key.
	 * @param mixed                          $value     Group value.
	 * @return void
	 */
	private function addGroup( array &$core, string $prefix, string $parentKey, mixed $value ): void {
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $name => $part ) {
			$sub = $this->subField( $parentKey, (string) $name );
			if ( null === $sub || ! self::isGroupChild( $parentKey, $sub['key'], $sub['name'] ) || DataTable::Rows === $sub['table'] ) {
				continue;
			}
			$raw = $prefix . '_' . $sub['name'];
			if ( DataTable::None === $sub['table'] ) {
				$core[ $raw ]       = array( '' ); // A Group's own row, as ACF saves it (exports carry it).
				$core[ '_' . $raw ] = array( $sub['key'] );
				$this->addGroup( $core, $raw, $sub['key'], $part );
				continue;
			}
			$leaf               = array(
				'key'   => $sub['key'],
				'table' => $sub['table'],
				'multi' => $sub['multi'],
				'path'  => array(),
			);
			$core[ $raw ]       = array( maybe_serialize( $this->groupValue( $leaf, $part, false ) ) );
			$core[ '_' . $raw ] = array( $sub['key'] );
		}
	}

	/**
	 * Add a Series' count, field key and scalar sub-field rows to a full-array read.
	 *
	 * @param array<string,array<int,mixed>> $core Meta being built.
	 * @param string                         $name Series name.
	 * @param string                         $key  Series field key.
	 * @param ObjectType                     $type Object type.
	 * @param int                            $id   Object ID.
	 * @return void
	 */
	private function addSeries( array &$core, string $name, string $key, ObjectType $type, int $id ): void {
		if ( ! $this->hasSeries( $type, $id, $key ) ) {
			return;
		}
		$rows                = $this->rowsOf( $type, $id, $key );
		$core[ $name ]       = array( self::rowCount( $rows ) );
		$core[ '_' . $name ] = array( $key );
		foreach ( $rows as $i => $row ) {
			foreach ( $row as $sub => $part ) {
				$def = $this->subField( $key, (string) $sub );
				if ( null === $def || DataTable::Rows === $def['table'] || DataTable::None === $def['table'] ) {
					continue;
				}
				$raw                = $name . '_' . $i . '_' . $def['name'];
				$value              = $this->toMeta( $part, $def );
				$core[ $raw ]       = array( maybe_serialize( null === $value ? '' : $value ) );
				$core[ '_' . $raw ] = array( $def['key'] );
			}
		}
	}

	/**
	 * A Series' raw meta value: its row count, '' when saved empty (as ACF saves it).
	 *
	 * @param array<int,mixed> $rows Rows.
	 * @return string
	 */
	private static function rowCount( array $rows ): string {
		return array() === $rows ? '' : (string) count( $rows );
	}

	/**
	 * Whether the object holds a saved Series (rows, or saved empty).
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Series field key.
	 * @return bool
	 */
	private function hasSeries( ObjectType $type, int $id, string $key ): bool {
		return array() !== $this->rowsOf( $type, $id, $key ) || $this->store->hasEmptyRows( $type, $id, $key );
	}

	/**
	 * A sub-field of a Series by name.
	 *
	 * @param string $seriesKey Series field key.
	 * @param string $name      Sub-field name.
	 * @return array{key:string,name:string,table:DataTable,multi:bool}|null
	 */
	private function subField( string $seriesKey, string $name ): ?array {
		$memo = 'sub|' . $this->db->table( 'nfields_fields' ) . '|' . $seriesKey . '|' . $name;
		if ( ! array_key_exists( $memo, $this->names ) ) {
			$rows   = array();
			$parent = null;
			foreach ( FieldMap::rows( $this->db ) as $row ) {
				if ( $seriesKey === (string) $row['field_key'] ) {
					$parent = (int) $row['field_id'];
					break;
				}
			}
			foreach ( null === $parent ? array() : FieldMap::rows( $this->db ) as $row ) {
				if ( $parent === (int) $row['parent_id'] && $name === (string) $row['field_name'] ) {
					$rows[] = $row;
					break;
				}
			}
			$this->names[ $memo ] = array() === $rows ? null : array(
				'key'   => (string) $rows[0]['field_key'],
				'name'  => (string) $rows[0]['field_name'],
				'table' => DataTable::from( (string) $rows[0]['data_table'] ),
				'multi' => 1 === (int) $rows[0]['multi'],
			);
		}
		return $this->names[ $memo ];
	}

	/**
	 * Full-array read: core's rows plus NF's fields in raw format, so copy and duplicate tools carry them.
	 *
	 * @param ObjectType $type      Object type.
	 * @param int        $id        Object ID.
	 * @param string     $meta_type Meta type.
	 * @return array<string,array<int,mixed>>
	 */
	private function all( ObjectType $type, int $id, string $meta_type ): array {
		$this->reading = true;
		try {
			$core = get_metadata( $meta_type, $id );
		} finally {
			$this->reading = false;
		}
		$core = is_array( $core ) ? $core : array();
		foreach ( $this->overlay( $type, $id ) as $key => $rows ) {
			$core[ $key ] = $rows;
		}
		return $core;
	}

	/**
	 * Whether every full-array read is left to core (while core() runs).
	 *
	 * @var bool
	 */
	private static bool $aside = false;

	/**
	 * An object's meta as core has it, without NF's fields.
	 *
	 * @param string $meta_type Meta type.
	 * @param int    $id        Object ID.
	 * @return array<string,array<int,mixed>>
	 */
	public static function core( string $meta_type, int $id ): array {
		$before      = self::$aside;
		self::$aside = true;
		try {
			$core = get_metadata( $meta_type, $id );
		} finally {
			self::$aside = $before;
		}
		return is_array( $core ) ? $core : array();
	}

	/**
	 * The NF rows of an object's full-array read (raw values and field keys), memoised until the object changes.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array<string,array<int,mixed>>
	 */
	private function overlay( ObjectType $type, int $id ): array {
		$fields = $this->db->table( 'nfields_fields' );
		$memo   = $fields . '|' . $type->value . '|' . $id;
		if ( isset( $this->overlays[ $memo ] ) ) {
			return $this->overlays[ $memo ];
		}
		$over = array();
		// Only the fields this object holds anything for (one query per result set), not a read per field of the site.
		$present = $this->present( $type, $id );
		$defs    = FieldMap::rows( $this->db );
		ksort( $present ); // Field order, so a later same-name field wins as before.
		foreach ( array_keys( $present ) as $fieldId ) {
			$row = $defs[ $fieldId ] ?? null;
			// Fields NF doesn't own here keep their core rows, as single-key reads do.
			if ( null === $row || ! $this->ownsKey( (string) $row['field_key'] ) ) {
				continue;
			}
			$table = DataTable::from( (string) $row['data_table'] );
			if ( DataTable::Rows === $table ) {
				$this->addSeries( $over, (string) $row['field_name'], (string) $row['field_key'], $type, $id );
				continue;
			}
			if ( DataTable::None === $table ) {
				$parts = $this->store->get( $type, $id, (string) $row['field_key'] );
				$this->addGroup( $over, (string) $row['field_name'], (string) $row['field_key'], $parts );
				if ( self::holdsValue( $parts ) && ! in_array( $this->acfType( (string) $row['field_key'] ), array( 'link', 'google_map' ), true ) ) {
					$over[ (string) $row['field_name'] ]       = array( '' ); // The Group's own row, as ACF saves it (exports carry it).
					$over[ '_' . (string) $row['field_name'] ] = array( (string) $row['field_key'] );
				}
				if ( in_array( $this->acfType( (string) $row['field_key'] ), array( 'link', 'google_map' ), true ) ) {
					// One serialised row in core; '' when saved empty.
					$leaf = array(
						'key'   => (string) $row['field_key'],
						'table' => $table,
						'multi' => false,
						'path'  => array(),
					);

					$over[ (string) $row['field_name'] ]       = array( maybe_serialize( $this->groupValue( $leaf, $parts, false ) ) );
					$over[ '_' . (string) $row['field_name'] ] = array( (string) $row['field_key'] );
				}
				continue;
			}
			$stored = $this->value( $type, $id, (string) $row['field_key'] );
			$value  = $this->toMeta(
				$stored,
				array(
					'key'   => (string) $row['field_key'],
					'table' => $table,
					'multi' => 1 === (int) $row['multi'],
				)
			);
			if ( '' === $value || array() === $value ) {
				// Saved empty: core holds a '' row for it (and its reference), which full-array readers index into.
				if ( ( null === $stored || array() === $stored ) && ! $this->store->isSavedEmpty( $type, $id, (string) $row['field_key'] ) ) {
					continue;
				}
				$value = $this->store->isSavedEmptyList( $type, $id, (string) $row['field_key'] ) ? array() : '';
			}
			// The full-array read gives raw rows, as core does: arrays and serialized-looking text are serialized strings.
			$over[ (string) $row['field_name'] ]       = array( maybe_serialize( $value ) );
			$over[ '_' . (string) $row['field_name'] ] = array( (string) $row['field_key'] );
		}
		if ( count( $this->overlays ) >= 5000 ) {
			$this->overlays = array();
		}
		$this->overlays[ $memo ] = $over;
		return $over;
	}

	/**
	 * Drop an object's memoised full-array rows after its NF values changed.
	 *
	 * @param mixed $object_type Object type value.
	 * @param mixed $object_id   Object ID.
	 * @return void
	 */
	public function onStoreChanged( mixed $object_type, mixed $object_id ): void {
		unset( $this->overlays[ $this->db->table( 'nfields_fields' ) . '|' . (int) $object_type . '|' . (int) $object_id ] );
	}

	/**
	 * Filter add_{type}_metadata. Adding twice with $unique, or to a scalar field that has a value, is refused like core.
	 *
	 * @param mixed  $check      Short-circuit value.
	 * @param int    $object_id  Object ID.
	 * @param string $meta_key   Key.
	 * @param mixed  $meta_value Value.
	 * @param bool   $unique     Unique.
	 * @return mixed
	 */
	public function add( mixed $check, $object_id, $meta_key, $meta_value, $unique = false ): mixed {
		return $this->write( $check, (int) $object_id, (string) $meta_key, $meta_value, true === $unique, true );
	}

	/**
	 * Filter update_{type}_metadata.
	 *
	 * @param mixed  $check      Short-circuit value.
	 * @param int    $object_id  Object ID.
	 * @param string $meta_key   Key.
	 * @param mixed  $meta_value Value.
	 * @param mixed  $prev_value Previous value (NF ignores it; a write-both passes it on to core).
	 * @return mixed
	 */
	public function update( mixed $check, $object_id, $meta_key, $meta_value, $prev_value = '' ): mixed {
		return $this->write( $check, (int) $object_id, (string) $meta_key, $meta_value, false, false, $prev_value );
	}

	/**
	 * Shared write path.
	 *
	 * @param mixed  $check  Short-circuit value.
	 * @param int    $id     Object ID.
	 * @param string $key    Meta key.
	 * @param mixed  $value  Value.
	 * @param bool   $unique Unique flag of add.
	 * @param bool   $isAdd  Called from add.
	 * @param mixed  $prev   Previous value of an update (passed on to core by a write-both).
	 * @return mixed
	 */
	private function write( mixed $check, int $id, string $key, mixed $value, bool $unique, bool $isAdd, mixed $prev = '' ): mixed {
		$type = $this->typeOfFilter();
		if ( null !== $check || null === $type || $this->passing || ! $this->isActive() ) {
			return $check;
		}
		if ( ! Upgrader::isCurrent() ) {
			return $this->refuseWhileBehind( $check, $key );
		}
		$op  = $isAdd ? 'add' : 'update';
		$hit = $this->resolve( $key, $type, $id );
		if ( null === $hit ) {
			$series = '';
			$done   = $this->seriesWrite( $key, $type, $id, $value, false, $series );
			if ( true === $done && $this->writesBoth( $series ) ) {
				return $this->alsoCore( $op, $id, $key, $value, $isAdd ? $unique : $prev );
			}
			if ( null === $done ) {
				$grouped = $this->groupWrite( $key, $type, $id, $value, $unique, $isAdd, $prev );
				if ( null !== $grouped ) {
					return $grouped;
				}
			}
			if ( null === $done && ! $isAdd && null !== $this->groupGet( $key, $type, $id ) ) {
				// A Group key is written by core, but core first reads the old value to skip an unchanged write, and
				// NF would answer that read (with what the bridge just stored): let core read its own row.
				return $this->alsoCore( $op, $id, $key, $value, $prev, true );
			}
			return $done ?? $check;
		}
		[ $def, $ref ] = $hit;
		if ( $ref ) {
			// Field keys live in nfields_fields; copied reference rows are discarded, unless ACF's rows are kept current.
			return $this->writesBoth( $def['key'] ) ? $this->alsoCore( $op, $id, $key, $value, $isAdd ? $unique : $prev ) : true;
		}
		$current = $this->store->get( $type, $id, $def['key'] );
		if ( $isAdd && ( $unique || ! $def['multi'] ) && null !== $current && array() !== $current ) {
			return false; // A scalar field holds one value; $unique refuses a second one.
		}
		$list = $value; // Core's own row, under write-both, gets the value as it came.
		if ( $def['multi'] && ! is_array( $value ) ) {
			$list = '' === $value || null === $value ? array() : array( $value );
		}
		try {
			$normal = TypeMap::normalize( $list, $def['table'], $def['multi'] );
			if ( ( null === $normal || array() === $normal ) && ( '' === $list || array() === $list ) && DataTable::Rows !== $def['table'] ) {
				$this->store->setEmpty( $type, $id, $def['key'], array() === $value ); // Saved empty, as core keeps '' (or an empty array) in the meta row.
			} else {
				$this->store->set( $type, $id, $def['key'], $normal );
			}
			$this->store->dropSameName( $type, $id, $def['key'] );
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, $key, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		return $this->writesBoth( $def['key'] ) ? $this->alsoCore( $op, $id, $key, $value, $isAdd ? $unique : $prev ) : true;
	}

	/**
	 * Filter delete_{type}_metadata.
	 *
	 * @param mixed  $check      Short-circuit value.
	 * @param int    $object_id  Object ID.
	 * @param string $meta_key   Key.
	 * @param mixed  $meta_value Value (ignored).
	 * @param bool   $delete_all Delete for all objects (not supported here).
	 * @return mixed
	 */
	public function delete( mixed $check, $object_id, $meta_key, $meta_value = '', $delete_all = false ): mixed {
		$type = $this->typeOfFilter();
		if ( null !== $check || null === $type || $delete_all || $this->passing || ! $this->isActive() ) {
			return $check;
		}
		if ( ! Upgrader::isCurrent() ) {
			return $this->refuseWhileBehind( $check, (string) $meta_key );
		}
		$id  = (int) $object_id;
		$key = (string) $meta_key;
		$hit = $this->resolve( $key, $type, $id );
		if ( null === $hit ) {
			$series = '';
			$done   = $this->seriesWrite( $key, $type, $id, null, true, $series );
			if ( true === $done ) {
				$this->alsoCore( 'delete', $id, $key, $meta_value );
			}
			return $done ?? $check;
		}
		[ $def, $ref ] = $hit;
		if ( ! $ref ) {
			$this->store->delete( $type, $id, $def['key'] );
			$this->store->dropSameName( $type, $id, $def['key'] );
		}
		// A delete also reaches core's own row, if any (left by a port, or from before NF owned the field): it would be read again.
		$this->alsoCore( 'delete', $id, $key, $this->writesBoth( $def['key'] ) ? $meta_value : '' );
		return true;
	}

	/**
	 * Refuse a Series write above the ceiling (filter nfields/meta/series_row_ceiling); reported on nfields/meta/error by the caller.
	 *
	 * @param int    $rows      Rows the write would create.
	 * @param string $seriesKey Series field key.
	 * @throws \RuntimeException When over the ceiling.
	 */
	private function assertWithinCeiling( int $rows, string $seriesKey ): void {
		$ceiling = max( 1, (int) apply_filters( 'nfields/meta/series_row_ceiling', self::SERIES_ROW_CEILING, $seriesKey ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( $rows > $ceiling ) {
			throw new \RuntimeException( esc_html( sprintf( 'Series write of %d rows is over the ceiling of %d.', $rows, $ceiling ) ) );
		}
	}

	/**
	 * Raw write of a top-level Series key: the row count (`name`), a scalar sub-field (`name_0_sub`) or one of
	 * their `_` reference rows (discarded; field keys live in nfields_fields). Writes go to NF rows only.
	 *
	 * @param string     $key    Meta key.
	 * @param ObjectType $type   Object type.
	 * @param int        $id     Object ID.
	 * @param mixed      $value  Value (ignored for a delete).
	 * @param bool       $delete Delete instead of write.
	 * @param string     $handled Set to the Series field key the write was for.
	 * @return bool|null True/false when the key is a Series key, null to fall through to core.
	 */
	private function seriesWrite( string $key, ObjectType $type, int $id, mixed $value, bool $delete, string &$handled = '' ): ?bool {
		if ( '' === $key ) {
			return null;
		}
		$ref  = '_' === $key[0];
		$name = $ref ? substr( $key, 1 ) : $key;
		try {
			$series = $this->field( $name, $type, $id );
			if ( null !== $series && DataTable::Rows === $series['table'] ) {
				$handled = $series['key'];
				if ( $ref ) {
					return true;
				}
				if ( $delete ) {
					$this->store->delete( $type, $id, $series['key'] );
					$this->store->dropSameName( $type, $id, $series['key'] );
					return true;
				}
				$count = max( 0, (int) ( is_scalar( $value ) ? $value : 0 ) );
				$this->assertWithinCeiling( $count, $series['key'] );
				$rows = array_slice( array_values( $this->store->getRows( $type, $id, $series['key'] ) ), 0, $count );
				$rows = array_pad( $rows, $count, array() );
				$this->store->setRows( $type, $id, $series['key'], $rows );
				return true;
			}
			if ( 1 > preg_match_all( '/_(\d+)_/', $name, $m, PREG_OFFSET_CAPTURE ) ) {
				return null;
			}
			foreach ( $m[0] as $i => $hit ) {
				$series = $this->field( substr( $name, 0, (int) $hit[1] ), $type, $id );
				if ( null === $series || DataTable::Rows !== $series['table'] ) {
					continue;
				}
				$sub = $this->subField( $series['key'], substr( $name, (int) $hit[1] + strlen( $hit[0] ) ) );
				if ( null === $sub || DataTable::Rows === $sub['table'] || DataTable::None === $sub['table'] ) {
					return null;
				}
				$handled = $series['key'];
				if ( $ref ) {
					return true;
				}
				$index = (int) $m[1][ $i ][0];
				if ( ! $delete ) {
					$this->assertWithinCeiling( min( $index, PHP_INT_MAX - 1 ) + 1, $series['key'] );
				}
				$rows = array_values( $this->store->getRows( $type, $id, $series['key'] ) );
				if ( $delete ) {
					if ( ! isset( $rows[ $index ][ $sub['name'] ] ) ) {
						return true;
					}
					unset( $rows[ $index ][ $sub['name'] ] );
				} else {
					if ( $sub['multi'] && ! is_array( $value ) ) {
						$value = '' === $value || null === $value ? array() : array( $value );
					}
					$rows                           = array_pad( $rows, $index + 1, array() );
					$rows[ $index ][ $sub['name'] ] = TypeMap::normalize( $value, $sub['table'], $sub['multi'] );
				}
				$this->store->setRows( $type, $id, $series['key'], $rows );
				return true;
			}
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, $key, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		return null;
	}

	/**
	 * Schema behind: refuse a write or delete of an NF-managed name (or its `_name` reference row) until the
	 * upgrade runs. Uses only nfields_fields columns present since schema 1. With no schema installed NF manages
	 * nothing, and a lookup error lets the write through (reported on nfields/meta/error) rather than block all meta.
	 *
	 * @param mixed  $check Short-circuit value.
	 * @param string $key   Meta key.
	 * @return mixed False to refuse, else $check.
	 */
	private function refuseWhileBehind( mixed $check, string $key ): mixed {
		$name = ltrim( $key, '_' );
		if ( '' === $name || (int) get_option( Upgrader::OPTION, 0 ) < 1 ) {
			return $check;
		}
		// A Series sub-key `<series>_<n>_<sub>` is managed when its Series prefix is.
		$names = array( $name );
		if ( preg_match_all( '/_\d+_/', $name, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[0] as $hit ) {
				$names[] = substr( $name, 0, (int) $hit[1] );
			}
		}
		$memo = 'behind|' . $this->db->table( 'nfields_fields' ) . '|' . $name;
		if ( ! array_key_exists( $memo, $this->managed ) ) {
			try {
				$this->managed[ $memo ] = array() !== $this->db->select(
					'SELECT field_id FROM ' . $this->db->table( 'nfields_fields' ) . ' WHERE field_name IN (' . implode( ',', array_fill( 0, count( $names ), '?' ) ) . ') AND parent_id = 0 LIMIT 1',
					$names
				);
			} catch ( \Throwable $e ) {
				do_action( 'nfields/meta/error', $e, $key, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				return $check;
			}
		}
		return $this->managed[ $memo ] ? false : $check;
	}

	/**
	 * Object type of the filter currently running (core filters carry the type only in the hook name).
	 *
	 * @return ObjectType|null
	 */
	private function typeOfFilter(): ?ObjectType {
		$hook = current_filter();
		if ( 1 === preg_match( '/^(?:add|update|delete)_(post|term|user|comment)_metadata$/', $hook, $m ) ) {
			return self::TYPES[ $m[1] ];
		}
		return null;
	}
}
