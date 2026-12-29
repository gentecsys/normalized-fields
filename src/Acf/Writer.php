<?php
/**
 * ACF write API in standalone mode: update_field, delete_field, row functions, acf_update_value.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Install\Upgrader;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Follows ACF's `acf_update_value()` / `acf_delete_value()` flow and its filters. Fields NF stores go through the
 * Store (typed tables, Series rows); anything else, and every write while the schema is behind, goes to core meta or
 * options exactly as ACF writes it, so the reader sees it.
 */
final class Writer {

	/**
	 * Constructor.
	 *
	 * @param Store               $store     Store.
	 * @param Reader              $reader    Reader (field lookup, value cache).
	 * @param FieldNames          $names     Field lookup.
	 * @param Loop|null           $loop      Series loop, for the current-row sub-field functions.
	 * @param FieldRegistrar|null $registrar Registers locally defined fields on their first write (standalone mode); null when ACF owns the definitions.
	 */
	public function __construct( private Store $store, private Reader $reader, private FieldNames $names, private ?Loop $loop = null, private ?FieldRegistrar $registrar = null ) {}

	/**
	 * `update_field()`.
	 *
	 * @param mixed $selector Field name or key.
	 * @param mixed $value    Value.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function updateField( mixed $selector, mixed $value, mixed $post_id = false ): bool {
		$post_id = PostId::valid( $post_id );
		$field   = $this->reader->maybeField( $selector, $post_id, false );
		if ( false === $field ) {
			$field = Reader::dummy( $selector );
		}
		return $this->updateValue( $value, $post_id, $field );
	}

	/**
	 * `acf_update_value()`: `acf/pre_update_value`, the `acf/update_value` filters, null deletes.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return bool
	 */
	public function updateValue( mixed $value, mixed $post_id, array $field ): bool {
		$check = apply_filters( 'acf/pre_update_value', null, $value, $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $check ) {
			return (bool) $check;
		}
		$value = apply_filters( 'acf/update_value', $value, $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		foreach ( array( 'type', 'name', 'key' ) as $variation ) {
			$value = apply_filters( "acf/update_value/{$variation}=" . (string) ( $field[ $variation ] ?? '' ), $value, $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		if ( 'link' === ( $field['type'] ?? '' ) && is_array( $value ) ) {
			$value = LinkValue::normalize( $value );
		}
		if ( 'link' === ( $field['type'] ?? '' ) && ( ! is_array( $value ) || empty( $value['url'] ) ) ) {
			$value = ''; // ACF saves a link without a URL, or null, as empty.
		}
		if ( null === $value ) {
			return $this->deleteValue( $post_id, $field );
		}
		/**
		 * Filters whether a value is stored; anything but null stops the write and is returned. NF writes a value and
		 * its field key together, so the filter runs once, with `$hidden` false.
		 *
		 * @param mixed  $pre     Null to store the value.
		 * @param mixed  $post_id ACF post ID.
		 * @param string $name    Field name.
		 * @param mixed  $value   Value.
		 * @param bool   $hidden  Always false.
		 */
		$pre = apply_filters( 'acf/pre_update_metadata', null, $post_id, (string) ( $field['name'] ?? '' ), $value, false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $pre ) {
			return (bool) $pre;
		}
		$ok = $this->persist( $value, $post_id, $field );
		$this->reader->flush();
		return $ok;
	}

	/**
	 * `acf_update_values()`: values keyed by field key.
	 *
	 * @param mixed $values  Values keyed by field key.
	 * @param mixed $post_id ACF post ID.
	 * @return void
	 */
	public function updateValues( mixed $values, mixed $post_id ): void {
		$post_id = PostId::valid( $post_id );
		$this->together(
			$post_id,
			function () use ( $values, $post_id ): void {
				foreach ( (array) $values as $key => $value ) {
					$field = $this->reader->maybeField( $key, $post_id );
					if ( false !== $field ) {
						$this->updateValue( $value, $post_id, $field );
					}
				}
			}
		);
	}

	/**
	 * Save many fields of one object at once: their writes reach the database together (see Store::together()).
	 *
	 * @param mixed    $post_id ACF post ID.
	 * @param \Closure $work    Saves the fields.
	 * @return mixed What it returns.
	 */
	public function together( mixed $post_id, \Closure $work ): mixed {
		$object = PostId::object( PostId::decode( PostId::valid( $post_id ) ) );
		if ( null === $object || ! Upgrader::isCurrent() ) {
			return $work();
		}
		return $this->store->together( $object[0], $object[1], $work );
	}

	/**
	 * `delete_field()`.
	 *
	 * @param mixed $selector Field name or key.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function deleteField( mixed $selector, mixed $post_id = false ): bool {
		$post_id = PostId::valid( $post_id );
		$field   = $this->reader->maybeField( $selector, $post_id );
		return false === $field ? false : $this->deleteValue( $post_id, $field );
	}

	/**
	 * `acf_delete_value()`: the `acf/delete_value` actions, then the value and its reference.
	 *
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return bool
	 */
	public function deleteValue( mixed $post_id, array $field ): bool {
		$name = (string) ( $field['name'] ?? '' );
		do_action( 'acf/delete_value', $post_id, $name, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		foreach ( array( 'type', 'name', 'key' ) as $variation ) {
			do_action( "acf/delete_value/{$variation}=" . (string) ( $field[ $variation ] ?? '' ), $post_id, $name, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		/**
		 * Filters whether a value is deleted; anything but null stops the delete and is returned.
		 *
		 * @param mixed  $pre     Null to delete the value.
		 * @param mixed  $post_id ACF post ID.
		 * @param string $name    Field name.
		 * @param bool   $hidden  Always false.
		 */
		$pre = apply_filters( 'acf/pre_delete_metadata', null, $post_id, $name, false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $pre ) {
			return (bool) $pre;
		}
		$ok      = true;
		$decoded = PostId::decode( $post_id );
		$nf      = $this->target( $decoded, $post_id, $field );
		if ( null !== $nf ) {
			try {
				$this->store->delete( $nf['type'], $nf['id'], $nf['key'] );
				$this->store->dropSameName( $nf['type'], $nf['id'], $nf['key'] );
			} catch ( \Throwable $e ) {
				do_action( 'nfields/meta/error', $e, $name, $nf['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				$ok = false;
			}
			if ( '' !== $name ) {
				// ACF's own copy (left by a port, or written before NF owned the field) would otherwise be read again.
				$this->coreDelete( $decoded, $name );
			}
		} elseif ( '' !== $name ) {
			$this->deferred( $decoded, $post_id, $field );
			$ok = $this->coreDelete( $decoded, $name );
		}
		$this->reader->flush();
		return $ok;
	}

	/**
	 * `add_row()`: append a row to a Series; returns its 1-based index.
	 *
	 * @param mixed $selector Series name or key.
	 * @param mixed $row      Sub-field values keyed by name or key.
	 * @param mixed $post_id  ACF post ID.
	 * @return int|false
	 */
	public function addRow( mixed $selector, mixed $row = false, mixed $post_id = false ): int|false {
		$series = $this->series( $selector, $post_id, false );
		if ( null === $series || ! is_array( $row ) ) {
			return false;
		}
		$rows = $this->store->getRows( $series['type'], $series['id'], $series['key'] );
		try {
			$rows[] = $this->toStoreRow( $series['key'], $row );
			$this->store->setRows( $series['type'], $series['id'], $series['key'], $rows );
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, (string) $series['key'], $series['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		$this->reader->flush();
		return count( $rows );
	}

	/**
	 * `update_row()`: merge values into row `$i` (1-based); `$i` one past the end appends.
	 *
	 * @param mixed $selector Series name or key.
	 * @param mixed $i        Row number, 1-based.
	 * @param mixed $row      Sub-field values keyed by name or key.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function updateRow( mixed $selector = '', mixed $i = 1, mixed $row = false, mixed $post_id = false ): bool {
		$series = $this->series( $selector, $post_id, false );
		$i      = (int) $i;
		if ( null === $series || ! is_array( $row ) || $i < 1 ) {
			return false;
		}
		$rows = $this->store->getRows( $series['type'], $series['id'], $series['key'] );
		if ( $i > count( $rows ) + 1 ) {
			return false;
		}
		try {
			$new            = $this->toStoreRow( $series['key'], $row );
			$rows[ $i - 1 ] = array_merge( $rows[ $i - 1 ] ?? array(), $new );
			$this->store->setRows( $series['type'], $series['id'], $series['key'], $rows );
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, (string) $series['key'], $series['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		$this->reader->flush();
		return true;
	}

	/**
	 * `delete_row()`: remove row `$i` (1-based); later rows move up.
	 *
	 * @param mixed $selector Series name or key.
	 * @param mixed $i        Row number, 1-based.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function deleteRow( mixed $selector = '', mixed $i = 1, mixed $post_id = false ): bool {
		$series = $this->series( $selector, $post_id );
		$i      = (int) $i;
		if ( null === $series || $i < 1 ) {
			return false;
		}
		$rows = $this->store->getRows( $series['type'], $series['id'], $series['key'] );
		if ( ! isset( $rows[ $i - 1 ] ) ) {
			return false;
		}
		unset( $rows[ $i - 1 ] );
		try {
			$this->store->setRows( $series['type'], $series['id'], $series['key'], array_values( $rows ) );
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, (string) $series['key'], $series['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		$this->reader->flush();
		return true;
	}

	/**
	 * `update_sub_field()`: a sub-field of the current loop row (string selector), or of an explicit row
	 * (`array( series, row, sub_field )`). One level only: NF does not store nested Series yet.
	 *
	 * @param mixed $selector Sub-field name or key, or the path array.
	 * @param mixed $value    Value.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function updateSubField( mixed $selector, mixed $value, mixed $post_id = false ): bool {
		if ( is_array( $selector ) ) {
			$path = array_values( $selector );
			if ( 3 !== count( $path ) || ! is_scalar( $path[2] ) ) {
				return false;
			}
			return $this->updateRow( $path[0], $path[1], array( (string) $path[2] => $value ), $post_id );
		}
		$current = $this->loop?->current();
		if ( null === $current || 1 !== $current['depth'] || $current['row'] < 1 || ! is_scalar( $selector ) ) {
			return false;
		}
		return $this->updateRow( (string) ( $current['field']['key'] ?? $current['selector'] ), $current['row'], array( (string) $selector => $value ), $current['post_id'] );
	}

	/**
	 * `delete_sub_field()`: empties a sub-field of the current loop row, or of an explicit row (same selectors as update_sub_field()).
	 *
	 * @param mixed $selector Sub-field name or key, or the path array.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function deleteSubField( mixed $selector, mixed $post_id = false ): bool {
		return $this->updateSubField( $selector, '', $post_id );
	}

	/**
	 * `add_sub_row()`: needs nested Series, which NF does not store yet.
	 *
	 * @param mixed $selector Path.
	 * @param mixed $row      Row.
	 * @param mixed $post_id  ACF post ID.
	 * @return false
	 */
	public function addSubRow( mixed $selector, mixed $row = false, mixed $post_id = false ): bool {
		unset( $selector, $row, $post_id );
		return false;
	}

	/**
	 * `delete_sub_row()`: needs nested Series, which NF does not store yet.
	 *
	 * @param mixed $selector Path.
	 * @param mixed $i        Row number.
	 * @param mixed $post_id  ACF post ID.
	 * @return false
	 */
	public function deleteSubRow( mixed $selector, mixed $i = 1, mixed $post_id = false ): bool {
		unset( $selector, $i, $post_id );
		return false;
	}

	/**
	 * Replace a nested row (nested Series are not stored yet: false).
	 *
	 * @param mixed $selector Path.
	 * @param mixed $i        Row number.
	 * @param mixed $row      Row.
	 * @param mixed $post_id  ACF post ID.
	 * @return false
	 */
	public function updateSubRow( mixed $selector, mixed $i = 1, mixed $row = false, mixed $post_id = false ): bool {
		unset( $selector, $i, $row, $post_id );
		return false;
	}

	/**
	 * Store, or core meta / options, for one value.
	 *
	 * @param mixed               $value   Raw ACF value (not null).
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return bool
	 */
	private function persist( mixed $value, mixed $post_id, array $field ): bool {
		$decoded = PostId::decode( $post_id );
		$name    = (string) ( $field['name'] ?? '' );
		$nf      = $this->target( $decoded, $post_id, $field );
		if ( null === $nf ) {
			if ( '' === $name ) {
				return false;
			}
			$this->deferred( $decoded, $post_id, $field );
			return $this->coreUpdate( $decoded, $name, $value, (string) ( $field['key'] ?? '' ) );
		}
		try {
			if ( $nf['series'] ) {
				$rows = is_array( $value ) ? array_values( $value ) : array();
				if ( ! is_array( $value ) && ! in_array( $value, array( '', false, 0, '0' ), true ) ) {
					return false;
				}
				$before = $this->rowCount( $nf );
				$this->store->setRows( $nf['type'], $nf['id'], $nf['key'], array_map( fn( $r ) => $this->toStoreRow( $nf['key'], (array) $r ), $rows ) );
				$this->store->dropSameName( $nf['type'], $nf['id'], $nf['key'] );
				// ACF stores the row count as the Series' meta value and reports whether that value changed.
				return count( $rows ) !== $before;
			}
			$before = $this->reader->metadata( $post_id, $field, false );
			$value  = self::unslash( $value );
			$list   = array() === $value;
			if ( $nf['multi'] && ! is_array( $value ) ) {
				$value = '' === $value ? array() : array( $value );
			}
			if ( DataTable::None === $nf['table'] ) {
				// Group, link or Google Map: the store writes each child.
				$def   = empty( $field['type'] ) ? $this->reader->definition( $nf['key'] ) : $field;
				$def   = false === $def ? $field : $def;
				$parts = $this->mergeComposite( $def, $value, $this->store->get( $nf['type'], $nf['id'], $nf['key'] ) );
				if ( null === $parts && in_array( $def['type'] ?? '', array( 'link', 'google_map' ), true ) ) {
					$this->store->setEmpty( $nf['type'], $nf['id'], $nf['key'] );
				} else {
					$this->store->set( $nf['type'], $nf['id'], $nf['key'], $parts );
				}
				$this->store->dropSameName( $nf['type'], $nf['id'], $nf['key'] );
				return $this->changed( $before, $post_id, $field );
			}
			$normal = TypeMap::normalize( is_bool( $value ) ? (int) $value : $value, $nf['table'], $nf['multi'] );
			if ( ( null === $normal || array() === $normal ) && ( '' === $value || array() === $value ) ) {
				$this->store->setEmpty( $nf['type'], $nf['id'], $nf['key'], $list ); // Saved empty, as ACF keeps '' (or an empty array) and its reference.
			} else {
				$this->store->set( $nf['type'], $nf['id'], $nf['key'], $normal );
			}
			$this->store->dropSameName( $nf['type'], $nf['id'], $nf['key'] );
		} catch ( \Throwable $e ) {
			do_action( 'nfields/meta/error', $e, $name, $nf['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		return $this->changed( $before, $post_id, $field );
	}

	/**
	 * A value without slashes: ACF saves through update_metadata(), which unslashes (and unslashes options itself).
	 * Objects are left alone.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function unslash( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( self::unslash( ... ), $value );
		}
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	/**
	 * Whether a write changed the stored value: ACF returns false when the meta value is the same.
	 *
	 * @param mixed               $before  Raw value before the write (null when none was stored).
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return bool
	 */
	private function changed( mixed $before, mixed $post_id, array $field ): bool {
		if ( null === $before ) {
			return true;
		}
		$this->reader->flush();
		return $before !== $this->reader->metadata( $post_id, $field, false );
	}

	/**
	 * The stored row count of a Series, or -1 when none is stored (never saved, or deleted).
	 *
	 * @param array{key:string,type:ObjectType,id:int} $nf Series and object.
	 * @return int
	 */
	private function rowCount( array $nf ): int {
		$count = count( $this->store->getRows( $nf['type'], $nf['id'], $nf['key'] ) );
		return 0 === $count && ! $this->store->hasEmptyRows( $nf['type'], $nf['id'], $nf['key'] ) ? -1 : $count;
	}

	/**
	 * The children to store for a group-like value: those in the value, and the stored ones it leaves out.
	 *
	 * @param array<string,mixed> $field   Group, link or map field.
	 * @param mixed               $value   Value being saved.
	 * @param mixed               $current Stored children by name.
	 * @return array<string,mixed>|null
	 */
	private function mergeComposite( array $field, mixed $value, mixed $current ): ?array {
		$normal = TypeMap::normalizeComposite( $field, $value );
		if ( ! is_array( $value ) || ! is_array( $current ) ) {
			return $normal;
		}
		$out = (array) $normal;
		foreach ( (array) ( TypeMap::composite( $field ) ?? array() ) as $part ) {
			$given = array_key_exists( $part['name'], $value ) || array_key_exists( $part['key'], $value )
				|| ( is_array( $part['field'] ) && isset( $part['field']['__key'] ) && array_key_exists( (string) $part['field']['__key'], $value ) );
			if ( ! $given && isset( $current[ $part['name'] ] ) ) {
				$out[ $part['name'] ] = $current[ $part['name'] ];
			}
		}
		return array() === $out ? null : $out;
	}

	/**
	 * While the schema is behind, NF tables are not written: ask for a re-copy after the upgrade and say so.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param mixed                            $post_id ACF post ID.
	 * @param array<string,mixed>              $field   Field.
	 * @return void
	 */
	private function deferred( array $decoded, mixed $post_id, array $field ): void {
		if ( Upgrader::isCurrent() || null === PostId::object( $decoded ) ) {
			return;
		}
		if ( false === get_option( Upgrader::NEEDS_RESYNC ) ) {
			update_option( Upgrader::NEEDS_RESYNC, 1, false );
		}
		do_action( 'nfields/acf/write_deferred', $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * The NF field and object a write goes to, or null when NF does not own it (or the schema is behind).
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param mixed                            $post_id ACF post ID.
	 * @param array<string,mixed>              $field   Field.
	 * @return array{key:string,table:DataTable,multi:bool,type:ObjectType,id:int,series:bool}|null
	 */
	private function target( array $decoded, mixed $post_id, array $field ): ?array {
		unset( $post_id );
		if ( ! Upgrader::isCurrent() ) {
			return null;
		}
		$key  = (string) ( $field['key'] ?? '' );
		$name = (string) ( $field['name'] ?? '' );
		$this->register( $key, $field );
		$own = $this->reader->owned( $decoded, $key, $name, true );
		if ( null !== $own ) {
			return $own + array( 'series' => false );
		}
		$object = PostId::object( $decoded );
		if ( null === $object || ! in_array( (string) ( $field['type'] ?? '' ), array( 'repeater', '' ), true ) ) {
			return null;
		}
		$series = $this->names->seriesKey( $key, $name, $object[0], $object[1] );
		return null === $series ? null : array(
			'key'    => $series,
			'table'  => DataTable::Rows,
			'multi'  => false,
			'type'   => $object[0],
			'id'     => $object[1],
			'series' => true,
		);
	}

	/**
	 * Put a locally defined top-level field (and its Series columns or group children) in the field map, on the first write.
	 *
	 * @param string              $key   Field key.
	 * @param array<string,mixed> $field Field.
	 * @return void
	 */
	private function register( string $key, array $field ): void {
		if ( null === $this->registrar || '' === $key || empty( $field['type'] ) || str_starts_with( (string) ( $field['parent'] ?? '' ), 'field_' ) || null !== $this->names->byKey( $key ) ) {
			return;
		}
		try {
			$this->registrar->ensure( $field );
		} catch ( \InvalidArgumentException ) {
			return;
		}
		$this->names->forget();
	}

	/**
	 * The NF Series behind a selector, when the schema is current.
	 *
	 * @param mixed $selector Name or key.
	 * @param mixed $post_id  ACF post ID.
	 * @param bool  $strict   False when the caller finds a field by name without a stored reference, as ACF's `add_row()` and `update_row()` do.
	 * @return array{key:string,type:ObjectType,id:int}|null
	 */
	private function series( mixed $selector, mixed $post_id, bool $strict = true ): ?array {
		$post_id = PostId::valid( $post_id );
		$field   = $this->reader->maybeField( $selector, $post_id, $strict );
		$this->deferred( PostId::decode( $post_id ), $post_id, false === $field ? Reader::dummy( $selector ) : $field );
		if ( false === $field || 'repeater' !== ( $field['type'] ?? '' ) ) {
			return null;
		}
		$target = $this->target( PostId::decode( $post_id ), $post_id, $field );
		return null !== $target && $target['series'] ? array(
			'key'  => $target['key'],
			'type' => $target['type'],
			'id'   => $target['id'],
		) : null;
	}

	/**
	 * A row keyed by sub-field name or key, as the Store takes it: names to normalised values.
	 *
	 * @param string             $series_key Series field key.
	 * @param array<mixed,mixed> $row        Row.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException On an unknown or unsupported sub-field.
	 */
	private function toStoreRow( string $series_key, array $row ): array {
		$subs   = $this->names->subFields( $series_key );
		$by_key = array();
		foreach ( $subs as $name => $sub ) {
			$by_key[ $sub['key'] ] = $name;
		}
		$out = array();
		foreach ( $row as $sel => $value ) {
			$sel  = (string) $sel;
			$name = isset( $subs[ $sel ] ) ? $sel : ( $by_key[ $sel ] ?? null );
			if ( null === $name ) {
				throw new \InvalidArgumentException( 'Unknown Series sub-field: ' . sanitize_key( $sel ) );
			}
			$sub = $subs[ $name ];
			if ( ! $sub['table']->hasValues() ) {
				throw new \InvalidArgumentException( 'Nested Series are not supported yet.' );
			}
			if ( $sub['multi'] && ! is_array( $value ) ) {
				$value = '' === $value || null === $value ? array() : array( $value );
			}
			$value        = self::unslash( $value );
			$out[ $name ] = TypeMap::normalize( is_bool( $value ) ? (int) $value : $value, $sub['table'], $sub['multi'] );
		}
		return $out;
	}

	/**
	 * Write a value and its reference to core meta or options, as ACF does.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param string                           $name    Field name.
	 * @param mixed                            $value   Value.
	 * @param string                           $key     Field key, '' when unknown.
	 * @return bool
	 */
	private function coreUpdate( array $decoded, string $name, mixed $value, string $key ): bool {
		if ( 'option' === $decoded['type'] ) {
			$prefix = $decoded['id'] . '_';
			$ok     = update_option( $prefix . $name, self::unslash( $value ) );
			if ( '' !== $key ) {
				update_option( '_' . $prefix . $name, $key );
			}
			return $ok;
		}
		if ( ! in_array( $decoded['type'], PostId::META_TYPES, true ) || (int) $decoded['id'] < 1 ) {
			return false;
		}
		$ok = update_metadata( $decoded['type'], (int) $decoded['id'], $name, $value );
		if ( '' !== $key ) {
			update_metadata( $decoded['type'], (int) $decoded['id'], '_' . $name, $key );
		}
		return false !== $ok;
	}

	/**
	 * Delete a value and its reference from core meta or options.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param string                           $name    Field name.
	 * @return bool
	 */
	private function coreDelete( array $decoded, string $name ): bool {
		if ( 'option' === $decoded['type'] ) {
			$prefix = $decoded['id'] . '_';
			delete_option( '_' . $prefix . $name );
			return delete_option( $prefix . $name );
		}
		if ( ! in_array( $decoded['type'], PostId::META_TYPES, true ) || (int) $decoded['id'] < 1 ) {
			return false;
		}
		delete_metadata( $decoded['type'], (int) $decoded['id'], '_' . $name );
		return delete_metadata( $decoded['type'], (int) $decoded['id'], $name );
	}
}
