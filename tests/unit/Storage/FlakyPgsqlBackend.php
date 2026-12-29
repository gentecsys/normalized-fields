<?php
/**
 * Test double: MySQL reporting itself as PostgreSQL, able to fail.
 *
 * @package NF
 */

use NFields\Backend\BackendInterface;
use NFields\Backend\DialectInterface;
use NFields\Backend\MysqlBackend;
use NFields\Backend\Pgsql\PgsqlUnavailableException;

/**
 * A backend that reports itself as PostgreSQL and can be told to fail, wrapping MySQL.
 */
final class FlakyPgsqlBackend implements BackendInterface {

	/**
	 * Whether writes fail.
	 *
	 * @var bool
	 */
	public bool $down = false;

	/**
	 * Whether writes fail with a rejected statement instead of an outage.
	 *
	 * @var bool
	 */
	public bool $reject = false;

	/**
	 * Whether an outage is reported as the circuit breaker refusing the call.
	 *
	 * @var bool
	 */
	public bool $breaker = false;

	/**
	 * Constructor.
	 *
	 * @param MysqlBackend $inner Real backend.
	 */
	public function __construct( private MysqlBackend $inner ) {}

	/** Name. @return string */
	public function name(): string {
		return 'pgsql';
	}

	/** Dialect. @return DialectInterface */
	public function dialect(): DialectInterface {
		return $this->inner->dialect();
	}

	/**
	 * Table.
	 *
	 * @param string $logical Logical name.
	 * @return string
	 */
	public function table( string $logical ): string {
		return $this->inner->table( $logical );
	}

	/**
	 * Prepare.
	 *
	 * @param string           $sql    SQL.
	 * @param array<int,mixed> $params Params.
	 * @return string
	 */
	public function prepare( string $sql, array $params ): string {
		return $this->inner->prepare( $sql, $params );
	}

	/**
	 * Select.
	 *
	 * @param string           $sql    SQL.
	 * @param array<int,mixed> $params Params.
	 * @return array<int,array<string,mixed>>
	 */
	public function select( string $sql, array $params = array() ): array {
		return $this->inner->select( $sql, $params );
	}

	/**
	 * Execute.
	 *
	 * @param string           $sql    SQL.
	 * @param array<int,mixed> $params Params.
	 * @return int
	 * @throws RuntimeException When the statement is rejected.
	 * @throws PgsqlUnavailableException When down.
	 */
	public function execute( string $sql, array $params = array() ): int {
		if ( $this->reject ) {
			throw new RuntimeException( 'value too long' );
		}
		if ( $this->down ) {
			throw new PgsqlUnavailableException( 'connection refused', $this->breaker ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double.
		}
		return $this->inner->execute( $sql, $params );
	}

	/** Insert id. @return int */
	public function insertId(): int {
		return $this->inner->insertId();
	}

	/**
	 * Transaction.
	 *
	 * @param callable $callback Work.
	 * @return mixed
	 */
	public function transaction( callable $callback ): mixed {
		return $this->inner->transaction( $callback );
	}

	/** Ping. @return bool */
	public function ping(): bool {
		return ! $this->down;
	}

	/**
	 * Lock.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public function tryLock( string $name ): bool {
		return $this->inner->tryLock( $name );
	}

	/**
	 * Unlock.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public function unlock( string $name ): void {
		$this->inner->unlock( $name );
	}
}
