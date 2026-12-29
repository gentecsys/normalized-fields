<?php
/**
 * Which block attributes can be bound to NF fields (contracts/api.md, "Block Bindings").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Bindings;

/**
 * Adds attributes to core's supported-attributes filter for a block type. Core's filter name is used only here.
 */
final class Registry {

	/**
	 * Attributes that only an image-like value fits.
	 */
	private const IMAGE_ATTRIBUTES = array( 'id', 'url', 'alt', 'title', 'caption' );

	/**
	 * Attributes added so far, by block type.
	 *
	 * @var array<string,string[]>
	 */
	private array $added = array();

	/**
	 * Hook the `nfields.bindable` key of block.json.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'block_type_metadata', array( $this, 'fromMetadata' ) );
	}

	/**
	 * Read `nfields.bindable` from block.json metadata when a block type is registered.
	 *
	 * @param array<string,mixed> $metadata Parsed block.json.
	 * @return array<string,mixed>
	 */
	public function fromMetadata( array $metadata ): array {
		$nf   = $metadata['nfields'] ?? null;
		$name = $metadata['name'] ?? null;
		if ( is_array( $nf ) && is_array( $nf['bindable'] ?? null ) && is_string( $name ) && '' !== $name ) {
			$declared = is_array( $metadata['attributes'] ?? null ) ? array_keys( $metadata['attributes'] ) : array();
			$this->add( $name, $nf['bindable'], $declared );
		}
		return $metadata;
	}

	/**
	 * Make attributes of a block type bindable.
	 *
	 * @param string   $block_type Block name, such as `my/event-card`.
	 * @param string[] $attributes Attribute names declared by the block.
	 * @return bool False when the block type is unknown or an attribute does not exist.
	 */
	public function bindable( string $block_type, array $attributes ): bool {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block_type );
		if ( null === $type ) {
			$this->misuse( sprintf( 'Block type "%s" is not registered.', $block_type ) );
			return false;
		}
		return $this->add( $block_type, $attributes, array_map( 'strval', array_keys( (array) $type->attributes ) ) );
	}

	/**
	 * Attributes of a block that suit one field, after the `nfields/bindings/attributes` filter.
	 *
	 * @param string              $block_type Block name.
	 * @param array<string,mixed> $field      Field definition.
	 * @return string[]
	 */
	public function attributesFor( string $block_type, array $field ): array {
		$attributes = $this->added[ $block_type ] ?? array();
		if ( in_array( (string) ( $field['type'] ?? '' ), array( 'image', 'file' ), true ) ) {
			$attributes = array_values( array_intersect( $attributes, self::IMAGE_ATTRIBUTES ) );
		}
		/**
		 * Adjusts the attributes offered for one field. Runs only for blocks NF binds.
		 *
		 * @param string[] $attributes Attribute names.
		 * @param string   $block_type Block name.
		 * @param array    $field      Field definition.
		 */
		$filtered = apply_filters( 'nfields/bindings/attributes', $attributes, $block_type, $field ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return is_array( $filtered ) ? array_values( array_map( 'strval', $filtered ) ) : $attributes;
	}

	/**
	 * Check the attributes and add them through core's filter.
	 *
	 * @param string   $block_type Block name.
	 * @param string[] $attributes Requested attribute names.
	 * @param string[] $declared   Attribute names the block declares.
	 * @return bool
	 */
	private function add( string $block_type, array $attributes, array $declared ): bool {
		$attributes = array_values( array_unique( array_filter( array_map( 'strval', $attributes ), static fn( string $a ): bool => '' !== $a ) ) );
		$unknown    = array_values( array_diff( $attributes, $declared ) );
		if ( array() !== $unknown ) {
			$this->misuse( sprintf( 'Block "%1$s" has no attribute %2$s.', $block_type, implode( ', ', $unknown ) ) );
			return false;
		}
		if ( ! isset( $this->added[ $block_type ] ) ) {
			$this->added[ $block_type ] = array();
			add_filter(
				'block_bindings_supported_attributes_' . $block_type,
				function ( $supported ) use ( $block_type ): array {
					return array_values( array_unique( array_merge( is_array( $supported ) ? $supported : array(), $this->added[ $block_type ] ) ) );
				}
			);
		}
		$this->added[ $block_type ] = array_values( array_unique( array_merge( $this->added[ $block_type ], $attributes ) ) );
		return true;
	}

	/**
	 * Report a mistake by the block author, under WP_DEBUG.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function misuse( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			_doing_it_wrong( 'nfields_register_bindable_attributes', esc_html( $message ), '1.0.0' );
		}
	}
}
