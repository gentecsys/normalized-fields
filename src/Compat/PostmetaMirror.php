<?php
/**
 * Layer 4: write-only wp_postmeta mirror for chosen scalar fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Compat;

use NF\Acf\TypeMap;
use NF\Install\Upgrader;
use NF\Migration\SwitchDecisions;
use NF\Storage\DataTable;
use NF\Storage\FieldDef;
use NF\Storage\FieldMap;
use NF\Storage\ObjectType;
use NF\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a copy of chosen scalar fields in the core meta tables for code that reads them with raw SQL.
 *
 * Off by default: a field is mirrored only when its key is in the `nf_mirror_fields` option, in the
 * `nf/compat/mirror_fields` filter, or has the `mirror` decision on the switch screen. Group, Series, link and
 * multi-valued fields are never mirrored. The copy is written after NF saved, straight to the core meta table (so
 * the meta API interception does not see it), and never read back: NF's tables stay the source of truth.
 */
final class PostmetaMirror {

	public const OPTION = 'nf_mirror_fields';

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
	 */
	public function __construct( private Store $store, private FieldMap $fields, private \Closure $definition, private ?\Closure $configured = null ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'update_option_' . self::OPTION, array( $this, 'reset' ) );
		add_action( 'nf/store/changed', array( $this, 'onStoreChanged' ), 20, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
			$keys = (array) apply_filters( 'nf/compat/mirror_fields', $keys ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
			do_action( 'nf/compat/mirror_schema_behind', (int) $objectType, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
	 * Write one field's copy.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param FieldDef   $def  Field.
	 * @return void
	 */
	private function mirror( ObjectType $type, int $id, FieldDef $def ): void {
		global $wpdb;
		[ $meta, $suffix, $column ] = self::TARGETS[ $type->value ];
		$table                      = $wpdb->$suffix;
		$stored                     = $this->store->get( $type, $id, $def->key );
		$field                      = ( $this->definition )( $def->key );
		$acf_type                   = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
		$value                      = null === $stored ? null : TypeMap::fieldMeta( $stored, $acf_type, $def->table, false );
		if ( is_array( $value ) ) {
			return; // An off-type value (an array in a scalar field) is not mirrored.
		}
		// phpcs:disable WordPress.DB.SlowDBQuery -- Core meta tables are written by key, as core does.
		$where = array(
			$column    => $id,
			'meta_key' => $def->name,
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s ORDER BY meta_id", $id, $def->name ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = is_array( $rows ) ? $rows : array();
		if ( null === $value ) {
			if ( array() === $rows ) {
				return;
			}
			$wpdb->delete( $table, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} elseif ( 1 === count( $rows ) ) {
			if ( (string) $rows[0]['meta_value'] === (string) $value ) {
				return;
			}
			$wpdb->update( $table, array( 'meta_value' => (string) $value ), array( 'meta_id' => (int) $rows[0]['meta_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		} else {
			if ( array() !== $rows ) {
				$wpdb->delete( $table, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$wpdb->insert( $table, $where + array( 'meta_value' => (string) $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}
		wp_cache_delete( $id, $meta . '_meta' );
	}
}
