<?php
/**
 * Block Bindings sources `nf/field` and `acf/field` (contracts/rest.md, "Block Bindings argument shapes").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Bindings;

use NF\Acf\PostId;
use NF\Rest\Exposure;
use NF\Rest\ObjectFieldsController;

/**
 * Server-side values for bound blocks. Visibility follows GET /nf/v1/{type}/{id}/fields: a field that is not
 * exposed, or an object the viewer may not read, gives null, so a bound block never shows more than REST would.
 */
final class Source {

	/**
	 * Value reader: (field key, ACF object ID, formatted) => value.
	 *
	 * @var \Closure
	 */
	private \Closure $read;

	/**
	 * Constructor.
	 *
	 * @param ObjectFieldsController $objects  Visibility rules and exposed fields.
	 * @param Exposure               $exposure Exposure rules.
	 * @param \Closure|null          $read     Value reader override (tests).
	 */
	public function __construct(
		private readonly ObjectFieldsController $objects,
		private readonly Exposure $exposure,
		?\Closure $read = null
	) {
		$this->read = $read ?? static fn( string $key, mixed $id, bool $formatted ): mixed => get_field( $key, $id, $formatted );
	}

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'registerSources' ) );
	}

	/**
	 * Register both sources with core, once each.
	 *
	 * @return void
	 */
	public function registerSources(): void {
		if ( ! function_exists( 'register_block_bindings_source' ) ) {
			return;
		}
		$sources = array(
			'nf/field'  => array( __( 'NF field', 'normalized-fields' ), array( $this, 'nfValue' ) ),
			'acf/field' => array( __( 'ACF field', 'normalized-fields' ), array( $this, 'acfValue' ) ),
		);
		foreach ( $sources as $name => $source ) {
			if ( function_exists( 'get_block_bindings_source' ) && null !== get_block_bindings_source( $name ) ) {
				continue;
			}
			register_block_bindings_source(
				$name,
				array(
					'label'              => $source[0],
					'get_value_callback' => $source[1],
					'uses_context'       => array( 'postId', 'postType' ),
				)
			);
		}
	}

	/**
	 * Value for `nf/field`: `{ key, object, format, row, sub }`.
	 *
	 * @param array<string,mixed> $args      Binding arguments.
	 * @param object|null         $block     Block instance (`context` holds postId).
	 * @param string              $attribute Bound attribute name.
	 * @return string|null
	 */
	public function nfValue( array $args, ?object $block = null, string $attribute = '' ): ?string {
		$object = isset( $args['object'] ) ? (string) $args['object'] : 'current';
		$target = $this->target( $object, $this->contextPost( $block ) );
		$row    = isset( $args['row'] ) && is_numeric( $args['row'] ) ? (int) $args['row'] : null;
		$sub    = isset( $args['sub'] ) && is_string( $args['sub'] ) ? $args['sub'] : '';
		$raw    = isset( $args['format'] ) && 'raw' === $args['format'];
		return $this->value( $target, isset( $args['key'] ) ? (string) $args['key'] : '', ! $raw, $row, $sub, $attribute );
	}

	/**
	 * Value for `acf/field`: `{ key, post }` with ACF's `$post_id` convention.
	 *
	 * @param array<string,mixed> $args      Binding arguments.
	 * @param object|null         $block     Block instance.
	 * @param string              $attribute Bound attribute name.
	 * @return string|null
	 */
	public function acfValue( array $args, ?object $block = null, string $attribute = '' ): ?string {
		$context = $this->contextPost( $block );
		if ( ! isset( $args['post'] ) || '' === (string) $args['post'] || false === $args['post'] ) {
			$target = $this->target( 'current', $context );
		} else {
			$decoded = PostId::decode( is_numeric( $args['post'] ) ? (int) $args['post'] : (string) $args['post'] );
			$target  = in_array( $decoded['type'], array( 'post', 'term', 'user', 'comment' ), true ) && (int) $decoded['id'] > 0
				? array( $decoded['type'], (string) (int) $decoded['id'] )
				: ( 'option' === $decoded['type'] ? array( 'options', 'option' ) : null );
		}
		return $this->value( $target, isset( $args['key'] ) ? (string) $args['key'] : '', true, null, '', $attribute );
	}

	/**
	 * The post of the block's context, or 0.
	 *
	 * @param object|null $block Block instance.
	 * @return int
	 */
	private function contextPost( ?object $block ): int {
		$context = is_object( $block ) && isset( $block->context ) && is_array( $block->context ) ? $block->context : array();
		return absint( $context['postId'] ?? 0 );
	}

	/**
	 * Resolve `current`, `post:<id>`, `term:<id>`, `user:<id>`, `comment:<id>` or `option` to a type and ID.
	 *
	 * @param string $target_arg Object argument.
	 * @param int    $current    The block context's post ID.
	 * @return array{0:string,1:string}|null
	 */
	private function target( string $target_arg, int $current ): ?array {
		if ( 'option' === $target_arg ) {
			return array( 'options', 'option' );
		}
		if ( 'current' === $target_arg ) {
			return $current > 0 ? array( 'post', (string) $current ) : null;
		}
		if ( 1 === preg_match( '/^(post|term|user|comment):([0-9]+)$/', $target_arg, $m ) ) {
			return array( $m[1], $m[2] );
		}
		return null;
	}

	/**
	 * Read one value after the visibility checks, as a string for the bound attribute.
	 *
	 * @param array{0:string,1:string}|null $target    Object type and ID.
	 * @param string                        $key       Field name or key.
	 * @param bool                          $formatted Apply the field's return format.
	 * @param int|null                      $row       Series row (0-based).
	 * @param string                        $sub       Sub-field name in that row.
	 * @param string                        $attribute Bound attribute name.
	 * @return string|null
	 */
	private function value( ?array $target, string $key, bool $formatted, ?int $row, string $sub, string $attribute ): ?string {
		if ( null === $target || '' === $key ) {
			return null;
		}
		$readable = $this->objects->readable( $target[0], $target[1] );
		$field    = null === $readable ? null : $this->find( $readable['fields'], $key );
		if ( null === $readable || null === $field ) {
			return null;
		}
		// Hidden sub-fields are stripped as REST does, so a container never leaks them.
		$value = $this->exposure->project( $field, ( $this->read )( (string) $field['key'], $readable['acf_id'], $formatted ), array() );
		if ( null !== $row || '' !== $sub ) {
			$value = $this->inRow( $field, $value, (int) $row, $sub );
		}
		return $this->text( $value, $attribute );
	}

	/**
	 * An exposed field by name or field key.
	 *
	 * @param array<string,array<string,mixed>> $fields Exposed fields by name.
	 * @param string                            $key    Name or key.
	 * @return array<string,mixed>|null
	 */
	private function find( array $fields, string $key ): ?array {
		if ( isset( $fields[ $key ] ) ) {
			return $fields[ $key ];
		}
		foreach ( $fields as $field ) {
			if ( (string) ( $field['key'] ?? '' ) === $key ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * One sub-field value of one Series row; null when the sub-field is not exposed or the row is missing.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Rows.
	 * @param int                 $row   Row index.
	 * @param string              $sub   Sub-field name.
	 * @return mixed
	 */
	private function inRow( array $field, mixed $value, int $row, string $sub ): mixed {
		if ( '' === $sub || ! is_array( $value ) || ! is_array( $field['sub_fields'] ?? null ) ) {
			return null;
		}
		$exposed = false;
		foreach ( $field['sub_fields'] as $candidate ) {
			if ( is_array( $candidate ) && ( $candidate['name'] ?? null ) === $sub && $this->exposure->isExposed( $candidate ) ) {
				$exposed = true;
				break;
			}
		}
		$rows = array_values( $value );
		$cell = $exposed && isset( $rows[ $row ] ) && is_array( $rows[ $row ] ) ? ( $rows[ $row ][ $sub ] ?? null ) : null;
		return is_object( $cell ) ? (array) $cell : $cell;
	}

	/**
	 * A value as the string a block attribute takes. Image and link arrays give the part the attribute names.
	 *
	 * @param mixed  $value     Field value.
	 * @param string $attribute Bound attribute name.
	 * @return string|null
	 */
	private function text( mixed $value, string $attribute ): ?string {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			$parts = array(
				'url'        => 'url',
				'id'         => 'ID',
				'alt'        => 'alt',
				'title'      => 'title',
				'caption'    => 'caption',
				'text'       => 'title',
				'linkTarget' => 'target',
			);
			$part  = $parts[ $attribute ] ?? null;
			if ( null === $part || ! isset( $value[ $part ] ) ) {
				return null;
			}
			$value = $value[ $part ];
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		return is_scalar( $value ) ? (string) $value : null;
	}
}
