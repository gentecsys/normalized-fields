<?php
/**
 * FacetWP: index NF values for facets and reindex when NF values change.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Acf\TypeMap;
use NFields\Install\Upgrader;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * FacetWP reads a custom field source (`cf/<name>`) from `wp_postmeta`, so a field kept only in NF tables gives it
 * nothing. For such a source this adapter hands FacetWP the NF value (every value of a multi-value field) through its
 * indexer, and asks FacetWP to reindex a post once, at shutdown, after NF changed it. Only top-level fields are
 * handled. A field with no NF value falls through to FacetWP's own postmeta read. Reads only.
 *
 * Values are given in the form ACF keeps in `wp_postmeta` (a date picker as `Ymd`, a true / false as `0` or `1`), so
 * facets built on a site's ACF data keep the same values after the move to NF.
 */
final class FacetIndexAdapter implements AdapterInterface {

	/**
	 * Most posts reindexed at shutdown in one request; FacetWP's own full reindex covers the rest.
	 */
	private const MAX_REINDEX = 50;

	/**
	 * Posts whose NF values changed in this request.
	 *
	 * @var array<int,true>
	 */
	private array $queued = array();

	/**
	 * Constructor.
	 *
	 * @param Store         $store    Value store.
	 * @param \Closure      $fields   Returns every field row (`FieldMap::rows()` shape).
	 * @param \Closure|null $indexRow Writes one facet row (takes the FacetWP row array); null calls FacetWP.
	 * @param \Closure|null $reindex  Reindexes one post; null calls FacetWP.
	 * @param string[]|null $plugins  Active plugin files, or null to read them.
	 * @param \Closure|null $definition ACF field definition by key: fn( string ): array|false (null: values as stored).
	 */
	public function __construct( private Store $store, private \Closure $fields, private ?\Closure $indexRow = null, private ?\Closure $reindex = null, private ?array $plugins = null, private ?\Closure $definition = null ) {}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'facet-index';
	}

	/**
	 * Whether FacetWP is active.
	 */
	public function targetActive(): bool {
		$plugins = $this->plugins ?? array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		foreach ( $plugins as $file ) {
			if ( str_starts_with( $file, 'facetwp/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'facetwp_indexer_post_facet', array( $this, 'indexFacet' ), 10, 2 );
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 30, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'shutdown', array( $this, 'flush' ), 5, 0 );
	}

	/**
	 * Filter: index a post's facet from NF when the facet's source is an NF-only field.
	 *
	 * @param mixed $handled True when the facet is already indexed.
	 * @param mixed $params  FacetWP params: `facet` (settings) and `defaults` (row fields such as `post_id`).
	 * @return mixed True when NF supplied the values, otherwise the input.
	 */
	public function indexFacet( mixed $handled, mixed $params ): mixed {
		if ( true === $handled || ! is_array( $params ) || ! Upgrader::isCurrent() ) {
			return $handled;
		}
		$source = isset( $params['facet']['source'] ) ? (string) $params['facet']['source'] : '';
		$id     = isset( $params['defaults']['post_id'] ) ? (int) $params['defaults']['post_id'] : 0;
		if ( $id < 1 || ! str_starts_with( $source, 'cf/' ) ) {
			return $handled;
		}
		$values = $this->values( $id, substr( $source, 3 ) );
		if ( array() === $values ) {
			return $handled;
		}
		$defaults = (array) $params['defaults'];
		foreach ( $values as $value ) {
			$this->write(
				array_merge(
					$defaults,
					array(
						'facet_value'         => $value,
						'facet_display_value' => $value,
					)
				)
			);
		}
		return true;
	}

	/**
	 * Action: NF changed an object's values.
	 *
	 * @param mixed $objectType Object type value.
	 * @param mixed $objectId   Object ID.
	 */
	public function onStoreChanged( mixed $objectType, mixed $objectId ): void {
		if ( ObjectType::Post->value === (int) $objectType && (int) $objectId > 0 ) {
			$this->queued[ (int) $objectId ] = true;
		}
	}

	/**
	 * Reindex the changed posts once.
	 */
	public function flush(): void {
		$ids          = array_slice( array_keys( $this->queued ), 0, self::MAX_REINDEX );
		$this->queued = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->reindex ) {
				( $this->reindex )( $id );
			} elseif ( function_exists( 'FWP' ) ) {
				FWP()->indexer->index( $id );
			}
		}
	}

	/**
	 * Scalar values of a post's top-level field, as strings (one entry per value of a multi-value field).
	 *
	 * @param int    $id   Post ID.
	 * @param string $name Field name.
	 * @return string[]
	 */
	public function values( int $id, string $name ): array {
		$held = $this->store->topLevelWithValues( ObjectType::Post, $id );
		foreach ( ( $this->fields )() as $field_id => $row ) {
			if ( (string) $row['field_name'] !== $name || 0 !== (int) $row['parent_id'] || ! isset( $held[ $field_id ] ) ) {
				continue;
			}
			if ( in_array( (string) $row['data_table'], array( DataTable::Rows->value, DataTable::None->value, DataTable::Json->value ), true ) ) {
				return array();
			}
			$key   = (string) $row['field_key'];
			$value = $this->asMeta( $this->store->get( ObjectType::Post, $id, $key ), $key, (string) $row['data_table'], 1 === (int) $row['multi'] );
			$out   = array();
			foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
				if ( is_scalar( $item ) && '' !== (string) $item ) {
					$out[] = (string) $item;
				}
			}
			return $out;
		}
		return array();
	}

	/**
	 * A stored value in the form ACF keeps in `wp_postmeta`, which is what FacetWP reads for a custom field source.
	 *
	 * @param mixed  $value Stored value.
	 * @param string $key   Field key.
	 * @param string $table Data table value.
	 * @param bool   $multi Multi-value field.
	 * @return mixed
	 */
	private function asMeta( mixed $value, string $key, string $table, bool $multi ): mixed {
		$data = DataTable::tryFrom( $table );
		if ( null === $value || null === $this->definition || null === $data ) {
			return $value;
		}
		$field = ( $this->definition )( $key );
		if ( ! is_array( $field ) ) {
			return $value;
		}
		return TypeMap::fieldMeta( $value, (string) ( $field['type'] ?? '' ), $data, $multi );
	}

	/**
	 * Write one facet row.
	 *
	 * @param array<string,mixed> $row FacetWP row.
	 */
	private function write( array $row ): void {
		if ( null !== $this->indexRow ) {
			( $this->indexRow )( $row );
		} elseif ( function_exists( 'FWP' ) ) {
			FWP()->indexer->index_row( $row );
		}
	}
}
