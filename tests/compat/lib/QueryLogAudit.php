<?php
/**
 * Finds reads of NF-owned keys from the core meta tables in a query log.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Compat;

/**
 * Checks a list of SQL statements for reads that should have gone to NF tables.
 */
final class QueryLogAudit {

	private const META_TABLE = '/\b\w*(?:postmeta|usermeta|termmeta|commentmeta|options)\b/i';

	/**
	 * Statements that read a core meta table and mention an NF-owned key.
	 *
	 * @param string[] $queries SQL statements from the query log.
	 * @param string[] $keys    NF-owned meta keys (field names and their `_name` references).
	 * @return string[] Offending statements.
	 */
	public static function violations( array $queries, array $keys ): array {
		$found = array();
		foreach ( $queries as $sql ) {
			if ( ! preg_match( '/^\s*(?:\(\s*)*select\b/i', $sql ) || ! preg_match( self::META_TABLE, $sql ) ) {
				continue;
			}
			foreach ( $keys as $key ) {
				if ( '' !== $key && preg_match( '/[\'"`]' . preg_quote( $key, '/' ) . '[\'"`]/', $sql ) ) {
					$found[] = $sql;
					break;
				}
			}
		}
		return $found;
	}
}
