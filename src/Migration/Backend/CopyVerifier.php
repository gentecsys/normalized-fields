<?php
/**
 * Compares one batch of a table between two backends.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration\Backend;

use NFields\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the source by key, reads the target rows in the same key range and reports rows that are missing, differ or
 * sit only in the target. Values are compared as the target stores them (slot columns converted, decimals without
 * trailing zeros, booleans as 1 and 0). Read only.
 */
final class CopyVerifier {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $source Backend that was copied from.
	 * @param BackendInterface $target Backend that was copied to.
	 */
	public function __construct(
		private BackendInterface $source,
		private BackendInterface $target
	) {}

	/**
	 * Compare the next batch.
	 *
	 * @param TableSpec                 $spec   Table.
	 * @param array<string,scalar>|null $cursor Key of the last row compared, or null to start.
	 * @param int                       $limit  Rows per batch.
	 * @return array{rows:int,cursor:array<string,scalar>|null,done:bool,problems:array<int,array{kind:string,key:string}>}
	 * @throws \InvalidArgumentException On an incomplete cursor.
	 */
	public function compare( TableSpec $spec, ?array $cursor, int $limit = 500 ): array {
		$limit = max( 1, min( 5000, $limit ) );
		$after = null === $cursor ? null : $this->cursorValues( $spec, $cursor );
		$rows  = $this->read( $this->source, $spec, $after, null, $limit );
		if ( array() === $rows ) {
			// Past the last source row: anything still in the target is extra.
			$extra = $this->read( $this->target, $spec, $after, null, 1 );
			return array(
				'rows'     => 0,
				'cursor'   => $cursor,
				'done'     => true,
				'problems' => array() === $extra ? array() : array( $this->problem( 'extra', $this->keyText( $spec, $extra[0] ) ) ),
			);
		}
		$lastRow = (array) end( $rows );
		$last    = array();
		foreach ( $spec->key as $column ) {
			$last[ $column ] = $lastRow[ $column ];
		}
		$found    = array();
		$targetRs = $this->read( $this->target, $spec, $after, array_values( $last ), PHP_INT_MAX );
		foreach ( $targetRs as $row ) {
			$found[ $this->keyText( $spec, $row ) ] = $row;
		}
		$problems = array();
		foreach ( $rows as $row ) {
			$key = $this->keyText( $spec, $row );
			if ( ! isset( $found[ $key ] ) ) {
				$problems[] = $this->problem( 'missing', $key );
				continue;
			}
			if ( $this->normalize( $spec, $row, true ) !== $this->normalize( $spec, $found[ $key ], false ) ) {
				$problems[] = $this->problem( 'differs', $key );
			}
			unset( $found[ $key ] );
		}
		foreach ( array_keys( $found ) as $key ) {
			$problems[] = $this->problem( 'extra', (string) $key );
		}
		$done = count( $rows ) < $limit;
		if ( $done ) {
			// Last source batch: anything in the target past its last key is extra (at least one is reported).
			$tail = $this->read( $this->target, $spec, array_values( $last ), null, 1 );
			if ( array() !== $tail ) {
				$problems[] = $this->problem( 'extra', $this->keyText( $spec, $tail[0] ) );
			}
		}
		return array(
			'rows'     => count( $rows ),
			'cursor'   => $last,
			'done'     => $done,
			'problems' => $problems,
		);
	}

	/**
	 * Row count of a table on one backend (current site).
	 *
	 * @param BackendInterface $backend Backend.
	 * @param TableSpec        $spec    Table.
	 * @return int
	 */
	public function count( BackendInterface $backend, TableSpec $spec ): int {
		$table = $backend->dialect()->quoteIdentifier( $backend->table( $spec->table ) );
		$rows  = $backend->select( "SELECT COUNT(*) AS n FROM {$table}" );
		return (int) ( $rows[0]['n'] ?? 0 );
	}

