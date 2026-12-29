<?php
/**
 * Thrown when the PostgreSQL backend cannot be reached.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The database is down, too slow, or the circuit breaker is open. Messages never contain the connection string.
 */
final class PgsqlUnavailableException extends RuntimeException {

	/**
	 * True when the breaker refused the call without trying the database.
	 *
	 * @var bool
	 */
	public readonly bool $circuitOpen;

	/**
	 * Constructor.
	 *
	 * @param string          $message     Message, free of credentials.
	 * @param bool            $circuitOpen Whether the breaker was open.
	 * @param \Throwable|null $previous    Cause.
	 */
	public function __construct( string $message, bool $circuitOpen = false, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->circuitOpen = $circuitOpen;
	}
}
