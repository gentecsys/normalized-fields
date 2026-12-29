<?php
/**
 * PostgreSQL dialect.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend;

defined( 'ABSPATH' ) || exit;

/**
 * PostgreSQL SQL text (contracts/backend.md). Identifiers are double-quoted, nulls are placed explicitly, there are no
 * index hints, and the statement timeout is a session setting made by the connection, not part of the SELECT.
 */
final class PgsqlDialect implements DialectInterface {

	/**
	 * Quote an identifier; fails closed on anything but word characters.
	 *
	 * @param string $name Identifier.
	 * @return string
	 * @throws \InvalidArgumentException When the name is not a plain identifier.
	 */
	public function quoteIdentifier( string $name ): string {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) {
			throw new \InvalidArgumentException( 'Invalid SQL identifier.' );
		}
		return '"' . $name . '"';
	}

	/**
	 * Upsert with ON CONFLICT on the key columns; DO NOTHING when there is nothing to update.
	 *
	 * @param string   $table        Physical table.
	 * @param string[] $keyColumns   Key columns.
	 * @param string[] $valueColumns Columns updated on conflict.
	 * @return string
	 */
	public function upsert( string $table, array $keyColumns, array $valueColumns ): string {
		$all   = array_merge( $keyColumns, $valueColumns );
		$cols  = implode( ', ', array_map( array( $this, 'quoteIdentifier' ), $all ) );
		$marks = implode( ', ', array_fill( 0, count( $all ), '?' ) );
		if ( str_starts_with( $table, 'nfields_' ) && ! in_array( 'site_id', $keyColumns, true ) ) {
			$keyColumns = array_merge( array( 'site_id' ), $keyColumns ); // Every key leads with site_id; the column itself is filled by the table default.
		}
		$keys   = implode( ', ', array_map( array( $this, 'quoteIdentifier' ), $keyColumns ) );
		$update = implode(
			', ',
			array_map(
				fn( string $c ): string => $this->quoteIdentifier( $c ) . ' = EXCLUDED.' . $this->quoteIdentifier( $c ),
				$valueColumns
			)
		);
		$action = '' === $update ? 'DO NOTHING' : "DO UPDATE SET {$update}";
		return 'INSERT INTO ' . $this->quoteIdentifier( $table ) . " ({$cols}) VALUES ({$marks}) ON CONFLICT ({$keys}) {$action}";
	}

	/**
	 * Limit clause.
	 *
	 * @param int $limit  Limit.
	 * @param int $offset Offset.
	 * @return string
	 */
	public function limit( int $limit, int $offset ): string {
		return 'LIMIT ' . max( 0, $limit ) . ' OFFSET ' . max( 0, $offset );
	}

	/**
	 * DELETE with a row cap: PostgreSQL has no LIMIT on DELETE, so pick the rows by ctid.
	 *
	 * @param string $table Physical table.
	 * @param string $where Condition SQL.
	 * @param int    $limit Maximum rows to delete.
	 * @return string
	 */
	public function deleteLimited( string $table, string $where, int $limit ): string {
		return 'DELETE FROM ' . $table . ' WHERE ctid IN (SELECT ctid FROM ' . $table . ' WHERE ' . $where . ' LIMIT ' . max( 1, $limit ) . ')';
	}

	/**
	 * ORDER BY item with explicit null placement.
	 *
	 * @param string $column Column.
	 * @param string $dir    ASC or DESC.
	 * @param string $nulls  FIRST or LAST.
	 * @return string
	 */
	public function nullsOrder( string $column, string $dir, string $nulls ): string {
		$dir   = 'DESC' === strtoupper( $dir ) ? 'DESC' : 'ASC';
		$nulls = 'FIRST' === strtoupper( $nulls ) ? 'FIRST' : 'LAST';
		return $this->quoteIdentifier( $column ) . " {$dir} NULLS {$nulls}";
	}

	/**
	 * Explicit cast by declared data type.
	 *
	 * @param string $expr     Expression.
	 * @param string $dataType int|dec|date|str.
	 * @return string
	 * @throws \InvalidArgumentException When the data type is unknown.
	 */
	public function cast( string $expr, string $dataType ): string {
		return match ( $dataType ) {
			'int'   => "CAST({$expr} AS bigint)",
			'dec'   => "CAST({$expr} AS numeric(24,10))",
			'date'  => "CAST({$expr} AS timestamp)",
			'str'   => "CAST({$expr} AS text)",
			default => throw new \InvalidArgumentException( 'Unknown data type.' ),
		};
	}

	/**
	 * PostgreSQL has no index hints.
	 *
	 * @param string $table Table.
	 * @param string $index Index.
	 * @return string
	 */
	public function indexHint( string $table, string $index ): string {
		return '';
	}

	/**
	 * Single-bit test on a signed bigint slot; bit 63 is the sign bit.
	 *
	 * @param string $column Column.
	 * @param int    $bit    Bit 0-63.
	 * @return string
	 */
	public function bit( string $column, int $bit ): string {
		return '(' . $this->quoteIdentifier( $column ) . ' & ' . $this->literal( 1 << max( 0, min( 63, $bit ) ) ) . ') <> 0';
	}

	/**
	 * Bitmask test.
	 *
	 * @param string $column Column.
	 * @param int    $mask   Mask.
	 * @param string $mode   any|all|none.
	 * @return string
	 * @throws \InvalidArgumentException When the mode is unknown.
	 */
	public function mask( string $column, int $mask, string $mode ): string {
		$col = $this->quoteIdentifier( $column );
		$m   = $this->literal( $mask );
		return match ( $mode ) {
			'any'   => "({$col} & {$m}) <> 0",
			'all'   => "({$col} & {$m}) = {$m}",
			'none'  => "({$col} & {$m}) = 0",
			default => throw new \InvalidArgumentException( 'Unknown mask mode.' ),
		};
	}

	/**
	 * PostgreSQL has no per-statement hint; the connection sets statement_timeout for the transaction. Unchanged.
	 *
	 * @param string $select SELECT statement.
	 * @param int    $ms     Milliseconds.
	 * @return string
	 */
	public function statementTimeout( string $select, int $ms ): string {
		return $select;
	}

	/**
	 * A text that is no date fails the cast on PostgreSQL; there is no zero date.
	 *
	 * @return bool
	 */
	public function zeroDates(): bool {
		return false;
	}

	/**
	 * Statement that reads one column's collation (NULL means the database default).
	 *
	 * @param string $table  Physical table.
	 * @param string $column Column, from the schema contract.
	 * @return string
	 * @throws \InvalidArgumentException When a name is not a plain identifier.
	 */
	public function columnCollationSql( string $table, string $column ): string {
		foreach ( array( $table, $column ) as $name ) {
			$this->quoteIdentifier( $name );
		}
		return 'SELECT collation_name AS "Collation" FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = \'' . $table . '\' AND column_name = \'' . $column . '\'';
	}

	/**
	 * A 64-bit integer as a bigint literal (the minimum value has no plain literal form).
	 *
	 * @param int $value Value.
	 * @return string
	 */
	private function literal( int $value ): string {
		return 'CAST(\'' . $value . '\' AS bigint)';
	}

	/**
	 * Prefix test as an equality on the leading characters: LIKE is refused on the nondeterministic collation, equality
	 * is not, and it keeps the column's case and accent insensitivity.
	 *
	 * @param string            $expr   Quoted column.
	 * @param string            $prefix Raw prefix.
	 * @param array<int,scalar> &$params Parameters, appended to.
	 * @return string
	 */
	public function prefixMatch( string $expr, string $prefix, array &$params ): string {
		$params[] = max( 1, mb_strlen( $prefix ) );
		$params[] = $prefix;
		return "LEFT({$expr}, CAST(? AS integer)) = CAST(? AS text) COLLATE \"nfields_ci\"";
	}
}
