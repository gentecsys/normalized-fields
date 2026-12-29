<?php
/**
 * Block Bindings sources `nfields/field` and `acf/field` (contracts/rest.md, "Block Bindings argument shapes").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Bindings;

use NFields\Acf\PostId;
use NFields\Rest\Exposure;
use NFields\Rest\ObjectFieldsController;

/**
 * Server-side values for bound blocks. Visibility follows GET /nfields/v1/{type}/{id}/fields: a field that is not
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
	 * Visibility results this request, by viewer and object (a Query Loop binds the same objects many times).
	 *
	 * @var array<string,array{acf_id:mixed,fields:array<string,array<string,mixed>>}|null>
	 */
	private array $readable = array();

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
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueueEditor' ) );
	}

	/**
	 * Load the editor side of `nfields/field` in the block editor, with the fields the edited post exposes.
	 *
	 * @return void
	 */
	public function enqueueEditor(): void {
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'bindings-editor.asset.php';
		$post      = get_post();
		if ( ! $post instanceof \WP_Post || ! is_readable( $assetFile ) ) {
			return;
		}
		$readable = $this->objects->readable( 'post', (string) $post->ID );
		$fields   = array();
		foreach ( null === $readable ? array() : $readable['fields'] as $field ) {
			$described = $this->exposure->describeField( $field );
			if ( null !== $described ) {
				$fields[] = array(
					'name'       => $described['name'],
					'label'      => $described['label'],
					'type'       => $described['type'],
					'sub_fields' => $described['sub_fields'] ?? array(),
				);
			}
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		$deps  = array_merge( (array) $asset['dependencies'], array( 'wp-core-data' ) );
		wp_enqueue_script( 'nfields-bindings-editor', $url . 'bindings-editor.js', $deps, (string) $asset['version'], true );
		wp_add_inline_script( 'nfields-bindings-editor', 'window.nfieldsBindings = ' . wp_json_encode( array( 'fields' => $fields ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_set_script_translations( 'nfields-bindings-editor', 'normalized-fields' );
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
			'nfields/field' => array( __( 'NF field', 'normalized-fields' ), array( $this, 'nfieldsValue' ) ),
			'acf/field'     => array( __( 'ACF field', 'normalized-fields' ), array( $this, 'acfValue' ) ),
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
	 * Value for `nfields/field`: `{ key, object, format, row, sub }`.
	 *
	 * @param array<string,mixed> $args      Binding arguments.
	 * @param object|null         $block     Block instance (`context` holds postId).
	 * @param string              $attribute Bound attribute name.
	 * @return string|null
	 */
	public function nfieldsValue( array $args, ?object $block = null, string $attribute = '' ): ?string {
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
	 * The post of the block's context; outside one (a single template, say), the current post; or 0.
	 *
	 * @param object|null $block Block instance.
	 * @return int
	 */
	private function contextPost( ?object $block ): int {
		$context = is_object( $block ) && isset( $block->context ) && is_array( $block->context ) ? $block->context : array();
		$id      = absint( $context['postId'] ?? 0 );
		return $id > 0 ? $id : absint( get_the_ID() );
	}

	/**
	 * Resolve `current`, `post:<id>`, `term:<id>`, `user:<id>`, `comment:<id>` or `option` to a type and ID.
	 *
	 * @param string $spec    Object argument.
	 * @param int    $current The block context's post ID.
	 * @return array{0:string,1:string}|null
	 */
	private function target( string $spec, int $current ): ?array {
		if ( 'option' === $spec ) {
			return array( 'options', 'option' );
		}
		if ( 'current' === $spec ) {
			return $current > 0 ? array( 'post', (string) $current ) : null;
		}
		if ( 1 === preg_match( '/^(post|term|user|comment):([0-9]+)$/', $spec, $m ) ) {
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
		$memo = get_current_user_id() . '|' . $target[0] . '|' . $target[1];
		if ( ! array_key_exists( $memo, $this->readable ) ) {
			$this->readable[ $memo ] = $this->objects->readable( $target[0], $target[1] );
		}
		$readable = $this->readable[ $memo ];
		$field    = null === $readable ? null : $this->find( $readable['fields'], $key );
		if ( null === $readable || null === $field ) {
			return null;
		}
		// Hidden sub-fields are stripped as REST does, so a container never leaks them.
		$value = $this->exposure->project( $field, ( $this->read )( (string) $field['key'], $readable['acf_id'], $formatted ), array() );
		if ( null !== $row || '' !== $sub ) {
			$value = $this->inRow( $field, $value, (int) $row, $sub );
		} elseif ( $formatted && in_array( (string) ( $field['type'] ?? '' ), array( 'image', 'file' ), true ) ) {
			$value = $this->attachment( $value, $attribute );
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
	 * An image or file returned as an ID or URL, as the array an image attribute picks from.
	 *
	 * @param mixed  $value     Field value.
	 * @param string $attribute Bound attribute name.
	 * @return mixed
	 */
	private function attachment( mixed $value, string $attribute ): mixed {
		if ( ! in_array( $attribute, array( 'id', 'url', 'alt', 'title', 'caption' ), true ) || ! is_scalar( $value ) || '' === (string) $value ) {
			return $value;
		}
		$id = is_numeric( $value ) ? (int) $value : attachment_url_to_postid( (string) $value );
		if ( $id < 1 || 'attachment' !== get_post_type( $id ) ) {
			return 'url' === $attribute && ! is_numeric( $value ) ? $value : null;
		}
		return array(
			'ID'      => $id,
			'url'     => (string) wp_get_attachment_url( $id ),
			'alt'     => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'title'   => get_the_title( $id ),
			'caption' => (string) wp_get_attachment_caption( $id ),
		);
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
