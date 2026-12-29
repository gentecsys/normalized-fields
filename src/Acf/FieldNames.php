<?php
/**
 * Top-level NF field lookup by name or key for the ACF read API.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Backend\BackendInterface;
use NFields\Pivot\FieldScope;
use NFields\Pivot\SlotAssigner;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the top-level NF field behind an ACF field name for an object (within the collections attached to a post's
 * type when several define the name) or behind a field key. Lookups are kept per table prefix, so they follow
 * `switch_blog`.
 */
final class FieldNames {

	/**
	 * Name lookups: prefix|type|name|subtype => field, or null when the name is not an NF field there.
	 *
	 * @var array<string,array{key:string,table:DataTable,multi:bool}|null>
	 */
	private array $names = array();

	/**
	 * Same-name candidates: prefix|type|name|subtype => [rows of the post type, other rows of the name].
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
	 * Every top-level field, per table prefix.
	 *
	 * @var array<string,array<int,array{field_id:int,key:string,name:string,table:DataTable,multi:bool}>>
	 */
	private array $all = array();

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db     Backend.
	 * @param FieldMap         $fields Field map.
	 * @param FieldScope|null  $scope  Chooses among same-name fields; defaults to a new FieldScope.
	 * @param \Closure|null    $holds  Whether an object has a value for a field row: fn( ObjectType, int, array ): bool.
	 *                                 Settles same-name fields of one post type per object; without it such names stay unresolved.
	 */
	public function __construct( private BackendInterface $db, private FieldMap $fields, private ?FieldScope $scope = null, private ?\Closure $holds = null ) {}

	/**
	 * Drop every cache when fields were registered or flushed (through any field map) since they were filled.
	 *
	 * @return void
	 */
	private function fresh(): void {
		if ( FieldMap::generation() !== $this->generation ) {
			$this->forget();
			$this->generation = FieldMap::generation();
		}
	}

	/**
	 * Drop the cached lookups, after fields were registered.
	 *
	 * @return void
	 */
	public function forget(): void {
		$this->names    = array();
		$this->sameName = array();
		$this->all      = array();
	}

	/**
	 * Keys of the fields with a name that several fields share, attached to the object: to a post's type, a term's
	 * taxonomy, or users.
	 *
	 * @param string     $name Field name.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return string[] Empty when the name is not shared, or nothing attached there has it.
	 */
	public function attachedTo( string $name, ObjectType $type, int $id ): array {
		$rows = FieldMap::topRows( $this->db )[ $name ] ?? array();
		if ( count( $rows ) < 2 ) {
			return array();
		}
		$term   = ObjectType::Term === $type ? get_term( $id ) : null;
		$target = match ( $type ) {
			ObjectType::Post => (string) get_post_type( $id ),
			ObjectType::Term => $term instanceof \WP_Term ? 'term:' . $term->taxonomy : '',
			ObjectType::User => SlotAssigner::USERS,
			default          => '',
		};
		if ( '' === $target ) {
			return array();
		}
		return array_column( ( $this->scope ?? new FieldScope() )->attachedRows( $rows, $target ), 'field_key' );
	}

