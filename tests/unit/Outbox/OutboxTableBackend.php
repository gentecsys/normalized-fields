<?php
/**
 * Test double: a site's outbox table reached with plain PDO.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing,WordPress.DB.RestrictedClasses -- Test double that talks to the database with PDO.

use NFields\Backend\BackendInterface;
use NFields\Backend\DialectInterface;
use NFields\Backend\MysqlDialect;

/**
 * The outbox side for this test: a site's outbox table reached with plain PDO, the way MysqlBackend reaches the
 * site's prefixed MySQL table. Only what OutboxStore uses is implemented.
 */
final class OutboxTableBackend implements BackendInterface {

	public function __construct( private PDO $pdo, private string $prefix ) {}

	public function name(): string {
		return 'mysql';
	}

	public function dialect(): DialectInterface {
		return new MysqlDialect();
	}

	public function table( string $logical ): string {
		return $this->prefix . $logical;
	}

	public function prepare( string $sql, array $params ): string {
		unset( $sql, $params );
		throw new LogicException( 'Not used by the outbox.' );
	}

	public function select( string $sql, array $params = array() ): array {
		$st = $this->pdo->prepare( $sql );
		$st->execute( array_values( $params ) );
		return $st->fetchAll( PDO::FETCH_ASSOC );
	}

	public function execute( string $sql, array $params = array() ): int {
		$st = $this->pdo->prepare( $sql );
		$st->execute( array_values( $params ) );
		return $st->rowCount();
	}

	public function insertId(): int {
		return (int) $this->pdo->lastInsertId();
	}

	public function transaction( callable $callback ): mixed {
		return $callback();
	}

	public function ping(): bool {
		return true;
	}

	public function tryLock( string $name ): bool {
		unset( $name );
		return true;
	}

	public function unlock( string $name ): void {
		unset( $name );
	}
}
