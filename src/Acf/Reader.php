<?php
/**
 * ACF template read API in standalone mode: get_field() and its family.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Install\Upgrader;
use NFields\Loading\FieldLoader;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Follows ACF's read path step by step (`acf_maybe_get_field`, `acf_get_reference`, `acf_get_value`,
 * `acf_get_metadata_by_field`, `acf_format_value`), with its filters, so values come back as ACF returns them.
 *
 * Values of NF fields are read from NF: posts through the batched FieldLoader (with the field type, so its targets are
 * primed), other objects through the Store, and turned into ACF's raw format. A field's reference (`_name`) exists when
 * NF holds a value for it. Names NF doesn't store, Series and group fields, and option ids other than 'options' fall
 * back to core meta and options, as ACF reads them.
 */
final class Reader {

	/**
	 * Constructor.
	 *
	 * @param Store         $store  Store.
	 * @param FieldLoader   $loader Post field loader.
	 * @param FieldNames    $names  NF field lookup.
	 * @param \Closure|null $lookup Field definition by key: fn( string $key ): array|false. Defaults to acf_get_field().
	 */
	public function __construct( private Store $store, private FieldLoader $loader, private FieldNames $names, private ?\Closure $lookup = null ) {}

	/**
	 * ACF's request value store: "$post_id:$name" => loaded value, plus ":formatted" and ":escaped" entries.
	 *
	 * @var array<string,mixed>
	 */
	private array $values = array();

	/**
	 * NF values read for terms, users, comments and options this request: "type|id|key" => stored value.
	 *
	 * @var array<string,mixed>
	 */
	private array $stored = array();

	/**
	 * Raw values read this request: "type|id|key|ACF type" => value. `get_fields()` reads each one twice.
	 *
	 * @var array<string,mixed>
	 */
	private array $raw = array();

	/**
	 * Field keys found this request for the names objects hold values under: "type|id|name" => key.
	 *
	 * @var array<string,string>
	 */
	private array $references = array();

	/**
	 * Whether format() neither reads nor writes the formatted entries (while uncached() runs).
	 *
	 * @var bool
	 */
	private bool $bypass = false;

	/**
	 * Add hooks: held values go when NF is written or the loading caches are flushed (chunks, switch_blog).
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nfields/store/changed', array( $this, 'flush' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'nfields/loading/flush', array( $this, 'flush' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Forget held values.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->values = array();
		$this->stored = array();
		$this->raw    = array();

		$this->references = array();
	}

	/**
	 * Run a lookup whose formatting differs from the normal return formats (Timber's `transform_value`): formatted
	 * values are neither taken from nor kept in the request store, so the two never mix.
	 *
	 * @param \Closure $lookup Lookup.
	 * @return mixed
	 */
	public function uncached( \Closure $lookup ): mixed {
		$previous     = $this->bypass;
		$this->bypass = true;
		try {
			return $lookup();
		} finally {
			$this->bypass = $previous;
		}
	}

	/**
	 * `get_field()`.
	 *
	 * @param mixed $selector     Field name or key.
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the value.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return mixed
	 */
	public function getField( mixed $selector, mixed $post_id = false, mixed $format_value = true, mixed $escape_html = false ): mixed {
		$post_id = PostId::valid( $post_id );
		$field   = $this->maybeField( $selector, $post_id );
		$dummy   = false;
		if ( false === $field ) {
			$field        = self::dummy( $selector );
			$format_value = false;
			$dummy        = true;
		}
		$value = $this->value( $post_id, $field );
		if ( ! $dummy && ! $format_value && $escape_html ) {
			self::escapeNeedsFormat( 'get_field' );
			return false;
		}
		if ( $format_value ) {
			$value = $escape_html ? $this->escaped( $value, $post_id, $field ) : $this->format( $value, $post_id, $field );
		}
		if ( $dummy && $escape_html ) {
			$value = Formatters::escDeep( $value );
		}
		return $value;
	}

