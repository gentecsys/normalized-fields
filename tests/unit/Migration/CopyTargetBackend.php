<?php
/**
 * Test double: the same MySQL with every NF table under another prefix.
 *
 * @package NF
 */

use NFields\Backend\BackendInterface;
use NFields\Backend\DialectInterface;
use NFields\Backend\MysqlBackend;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Test double.

/**
 * The same MySQL, with every NF table named with a different prefix: a second backend for the copy.
 */
final class NFIELDS_Test_Copy_Target implements BackendInterface {

	public function __construct( private MysqlBackend $inner ) {}

	public function name(): string {
		return $this->inner->name();
	}

	public function dialect(): DialectInterface {
		return $this->inner->dialect();
	}

	public function table( string $logical ): string {
		return 'nfcp_' . $logical;
	}

	public function prepare( string $sql, array $params ): string {
		return $this->inner->prepare( $sql, $params );
	}

	public function select( string $sql, array $params = array() ): array {
		return $this->inner->select( $sql, $params );
	}

	public function execute( string $sql, array $params = array() ): int {
		return $this->inner->execute( $sql, $params );
	}

	public function insertId(): int {
		return $this->inner->insertId();
	}

	public function transaction( callable $callback ): mixed {
		return $this->inner->transaction( $callback );
	}

	public function ping(): bool {
		return true;
	}

	public function tryLock( string $name ): bool {
		return $this->inner->tryLock( $name );
	}

	public function unlock( string $name ): void {
		$this->inner->unlock( $name );
	}
}
