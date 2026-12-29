<?php
/**
 * Layer 4: write-only wp_postmeta mirror for chosen scalar fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Acf\TypeMap;
use NFields\Install\Upgrader;
use NFields\Migration\SwitchDecisions;
use NFields\Storage\DataTable;
use NFields\Storage\FieldDef;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a copy of chosen scalar fields in the core meta tables for code that reads them with raw SQL.
 *
 * Off by default: a field is mirrored only when its key is in the `nfields_mirror_fields` option, in the
 * `nfields/compat/mirror_fields` filter, or has the `mirror` decision on the switch screen. Group, Series, link and
 * multi-valued fields are never mirrored. The copy is written after NF saved, straight to the core meta table (so
 * the meta API interception does not see it), and never read back: NF's tables stay the source of truth.
 *
 * Like ACF, each copy has a `_<name>` row holding the field key. The mirror removes a copy only when that row names
 * the field, so a meta row of the same name that another plugin wrote (on an object NF has no value for) is left alone.
 */
final class PostmetaMirror {

	public const OPTION = 'nfields_mirror_fields';

	/**
	 * Option holding the result of the last drift check.
	 */
	public const DRIFT_OPTION = 'nfields_mirror_drift';

	/**
	 * Cron event of the scheduled drift check.
	 */
	public const CRON_EVENT = 'nfields_mirror_drift_check';

	/**
	 * ACF types that hold one scalar (or one ID).
	 *
	 * @var string[]
	 */
	public const SCALAR_TYPES = array(
		'text',
		'textarea',
		'number',
		'range',
		'email',
		'url',
		'password',
		'date_picker',
		'date_time_picker',
		'time_picker',
		'select',
		'radio',
		'button_group',
		'true_false',
		'color_picker',
		'image',
		'file',
		'post_object',
		'page_link',
		'user',
	);

	/**
	 * Meta table and object column per object type.
	 *
	 * @var array<int,array{0:string,1:string,2:string}> Meta type, table suffix, column.
	 */
	private const TARGETS = array(
		1 => array( 'post', 'postmeta', 'post_id' ),
		2 => array( 'term', 'termmeta', 'term_id' ),
		3 => array( 'user', 'usermeta', 'user_id' ),
		4 => array( 'comment', 'commentmeta', 'comment_id' ),
	);

	/**
	 * Mirrored field keys, memoised per request.
	 *
	 * @var string[]|null
	 */
	private ?array $keys = null;

