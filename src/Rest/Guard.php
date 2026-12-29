<?php
/**
 * Early anonymous guard for the nfields/v1 query routes (contracts/rest.md, "Anonymous access and load control").
 *
 * This file is loaded before Composer's autoloader, so it has no dependencies and uses no WordPress function
 * until a response is sent.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Refuses unknown, dangerous and over-long requests and redirects non-canonical URLs.
 */
final class Guard {

	/**
	 * Parameters the query routes understand.
	 */
	private const KNOWN = array(
		'where',
		'any',
		'all',
		'related',
		'row',
		'search',
		'tax',
		'status',
		'orderby',
		'order',
		'per_page',
		'page',
		'after',
		'count',
		'fields',
		'embed',
		'facets',
	);

	/**
	 * Parameters that change the response envelope or the HTTP method.
	 */
	private const REFUSED = array( '_method', '_envelope', '_jsonp', 'callback', 'rest_route' );

	/**
	 * Parameter defaults removed from the canonical URL.
	 */
	private const DEFAULTS = array(
		'per_page' => '10',
		'page'     => '1',
		'count'    => 'capped',
		'fields'   => 'id,title,link',
	);

	/**
	 * Default URL length limit.
	 */
	public const MAX_URL = 2000;

	/**
	 * Run the guard for the current request and stop it when refused. Called from the main plugin file.
	 *
	 * @return void
	 */
	public static function early(): void {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		$cookie = isset( $_SERVER['HTTP_COOKIE'] ) ? (string) $_SERVER['HTTP_COOKIE'] : '';
		// phpcs:enable
		$auth = ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) || isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( $auth || str_contains( $cookie, 'wordpress_logged_in_' ) ) {
			// Logged in, a forged cookie, or credentials in a header: the same check repeats at rest_pre_dispatch once WordPress has authenticated.
			return;
		}
		$result = self::inspect( $method, $uri, self::mode() );
		if ( null === $result ) {
			return;
		}
		self::send( $result );
	}

	/**
	 * Decide what to do with a request.
	 *
	 * @param string $method HTTP method.
	 * @param string $uri    Request URI with query string.
	 * @param string $mode   `profiles`, `open` or `off`.
	 * @return array{status:int,code:string,message:string,location:?string}|null Null lets the request through.
	 */
	public static function inspect( string $method, string $uri, string $mode = 'profiles' ): ?array {
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return null;
		}
		// One leading slash only (a protocol-relative Location would leave the site); WordPress matches routes case-insensitively and decoded.
		$raw     = (string) parse_url( $uri, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$path    = '/' . ltrim( (string) preg_replace( '#[\\\\/]+#', '/', $raw ), '/' );
		$decoded = strtolower( rawurldecode( $path ) );
		$query   = (string) parse_url( $uri, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		parse_str( $query, $params );

		$routed = isset( $params['rest_route'] ) && is_string( $params['rest_route'] ) && 1 === preg_match( '#^[/\\\\]*nfields/v1/(query|facets)([/\\\\]|$)#i', rawurldecode( $params['rest_route'] ) );
		if ( ! $routed && 1 !== preg_match( '#(^|/)nfields/v1/(query|facets)/[^/]+/*$#', $decoded ) ) {
			return null;
		}
		if ( 'off' === $mode ) {
			return self::refuse( 'Anonymous queries are turned off.' );
		}
		if ( $routed ) {
			return self::refuse( 'Use the /wp-json/ form of the route.' );
		}
		if ( strlen( $uri ) > self::maxUrl() ) {
			return self::refuse( 'The URL is too long.' );
		}
		foreach ( array_keys( $params ) as $name ) {
			$name = (string) $name;
			if ( in_array( $name, self::REFUSED, true ) || ! in_array( $name, self::KNOWN, true ) ) {
				return self::refuse( 'Unknown parameter.' );
			}
		}
		$canonical = self::canonical( $params );
		if ( $canonical !== $query ) {
			$location = $path . ( '' === $canonical ? '' : '?' . $canonical );
			return array(
				'status'   => 308,
				'code'     => 'nfields_rest_canonical',
				'message'  => 'Redirecting to the canonical URL.',
				'location' => $location,
			);
		}
		return null;
	}

	/**
	 * Canonical query string: parameters sorted, empty values and defaults removed, RFC 3986 encoding.
	 *
	 * @param array<mixed> $params Parsed parameters.
	 * @return string
	 */
	public static function canonical( array $params ): string {
		$params = self::clean( $params );
		foreach ( self::DEFAULTS as $name => $default ) {
			if ( isset( $params[ $name ] ) && $default === $params[ $name ] ) {
				unset( $params[ $name ] );
			}
		}
		self::sortDeep( $params );
		return http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Drop empty values.
	 *
	 * @param array<mixed> $value Parameters.
	 * @return array<mixed>
	 */
	private static function clean( array $value ): array {
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$v = self::clean( $v );
			}
			if ( '' === $v || array() === $v ) {
				unset( $value[ $k ] );
			} else {
				$value[ $k ] = $v;
			}
		}
		return $value;
	}

	/**
	 * Sort keys recursively.
	 *
	 * @param array<mixed> $value Value, sorted in place.
	 * @return void
	 */
	private static function sortDeep( array &$value ): void {
		ksort( $value );
		foreach ( $value as &$v ) {
			if ( is_array( $v ) ) {
				self::sortDeep( $v );
			}
		}
	}

	/**
	 * Build a refusal.
	 *
	 * @param string $message Message.
	 * @return array{status:int,code:string,message:string,location:?string}
	 */
	private static function refuse( string $message ): array {
		return array(
			'status'   => 400,
			'code'     => 'nfields_rest_query_not_allowed',
			'message'  => $message,
			'location' => null,
		);
	}

	/**
	 * Anonymous mode: a constant, else the autoloaded option.
	 *
	 * @return string
	 */
	public static function mode(): string {
		$mode = defined( 'NFIELDS_REST_ANONYMOUS_MODE' ) ? NFIELDS_REST_ANONYMOUS_MODE : ( function_exists( 'get_option' ) ? get_option( 'nfields_rest_anonymous_mode', 'profiles' ) : 'profiles' );
		return in_array( $mode, array( 'profiles', 'open', 'off' ), true ) ? $mode : 'profiles';
	}

	/**
	 * URL length limit: a constant, else the default.
	 *
	 * @return int
	 */
	private static function maxUrl(): int {
		return defined( 'NFIELDS_REST_MAX_URL_LENGTH' ) ? max( 100, (int) NFIELDS_REST_MAX_URL_LENGTH ) : self::MAX_URL;
	}

	/**
	 * Send the response and stop.
	 *
	 * @param array{status:int,code:string,message:string,location:?string} $result Decision.
	 * @return void
	 */
	private static function send( array $result ): void {
		if ( headers_sent() ) {
			return;
		}
		http_response_code( $result['status'] );
		header( 'Vary: Accept-Encoding' );
		if ( null !== $result['location'] ) {
			header( 'Location: ' . $result['location'] );
			header( 'Cache-Control: public, max-age=3600' );
			exit;
		}
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=60' );
		$body = array(
			'code'    => $result['code'],
			'message' => $result['message'],
			'data'    => array( 'status' => $result['status'] ),
		);
		echo json_encode( $body ); // phpcs:ignore WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions.json_encode_json_encode
		exit;
	}
}