	/**
	 * `the_field()`: echoes the value, lists joined with ', ', escaped unless `acf/the_field/allow_unsafe_html` allows it.
	 *
	 * @param mixed $selector     Field name or key.
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the value.
	 * @return void
	 */
	public function theField( mixed $selector, mixed $post_id = false, mixed $format_value = true ): void {
		$field = $this->getFieldObject( $selector, $post_id, $format_value, true, $format_value );
		$value = $field ? $field['value'] : $this->getField( $selector, $post_id, $format_value, $format_value );
		if ( is_array( $value ) ) {
			$value = implode( ', ', $value );
		}
		if ( ! is_scalar( $value ) ) {
			return;
		}
		if ( ! $format_value ) {
			$value = Formatters::escHtml( $value );
		}
		$unescaped = $this->getField( $selector, $post_id, $format_value, false );
		if ( is_array( $unescaped ) ) {
			$unescaped = implode( ', ', $unescaped );
		}
		if ( ! is_scalar( $unescaped ) ) {
			$unescaped = false;
		}
		$type = is_array( $field ) && isset( $field['type'] ) ? $field['type'] : 'text';
		if ( apply_filters( 'acf/the_field/allow_unsafe_html', false, $selector, $post_id, $type, $field ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$value = $unescaped;
		} elseif ( false !== $unescaped && (string) $value !== (string) $unescaped ) {
			do_action( 'acf/removed_unsafe_html', 'the_field', $selector, $field, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		echo $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above, as ACF does, unless a filter allows unsafe HTML.
	}

	/**
	 * `get_field_object()`.
	 *
	 * @param mixed $selector     Field name or key.
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the value (or ACF 4's array( 'format_value' => ... )).
	 * @param mixed $load_value   Load the value.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return array<string,mixed>|false
	 */
	public function getFieldObject( mixed $selector, mixed $post_id = false, mixed $format_value = true, mixed $load_value = true, mixed $escape_html = false ): array|false {
		if ( is_array( $format_value ) && isset( $format_value['format_value'] ) ) {
			$format_value = $format_value['format_value'];
		}
		$post_id = PostId::valid( $post_id );
		$field   = $this->maybeField( $selector, $post_id );
		if ( false === $field ) {
			return false;
		}
		if ( $load_value ) {
			$field['value'] = $this->value( $post_id, $field );
		}
		if ( ! $format_value && $escape_html ) {
			self::escapeNeedsFormat( 'get_field_object' );
			$field['value'] = false;
			return $field;
		}
		if ( $load_value && $format_value ) {
			$field['value'] = $escape_html ? $this->escaped( $field['value'], $post_id, $field ) : $this->format( $field['value'], $post_id, $field );
		}
		return $field;
	}

	/**
	 * `get_field_objects()`: every field with a stored reference on the object, keyed by name.
	 *
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the values.
	 * @param mixed $load_value   Load the values.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return array<string,array<string,mixed>>|false
	 */
	public function getFieldObjects( mixed $post_id = false, mixed $format_value = true, mixed $load_value = true, mixed $escape_html = false ): array|false {
		$post_id = PostId::valid( $post_id );
		$known   = array();
		$meta    = $this->meta( $post_id, $known );
		if ( array() === $meta ) {
			return false;
		}
		if ( ! $format_value && $escape_html ) {
			self::escapeNeedsFormat( 'get_field_objects' );
		}
		$fields = array();
		foreach ( $meta as $name => $value ) {
			$ref = $meta[ '_' . $name ] ?? null;
			if ( ! is_string( $ref ) && ! is_numeric( $ref ) ) {
				continue;
			}
			$field = $this->lookup( (string) $ref );
			if ( false === $field || ( $field['name'] ?? null ) !== (string) $name ) {
				continue;
			}
			if ( $load_value ) {
				$field['value'] = $this->value( $post_id, $field, $known[ $name ] ?? null );
			}
			if ( ! $format_value && $escape_html ) {
				$field['value'] = false;
			}
			if ( $load_value && $format_value ) {
				$field['value'] = $escape_html ? $this->escaped( $field['value'], $post_id, $field ) : $this->format( $field['value'], $post_id, $field );
			}
			$fields[ (string) $name ] = $field;
		}
		return array() === $fields ? false : $fields;
	}

	/**
	 * `get_fields()`: values of get_field_objects() keyed by name.
	 *
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the values.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return array<string,mixed>|false
	 */
	public function getFields( mixed $post_id = false, mixed $format_value = true, mixed $escape_html = false ): array|false {
		if ( ! $format_value && $escape_html ) {
			self::escapeNeedsFormat( 'get_fields' );
			return false;
		}
		$fields = $this->getFieldObjects( $post_id, $format_value, true, $escape_html );
		if ( false === $fields ) {
			return false;
		}
		return array_map( static fn( array $field ): mixed => $field['value'], $fields );
	}

	/**
	 * `acf_maybe_get_field()` (strict): a field by key, or by the reference stored under a name for the object.
	 *
	 * @param mixed $selector Field name or key.
	 * @param mixed $post_id  ACF post ID (already validated).
	 * @param bool  $strict   False to fall back to the definition registered under the name, as `update_field()` does.
	 * @return array<string,mixed>|false
	 */
	public function maybeField( mixed $selector, mixed $post_id, bool $strict = true ): array|false {
		if ( self::isFieldKey( $selector ) ) {
			return $this->lookup( (string) $selector );
		}
		if ( ! is_scalar( $selector ) || '' === (string) $selector ) {
			return false;
		}
		$ref = $this->reference( (string) $selector, $post_id );
		if ( ! $strict ) {
			$ref = $this->saveKey( (string) $selector, $post_id, is_string( $ref ) ? $ref : '' );
		}
		if ( ! is_string( $ref ) || '' === $ref ) {
			return $strict ? false : $this->lookup( (string) $selector );
		}
		$field = $this->lookup( $ref );
		if ( false === $field ) {
			return $strict ? false : $this->lookup( (string) $selector );
		}
		$field['name'] = (string) $selector;
		return $field;
	}

	/**
	 * `acf_get_value()`: the raw value (default value when unset), through `acf/pre_load_value` and `acf/load_value`.
	 *
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @param mixed               $known   What the store holds, when the caller has just read it.
	 * @return mixed
	 */
	public function value( mixed $post_id, array $field, mixed $known = null ): mixed {
		$value = apply_filters( 'acf/pre_load_value', null, $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $value ) {
			return $value;
		}
		if ( null !== $known ) {
			$cache                           = self::cacheKey( $post_id, (string) $field['name'] );
			return $this->values[ $cache ] ??= apply_filters( 'acf/load_value', $known, $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		$decoded = PostId::decode( $post_id );
		$option  = 'option' === $decoded['type'] && 'options' !== $decoded['id'];
		$allow   = true;
		if ( empty( $field['type'] ) && empty( $field['key'] ) ) {
			do_action( 'acf/get_invalid_field_value', $field, 'acf_get_value' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( apply_filters( 'acf/prevent_access_to_unknown_fields', false ) || $option ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				$allow = false;
			}
		}
		$name = (string) ( $field['name'] ?? '' );
		if ( $option ) {
			// Other option ids only load fields whose stored reference is the field's own key.
			$ref = $this->hidden( $post_id, $name );
			if ( ! $ref || ( ( $field['key'] ?? null ) !== $ref && ( ! isset( $field['__key'] ) || $field['__key'] !== $ref ) ) ) {
				$allow = false;
			}
		}
		$cache = self::cacheKey( $post_id, $name );
		if ( $allow ) {
			if ( isset( $this->values[ $cache ] ) ) {
				return $this->values[ $cache ];
			}
			$value = $this->series( $post_id, $field ) ?? $this->metadata( $post_id, $field );
		}
		if ( null === $value && isset( $field['default_value'] ) ) {
			$value = $field['default_value'];
		}
		$value = apply_filters( 'acf/load_value', $value, $post_id, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( $allow ) {
			$this->values[ $cache ] = $value;
		}
		return $value;
	}

	/**
	 * `acf_format_value()`: through `acf/pre_format_value` and `acf/format_value` (and its variations).
	 *
	 * @param mixed               $value       Raw value.
	 * @param mixed               $post_id     ACF post ID.
	 * @param array<string,mixed> $field       Field.
	 * @param bool                $escape_html Ask the field type for HTML-safe output.
	 * @return mixed
	 */
	public function format( mixed $value, mixed $post_id, array $field, bool $escape_html = false ): mixed {
		$check = apply_filters( 'acf/pre_format_value', null, $value, $post_id, $field, $escape_html ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $check ) {
			return $check;
		}
		$cache = self::cacheKey( $post_id, (string) ( $field['name'] ?? '' ) ) . ( $escape_html ? ':escaped' : ':formatted' );
		if ( ! $this->bypass && isset( $this->values[ $cache ] ) ) {
			return $this->values[ $cache ];
		}
		if ( 'repeater' === ( $field['type'] ?? '' ) && is_array( $value ) ) {
			$value = $this->formatRows( $value, $post_id, $field, $escape_html );
		}
		if ( ( 'group' === ( $field['type'] ?? '' ) || TypeMap::isGroupClone( $field ) ) && is_array( $value ) ) {
			$value = $this->formatGroup( $value, $post_id, $field, $escape_html );
		}
		$value = apply_filters( 'acf/format_value', $value, $post_id, $field, $escape_html ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( ! $this->bypass ) {
			$this->values[ $cache ] = $value;
		}
		return $value;
	}

	/**
	 * `acf_get_reference()`: the field key stored for a name on an object, or null.
	 *
	 * @param string $name    Field name.
	 * @param mixed  $post_id ACF post ID.
	 * @return mixed
	 */
	public function reference( string $name, mixed $post_id ): mixed {
		$ref = apply_filters( 'acf/pre_load_reference', null, $name, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $ref ) {
			return $ref;
		}
		$ref = apply_filters( 'acf/pre_load_metadata', null, $post_id, $name, true ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $ref ) {
			return '__return_null' === $ref ? null : $ref;
		}
		$decoded = PostId::decode( $post_id );
		if ( empty( $decoded['id'] ) || empty( $decoded['type'] ) || ! in_array( $decoded['type'], PostId::META_TYPES, true ) ) {
			return null;
		}
		$ref = $this->storedReference( $decoded, $name );
		return apply_filters( 'acf/load_reference', $ref, $name, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * `acf_get_metadata_by_field( $post_id, $field, true )`: the stored reference, through `acf/pre_load_metadata` only.
	 *
	 * @param mixed  $post_id ACF post ID.
	 * @param string $name    Field name.
	 * @return mixed
	 */
	private function hidden( mixed $post_id, string $name ): mixed {
		if ( '' === $name ) {
			return null;
		}
		$pre = apply_filters( 'acf/pre_load_metadata', null, $post_id, $name, true ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $pre ) {
			return '__return_null' === $pre ? null : $pre;
		}
		$decoded = PostId::decode( $post_id );
		if ( ! $decoded['id'] ) {
			return null;
		}
		return in_array( $decoded['type'], PostId::META_TYPES, true ) ? $this->storedReference( $decoded, $name ) : false;
	}

	/**
	 * The reference stored for a name: the NF field's key when NF holds a value, otherwise core's `_name` row.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param string                           $name    Field name.
	 * @return mixed
	 */
	private function storedReference( array $decoded, string $name ): mixed {
		$object = PostId::object( $decoded );
		$memo   = null === $object ? '' : $object[0]->value . '|' . $object[1] . '|' . $name;
		if ( isset( $this->references[ $memo ] ) ) {
			return $this->references[ $memo ];
		}
		if ( null !== $object && Upgrader::isCurrent() ) {
			$series = $this->names->seriesKey( '', $name, $object[0], $object[1] );
			if ( null !== $series ) {
				$rows = $this->series(
					'post' === $decoded['type'] ? (int) $decoded['id'] : $decoded['type'] . '_' . $decoded['id'],
					array(
						'type' => 'repeater',
						'key'  => $series,
						'name' => $name,
					)
				);
				// A Series saved with no rows keeps its reference, as ACF keeps `''` and `_name`.
				if ( ! is_array( $rows ) && ! $this->store->hasEmptyRows( $object[0], $object[1], $series ) ) {
					return null;
				}
				$this->references[ $memo ] = $series;
				return $series;
			}
		}
		$owned = $this->owned( $decoded, '', $name );
		if ( null !== $owned ) {
			// The field's type goes to the loader, so the first (batched) load primes its targets.
			if ( null === $this->read( $owned, $this->typeOf( $owned['key'] ) ) ) {
				return null;
			}
			$this->references[ $memo ] = $owned['key'];
			return $owned['key'];
		}
		return $this->core( $decoded, $name, true );
	}

	/**
	 * The rows of a Series NF stores, in ACF's load shape: a list of rows keyed by sub-field key with raw values.
	 *
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return array<int,array<string,mixed>>|false|null Null when NF does not own the field; false when it has no rows.
	 */
	public function series( mixed $post_id, array $field ): array|false|null {
		if ( 'repeater' !== ( $field['type'] ?? '' ) || ! Upgrader::isCurrent() ) {
			return null;
		}
		$decoded = PostId::decode( $post_id );
		$object  = PostId::object( $decoded );
		if ( null === $object || ! in_array( $decoded['type'], PostId::META_TYPES, true ) ) {
			return null;
		}
		$pre = apply_filters( 'acf/pre_load_metadata', null, $post_id, (string) ( $field['name'] ?? '' ), false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $pre ) {
			return null;
		}
		$key = $this->names->seriesKey( (string) ( $field['key'] ?? '' ), (string) ( $field['name'] ?? '' ), $object[0], $object[1] );
		if ( null === $key ) {
			return null;
		}
		try {
			$stored = ObjectType::Post === $object[0] ? $this->loader->rows( $object[1], $key ) : $this->store->getRows( $object[0], $object[1], $key );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
		if ( array() === $stored && ! $this->store->hasEmptyRows( $object[0], $object[1], $key ) ) {
			// The rows may be held by another Series of the same name; ACF reads them by sub-field name.
			$other  = $this->names->seriesKey( '', (string) ( $field['name'] ?? '' ), $object[0], $object[1] );
			$stored = null === $other || $other === $key ? array() : $this->store->getRows( $object[0], $object[1], $other );
		}
		$subs = $this->names->subFields( $key );
		$out  = array();
		foreach ( $stored as $row ) {
			$raw = array();
			foreach ( $row as $name => $value ) {
				$sub = $subs[ $name ] ?? null;
				if ( null === $sub ) {
					continue;
				}
				$type = $this->typeOf( $sub['key'] );
				if ( DataTable::None === $sub['table'] || DataTable::Rows === $sub['table'] ) {
					$raw[ $sub['key'] ] = $value;
					continue;
				}
				if ( null === $value ) {
					$value = ''; // ACF writes every sub-field of a row, so an empty cell reads as its '' meta row.
				} elseif ( array() !== $value && ( ! is_array( $value ) || ! empty( $sub['multi'] ) || 'taxonomy' === $type ) ) {
					// An array in a scalar sub-field (taxonomy aside) is an off-type value: kept as stored.
					$value = TypeMap::toRaw( $value, $type, $sub['table'], $this->isSingleTaxonomy( $type, $sub['key'] ) );
				}
				$raw[ $sub['key'] ] = $value;
			}
			$out[] = $raw;
		}
		return array() === $out ? false : $out;
	}

	/**
	 * A Series sub-field definition by name or key, named for the row it is read in (`series_0_sub`), as ACF does.
	 *
	 * @param array<string,mixed> $field    Series field.
	 * @param string              $selector Sub-field name or key.
	 * @param int                 $row      Row index, -1 for the bare sub-field.
	 * @return array<string,mixed>|false
	 */
	public function subField( array $field, string $selector, int $row = -1 ): array|false {
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
			if ( is_array( $sub ) && ( ( $sub['name'] ?? null ) === $selector || ( $sub['key'] ?? null ) === $selector ) ) {
				$sub['parent'] = $field['ID'] ?? ( $field['key'] ?? 0 );
				if ( $row >= 0 ) {
					$sub['name'] = ( $field['name'] ?? '' ) . '_' . $row . '_' . ( $sub['name'] ?? '' );
				}
				return $sub;
			}
		}
		return false;
	}

	/**
	 * The formatted rows of a Series: a list of rows keyed by sub-field name.
	 *
	 * @param array<int|string,mixed> $rows        Rows in load shape.
	 * @param mixed                   $post_id     ACF post ID.
	 * @param array<string,mixed>     $field       Series field.
	 * @param bool                    $escape_html HTML-safe output.
	 * @return array<int,array<string,mixed>>|false
	 */
	private function formatRows( array $rows, mixed $post_id, array $field, bool $escape_html ): array|false {
		$out = array();
		foreach ( array_values( $rows ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$formatted = array();
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				if ( ! is_array( $sub ) || ! isset( $sub['key'] ) || ! array_key_exists( $sub['key'], $row ) ) {
					continue;
				}
				$name          = (string) ( $sub['name'] ?? '' );
				$sub['parent'] = $field['ID'] ?? ( $field['key'] ?? 0 );
				$sub['name']   = ( $field['name'] ?? '' ) . '_' . $i . '_' . $name;

				$formatted[ $name ] = $escape_html ? $this->escaped( $row[ $sub['key'] ], $post_id, $sub ) : $this->format( $row[ $sub['key'] ], $post_id, $sub );
			}
			$out[] = $formatted;
		}
		return array() === $out ? false : $out;
	}

	/**
	 * The bare sub-field name out of a row-prefixed one.
	 *
	 * @param array<string,mixed> $sub    Sub-field named for its row.
	 * @param string              $outer  Parent field name.
	 * @param int                 $row    Row index.
	 * @return string
	 */
	public function subName( array $sub, string $outer, int $row ): string {
		$prefix = $outer . '_' . $row . '_';
		$name   = (string) ( $sub['name'] ?? '' );
		return str_starts_with( $name, $prefix ) ? substr( $name, strlen( $prefix ) ) : $name;
	}

	/**
	 * `acf_get_metadata_by_field()`: the stored raw value, null when there is none (false for a type ACF has no store for).
	 *
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @param bool                $shown   Whether the value will be shown, so what it points to (posts, images) is loaded too.
	 * @return mixed
	 */
	public function metadata( mixed $post_id, array $field, bool $shown = true ): mixed {
		$name = (string) ( $field['name'] ?? '' );
		if ( '' === $name ) {
			return null;
		}
		$pre = apply_filters( 'acf/pre_load_metadata', null, $post_id, $name, false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $pre ) {
			return '__return_null' === $pre ? null : $pre;
		}
		$decoded = PostId::decode( $post_id );
		if ( ! $decoded['id'] ) {
			return null;
		}
		if ( ! in_array( $decoded['type'], PostId::META_TYPES, true ) ) {
			return false;
		}
		$owned = $this->owned( $decoded, (string) ( $field['key'] ?? '' ), $name );
		if ( null !== $owned ) {
			return $this->read( $owned, (string) ( $field['type'] ?? '' ), $shown );
		}
		return $this->core( $decoded, $name, false );
	}

	/**
	 * `acf_get_meta()`: name => raw value plus `_name` => field key, for every field stored on the object (a Series as '').
	 *
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $known   Filled with the values that value() would read again: plain fields of NF whose
	 *                                     name no other field has, while no filter answers or changes stored values.
	 * @return array<string,mixed>
	 */
	public function meta( mixed $post_id, array &$known = array() ): array {
		$pre = apply_filters( 'acf/pre_load_meta', null, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $pre ) {
			return '__return_null' === $pre ? array() : (array) $pre;
		}
		$decoded  = PostId::decode( $post_id );
		$meta     = array();
		$filtered = has_filter( 'acf/load_meta' );
		if ( in_array( $decoded['type'], array( 'post', 'term', 'user', 'comment' ), true ) && $decoded['id'] ) {
			// NF's fields are added below; only a filter sees the other rows NF makes up for core's readers.
			$all = $filtered ? get_metadata( $decoded['type'], (int) $decoded['id'] ) : MetaInterceptor::core( $decoded['type'], (int) $decoded['id'] );
			foreach ( is_array( $all ) ? $all : array() as $key => $values ) {
				if ( isset( $all[ '_' . $key ] ) ) {
					$meta[ $key ]       = self::unserialize( $values[0] ?? null );
					$meta[ '_' . $key ] = self::unserialize( $all[ '_' . $key ][0] ?? null );
				}
			}
		}
		$object = PostId::object( $decoded );
		if ( null !== $object && Upgrader::isCurrent() ) {
			// Only the fields the object holds (a value, a composite part or a saved-empty marker): one batched query.
			$plain   = ! $filtered && 'option' !== $decoded['type'] && ! has_filter( 'acf/pre_load_metadata' );
			$present = ObjectType::Post === $object[0] ? $this->loader->present( $object[1] ) : $this->store->topLevelWithValues( $object[0], $object[1] );
			$names   = $plain ? $this->names->counts() : array(); // After the values: a cached field map comes with them.
			foreach ( $this->names->all() as $def ) {
				if ( ! isset( $present[ $def['field_id'] ] ) ) {
					continue;
				}
				if ( DataTable::Rows === $def['table'] ) {
					if ( ! $filtered ) {
						$meta[ $def['name'] ]       = '';
						$meta[ '_' . $def['name'] ] = $def['key'];
					}
					continue;
				}
				unset( $def['field_id'] );
				$owned = $def + array(
					'type'  => $object[0],
					'id'    => $object[1],
					'child' => false,
				);
				$value = $this->read( $owned, $this->typeOf( $def['key'] ) );
				if ( null === $value ) {
					continue;
				}
				if ( $plain && DataTable::None !== $def['table'] && 1 === $names[ $def['name'] ] ) {
					$known[ $def['name'] ] = $value;
				}
				if ( DataTable::None === $def['table'] && 'group' === $this->typeOf( $def['key'] ) ) {
					$value = ''; // ACF keeps a group's own meta empty; its children are the values.
				}
				$meta[ $def['name'] ]       = $value;
				$meta[ '_' . $def['name'] ] = $def['key'];
			}
		}
		return (array) apply_filters( 'acf/load_meta', $meta, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * The NF field behind a key or a name on a decoded object, when NF stores its values in typed tables.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param string                           $key     Field key, '' when unknown.
	 * @param string                           $name    Field name.
	 * @param bool                             $exact   The key's own field (a write), not the field the value is read from.
	 * @return array{key:string,table:DataTable,multi:bool,type:ObjectType,id:int,child:bool}|null
	 */
	public function owned( array $decoded, string $key, string $name, bool $exact = false ): ?array {
		$object = PostId::object( $decoded );
		if ( null === $object || ! Upgrader::isCurrent() ) {
			return null;
		}
		$def   = '' === $key ? null : ( $exact ? $this->names->byKey( $key ) : $this->names->readFrom( $key, $name, $object[0], $object[1] ) );
		$def   = $def ?? $this->names->byName( $name, $object[0], $object[1] );
		$child = false;
		if ( null === $def && '' !== $name ) {
			// `<group>_<child>`: ACF's meta name for a group's sub-field.
			$def   = $this->names->groupChild( $name, $object[0], $object[1] );
			$child = null !== $def;
		}
		if ( null === $def || DataTable::Rows === $def['table'] ) {
			return null;
		}
		return $def + array(
			'type'  => $object[0],
			'id'    => $object[1],
			'child' => $child,
		);
	}

	/**
	 * Raw value of an NF field on an object; null when NF holds none.
	 *
	 * @param array{key:string,table:DataTable,multi:bool,type:ObjectType,id:int,child?:bool} $owned    Field and object.
	 * @param string                                                                          $acf_type ACF field type, '' when unknown.
	 * @param bool                                                                            $shown    Whether the value will be shown, so what it points to is loaded too.
	 * @return mixed
	 */
	private function read( array $owned, string $acf_type, bool $shown = true ): mixed {
		$memo                        = $owned['type']->value . '|' . $owned['id'] . '|' . $owned['key'] . '|' . $acf_type;
		return $this->raw[ $memo ] ??= $this->fresh( $owned, $acf_type, $shown );
	}

	/**
	 * What read() returns, from the store.
	 *
	 * @param array{key:string,table:DataTable,multi:bool,type:ObjectType,id:int,child?:bool} $owned    Field and object.
	 * @param string                                                                          $acf_type ACF field type, '' when unknown.
	 * @param bool                                                                            $shown    Whether the value will be shown.
	 * @return mixed
	 */
	private function fresh( array $owned, string $acf_type, bool $shown ): mixed {
		if ( DataTable::None === $owned['table'] ) {
			// A link or Google Map saved empty reads as ACF's ''.
			return $this->readComposite( $owned ) ?? ( $this->store->isSavedEmpty( $owned['type'], $owned['id'], $owned['key'] ) ? '' : null );
		}
		if ( ObjectType::Post === $owned['type'] && empty( $owned['child'] ) ) {
			$ids    = 'post_object' === $acf_type || 'relationship' === $acf_type ? ( $this->lookup( $owned['key'] )['return_format'] ?? '' ) : '';
			$stored = $this->loader->get( $owned['id'], $owned['key'], $shown && '' !== $acf_type ? $acf_type : null, 'id' === $ids );
		} else {
			$memo = $owned['type']->value . '|' . $owned['id'] . '|' . $owned['key'];
			if ( ! array_key_exists( $memo, $this->stored ) ) {
				try {
					$this->stored[ $memo ] = $this->store->get( $owned['type'], $owned['id'], $owned['key'] );
				} catch ( \InvalidArgumentException ) {
					$this->stored[ $memo ] = null;
				}
			}
			$stored = $this->stored[ $memo ];
		}
		if ( null === $stored || array() === $stored ) {
			// A field saved empty keeps its reference and the empty raw value it was given (a taxonomy field loads a list).
			if ( $this->store->isSavedEmpty( $owned['type'], $owned['id'], $owned['key'] ) ) {
				return 'taxonomy' === $acf_type || $this->store->isSavedEmptyList( $owned['type'], $owned['id'], $owned['key'] ) ? array() : '';
			}
			return null;
		}
		if ( is_array( $stored ) && empty( $owned['multi'] ) && 'taxonomy' !== $acf_type ) {
			return $stored; // An off-type value (an array kept in a scalar field): as stored, like core's unserialized row.
		}
		return TypeMap::toRaw( $stored, $acf_type, $owned['table'], $this->isSingleTaxonomy( $acf_type, $owned['key'] ) );
	}

	/**
	 * Whether a field is a taxonomy field shown as select or radio (one term, scalar raw value).
	 *
	 * @param string $acf_type ACF field type.
	 * @param string $key      Field key.
	 */
	private function isSingleTaxonomy( string $acf_type, string $key ): bool {
		if ( 'taxonomy' !== $acf_type ) {
			return false;
		}
		$field = $this->lookup( $key );
		return false !== $field && in_array( $field['field_type'] ?? '', array( 'select', 'radio' ), true );
	}

	/**
	 * Raw value of a group, link or Google Map field: the children as ACF loads them (a group by sub-field key,
	 * link and Google Map by part name). Null when NF holds none of them.
	 *
	 * @param array{key:string,table:DataTable,multi:bool,type:ObjectType,id:int,child?:bool} $owned Field and object.
	 * @return array<string,mixed>|null
	 */
	private function readComposite( array $owned ): ?array {
		$field = $this->lookup( $owned['key'] );
		$parts = false === $field ? null : TypeMap::composite( $field );
		if ( null === $parts ) {
			return null;
		}
		try {
			$stored = $this->store->get( $owned['type'], $owned['id'], $owned['key'] );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
		$raw = $this->compositeRaw( is_array( $stored ) ? $stored : array(), $parts );
		return array() === $raw ? null : self::trimLink( $field, $raw );
	}

	/**
	 * A link without an internal target loads as ACF's three parts: the unset `type` and `post_id` are left out.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param array<string,mixed> $raw   Raw children.
	 * @return array<string,mixed>
	 */
	private static function trimLink( array $field, array $raw ): array {
		if ( 'link' === ( $field['type'] ?? '' ) ) {
			foreach ( array( 'type', 'post_id' ) as $part ) {
				if ( '' === ( $raw[ $part ] ?? null ) ) {
					unset( $raw[ $part ] );
				}
			}
		}
		return $raw;
	}

	/**
	 * Stored children to raw values.
	 *
	 * @param array<string,mixed>                                                                                $stored Children by name, as the store returns them.
	 * @param array<int,array{key:string,name:string,table:DataTable,multi:bool,field:array<string,mixed>|null}> $parts  Child definitions.
	 * @return array<string,mixed> Empty when every child is unset.
	 */
	private function compositeRaw( array $stored, array $parts ): array {
		$raw   = array();
		$found = false;
		foreach ( $parts as $part ) {
			$value = $stored[ $part['name'] ] ?? null;
			$slot  = is_array( $part['field'] ) ? $part['key'] : $part['name'];
			$inner = is_array( $part['field'] ) ? TypeMap::composite( $part['field'] ) : null;
			if ( null !== $inner ) {
				$value = $this->compositeRaw( is_array( $value ) ? $value : array(), $inner );
				if ( array() !== $value ) {
					$found = true;
					$value = self::trimLink( (array) $part['field'], $value );
				}
				$raw[ $slot ] = array() === $value ? '' : $value;
				continue;
			}
			if ( null !== $value && array() !== $value ) {
				$found = true;
				$type  = is_array( $part['field'] ) ? (string) ( $part['field']['type'] ?? '' ) : '';
				$value = TypeMap::toRaw( $value, $type, $part['table'], is_array( $part['field'] ) && $this->isSingleTaxonomy( $type, $part['key'] ) );
			} else {
				$value = $part['multi'] ? array() : '';
			}
			$raw[ $slot ] = $value;
		}
		return $found ? $raw : array();
	}

	/**
	 * The formatted value of a group: an array keyed by sub-field name, each formatted by its own type.
	 *
	 * @param array<string,mixed> $value       Raw group value, keyed by sub-field key.
	 * @param mixed               $post_id     ACF post ID.
	 * @param array<string,mixed> $field       Group field.
	 * @param bool                $escape_html HTML-safe output.
	 * @return array<string,mixed>
	 */
	private function formatGroup( array $value, mixed $post_id, array $field, bool $escape_html ): array {
		$out = array();
		foreach ( (array) ( TypeMap::composite( $field ) ?? array() ) as $part ) {
			if ( ! is_array( $part['field'] ) ) {
				continue;
			}
			$sub         = $part['field'];
			$sub['name'] = (string) ( $field['name'] ?? '' ) . '_' . $part['name'];
			$raw         = $value[ $part['key'] ] ?? ( 'repeater' === ( $sub['type'] ?? '' ) ? false : null );
			if ( null === $raw ) {
				continue;
			}
			$out[ $part['name'] ] = $escape_html ? $this->escaped( $raw, $post_id, $sub ) : $this->format( $raw, $post_id, $sub );
		}
		return $out;
	}

	/**
	 * A value or reference ACF would read from core meta or options.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded post ID.
	 * @param string                           $name    Field name.
	 * @param bool                             $hidden  Read the `_name` reference.
	 * @return mixed
	 */
	private function core( array $decoded, string $name, bool $hidden ): mixed {
		$prefix = $hidden ? '_' : '';
		if ( 'option' === $decoded['type'] ) {
			return get_option( $prefix . $decoded['id'] . '_' . $name, null );
		}
		$meta = get_metadata( $decoded['type'], (int) $decoded['id'], $prefix . $name, false );
		return is_array( $meta ) ? ( $meta[0] ?? null ) : null;
	}

	/**
	 * The formatted value in HTML-safe form: field types that escape themselves are asked to, others are escaped after.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	private function escaped( mixed $value, mixed $post_id, array $field ): mixed {
		if ( Formatters::escapesHtml( (string) ( $field['type'] ?? '' ) ) ) {
			return $this->format( $value, $post_id, $field, true );
		}
		return Formatters::escDeep( $this->format( $value, $post_id, $field ) );
	}

	/**
	 * A field definition by key (the local registry, or ACF's own lookup).
	 *
	 * @param string $key Field key.
	 * @return array<string,mixed>|false
	 */
	public function definition( string $key ): array|false {
		return $this->lookup( $key );
	}

	/**
	 * ACF type of a field key, '' when it has no definition.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function typeOf( string $key ): string {
		$field = $this->lookup( $key );
		return false === $field ? '' : (string) ( $field['type'] ?? '' );
	}

	/**
	 * Key in the value store, as ACF builds it.
	 *
	 * @param mixed  $post_id ACF post ID.
	 * @param string $name    Field name.
	 * @return string
	 */
	private static function cacheKey( mixed $post_id, string $name ): string {
		return ( is_scalar( $post_id ) ? (string) $post_id : '' ) . ':' . $name;
	}

	/**
	 * The field a save by name goes to when several fields share the name: one attached to the object, which queries on
	 * its kind read. A post that already has a value keeps the field it was saved with, as in ACF.
	 *
	 * @param string $name    Field name.
	 * @param mixed  $post_id ACF post ID.
	 * @param string $ref     Key the object's value refers to, '' when there is none.
	 * @return string Field key, or '' when the name decides.
	 */
	private function saveKey( string $name, mixed $post_id, string $ref ): string {
		$object = PostId::object( PostId::decode( PostId::valid( $post_id ) ) );
		if ( null === $object || ( '' !== $ref && \NFields\Storage\ObjectType::Post === $object[0] ) ) {
			return $ref;
		}
		$keys = $this->names->attachedTo( $name, $object[0], $object[1] );
		if ( array() === $keys || in_array( $ref, $keys, true ) ) {
			return $ref;
		}
		$named = $this->lookup( $name ); // What ACF would take: the field registered last under the name.
		return false !== $named && in_array( $named['key'] ?? '', $keys, true ) ? (string) $named['key'] : $keys[ count( $keys ) - 1 ];
	}

	/**
	 * A field definition by key.
	 *
	 * @param string $key Field key.
	 * @return array<string,mixed>|false
	 */
	private function lookup( string $key ): array|false {
		if ( null !== $this->lookup ) {
			$field = ( $this->lookup )( $key );
		} else {
			$field = function_exists( 'acf_get_field' ) ? acf_get_field( $key ) : false;
		}
		return is_array( $field ) ? $field : false;
	}

	/**
	 * The text field ACF builds for a selector it can't resolve.
	 *
	 * @param mixed $selector Selector.
	 * @return array<string,mixed>
	 */
	public static function dummy( mixed $selector ): array {
		return array(
			'ID'                => 0,
			'key'               => '',
			'label'             => '',
			'name'              => is_scalar( $selector ) ? (string) $selector : '',
			'aria-label'        => '',
			'prefix'            => '',
			'type'              => '',
			'value'             => null,
			'menu_order'        => 0,
			'instructions'      => '',
			'required'          => false,
			'id'                => '',
			'class'             => '',
			'conditional_logic' => false,
			'parent'            => 0,
			'wrapper'           => array(),
		);
	}

	/**
	 * `acf_is_field_key()`.
	 *
	 * @param mixed $id Selector.
	 * @return bool
	 */
	public static function isFieldKey( mixed $id ): bool {
		if ( is_string( $id ) && str_starts_with( $id, 'field_' ) ) {
			return true;
		}
		return (bool) apply_filters( 'acf/is_field_key', false, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * `acf_maybe_unserialize()`: unserialize serialized strings, never into objects.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	private static function unserialize( mixed $data ): mixed {
		if ( is_string( $data ) && is_serialized( $data ) ) {
			return @unserialize( trim( $data ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- as ACF: no objects.
		}
		return $data;
	}

	/**
	 * Report an escaped read without formatting, as ACF 6.2.6+ does.
	 *
	 * @param string $caller Function name.
	 * @return void
	 */
	private static function escapeNeedsFormat( string $caller ): void {
		_doing_it_wrong(
			esc_html( $caller ),
			esc_html__( 'Returning an escaped HTML value is only possible when format_value is also true. The field value has not been returned for security.', 'normalized-fields' ),
			'6.2.6'
		);
	}
}
