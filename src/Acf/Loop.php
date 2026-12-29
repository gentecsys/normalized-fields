<?php
/**
 * ACF's Series loop (`have_rows()`, `the_row()`, `get_sub_field()`) for standalone mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Global, nested loop state keyed by field and `$post_id`, as `includes/loop.php` in ACF keeps it: a stack of
 * loops, the last one active; a loop is dropped when its rows run out.
 */
final class Loop {

	/**
	 * Loop stack. Each loop: selector, name (row-prefixed meta name), value (rows keyed by sub-field key), field, i, post_id.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $loops = array();

	/**
	 * Constructor.
	 *
	 * @param Reader        $reader   Reader.
	 * @param Settings|null $settings Settings, for `row_index_offset`.
	 */
	public function __construct( private Reader $reader, private ?Settings $settings = null ) {}

	/**
	 * `have_rows()`.
	 *
	 * @param mixed $selector Series (or group) field name or key, or a sub-field name inside a loop.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	public function haveRows( mixed $selector, mixed $post_id = false ): bool {
		$selector = is_scalar( $selector ) ? (string) $selector : '';
		$active   = $this->active();
		$post_id  = ( null !== $active && ( false === $post_id || '' === $post_id || null === $post_id ) ) ? $active['post_id'] : PostId::valid( $post_id );
		if ( null === $active ) {
			$this->open( $selector, $post_id );
		} elseif ( (string) $active['post_id'] !== (string) $post_id ) {
			$this->reset();
			$this->open( $selector, $post_id );
		} elseif ( $active['selector'] !== $selector ) {
			$sub = $this->reader->subField( $active['field'], $selector );
			if ( false !== $sub && $active['i'] >= 0 && isset( $active['value'][ $active['i'] ] ) ) {
				$this->openChild( $active, $sub, $selector );
			} else {
				$this->reset();
				$this->open( $selector, $post_id );
			}
		}
		$loop = $this->active();
		if ( null === $loop ) {
			return false;
		}
		if ( isset( $loop['value'][ $loop['i'] + 1 ] ) ) {
			return true;
		}
		array_pop( $this->loops );
		return false;
	}

	/**
	 * `the_row()`: step to the next row.
	 *
	 * @param mixed $format Format the row's values (name-keyed).
	 * @return array<string,mixed>|false
	 */
	public function theRow( mixed $format = false ): array|false {
		$last = array_key_last( $this->loops );
		if ( null === $last ) {
			return false;
		}
		++$this->loops[ $last ]['i'];
		return $this->getRow( $format );
	}

	/**
	 * `get_row()`: the current row.
	 *
	 * @param mixed $format Format the values and key them by sub-field name.
	 * @return array<string,mixed>|false
	 */
	public function getRow( mixed $format = false ): array|false {
		$loop = $this->active();
		if ( null === $loop || ! isset( $loop['value'][ $loop['i'] ] ) ) {
			return false;
		}
		$row = $loop['value'][ $loop['i'] ];
		if ( ! $format ) {
			return $row;
		}
		$out = array();
		foreach ( (array) ( $loop['field']['sub_fields'] ?? array() ) as $sub ) {
			$sub = is_array( $sub ) ? $this->reader->subField( $loop['field'], (string) ( $sub['key'] ?? '' ), (int) $loop['i'] ) : false;
			if ( false !== $sub && array_key_exists( $sub['key'], $row ) ) {
				$out[ $this->reader->subName( $sub, (string) $loop['field']['name'], (int) $loop['i'] ) ] = $this->reader->format( $row[ $sub['key'] ], $loop['post_id'], $sub );
			}
		}
		return $out;
	}

	/**
	 * `get_row_index()`: 1-based index of the current row; 0 outside a loop.
	 *
	 * @return int
	 */
	public function rowIndex(): int {
		$loop = $this->active();
		return null === $loop ? 0 : (int) $loop['i'] + (int) ( $this->settings?->get( 'row_index_offset', 1 ) ?? 1 );
	}

	/**
	 * `reset_rows()`: drop every loop.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->loops = array();
	}

	/**
	 * `get_sub_field()`.
	 *
	 * @param mixed $selector     Sub-field name or key.
	 * @param mixed $format_value Format the value.
	 * @param mixed $escape_html  HTML-safe output.
	 * @return mixed
	 */
	public function getSubField( mixed $selector = '', mixed $format_value = true, mixed $escape_html = false ): mixed {
		$sub = $this->subFieldObject( $selector, $format_value, true, $escape_html );
		return false === $sub ? false : $sub['value'];
	}

