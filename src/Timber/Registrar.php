<?php
/**
 * Adds NF's integration to Timber's integration list.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Timber;

/**
 * Hooks `timber/integrations`; does nothing when Timber is absent.
 */
final class Registrar {

	/**
	 * Add the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'timber/integrations', array( $this, 'integrations' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( ! interface_exists( 'Timber\\Integrations\\IntegrationInterface' ) && $this->legacy() ) {
			// Timber 1.x has no integration list: hook its legacy filters directly.
			( new MetaProvider() )->register( true );
		}
	}

	/**
	 * Whether the Timber 1.x filters are on.
	 *
	 * @return bool
	 */
	private function legacy(): bool {
		/**
		 * Whether to answer the Timber 1.x meta filters.
		 *
		 * @param bool $on Default from the nf_timber_legacy_filters option, false.
		 */
		return (bool) apply_filters( 'nf/timber/legacy_filters', (bool) get_option( 'nf_timber_legacy_filters', false ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Append the NF integration (Timber 2 only).
	 *
	 * @param mixed $integrations Integration objects.
	 * @return mixed
	 */
	public function integrations( $integrations ) {
		if ( ! is_array( $integrations ) || ! interface_exists( 'Timber\\Integrations\\IntegrationInterface' ) ) {
			return $integrations;
		}
		/**
		 * Whether to answer the Timber 1.x meta filters too.
		 *
		 * @param bool $on Default false.
		 */
		$legacy         = (bool) apply_filters( 'nf/timber/legacy_filters', (bool) get_option( 'nf_timber_legacy_filters', false ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$integrations[] = new Integration( new MetaProvider(), $legacy );
		return $integrations;
	}
}
