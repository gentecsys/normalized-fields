<?php
/**
 * Block Bindings public API (contracts/api.md). Thin wrapper; the logic is in NFields\Bindings\Registry.
 *
 * @package NF
 */

declare(strict_types=1);

// No ABSPATH guard: Composer loads this file with its autoloader, which sites managed with Composer do before WordPress
// starts. Leaving here would lose the functions for the whole request. It only declares a guarded function.

if ( ! function_exists( 'nfields_register_bindable_attributes' ) ) {
	/**
	 * Make a block type's attributes bindable to NF fields.
	 *
	 * @param string   $block_type Block name, such as `my/event-card`.
	 * @param string[] $attributes Attribute names declared in the block's block.json.
	 * @return bool False when the block type is unknown or an attribute does not exist.
	 */
	function nfields_register_bindable_attributes( string $block_type, array $attributes ): bool {
		return \NFields\Plugin::bindings()->bindable( $block_type, $attributes );
	}
}
