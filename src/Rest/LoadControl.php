<?php
/**
 * Anonymous load control for the query routes: prefix budgets, cold slots and degradation.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Used by QueryController for logged-out requests only.
 */
final class LoadControl {

	/**
	 * Constructor.
	 *
	 * @param ColdSlots   $slots   Cold slots.
	 * @param RateLimiter $limiter Prefix budgets.
	 * @param \Closure    $ip      fn(): string returning the client address.
	 */
	public function __construct(
		private readonly ColdSlots $slots,
		private readonly RateLimiter $limiter,
		private readonly \Closure $ip
	) {
	}

	/**
	 * Default wiring: constants `NFIELDS_TRUSTED_IP_HEADER` and `NFIELDS_TRUSTED_PROXIES` (array or comma list).
	 *
	 * @return self
	 */
	public static function fromEnvironment(): self {
		return new self(
			new ColdSlots(),
			new RateLimiter(),
			static function (): string {
				$header  = defined( 'NFIELDS_TRUSTED_IP_HEADER' ) ? (string) constant( 'NFIELDS_TRUSTED_IP_HEADER' ) : '';
				$proxies = defined( 'NFIELDS_TRUSTED_PROXIES' ) ? constant( 'NFIELDS_TRUSTED_PROXIES' ) : array();
				$proxies = is_array( $proxies ) ? $proxies : explode( ',', (string) $proxies );
				return ClientIp::resolve( $_SERVER, $header, array_values( array_filter( array_map( 'trim', array_map( 'strval', $proxies ) ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			}
		);
	}

	/**
	 * Charge the request against the prefix budgets.
	 *
	 * @param int $cost Cold cost of the request.
	 * @return \WP_REST_Response|null 429 response when over budget.
	 */
	public function admit( int $cost ): ?\WP_REST_Response {
		if ( $this->limiter->charge( ( $this->ip )(), $cost ) ) {
			return null;
		}
		return self::refusal( 'nfields_rest_rate_limited', __( 'Too many requests. Try again shortly.', 'normalized-fields' ), 429, '30' );
	}

	/**
	 * Run cold work in a slot.
	 *
	 * @param string   $kind ColdSlots::COUNT or ColdSlots::LIST.
	 * @param \Closure $work The work.
	 * @return array{0:bool,1:mixed} Whether a slot was free, and the work's result.
	 */
	public function run( string $kind, \Closure $work ): array {
		$slot = $this->slots->take( $kind, ( $this->ip )() );
		if ( null === $slot ) {
			return array( false, null );
		}
		try {
			return array( true, \NFields\Query\ColdWork::scope( $work ) );
		} finally {
			$this->slots->release( $slot );
		}
	}

	/**
	 * 503 for saturated list slots.
	 *
	 * @return \WP_REST_Response
	 */
	public static function busy(): \WP_REST_Response {
		return self::refusal( 'nfields_rest_busy', __( 'The server is busy. Try again shortly.', 'normalized-fields' ), 503, '5' );
	}

	/**
	 * Uncached error response in the REST error shape.
	 *
	 * @param string $code        Error code.
	 * @param string $message     Message.
	 * @param int    $status      HTTP status.
	 * @param string $retry_after Retry-After seconds.
	 * @return \WP_REST_Response
	 */
	private static function refusal( string $code, string $message, int $status, string $retry_after ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
			$status
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Retry-After', $retry_after );
		return $response;
	}
}
