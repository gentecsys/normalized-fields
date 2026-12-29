<?php
/**
 * Field map: field key to field_id.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Storage;

use NFields\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and registers nfields_fields rows. Cached in memory per request (keyed by physical table, so switch_blog is safe).
 */
final class FieldMap {

	/**
	 * In-memory cache, keyed by physical table so switch_blog is safe.
	 *
	 * @var array<string,FieldDef>
	 */
	private array $byKey = array();

	/**
	 * Constructor. A new map reads the table afresh, so it also drops the shared copy.
	 *
	 * @param BackendInterface $db Backend.
	 */
	public function __construct( private BackendInterface $db ) {
		if ( null !== self::$shared ) {
			unset( self::$shared[ $db ] );
		}
	}

	/**
	 * Bumped whenever any field map registers a field or is flushed, so name caches elsewhere can tell they are stale.
	 *
	 * @var int
	 */
	private static int $generation = 0;

	/**
	 * The current generation of field definitions.
	 *
	 * @return int
	 */
	public static function generation(): int {
		return self::$generation;
	}

	/**
	 * Rows of `nfields_fields` read this request, per backend and physical table: the generation they belong to, the rows by
	 * field ID, and the top-level rows by name.
	 *
	 * @var \WeakMap<BackendInterface,array<string,array{0:int,1:array<int,array<string,mixed>>,2:array<string,array<int,array<string,mixed>>>}>>|null
	 */
	private static ?\WeakMap $shared = null;

	/**
	 * Every row of `nfields_fields` on the current site, by field ID in registration order: one query per request, shared by
	 * everything that looks fields up.
	 *
	 * @param BackendInterface $db Backend.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( BackendInterface $db ): array {
		return self::shared( $db )[1];
	}

	/**
	 * Top-level rows of `nfields_fields` by field name, each list in registration order.
	 *
	 * @param BackendInterface $db Backend.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public static function topRows( BackendInterface $db ): array {
		return self::shared( $db )[2];
	}

	/**
	 * The shared copy for the current site and generation.
	 *
	 * @param BackendInterface $db Backend.
	 * @return array{0:int,1:array<int,array<string,mixed>>,2:array<string,array<int,array<string,mixed>>>}
	 */
	private static function shared( BackendInterface $db ): array {
		self::$shared ??= new \WeakMap();
		$table          = $db->table( 'nfields_fields' );
		$held           = self::$shared[ $db ] ?? array();
		if ( ! isset( $held[ $table ] ) || self::$generation !== $held[ $table ][0] ) {
			$rows = array();
			$top  = array();
			$all  = ValueCache::fields( $db );
			if ( null === $all ) {
				$all = $db->select( 'SELECT * FROM ' . $table . ' ORDER BY field_id' );
				ValueCache::keepFields( $db, $all );
			}
			foreach ( $all as $row ) {
				$rows[ (int) $row['field_id'] ] = $row;
				if ( 0 === (int) $row['parent_id'] ) {
					$top[ (string) $row['field_name'] ][] = $row;
				}
			}
			$held[ $table ]      = array( self::$generation, $rows, $top );
			self::$shared[ $db ] = $held;
		}
		return $held[ $table ];
	}

	/**
	 * Add a row just written or found to the shared copy, and carry the copy over to the current generation.
	 *
	 * @param FieldDef $def  Field.
	 * @param int      $from Generation the copy has to be at to still be complete.
	 * @return void
	 */
	private function share( FieldDef $def, int $from ): void {
		$table = $this->db->table( 'nfields_fields' );
		$held  = null === self::$shared ? array() : ( self::$shared[ $this->db ] ?? array() );
		if ( ! isset( $held[ $table ] ) || $from !== $held[ $table ][0] || isset( $held[ $table ][1][ $def->id ] ) ) {
			return; // A copy at another generation is read again when next asked for.
		}
		$row                           = array(
			'field_id'   => $def->id,
			'field_key'  => $def->key,
			'field_name' => $def->name,
			'parent_id'  => $def->parentId,
			'data_table' => $def->table->value,
			'multi'      => $def->multi ? 1 : 0,
		);
		$held[ $table ][0]             = self::$generation;
		$held[ $table ][1][ $def->id ] = $row;
		if ( 0 === $def->parentId ) {
			$held[ $table ][2][ $def->name ][] = $row;
		}
		self::$shared[ $this->db ] = $held;
	}

	/**
	 * Find a field by key.
	 *
	 * @param string $key Field key.
	 * @return FieldDef|null
	 */
	public function byKey( string $key ): ?FieldDef {
		$this->sync();
		$table = $this->db->table( 'nfields_fields' );
		$memo  = $table . '|' . $key;
		if ( isset( $this->byKey[ $memo ] ) ) {
			return $this->byKey[ $memo ];
		}
		$this->loadAll();
		return $this->byKey[ $memo ] ?? null;
	}