	/**
	 * The top-level field a name stands for on an object.
	 *
	 * @param string     $name Field name.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array{key:string,table:DataTable,multi:bool}|null Null when the name is not an NF field there.
	 */
	public function byName( string $name, ObjectType $type, int $id ): ?array {
		if ( '' === $name ) {
			return null;
		}
		$subtype = ObjectType::Post === $type && $id > 0 ? (string) get_post_type( $id ) : '';
		if ( ObjectType::Term === $type && count( FieldMap::topRows( $this->db )[ $name ] ?? array() ) > 1 ) {
			$term    = get_term( $id ); // Only a name several fields share needs the taxonomy.
			$subtype = $term instanceof \WP_Term ? $term->taxonomy : '';
		}
		$table = $this->db->table( 'nfields_fields' );
		$memo  = $table . '|' . $type->value . '|' . $name . '|' . $subtype;
		$this->fresh();
		if ( array_key_exists( $memo, $this->names ) ) {
			return $this->names[ $memo ];
		}
		if ( ! isset( $this->sameName[ $memo ] ) ) {
			$rows                    = FieldMap::topRows( $this->db )[ $name ] ?? array();
			$hits                    = ( $this->scope ?? new FieldScope() )->candidates( $rows, $type, $subtype );
			$this->sameName[ $memo ] = array( $hits, null === $this->holds ? array() : FieldScope::others( $rows, $hits ) );
		}
		[ $hits, $others ] = $this->sameName[ $memo ];
		if ( count( $hits ) > 1 && null === $this->holds ) {
			// Several fields of this post type share the name and nothing can tell which one holds the value.
			$this->names[ $memo ] = null;
			return null;
		}
		$holds = $this->holds;
		// Several fields share the name (ACF allows it): pick per object, as ACF follows the object's stored reference.
		$row = FieldScope::pick( $hits, static fn( array $r ): bool => null !== $holds && (bool) $holds( $type, $id, $r ), $others );
		$def = null;
		if ( null !== $row ) {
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
	 * The top-level field with a key.
	 *
	 * @param string $key Field key.
	 * @return array{key:string,table:DataTable,multi:bool}|null
	 */
	public function byKey( string $key ): ?array {
		$def = '' === $key ? null : $this->fields->byKey( $key );
		if ( null === $def || 0 !== $def->parentId ) {
			return null;
		}
		return array(
			'key'   => $def->key,
			'table' => $def->table,
			'multi' => $def->multi,
		);
	}

	/**
	 * The top-level field an object's value is read from when asked by key. ACF reads the meta row named after the
	 * field, so where the object holds its value in another field of the same name (and shape), that one answers.
	 *
	 * @param string     $key  Field key.
	 * @param string     $name Field name asked for.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array{key:string,table:DataTable,multi:bool}|null
	 */
	public function readFrom( string $key, string $name, ObjectType $type, int $id ): ?array {
		$def = $this->byKey( $key );
		if ( null === $def || '' === $name ) {
			return $def;
		}
		$same = FieldMap::topRows( $this->db )[ $name ] ?? array();
		if ( count( $same ) < 2 ) {
			return $def; // No other field has the name.
		}
		if ( $name !== $this->fields->byKey( $key )?->name ) {
			return $def;
		}
		$here = $this->byName( $name, $type, $id );
		return null !== $here && $here['table'] === $def['table'] && $here['multi'] === $def['multi'] ? $here : $def;
	}

	/**
	 * The child of a group an ACF meta name stands for: `<group>_<child>`, nested as `<group>_<inner>_<child>`.
	 *
	 * @param string     $name Meta name.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array{key:string,table:DataTable,multi:bool}|null Null when the name is not a group child there.
	 */
	public function groupChild( string $name, ObjectType $type, int $id ): ?array {
		$offset = 0;
		while ( false !== ( $pos = strpos( $name, '_', $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$offset = $pos + 1;
			if ( 0 === $pos ) {
				continue;
			}
			$top = $this->byName( substr( $name, 0, $pos ), $type, $id );
			$def = null !== $top && DataTable::None === $top['table'] ? $this->fields->byKey( $top['key'] ) : null;
			$hit = null !== $def ? $this->descend( $def, substr( $name, $pos + 1 ) ) : null;
			if ( null !== $hit ) {
				return array(
					'key'   => $hit->key,
					'table' => $hit->table,
					'multi' => $hit->multi,
				);
			}
		}
		return null;
	}

	/**
	 * Find a (nested) child of a group by the remainder of a meta name.
	 *
	 * @param \NFields\Storage\FieldDef $group Group definition.
	 * @param string                    $rest  Child name, or `<inner group>_<child>`.
	 * @return \NFields\Storage\FieldDef|null
	 */
	private function descend( \NFields\Storage\FieldDef $group, string $rest ): ?\NFields\Storage\FieldDef {
		foreach ( $this->fields->children( $group->id ) as $child ) {
			if ( $child->name === $rest && DataTable::None !== $child->table ) {
				return $child;
			}
			if ( DataTable::None === $child->table && str_starts_with( $rest, $child->name . '_' ) ) {
				$hit = $this->descend( $child, substr( $rest, strlen( $child->name ) + 1 ) );
				if ( null !== $hit ) {
					return $hit;
				}
			}
		}
		return null;
	}

	/**
	 * The sub-fields of a Series field, by name.
	 *
	 * @param string $key Series field key.
	 * @return array<string,array{key:string,table:DataTable,multi:bool}>
	 */
	public function subFields( string $key ): array {
		$def = $this->fields->byKey( $key );
		if ( null === $def || DataTable::Rows !== $def->table ) {
			return array();
		}
		$out = array();
		foreach ( $this->fields->children( $def->id ) as $child ) {
			$out[ $child->name ] = array(
				'key'   => $child->key,
				'table' => $child->table,
				'multi' => $child->multi,
			);
		}
		return $out;
	}

	/**
	 * The top-level Series field behind a key or a name on an object.
	 *
	 * @param string     $key  Field key, '' when unknown.
	 * @param string     $name Field name.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return string|null The Series field key, or null when the field is not an NF Series there.
	 */
	public function seriesKey( string $key, string $name, ObjectType $type, int $id ): ?string {
		$def = '' !== $key ? $this->fields->byKey( $key ) : null;
		if ( null !== $def ) {
			return 0 === $def->parentId && DataTable::Rows === $def->table ? $def->key : null;
		}
		$def = $this->byName( $name, $type, $id );
		return null !== $def && DataTable::Rows === $def['table'] ? $def['key'] : null;
	}

	/**
	 * How many top-level fields have each name.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		return array_map( 'count', FieldMap::topRows( $this->db ) );
	}

	/**
	 * Every top-level field, in registration order.
	 *
	 * @return array<int,array{field_id:int,key:string,name:string,table:DataTable,multi:bool}>
	 */
	public function all(): array {
		$this->fresh();
		$table = $this->db->table( 'nfields_fields' );
		if ( isset( $this->all[ $table ] ) ) {
			return $this->all[ $table ];
		}
		$out = array();
		foreach ( FieldMap::rows( $this->db ) as $row ) {
			if ( 0 !== (int) $row['parent_id'] ) {
				continue;
			}
			$out[] = array(
				'field_id' => (int) $row['field_id'],
				'key'      => (string) $row['field_key'],
				'name'     => (string) $row['field_name'],
				'table'    => DataTable::from( (string) $row['data_table'] ),
				'multi'    => 1 === (int) $row['multi'],
			);
		}
		$this->all[ $table ] = $out;
		return $out;
	}
}
