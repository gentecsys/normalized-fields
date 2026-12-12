<?php
/**
 * GET and HEAD requests on NF routes (and the `nf` parameter on core routes) read the URL only.
 *
 * WP_REST_Request::get_param() lets a JSON body beat the URL and the route parameters, which would void the
 * query profiles, the value limits and the URL-keyed cache. A visitor's body is refused; a signed-in user's is dropped.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

/**
 * Drops or refuses a body on a read request.
 */
final class UrlOnlyReads {

	/**
	 * Hook the check ahead of the anonymous policy.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'preDispatch' ), 1, 3 );
	}

	/**
	 * Refuse a visitor's body, or drop a signed-in user's body.
	 *
	 * @param mixed            $result  Result so far.
	 * @param mixed            $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function preDispatch( mixed $result, $server, $request ): mixed {
		unset( $server );
		if ( null !== $result || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $result;
		}
		$has_body = '' !== (string) $request->get_body() || array() !== $request->get_body_params() || array() !== $request->get_file_params();
		if ( ! $has_body || ! $this->concerned( $request ) ) {
			return $result;
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'nf_rest_body_not_allowed',
				__( 'A GET request reads the URL only.', 'normalized-fields' ),
				array( 'status' => 400 )
			);
		}
		$request->set_body( '' );
		$request->set_body_params( array() );
		$request->set_file_params( array() );
		return $result;
	}

	/**
	 * Whether the request is an NF route, or carries an `nf` parameter anywhere (URL or body).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private function concerned( \WP_REST_Request $request ): bool {
		if ( 1 === preg_match( '#^/+nf/v1(/|$)#i', rawurldecode( $request->get_route() ) ) ) {
			return true;
		}
		if ( array_key_exists( 'nf', $request->get_query_params() ) || array_key_exists( 'nf', $request->get_body_params() ) ) {
			return true;
		}
		$json = $request->get_json_params();
		return is_array( $json ) && array_key_exists( 'nf', $json );
	}
}
