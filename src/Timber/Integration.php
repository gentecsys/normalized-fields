<?php
/**
 * Timber 2 integration (loaded only when Timber's interface exists).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Timber;

use Timber\Integration\IntegrationInterface;

/**
 * Registered through `timber/integrations`; Timber calls should_init() then init().
 */
final class Integration implements IntegrationInterface {

	/**
	 * Build the integration.
	 *
	 * @param MetaProvider $provider Meta provider.
	 */
	public function __construct( private MetaProvider $provider ) {}

	/**
	 * Active only without ACF: with ACF, Timber's own ACF integration answers.
	 *
	 * @return bool
	 */
	public function should_init(): bool {
		return \NFields\Plugin::standalone();
	}

	/**
	 * Take over Timber's meta filters. NF's `ACF` shim makes Timber start its own ACF integration too; that one
	 * expects ACF's internals (it swaps the field types' format_value callbacks), so its hooks are removed and NF
	 * answers instead. Timber starts its built-in integrations first, so they are hooked by now.
	 *
	 * @return void
	 */
	public function init(): void {
		$acf = 'Timber\\Integration\\AcfIntegration';
		// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores
		remove_filter( 'timber/post/pre_meta', array( $acf, 'post_get_meta_field' ), 10 );
		remove_filter( 'timber/post/meta_object_field', array( $acf, 'post_meta_object' ), 10 );
		remove_filter( 'timber/term/pre_meta', array( $acf, 'term_get_meta_field' ), 10 );
		remove_filter( 'timber/user/pre_meta', array( $acf, 'user_get_meta_field' ), 10 );
		remove_filter( 'timber/term/meta/set', array( $acf, 'term_set_meta' ), 10 );
		// phpcs:enable
		$this->provider->register();
	}
}
