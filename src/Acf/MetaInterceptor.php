<?php
/**
 * Layer 1 compatibility: answer the core meta API for NF-managed keys.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

use NF\Backend\BackendInterface;
use NF\Core\Ownership;
use NF\Install\Upgrader;
use NF\Pivot\FieldScope;
use NF\Storage\DataTable;
use NF\Storage\ObjectType;
use NF\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Routes get/add/update/delete_{type}_metadata for NF-managed field names to the NF store.
 *
 * Only active in standalone mode (ACF absent), where NF owns the values; with ACF active the Bridge
 * mirrors ACF's own postmeta writes instead. Top-level scalar and multi-valued fields are covered.
 * Series and Group raw meta reads (count, `rows_0_name`, `group_sub`, nested groups and the `_` reference rows)
 * are answered; Series raw writes (count, scalar sub-fields, their `_` rows and deletes) go to NF rows; Group raw writes are not intercepted yet and fall through to core.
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
	 * Top-level group-like field names by table prefix (nf_fields table => name => true).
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
	 * Constructor.
	 *
	 * @param Store            $store  Store.
	 * @param BackendInterface $db     Backend.
	 * @param \Closure|null    $active Whether interception is on: fn(): bool. Defaults to "ACF is not loaded".
	 * @param \Closure|null    $typeOf ACF type of a field key: fn( string ): string. Defaults to acf_get_field() when present.
	 * @param Ownership|null   $owner  Field ownership: only NF-owned fields are answered. Without it, interception is on while ACF is absent.
	 */
	public function __construct( private Store $store, private BackendInterface $db, private ?\Closure $active = null, private ?\Closure $typeOf = null, private ?Ownership $owner = null ) {}

	/**
	 * ACF type of a field key, empty when unknown.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function acfType( string $key ): string {
		if ( null !== $this->typeOf ) {
			return (string) ( $this->typeOf )( $key );
		}
		if ( function_exists( 'acf_get_field' ) ) {
			$f = acf_get_field( $key );
			return is_array( $f ) ? (string) ( $f['type'] ?? '' ) : '';
		}
		return '';
	}

	/**
	 * Raw meta value of a stored field.
	 *
	 * @param mixed                                        $stored Store value.
	 * @param array{key:string,table:DataTable,multi:bool} $def    Field.
	 * @return mixed
	 */
	private function toMeta( mixed $stored, array $def ): mixed {
		$type = $this->acfType( $def['key'] );
		if ( is_array( $stored ) ) {
			$stored = array_map( static fn( $v ) => TypeMap::toMeta( $v, $type, $def['table'] ), $stored );
		} else {
			$stored = TypeMap::toMeta( $stored, $type, $def['table'] );
		}
		return self::raw( $stored );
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
		if ( null !== $this->owner && null !== $this->owner->mode() ) {
			return $this->owner->anyOwned();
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
	 * @throws \InvalidArgumentException When the name is ambiguous and the post type does not settle it.
	 */
	private function field( string $name, ?ObjectType $type = null, int $id = 0 ): ?array {
		$subtype = ObjectType::Post === $type && $id > 0 ? (string) get_post_type( $id ) : '';
		$memo    = $this->db->table( 'nf_fields' ) . '|' . $name . '|' . $subtype;
		if ( array_key_exists( $memo, $this->names ) ) {
			return $this->names[ $memo ];
		}
		$rows = $this->db->select(
			'SELECT field_key, data_table, multi FROM ' . $this->db->table( 'nf_fields' ) . ' WHERE field_name = ? AND parent_id = 0 ORDER BY field_id',
			array( $name )
		);
		$row  = ( new FieldScope() )->choose( $rows, $type ?? ObjectType::Post, $subtype, $name );
		$def  = null;
		if ( null !== $row && ( null === $this->owner || null === $this->owner->mode() || $this->owner->owns( (string) $row['field_key'] ) ) ) {
			$def = array(
				'key'   => (string) $row['field_key'],
				'table' => DataTable::from( (string) $row['data_table'] ),
				'multi' => 1 === (int) $row['multi'],
			);
		}
		$this->names[ $memo ] = $def;
		return $def;
	}

	/**
	 * Raw (meta API) shape of a stored value: scalars as strings, lists of strings.
	 *
	 * @param mixed $value Store value.
	 * @return mixed
	 */
	private static function raw( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'raw' ), $value );
		}
		if ( null === $value ) {
			return '';
		}
		return is_bool( $value ) ? ( $value ? '1' : '0' ) : ( is_scalar( $value ) ? (string) $value : $value );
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
		if ( null !== $check || null === $type || $this->reading || ! $this->isActive() || ! Upgrader::isCurrent() ) {
			return $check;
		}
		$id = (int) $object_id;
		if ( '' === (string) $meta_key ) {
			return $this->all( $type, $id, $meta_type );
		}
		$series = $this->seriesGet( (string) $meta_key, $type, $id );
		if ( null !== $series ) {
			return ( $single || '' !== $series[0] ) ? $series : array();
		}
		$group = $this->groupGet( (string) $meta_key, $type, $id );
		if ( null !== $group ) {
			return ( $single || '' !== $group[0] ) ? $group : array();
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
			$stored = $this->store->get( $type, $id, $def['key'] );
			$value  = ( ( null === $stored || array() === $stored ) && ! $this->store->isSavedEmpty( $type, $id, $def['key'] ) ) ? '' : $def['key'];
		} else {
			$value = $this->toMeta( $this->store->get( $type, $id, $def['key'] ), $def );
			if ( $def['multi'] ) {
				$value = is_array( $value ) ? $value : array();
				if ( array() === $value ) {
					$value = '';
				}
			}
		}
		// Core takes element 0 of the array for single reads.
		return ( $single || '' !== $value ) ? array( $value ) : array();
	}

	/**
	 * Raw meta of a top-level Series: the row count (`name`), the field key (`_name`), a scalar sub-field
	 * (`name_0_sub`) and its field key (`_name_0_sub`). Nested Series and Group sub-fields fall through.
	 *
	 * @param string     $key  Meta key.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array{0:mixed}|null One-element list as core expects, or null when the key is not a Series key.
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
				return array( $this->hasSeries( $type, $id, $def['key'] ) ? $def['key'] : '' );
			}
			if ( ! $this->hasSeries( $type, $id, $def['key'] ) ) {
				return array( '' );
			}
			return array( (string) count( $this->store->getRows( $type, $id, $def['key'] ) ) );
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
			if ( ! $this->hasSeries( $type, $id, $series['key'] ) ) {
				return array( '' );
			}
			if ( $ref ) {
				return array( isset( $this->store->getRows( $type, $id, $series['key'] )[ $index ] ) ? $sub['key'] : '' );
			}
			$rows = $this->store->getRows( $type, $id, $series['key'] );
			if ( ! isset( $rows[ $index ] ) || ! array_key_exists( $sub['name'], $rows[ $index ] ) ) {
				return array( '' );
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
		$table = $this->db->table( 'nf_fields' );
		if ( ! isset( $this->groupNames[ $table ] ) ) {
			$this->groupNames[ $table ] = array();
			$rows                       = $this->db->select(
				'SELECT field_name FROM ' . $table . ' WHERE parent_id = 0 AND data_table = ?',
				array( DataTable::None->value )
			);
			foreach ( $rows as $row ) {
				$this->groupNames[ $table ][ (string) $row['field_name'] ] = true;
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
	 * group's own row is ''. Link, Google Map and Group-in-Series keys fall through.
	 *
	 * @param string     $key  Meta key.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array{0:mixed}|null One-element list as core expects, or null when the key is not a Group key.
	 */
	private function groupGet( string $key, ObjectType $type, int $id ): ?array {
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
						$value = $this->store->get( $type, $id, $top['key'] );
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
		if ( DataTable::None === $leaf['table'] ) {
			return ''; // A group's own row is empty in ACF.
		}
		foreach ( $leaf['path'] as $step ) {
			$value = is_array( $value ) ? ( $value[ $step ] ?? null ) : null;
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
				$this->addGroup( $core, $raw, $sub['key'], $part );
				continue;
			}
			$leaf               = array(
				'key'   => $sub['key'],
				'table' => $sub['table'],
				'multi' => $sub['multi'],
				'path'  => array(),
			);
			$core[ $raw ]       = array( $this->groupValue( $leaf, $part, false ) );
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
		$rows                = $this->store->getRows( $type, $id, $key );
		$core[ $name ]       = array( (string) count( $rows ) );
		$core[ '_' . $name ] = array( $key );
		foreach ( $rows as $i => $row ) {
			foreach ( $row as $sub => $part ) {
				$def = $this->subField( $key, (string) $sub );
				if ( null === $def || DataTable::Rows === $def['table'] || DataTable::None === $def['table'] ) {
					continue;
				}
				$raw                = $name . '_' . $i . '_' . $def['name'];
				$value              = $this->toMeta( $part, $def );
				$core[ $raw ]       = array( null === $value ? '' : $value );
				$core[ '_' . $raw ] = array( $def['key'] );
			}
		}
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
		return array() !== $this->store->getRows( $type, $id, $key ) || $this->store->hasEmptyRows( $type, $id, $key );
	}

	/**
	 * A sub-field of a Series by name.
	 *
	 * @param string $seriesKey Series field key.
	 * @param string $name      Sub-field name.
	 * @return array{key:string,name:string,table:DataTable,multi:bool}|null
	 */
	private function subField( string $seriesKey, string $name ): ?array {
		$memo = 'sub|' . $this->db->table( 'nf_fields' ) . '|' . $seriesKey . '|' . $name;
		if ( ! array_key_exists( $memo, $this->names ) ) {
			$rows                 = $this->db->select(
				'SELECT c.field_key, c.field_name, c.data_table, c.multi FROM ' . $this->db->table( 'nf_fields' ) . ' c JOIN ' . $this->db->table( 'nf_fields' ) . ' p ON p.field_id = c.parent_id WHERE p.field_key = ? AND c.field_name = ? ORDER BY c.field_id LIMIT 1',
				array( $seriesKey, $name )
			);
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
		$rows = $this->db->select(
			'SELECT field_key, field_name, data_table, multi FROM ' . $this->db->table( 'nf_fields' ) . ' WHERE parent_id = 0 ORDER BY field_id'
		);
		foreach ( $rows as $row ) {
			$table = DataTable::from( (string) $row['data_table'] );
			if ( DataTable::Rows === $table ) {
				$this->addSeries( $core, (string) $row['field_name'], (string) $row['field_key'], $type, $id );
				continue;
			}
			if ( DataTable::None === $table ) {
				$this->addGroup( $core, (string) $row['field_name'], (string) $row['field_key'], $this->store->get( $type, $id, (string) $row['field_key'] ) );
				continue;
			}
			$value = $this->toMeta(
				$this->store->get( $type, $id, (string) $row['field_key'] ),
				array(
					'key'   => (string) $row['field_key'],
					'table' => $table,
					'multi' => 1 === (int) $row['multi'],
				)
			);
			if ( '' === $value || array() === $value ) {
				continue;
			}
			// The full-array read gives raw rows, as core does: multi-valued fields are serialized strings.
			$core[ (string) $row['field_name'] ]       = array( is_array( $value ) ? maybe_serialize( $value ) : $value );
			$core[ '_' . (string) $row['field_name'] ] = array( (string) $row['field_key'] );
		}
		return $core;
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
	 * @param mixed  $prev_value Previous value (ignored).
	 * @return mixed
	 */
	public function update( mixed $check, $object_id, $meta_key, $meta_value, $prev_value = '' ): mixed {
		unset( $prev_value );
		return $this->write( $check, (int) $object_id, (string) $meta_key, $meta_value, false, false );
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
	 * @return mixed
	 */
	private function write( mixed $check, int $id, string $key, mixed $value, bool $unique, bool $isAdd ): mixed {
		$type = $this->typeOfFilter();
		if ( null !== $check || null === $type || ! $this->isActive() ) {
			return $check;
		}
		if ( ! Upgrader::isCurrent() ) {
			return $this->refuseWhileBehind( $check, $key );
		}
		$hit = $this->resolve( $key, $type, $id );
		if ( null === $hit ) {
			$done = $this->seriesWrite( $key, $type, $id, $value, false );
			return $done ?? $check;
		}
		[ $def, $ref ] = $hit;
		if ( $ref ) {
			return true; // Field keys live in nf_fields; copied reference rows are discarded.
		}
		$current = $this->store->get( $type, $id, $def['key'] );
		if ( $isAdd && ( $unique || ! $def['multi'] ) && null !== $current && array() !== $current ) {
			return false; // A scalar field holds one value; $unique refuses a second one.
		}
		if ( $def['multi'] && ! is_array( $value ) ) {
			$value = '' === $value || null === $value ? array() : array( $value );
		}
		try {
			$normal = TypeMap::normalize( $value, $def['table'], $def['multi'] );
			if ( ( null === $normal || array() === $normal ) && ( '' === $value || array() === $value ) && DataTable::Rows !== $def['table'] ) {
				$this->store->setEmpty( $type, $id, $def['key'] ); // Saved empty, as core keeps '' for the meta row.
			} else {
				$this->store->set( $type, $id, $def['key'], $normal );
			}
		} catch ( \Throwable $e ) {
			do_action( 'nf/meta/error', $e, $key, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		return true;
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
		unset( $meta_value );
		$type = $this->typeOfFilter();
		if ( null !== $check || null === $type || $delete_all || ! $this->isActive() ) {
			return $check;
		}
		if ( ! Upgrader::isCurrent() ) {
			return $this->refuseWhileBehind( $check, (string) $meta_key );
		}
		$hit = $this->resolve( (string) $meta_key, $type, (int) $object_id );
		if ( null === $hit ) {
			$done = $this->seriesWrite( (string) $meta_key, $type, (int) $object_id, null, true );
			return $done ?? $check;
		}
		[ $def, $ref ] = $hit;
		if ( $ref ) {
			return true;
		}
		$this->store->delete( $type, (int) $object_id, $def['key'] );
		return true;
	}

	/**
	 * Raw write of a top-level Series key: the row count (`name`), a scalar sub-field (`name_0_sub`) or one of
	 * their `_` reference rows (discarded; field keys live in nf_fields). Writes go to NF rows only.
	 *
	 * @param string     $key    Meta key.
	 * @param ObjectType $type   Object type.
	 * @param int        $id     Object ID.
	 * @param mixed      $value  Value (ignored for a delete).
	 * @param bool       $delete Delete instead of write.
	 * @return bool|null True/false when the key is a Series key, null to fall through to core.
	 */
	private function seriesWrite( string $key, ObjectType $type, int $id, mixed $value, bool $delete ): ?bool {
		if ( '' === $key ) {
			return null;
		}
		$ref  = '_' === $key[0];
		$name = $ref ? substr( $key, 1 ) : $key;
		try {
			$series = $this->field( $name, $type, $id );
			if ( null !== $series && DataTable::Rows === $series['table'] ) {
				if ( $ref ) {
					return true;
				}
				if ( $delete ) {
					$this->store->delete( $type, $id, $series['key'] );
					return true;
				}
				$count = max( 0, (int) ( is_scalar( $value ) ? $value : 0 ) );
				$rows  = array_slice( array_values( $this->store->getRows( $type, $id, $series['key'] ) ), 0, $count );
				$rows  = array_pad( $rows, $count, array() );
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
				if ( $ref ) {
					return true;
				}
				$index = (int) $m[1][ $i ][0];
				$rows  = array_values( $this->store->getRows( $type, $id, $series['key'] ) );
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
			do_action( 'nf/meta/error', $e, $key, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		return null;
	}

	/**
	 * Schema behind: refuse a write or delete of an NF-managed name (or its `_name` reference row) until the
	 * upgrade runs. Uses only nf_fields columns present since schema 1. With no schema installed NF manages
	 * nothing, and a lookup error lets the write through (reported on nf/meta/error) rather than block all meta.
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
		$memo = 'behind|' . $this->db->table( 'nf_fields' ) . '|' . $name;
		if ( ! array_key_exists( $memo, $this->managed ) ) {
			try {
				$this->managed[ $memo ] = array() !== $this->db->select(
					'SELECT field_id FROM ' . $this->db->table( 'nf_fields' ) . ' WHERE field_name IN (' . implode( ',', array_fill( 0, count( $names ), '?' ) ) . ') AND parent_id = 0 LIMIT 1',
					$names
				);
			} catch ( \Throwable $e ) {
				do_action( 'nf/meta/error', $e, $key, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