	/**
	 * `the_sub_field()`: echo, lists joined with ', ', escaped.
	 *
	 * @param mixed $selector     Sub-field name or key.
	 * @param mixed $format_value Format the value.
	 * @return void
	 */
	public function theSubField( mixed $selector = '', mixed $format_value = true ): void {
		$value = $this->getSubField( $selector, $format_value, (bool) $format_value );
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}
		if ( ! is_scalar( $value ) ) {
			return;
		}
		echo ! $format_value ? Formatters::escHtml( $value ) : $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the formatter (escape_html) or above.
	}

	/**
	 * `get_sub_field_object()`.
	 *
	 * @param mixed $selector     Sub-field name or key.
	 * @param mixed $format_value Format the value.
	 * @param mixed $load_value   Load the value.
	 * @param mixed $escape_html  HTML-safe output.
	 * @return array<string,mixed>|false
	 */
	public function subFieldObject( mixed $selector, mixed $format_value = true, mixed $load_value = true, mixed $escape_html = false ): array|false {
		$loop = $this->active();
		if ( null === $loop || ! is_scalar( $selector ) ) {
			return false;
		}
		$row = $loop['value'][ $loop['i'] ] ?? null;
		$sub = $this->reader->subField( $loop['field'], (string) $selector, (int) $loop['i'] );
		if ( ! is_array( $row ) || false === $sub ) {
			return false;
		}
		if ( ! $load_value ) {
			return $sub;
		}
		$value = $row[ $sub['key'] ] ?? null;
		if ( null === $value && isset( $sub['default_value'] ) ) {
			$value = $sub['default_value'];
		}
		if ( $format_value ) {
			$value = $escape_html && Formatters::escapesHtml( (string) ( $sub['type'] ?? '' ) )
				? $this->reader->format( $value, $loop['post_id'], $sub, true )
				: $this->reader->format( $value, $loop['post_id'], $sub );
			if ( $escape_html && ! Formatters::escapesHtml( (string) ( $sub['type'] ?? '' ) ) ) {
				$value = Formatters::escDeep( $value );
			}
		}
		$sub['value'] = $value;
		return $sub;
	}

	/**
	 * The innermost loop and the depth of the stack, for the write API's current-row functions.
	 *
	 * @return array{selector:string,field:array<string,mixed>,post_id:mixed,row:int,depth:int}|null Row is 1-based, 0 before the first `the_row()`.
	 */
	public function current(): ?array {
		$loop = $this->active();
		if ( null === $loop ) {
			return null;
		}
		return array(
			'selector' => (string) $loop['selector'],
			'field'    => (array) $loop['field'],
			'post_id'  => $loop['post_id'],
			'row'      => (int) $loop['i'] + 1,
			'depth'    => count( $this->loops ),
		);
	}

	/**
	 * The innermost loop.
	 *
	 * @return array<string,mixed>|null
	 */
	private function active(): ?array {
		$last = array_key_last( $this->loops );
		return null === $last ? null : $this->loops[ $last ];
	}

	/**
	 * Start a top-level loop on a field of an object.
	 *
	 * @param string $selector Field name or key.
	 * @param mixed  $post_id  ACF post ID.
	 * @return void
	 */
	private function open( string $selector, mixed $post_id ): void {
		$field = $this->reader->maybeField( $selector, $post_id );
		if ( false === $field ) {
			return;
		}
		$value = $this->reader->value( $post_id, $field );
		$this->push( $selector, (string) ( $field['name'] ?? '' ), $value, $field, $post_id );
	}

	/**
	 * Start a loop on a Series sub-field of the current row.
	 *
	 * @param array<string,mixed> $outer    Parent loop.
	 * @param array<string,mixed> $sub      Sub-field.
	 * @param string              $selector Selector the loop was opened with.
	 * @return void
	 */
	private function openChild( array $outer, array $sub, string $selector ): void {
		$sub = $this->reader->subField( $outer['field'], (string) $sub['key'], (int) $outer['i'] );
		if ( false === $sub ) {
			return;
		}
		$this->push( $selector, (string) $sub['name'], $outer['value'][ $outer['i'] ][ $sub['key'] ] ?? null, $sub, $outer['post_id'] );
	}

	/**
	 * Add a loop to the stack, normalising its rows.
	 *
	 * @param string              $selector Selector the loop was opened with.
	 * @param string              $name     Meta name of the field (row-prefixed for sub-fields).
	 * @param mixed               $value    Rows, or a group's values.
	 * @param array<string,mixed> $field    Field.
	 * @param mixed               $post_id  ACF post ID.
	 * @return void
	 */
	private function push( string $selector, string $name, mixed $value, array $field, mixed $post_id ): void {
		if ( 'group' === ( $field['type'] ?? '' ) && is_array( $value ) ) {
			$value = array( $value ); // A group is a loop of one row.
		}
		$this->loops[] = array(
			'selector' => $selector,
			'name'     => $name,
			'value'    => is_array( $value ) ? array_values( $value ) : array(),
			'field'    => array( 'name' => $name ) + $field,
			'i'        => -1,
			'post_id'  => $post_id,
		);
	}
}