	/**
	 * Constructor.
	 *
	 * @param Store         $store      Value store.
	 * @param FieldMap      $fields     Field map.
	 * @param \Closure      $definition Field definition by key: fn( string ): array|false.
	 * @param \Closure|null $configured Keys chosen to mirror: fn(): string[] (default: the option, the filter, switch decisions).
	 * @param \Closure|null $start      Queues the drift job: fn( array $args ): string (default: nothing is queued).
	 */
	public function __construct( private Store $store, private FieldMap $fields, private \Closure $definition, private ?\Closure $configured = null, private ?\Closure $start = null ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'update_option_' . self::OPTION, array( $this, 'reset' ) );
		add_action( 'add_option_' . self::OPTION, array( $this, 'reset' ) );
		add_action( 'delete_option_' . self::OPTION, array( $this, 'reset' ) );
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 20, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'admin_init', array( $this, 'syncSchedule' ) );
		add_action( self::CRON_EVENT, array( $this, 'queueCheck' ) );
	}

	/**
	 * Keep the daily drift check scheduled while fields are mirrored, and unscheduled when none are. Runs only in the
	 * admin, so a visitor request never writes the cron option.
	 *
	 * @return void
	 */
	public function syncSchedule(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$next = wp_next_scheduled( self::CRON_EVENT );
		if ( array() !== $this->configured() ) {
			if ( false === $next ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_EVENT );
			}
		} elseif ( false !== $next ) {
			wp_clear_scheduled_hook( self::CRON_EVENT );
		}
	}

	/**
	 * Cron event: queue a read-only drift check. The job does the work in slices; nothing is changed unless the
	 * `nfields/compat/mirror_drift_fix` filter returns true.
	 *
	 * @return void
	 */
	public function queueCheck(): void {
		if ( null === $this->start || array() === $this->configured() || ! Upgrader::isCurrent() ) {
			return;
		}
		/**
		 * Whether the scheduled drift check rewrites copies that differ from NF's value (default: only report).
		 *
		 * @param bool $fix Reconcile.
		 */
		$fix = (bool) apply_filters( 'nfields/compat/mirror_drift_fix', false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		( $this->start )( array( 'fix' => $fix ) );
	}

	/**
	 * Mirrored field keys the mirror can write, in order.
	 *
	 * @return string[]
	 */
	public function mirroredKeys(): array {
		return array_values( array_filter( $this->configured(), fn( string $key ): bool => null !== $this->mirrorable( $key ) ) );
	}

	/**
	 * Mirrored fields with the number of copies each has in the core meta tables (rows whose `_<name>` row holds its key).
	 *
	 * @return array<int,array{key:string,name:string,rows:int}>
	 */
	public function usage(): array {
		global $wpdb;
		$out = array();
		foreach ( $this->mirroredKeys() as $key ) {
			$def = $this->mirrorable( $key );
			if ( null === $def ) {
				continue;
			}
			$rows = 0;
			foreach ( self::TARGETS as [ , $suffix ] ) {
				$table = (string) $wpdb->$suffix;
				$rows += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE meta_key = %s AND meta_value = %s", '_' . $def->name, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			}
			$out[] = array(
				'key'  => $key,
				'name' => $def->name,
				'rows' => $rows,
			);
		}
		return $out;
	}

	/**
	 * Compare one batch of a field's copies with NF's values. A copy is a row whose `_<name>` row holds the field key.
	 *
	 * @param string $key    Field key.
	 * @param int    $target Index into the meta tables (1 post, 2 term, 3 user, 4 comment).
	 * @param int    $after  Last `_<name>` meta ID seen in this table.
	 * @param int    $limit  Most copies to look at.
	 * @param bool   $fix    Rewrite copies that differ.
	 * @return array{checked:int,drifted:int,fixed:int,last:int,more:bool}
	 */
	public function checkBatch( string $key, int $target, int $after, int $limit, bool $fix ): array {
		global $wpdb;
		$result = array(
			'checked' => 0,
			'drifted' => 0,
			'fixed'   => 0,
			'last'    => $after,
			'more'    => false,
		);
		$def    = $this->mirrorable( $key );
		$type   = ObjectType::tryFrom( $target );
		if ( null === $def || null === $type || ! isset( self::TARGETS[ $target ] ) ) {
			return $result;
		}
		[ , $suffix, $column ] = self::TARGETS[ $target ];
		$table                 = (string) $wpdb->$suffix;
		$references            = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, {$column} AS object_id FROM {$table} WHERE meta_key = %s AND meta_value = %s AND meta_id > %d ORDER BY meta_id LIMIT %d", '_' . $def->name, $key, $after, $limit + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$references            = is_array( $references ) ? $references : array();
		$result['more']        = count( $references ) > $limit;
		foreach ( array_slice( $references, 0, $limit ) as $row ) {
			$id                = (int) $row['object_id'];
			$result['last']    = (int) $row['meta_id'];
			$expected          = $this->expected( $type, $id, $def );
			$actual            = $this->rows( $table, $column, $id, $def->name );
			$result['checked'] = $result['checked'] + 1;
			if ( false === $expected || $this->matches( $expected, $actual ) ) {
				continue;
			}
			$result['drifted'] = $result['drifted'] + 1;
			if ( $fix ) {
				$this->mirror( $type, $id, $def );
				$result['fixed'] = $result['fixed'] + 1;
			}
		}
		return $result;
	}

	/**
	 * Whether the copy rows hold what NF holds.
	 *
	 * @param string|null                    $expected NF's value as meta text, null when NF has none.
	 * @param array<int,array<string,mixed>> $actual   The copy's rows.
	 * @return bool
	 */
	private function matches( ?string $expected, array $actual ): bool {
		if ( null === $expected ) {
			return array() === $actual;
		}
		return 1 === count( $actual ) && (string) $actual[0]['meta_value'] === $expected;
	}

	/**
	 * What the copy of a field should hold.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param FieldDef   $def  Field.
	 * @return string|null|false Meta text, null when NF has no value, false when the value cannot be mirrored.
	 */
	private function expected( ObjectType $type, int $id, FieldDef $def ): string|null|false {
		$stored   = $this->store->get( $type, $id, $def->key );
		$field    = ( $this->definition )( $def->key );
		$acf_type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
		$value    = null === $stored ? null : TypeMap::fieldMeta( $stored, $acf_type, $def->table, false );
		if ( is_array( $value ) ) {
			return false;
		}
		return null === $value ? null : (string) $value;
	}

	/**
	 * Field keys chosen for mirroring, whatever their type (see mirrorable()).
	 *
	 * @return string[]
	 */
	public function configured(): array {
		if ( null !== $this->keys ) {
			return $this->keys;
		}
		if ( null !== $this->configured ) {
			$keys = ( $this->configured )();
		} else {
			$keys = array_map( 'strval', (array) get_option( self::OPTION, array() ) );
			foreach ( ( new SwitchDecisions() )->all() as $key => $row ) {
				if ( SwitchDecisions::MIRROR === $row['decision'] ) {
					$keys[] = $key;
				}
			}
			/**
			 * Field keys to mirror to wp_postmeta (Layer 4). Only scalar fields are ever mirrored.
			 *
			 * @param string[] $keys Field keys.
			 */
			$keys = (array) apply_filters( 'nfields/compat/mirror_fields', $keys ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		$this->keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ), static fn( string $k ): bool => '' !== $k ) ) );
		return $this->keys;
	}

	/**
	 * Forget the memoised key list (after the option changed).
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->keys = null;
	}

	/**
	 * Whether a field may be mirrored: top level, one value, a scalar ACF type.
	 *
	 * @param string $key Field key.
	 * @return FieldDef|null Its map entry, or null when it must not be mirrored.
	 */
	public function mirrorable( string $key ): ?FieldDef {
		$def = $this->fields->byKey( $key );
		if ( null === $def || $def->parentId > 0 || $def->multi || ! $def->table->hasValues() ) {
			return null;
		}
		$field = ( $this->definition )( $key );
		$type  = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
		if ( ! in_array( $type, self::SCALAR_TYPES, true ) ) {
			return null;
		}
		if ( in_array( $type, array( 'select', 'post_object', 'page_link', 'user' ), true ) && ! empty( $field['multiple'] ) ) {
			return null;
		}
		return $def;
	}

	/**
	 * Action: an object's NF values changed. Rewrites the mirror of its mirrored fields.
	 *
	 * @param mixed $objectType Object type value.
	 * @param mixed $objectId   Object ID.
	 * @return void
	 */
	public function onStoreChanged( mixed $objectType, mixed $objectId ): void {
		$keys = $this->configured();
		$id   = (int) $objectId;
		if ( array() === $keys || $id < 1 || ! isset( self::TARGETS[ (int) $objectType ] ) ) {
			return;
		}
		if ( ! Upgrader::isCurrent() ) {
			if ( false === get_option( Upgrader::NEEDS_RESYNC ) ) {
				update_option( Upgrader::NEEDS_RESYNC, 1, false );
			}
			do_action( 'nfields/compat/mirror_schema_behind', (int) $objectType, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return;
		}
		$type = ObjectType::tryFrom( (int) $objectType );
		if ( null === $type ) {
			return;
		}
		foreach ( $keys as $key ) {
			$def = $this->mirrorable( $key );
			if ( null !== $def ) {
				$this->mirror( $type, $id, $def );
			}
		}
	}

	/**
	 * Write one field's copy and its `_<name>` key row, or remove both when NF has no value and the key row is ours.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param FieldDef   $def  Field.
	 * @return void
	 */
	private function mirror( ObjectType $type, int $id, FieldDef $def ): void {
		global $wpdb;
		[ $meta, $suffix, $column ] = self::TARGETS[ $type->value ];
		$table                      = (string) $wpdb->$suffix;
		$value                      = $this->expected( $type, $id, $def );
		if ( false === $value ) {
			return; // An off-type value (an array in a scalar field) is not mirrored.
		}
		$reference = '_' . $def->name;
		if ( null === $value ) {
			$rows = $this->rows( $table, $column, $id, $reference );
			if ( array() === $rows || $def->key !== (string) $rows[0]['meta_value'] ) {
				return; // Not a copy NF wrote: the rows belong to someone else.
			}
			$changed = $this->put( $table, $column, $id, $def->name, null );
			$changed = $this->put( $table, $column, $id, $reference, null ) || $changed;
		} else {
			$changed = $this->put( $table, $column, $id, $def->name, $value );
			$changed = $this->put( $table, $column, $id, $reference, $def->key ) || $changed;
		}
		if ( $changed ) {
			wp_cache_delete( $id, $meta . '_meta' );
		}
	}

	/**
	 * Raw meta rows of one key, oldest first.
	 *
	 * @param string $table  Meta table.
	 * @param string $column Object column.
	 * @param int    $id     Object ID.
	 * @param string $key    Meta key.
	 * @return array<int,array<string,mixed>>
	 */
	private function rows( string $table, string $column, int $id, string $key ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s ORDER BY meta_id", $id, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Make one meta key hold exactly one row with this value, or none when the value is null.
	 *
	 * @param string      $table  Meta table.
	 * @param string      $column Object column.
	 * @param int         $id     Object ID.
	 * @param string      $key    Meta key.
	 * @param string|null $value  Value, null to remove.
	 * @return bool Whether a row changed.
	 */
	private function put( string $table, string $column, int $id, string $key, ?string $value ): bool {
		global $wpdb;
		$rows = $this->rows( $table, $column, $id, $key );
		// phpcs:disable WordPress.DB.SlowDBQuery -- Core meta tables are written by key, as core does.
		$where = array(
			$column    => $id,
			'meta_key' => $key,
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		if ( null === $value ) {
			if ( array() === $rows ) {
				return false;
			}
			$wpdb->delete( $table, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return true;
		}
		if ( 1 === count( $rows ) ) {
			if ( (string) $rows[0]['meta_value'] === $value ) {
				return false;
			}
			$wpdb->update( $table, array( 'meta_value' => $value ), array( 'meta_id' => (int) $rows[0]['meta_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			return true;
		}
		if ( array() !== $rows ) {
			$wpdb->delete( $table, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->insert( $table, $where + array( 'meta_value' => $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return true;
	}
}
