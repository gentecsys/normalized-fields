<?php
/**
 * MariaDB dialect.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Backend;

defined( 'ABSPATH' ) || exit;

/**
 * Where MariaDB differs from MySQL.
 */
final class MariaDbDialect extends MysqlDialect {

	/**
	 * MariaDB compares a text that is no date as 0000-00-00.
	 *
	 * @return bool
	 */
	public function zeroDates(): bool {
		return true;
	}
}
