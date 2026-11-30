<?php
/**
 * Timber 2 integration entry (loaded only when Timber's interface exists).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Timber;

use Timber\Integrations\IntegrationInterface;

/**
 * Registered through `timber/integrations`; Timber calls should_init() then init().
 */
final class Integration implements IntegrationInterface {

	/**
	 * Build the integration.
	 *
	 * @param MetaProvider $provider Meta provider.
	 * @param bool         $legacy   Hook the Timber 1.x filters too.
	 */
	public function __construct( private MetaProvider $provider, private bool $legacy ) {}

	/**
	 * Active only without ACF, since Timber ships its own ACF integration.
	 *
	 * @return bool
	 */
	public function should_init(): bool {
		return \NF\Plugin::standalone();
	}

	/**
	 * Hook Timber's meta filters.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->provider->register( $this->legacy );
	}
}
