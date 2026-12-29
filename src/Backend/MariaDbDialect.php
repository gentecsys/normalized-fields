<?php
/**
 * MariaDB dialect.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend;

defined( 'ABSPATH' ) || exit;

/**
 * Where MariaDB differs from MySQL.
 */
final class MariaDbDialect extends MysqlDialect {

	/**
	 * A SELECT with a time limit: MariaDB ignores MySQL's hint, and takes a variable for one statement instead.
	 *
	 * @param string $select SELECT statement.
	 * @param int    $ms     Milliseconds.
	 * @return string
	 */
	public function statementTimeout( string $select, int $ms ): string {
		return sprintf( 'SET STATEMENT max_statement_time=%d.%03d FOR ', intdiv( max( 1, $ms ), 1000 ), max( 1, $ms ) % 1000 ) . ltrim( $select );
	}

	/**
	 * MariaDB compares a text that is no date as 0000-00-00.
	 *
	 * @return bool
	 */
	public function zeroDates(): bool {
		return true;
	}
}