	/**
	 * A problem entry.
	 *
	 * @param string $kind missing, differs or extra.
	 * @param string $key  Key text.
	 * @return array{kind:string,key:string}
	 */
	private function problem( string $kind, string $key ): array {
		return array(
			'kind' => $kind,
			'key'  => $key,
		);
	}

	/**
	 * Key values of a cursor, in key order.
	 *
	 * @param TableSpec            $spec   Table.
	 * @param array<string,scalar> $cursor Cursor.
	 * @return array<int,scalar>
	 * @throws \InvalidArgumentException On an incomplete cursor.
	 */
	private function cursorValues( TableSpec $spec, array $cursor ): array {
		$out = array();
		foreach ( $spec->key as $column ) {
			if ( ! isset( $cursor[ $column ] ) ) {
				throw new \InvalidArgumentException( 'Incomplete verify cursor.' );
			}
			$out[] = $cursor[ $column ];
		}
		return $out;
	}

	/**
	 * Rows of a table after a key and up to a key, by key.
	 *
	 * @param BackendInterface       $backend Backend.
	 * @param TableSpec              $spec    Table.
	 * @param array<int,scalar>|null $after   Key values to start after (exclusive).
	 * @param array<int,scalar>|null $upTo    Key values to stop at (inclusive).
	 * @param int                    $limit   Row limit.
	 * @return array<int,array<string,scalar|null>>
	 */
	private function read( BackendInterface $backend, TableSpec $spec, ?array $after, ?array $upTo, int $limit ): array {
		$dialect = $backend->dialect();
		$table   = $dialect->quoteIdentifier( $backend->table( $spec->table ) );
		$cols    = implode( ', ', array_map( array( $dialect, 'quoteIdentifier' ), $spec->key ) );
		$marks   = '( ' . implode( ', ', array_fill( 0, count( $spec->key ), '?' ) ) . ' )';
		$where   = array();
		$params  = array();
		if ( null !== $after ) {
			$where[] = "( {$cols} ) > {$marks}";
			$params  = array_merge( $params, $after );
		}
		if ( null !== $upTo ) {
			$where[] = "( {$cols} ) <= {$marks}";
			$params  = array_merge( $params, $upTo );
		}
		$sql = "SELECT * FROM {$table}" . ( array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where ) ) . " ORDER BY {$cols}";
		if ( $limit < PHP_INT_MAX ) {
			$sql     .= ' LIMIT ?';
			$params[] = $limit;
		}
		return $backend->select( $sql, $params );
	}

	/**
	 * Key of a row as text.
	 *
	 * @param TableSpec                 $spec Table.
	 * @param array<string,scalar|null> $row  Row.
	 * @return string
	 */
	private function keyText( TableSpec $spec, array $row ): string {
		$parts = array();
		foreach ( $spec->key as $column ) {
			$parts[] = $column . '=' . (string) ( $row[ $column ] ?? '' );
		}
		return implode( ',', $parts );
	}

	/**
	 * A row reduced to comparable text values, without `site_id`.
	 *
	 * @param TableSpec                 $spec    Table.
	 * @param array<string,scalar|null> $row     Row.
	 * @param bool                      $fromSrc Whether the row comes from the source (its slot columns are converted).
	 * @return array<string,string|null>
	 */
	private function normalize( TableSpec $spec, array $row, bool $fromSrc ): array {
		unset( $row['site_id'] );
		$out = array();
		foreach ( $row as $column => $value ) {
			if ( null === $value ) {
				$out[ $column ] = null;
				continue;
			}
			if ( is_bool( $value ) ) {
				$out[ $column ] = $value ? '1' : '0';
				continue;
			}
			$text = (string) $value;
			if ( $fromSrc && in_array( $column, $spec->unsigned, true ) ) {
				$text = SlotValue::convert( $text, $this->source->name(), $this->target->name() );
			}
			if ( 'nfields_dec' === $spec->table && 1 === preg_match( '/^-?\d+\.\d+$/', $text ) ) {
				$text = rtrim( rtrim( $text, '0' ), '.' );
			}
			$out[ $column ] = $text;
		}
		ksort( $out );
		return $out;
	}
}
