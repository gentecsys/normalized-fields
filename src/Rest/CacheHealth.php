<?php
/**
 * Site Health test: visitor limits need a shared counter store.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Without a persistent object cache or APCu the rate limiter counts nothing (contracts/rest.md); the slots still apply.
 */
final class CacheHealth {

	/**
	 * Hook the test.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
	}

	/**
	 * Add the test.
	 *
	 * @param array<string,mixed> $tests Direct and async tests.
	 * @return array<string,mixed>
	 */
	public function tests( array $tests ): array {
		$tests['direct']['nfields_rate_limit_store'] = array(
			'label' => __( 'Normalized Fields rate limit store', 'normalized-fields' ),
			'test'  => array( $this, 'result' ),
		);
		return $tests;
	}

	/**
	 * Whether a counter store exists.
	 *
	 * @return bool
	 */
	public static function hasStore(): bool {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return true;
		}
		return function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) && filter_var( ini_get( 'apc.enabled' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Test result in Site Health's format.
	 *
	 * @return array<string,mixed>
	 */
	public function result(): array {
		$ok = self::hasStore();
		return array(
			'label'       => $ok ? __( 'Visitor rate limits have a counter store', 'normalized-fields' ) : __( 'Visitor rate limits cannot count requests', 'normalized-fields' ),
			'status'      => $ok ? 'good' : 'recommended',
			'badge'       => array(
				'label' => __( 'Performance', 'normalized-fields' ),
				'color' => $ok ? 'blue' : 'orange',
			),
			'description' => '<p>' . esc_html(
				$ok
					? __( 'Normalized Fields counts visitors\' expensive queries in the object cache or APCu.', 'normalized-fields' )
					: __( 'There is no persistent object cache and no APCu, so the per-visitor request budget for public queries counts nothing. The fixed number of concurrent expensive queries still applies. Install a persistent object cache (Redis or Memcached) or APCu.', 'normalized-fields' )
			) . '</p>',
			'actions'     => '',
			'test'        => 'nfields_rate_limit_store',
		);
	}
}