	/**
	 * Load every field of the current site in one query (the map is small), and keep it for the request.
	 *
	 * @return void
	 */
	private function loadAll(): void {
		$table = $this->db->table( 'nfields_fields' );
		if ( isset( $this->loaded[ $table ] ) ) {
			return;
		}
		$this->loaded[ $table ] = true;
		$kids                   = array();
		foreach ( self::rows( $this->db ) as $row ) {
			$def                                     = $this->hydrate( $row );
			$this->byKey[ $table . '|' . $def->key ] = $def;
			$kids[ $def->parentId ][]                = $def;
		}
		foreach ( $kids as $parent => $list ) {
			$this->children[ $table . '|' . $parent ] = $list;
		}
	}

	/**
	 * One field straight from the database, for register() to find a row another request added after loadAll().
	 *
	 * @param string $key Field key.
	 * @return FieldDef|null
	 */
	private function fetchOne( string $key ): ?FieldDef {
		$table = $this->db->table( 'nfields_fields' );
		$rows  = $this->db->select( 'SELECT field_id, field_key, field_name, parent_id, data_table, multi FROM ' . $table . ' WHERE field_key = ?', array( $key ) );
		if ( array() === $rows ) {
			return null;
		}
		$def                                = $this->hydrate( $rows[0] );
		$this->byKey[ $table . '|' . $key ] = $def;
		if ( isset( $this->loaded[ $table ] ) ) {
			$this->children[ $table . '|' . $def->parentId ][] = $def;
		}
		$this->share( $def, self::$generation );
		return $def;
	}

	/**
	 * Tables whose fields were all loaded by loadAll().
	 *
	 * @var array<string,true>
	 */
	private array $loaded = array();

	/**
	 * Register a field, or return the existing one. A key never changes its type here; use a migration.
	 *
	 * @param string    $key      Field key.
	 * @param string    $name     Field name.
	 * @param DataTable $table    Data table.
	 * @param bool      $multi    Multi-valued.
	 * @param int       $parentId Parent field_id.
	 * @return FieldDef
	 * @throws \RuntimeException When the insert fails for any reason but the key being registered meanwhile. A key that exists with a different type throws InvalidArgumentException.
	 */
	public function register( string $key, string $name, DataTable $table, bool $multi = false, int $parentId = 0 ): FieldDef {
		$existing = $this->byKey( $key ) ?? $this->fetchOne( $key );
		if ( null !== $existing ) {
			return $this->sameStorage( $existing, $table, $multi );
		}
		$t = $this->db->table( 'nfields_fields' );
		try {
			$this->db->execute(
				'INSERT INTO ' . $t . ' (field_key, field_name, parent_id, data_table, multi) VALUES (?, ?, ?, ?, ?)',
				array( $key, $name, $parentId, $table->value, $multi ? 1 : 0 )
			);
		} catch ( \RuntimeException $e ) {
			// Another request registered the same key after the lookup above (the key is unique): use its row.
			$existing = $this->fetchOne( $key );
			if ( null === $existing ) {
				throw $e;
			}
			return $this->sameStorage( $existing, $table, $multi );
		}
		$def                            = new FieldDef( $this->db->insertId(), $key, $name, $parentId, $table, $multi );
		$this->byKey[ $t . '|' . $key ] = $def;
		if ( isset( $this->loaded[ $t ] ) ) {
			$this->children[ $t . '|' . $parentId ][] = $def;
		} else {
			unset( $this->children[ $t . '|' . $parentId ] );
		}
		ValueCache::fieldsChanged( $this->db );
		++self::$generation;
		$this->seen = self::$generation;
		$this->share( $def, self::$generation - 1 );
		return $def;
	}

	/**
	 * The registered field, when it is stored the way the caller wants.
	 *
	 * @param FieldDef  $existing Registered field.
	 * @param DataTable $table    Wanted data table.
	 * @param bool      $multi    Wanted multi flag.
	 * @return FieldDef
	 * @throws \InvalidArgumentException When it is stored another way.
	 */
	private function sameStorage( FieldDef $existing, DataTable $table, bool $multi ): FieldDef {
		if ( $existing->table !== $table || $existing->multi !== $multi ) {
			throw new \InvalidArgumentException( 'Field key already registered with a different storage type.' );
		}
		return $existing;
	}

