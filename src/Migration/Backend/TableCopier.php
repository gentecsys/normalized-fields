<?php
/**
 * Copies one batch of a table from one backend to another.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration\Backend;

use NF\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Reads rows after a keyset cursor from the source and upserts them into the target through the target's dialect.
 * Rows are written by key, so a batch that runs twice, or a copy restarted from an earlier cursor, changes nothing.
 * `site_id` is never copied: PostgreSQL fills it from the site setting and MySQL has no such column.
 */
final class TableCopier {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $source Backend to read.
	 * @param BackendInterface $target Backend to write.
	 */
	public function __construct(
		private BackendInterface $source,
		private BackendInterface $target
	) {}

	/**
	 * Copy the next batch.
	 *
	 * @param TableSpec                 $spec   Table.
	 * @param array<string,scalar>|null $cursor Key of the last row copied, or null to start.
	 * @param int                       $limit  Rows per batch.
	 * @return array{copied:int,cursor:array<string,scalar>|null,done:bool} `cursor` is the key to pass next time.
	 * @throws \InvalidArgumentException On an incomplete cursor.
	 */
	public function copy( TableSpec $spec, ?array $cursor, int $limit = 500 ): array {
		$limit   = max( 1, min( 5000, $limit ) );
		$dialect = $this->source->dialect();
		$table   = $dialect->quoteIdentifier( $this->source->table( $spec->table ) );
		$cols    = implode( ', ', array_map( array( $dialect, 'quoteIdentifier' ), $spec->key ) );
		$params  = array();
		$where   = '';
		if ( null !== $cursor ) {
			$where = " WHERE ( {$cols} ) > ( " . implode( ', ', array_fill( 0, count( $spec->key ), '?' ) ) . ' )';
			foreach ( $spec->key as $column ) {
				if ( ! isset( $cursor[ $column ] ) ) {
					throw new \InvalidArgumentException( 'Incomplete copy cursor.' );
				}
				$params[] = $cursor[ $column ];
			}
		}
		$params[] = $limit;
		$rows     = $this->source->select( "SELECT * FROM {$table}{$where} ORDER BY {$cols} LIMIT ?", $params );
		if ( array() === $rows ) {
			return array(
				'copied' => 0,
				'cursor' => $cursor,
				'done'   => true,
			);
		}
		$this->target->transaction(
			function () use ( $spec, $rows ): void {
				foreach ( $rows as $row ) {
					unset( $row['site_id'] );
					$values = array_diff_key( $row, array_flip( $spec->key ) );
					$sql    = $this->target->dialect()->upsert( $this->target->table( $spec->table ), $spec->key, array_keys( $values ) );
					$bound  = array();
					foreach ( $spec->key as $column ) {
						$bound[] = $row[ $column ];
					}
					foreach ( $values as $value ) {
						$bound[] = $value;
					}
					$this->target->execute( $sql, $bound );
				}
			}
		);
		$last = (array) end( $rows );
		$next = array();
		foreach ( $spec->key as $column ) {
			$next[ $column ] = $last[ $column ];
		}
		return array(
			'copied' => count( $rows ),
			'cursor' => $next,
			'done'   => count( $rows ) < $limit,
		);
	}
}
