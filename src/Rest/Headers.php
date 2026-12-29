<?php
/**
 * Cache headers shared by the nfields/v1 controllers (contracts/rest.md, "Caching").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Public headers for anonymous requests, private and uncached for everyone else.
 */
final class Headers {

	/**
	 * Wrap data in a response with the cache headers.
	 *
	 * @param mixed    $data      Response data.
	 * @param string[] $surrogate Surrogate keys, only sent on anonymous (public) responses.
	 * @param bool     $no_store  Force `private, no-store` (password-dependent responses).
	 * @return \WP_REST_Response
	 */
	public function respond( mixed $data, array $surrogate = array(), bool $no_store = false ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		if ( $no_store || is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'private, no-store' );
		} else {
			$ttl = max( 0, (int) apply_filters( 'nfields/rest/cache_ttl', 300 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$response->header( 'Cache-Control', sprintf( 'public, s-maxage=%d, stale-while-revalidate=%d, stale-if-error=3600', $ttl, 2 * $ttl ) );
			if ( array() !== $surrogate ) {
				$response->header( 'Surrogate-Key', implode( ' ', $surrogate ) );
			}
		}
		$response->header( 'Vary', 'Accept-Encoding', false );
		return $response;
	}
}
