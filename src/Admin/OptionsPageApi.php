<?php
/**
 * The object `acf_options_page()` returns.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * ACF's options page manager, with the methods themes call. Each one delegates to the registry.
 */
final class OptionsPageApi {

	/**
	 * Constructor.
	 *
	 * @param OptionsPageRegistry $pages Page definitions.
	 */
	public function __construct( private readonly OptionsPageRegistry $pages ) {}

	/**
	 * Add a page.
	 *
	 * @param array<string,mixed>|string $page Page arguments or a title.
	 * @return array<string,mixed>|false
	 */
	public function add_page( $page = '' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- ACF's method name.
		return acf_add_options_page( $page );
	}

	/**
	 * Add a sub page.
	 *
	 * @param array<string,mixed>|string $page Page arguments or a title.
	 * @return array<string,mixed>|false
	 */
	public function add_sub_page( $page = '' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- ACF's method name.
		return acf_add_options_sub_page( $page );
	}

	/**
	 * One page by slug.
	 *
	 * @param string $slug Menu slug.
	 * @return array<string,mixed>|null
	 */
	public function get_page( string $slug ): ?array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- ACF's method name.
		$page = $this->pages->find( $slug );
		return null === $page ? null : OptionsPageRegistry::toAcf( $page );
	}

	/**
	 * Change a page for this request.
	 *
	 * @param string              $slug Menu slug.
	 * @param array<string,mixed> $data Settings to change.
	 * @return array<string,mixed>|false
	 */
	public function update_page( $slug = '', $data = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- ACF's method name.
		return acf_update_options_page( $slug, $data );
	}

	/**
	 * Every page.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_pages(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- ACF's method name.
		return array_map( array( OptionsPageRegistry::class, 'toAcf' ), $this->pages->active() );
	}
}
