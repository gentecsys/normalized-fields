<?php
/**
 * Anonymous load control at `rest_pre_dispatch` for /query and /facets: repeats the early guard's checks (a
 * forged login cookie skips the early one), enforces the collection's query profile and snaps range buckets.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Hooked by the REST server. Reads only: nothing is written on this path.
 */
final class AnonymousPolicy {

	/**
	 * Constructor.
	 *
	 * @param QueryController $query Source of the merged profile.
	 */
	public function __construct( private readonly QueryController $query ) {}

	/**
	 * Hook the check.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'preDispatch' ), 5, 3 );
	}

	/**
	 * Refuse, redirect or normalise an anonymous query request.
	 *
	 * @param mixed            $result  Result so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function preDispatch( mixed $result, $server, $request ): mixed {
		unset( $server );
		if ( null !== $result || ! $request instanceof \WP_REST_Request || ! LimitScope::limited() ) {
			return $result;
		}
		if ( 1 !== preg_match( '#^/+nfields/v1/(query|facets)/([^/]+)/*$#', strtolower( rawurldecode( $request->get_route() ) ), $m ) ) {
			return $result;
		}
		if ( 'GET' !== $request->get_method() && 'HEAD' !== $request->get_method() ) {
			return $result;
		}
		// Anonymous responses carry no CORS vary: the URL is the cache key.
		remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );

		$mode = Guard::mode();
		if ( 'off' === $mode ) {
			return $this->refusal( 'Anonymous queries are turned off.' );
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' !== $uri ) {
			$late = Guard::inspect( $request->get_method(), $uri, $mode );
			if ( null !== $late ) {
				return 308 === $late['status'] ? $this->redirect( (string) $late['location'] ) : $this->refusal( $late['message'] );
			}
		}
		if ( 'profiles' !== $mode ) {
			return $result;
		}
		$params = $request->get_query_params();
		$max    = max( 1, (int) apply_filters( 'nfields/rest/max_values', 20 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$check  = Profile::check( $this->query->profileFor( $m[2] ), $params, $max );
		if ( null !== $check['error'] ) {
			return $this->refusal( $check['error'] );
		}
		if ( $check['params'] !== $params ) {
			$canonical = Guard::canonical( $check['params'] );
			$path      = '/' . ltrim( (string) preg_replace( '#[\\\\/]+#', '/', (string) wp_parse_url( '' !== $uri ? $uri : rest_url( ltrim( $request->get_route(), '/' ) ), PHP_URL_PATH ) ), '/' );
			return $this->redirect( $path . ( '' === $canonical ? '' : '?' . $canonical ) );
		}
		return $result;
	}

	/**
	 * 400 `nfields_rest_query_not_allowed`, cacheable for 60 seconds.
	 *
	 * @param string $message Reason.
	 * @return \WP_REST_Response
	 */
	private function refusal( string $message ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'code'    => 'nfields_rest_query_not_allowed',
				'message' => $message,
				'data'    => array( 'status' => 400 ),
			),
			400
		);
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'Vary', 'Accept-Encoding' );
		return $response;
	}

	/**
	 * 308 to the canonical URL.
	 *
	 * @param string $location Path and query.
	 * @return \WP_REST_Response
	 */
	private function redirect( string $location ): \WP_REST_Response {
		$response = new \WP_REST_Response( null, 308 );
		$response->header( 'Location', $location );
		$response->header( 'Cache-Control', 'public, max-age=3600' );
		$response->header( 'Vary', 'Accept-Encoding' );
		return $response;
	}
}