	/**
	 * Change the storage of a registered field (its type changed). Only the registration changes: values in the old
	 * table no longer belong to the field, so callers remove them (FieldRetype). Statistics restart from zero.
	 *
	 * @param string    $key   Field key.
	 * @param DataTable $table New data table.
	 * @param bool      $multi New multi flag.
	 * @return FieldDef|null The field as now registered; null when the key is not registered.
	 */
	public function retype( string $key, DataTable $table, bool $multi ): ?FieldDef {
		$def = $this->byKey( $key ) ?? $this->fetchOne( $key );
		if ( null === $def ) {
			return null;
		}
		if ( $def->table === $table && $def->multi === $multi ) {
			return $def;
		}
		$this->db->execute(
			'UPDATE ' . $this->db->table( 'nfields_fields' ) . ' SET data_table = ?, multi = ?, row_count = 0, distinct_count = 0 WHERE field_id = ?',
			array( $table->value, $multi ? 1 : 0, $def->id )
		);
		ValueCache::reset( $this->db );
		++self::$generation; // Every map and the shared copy read the fields again.
		return $this->byKey( $key );
	}

	/**
	 * Key prefix of a field that left the map: its values wait for the purge job, and the key and name are free
	 * for the field's next registration.
	 */
	public const RETIRED_PREFIX = 'retired:';

	/**
	 * Take a field out of the map under a retired key, name and parent, keeping its field_id for the purge.
	 *
	 * @param FieldDef $def Field.
	 * @return void
	 */
	public function retire( FieldDef $def ): void {
		$retired = self::RETIRED_PREFIX . $def->id;
		$this->db->execute(
			'UPDATE ' . $this->db->table( 'nfields_fields' ) . ' SET field_key = ?, field_name = ?, parent_id = 0, row_count = 0, distinct_count = 0 WHERE field_id = ?',
			array( $retired, $retired, $def->id )
		);
		ValueCache::reset( $this->db );
		++self::$generation; // Every map and the shared copy read the fields again.
	}

	/**
	 * Delete retired fields whose values are gone. Live fields are never deleted here.
	 *
	 * @param int[] $ids Field ids.
	 * @return void
	 */
	public function discardRetired( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$this->db->execute(
			'DELETE FROM ' . $this->db->table( 'nfields_fields' ) . ' WHERE field_id IN (' . $in . ') AND field_key LIKE ?',
			array_merge( array_map( 'absint', $ids ), array( self::RETIRED_PREFIX . '%' ) )
		);
		ValueCache::fieldsChanged( $this->db );
		++self::$generation;
	}

	/**
	 * Rename a registered field (its name changed in the definition). Values are kept: they belong to the field id.
	 *
	 * @param string $key  Field key.
	 * @param string $name New name.
	 * @return FieldDef|null The field as now registered; null when the key is not registered.
	 */
	public function rename( string $key, string $name ): ?FieldDef {
		$def = $this->byKey( $key ) ?? $this->fetchOne( $key );
		if ( null === $def || '' === $name || $def->name === $name ) {
			return $def;
		}
		$this->db->execute( 'UPDATE ' . $this->db->table( 'nfields_fields' ) . ' SET field_name = ? WHERE field_id = ?', array( $name, $def->id ) );
		ValueCache::fieldsChanged( $this->db );
		++self::$generation; // Name lookups read the fields again.
		return $this->byKey( $key );
	}

	/**
	 * Sub-fields of a field (Series columns), in registration order.
	 *
	 * @param int $parentId Parent field_id.
	 * @return FieldDef[]
	 */
	public function children( int $parentId ): array {
		$this->sync();
		$table = $this->db->table( 'nfields_fields' );
		$memo  = $table . '|' . $parentId;
		$this->loadAll();
		return $this->children[ $memo ] ?? array();
	}

	/**
	 * Children by table prefix and parent field_id (memo of children(); fields are only added through register()).
	 *
	 * @var array<string,FieldDef[]>
	 */
	private array $children = array();

	/**
	 * Drop the in-memory cache.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->byKey    = array();
		$this->children = array();
		$this->loaded   = array();
		++self::$generation;
		$this->seen = self::$generation;
	}

	/**
	 * Generation this instance's cache was filled at.
	 *
	 * @var int
	 */
	private int $seen = 0;

	/**
	 * Drop this instance's cache when another instance flushed (fields deleted or re-registered elsewhere).
	 *
	 * @return void
	 */
	private function sync(): void {
		if ( $this->seen !== self::$generation ) {
			$this->byKey    = array();
			$this->children = array();
			$this->loaded   = array();
			$this->seen     = self::$generation;
		}
	}

	/**
	 * Build a definition from a row.
	 *
	 * @param array<string,scalar|null> $row Row.
	 * @return FieldDef
	 */
	private function hydrate( array $row ): FieldDef {
		return new FieldDef(
			(int) $row['field_id'],
			(string) $row['field_key'],
			(string) $row['field_name'],
			(int) $row['parent_id'],
			DataTable::from( (string) $row['data_table'] ),
			1 === (int) $row['multi']
		);
	}
}
