<?php
/**
 * Adds NF's integration to Timber 2's integration list.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Timber;

/**
 * Hooks `timber/integrations`. Timber may load after NF (from a theme), so the interface is checked when Timber
 * applies the filter; without Timber 2 nothing happens.
 */
final class Registrar {

	/**
	 * Timber 2's integration interface.
	 */
	public const INTERFACE_NAME = 'Timber\\Integration\\IntegrationInterface';

	/**
	 * Add the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'timber/integrations', array( $this, 'integrations' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Append the NF integration.
	 *
	 * @param mixed $integrations Integration objects.
	 * @return mixed
	 */
	public function integrations( $integrations ) {
		if ( ! is_array( $integrations ) || ! interface_exists( self::INTERFACE_NAME ) ) {
			return $integrations;
		}
		$integrations[] = new Integration( new MetaProvider() );
		return $integrations;
	}
}
