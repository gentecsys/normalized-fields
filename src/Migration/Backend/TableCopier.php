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
	 * Run once after a table's last batch: on PostgreSQL, move the identity sequence past the copied IDs so the next
	 * insert does not reuse one. Does nothing for other tables or backends.
	 *
	 * @param TableSpec $spec Table.
	 */
	public function finish( TableSpec $spec ): void {
		if ( '' === $spec->identity || 'pgsql' !== $this->target->name() ) {
			return;
		}
		$dialect = $this->target->dialect();
		$table   = $this->target->table( $spec->table );
		$column  = $dialect->quoteIdentifier( $spec->identity );
		// Table names are lower-case nf_ names (backend table()), so the unquoted regclass text is safe; MAX spans all sites because the sequence is global.
		$max     = $this->target->select( 'SELECT COALESCE( MAX( ' . $column . ' ), 0 ) + 1 AS n FROM ' . $dialect->quoteIdentifier( $table ) );
		$this->target->select( 'SELECT setval( pg_get_serial_sequence( ?, ? ), ?, false ) AS v', array( $table, $spec->identity, (int) $max[0]['n'] ) );
	}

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
					foreach ( $spec->unsigned as $column ) {
						if ( isset( $row[ $column ] ) ) {
							$row[ $column ] = $this->convertSlot( (string) $row[ $column ] );
						}
					}
					$values = array_diff_key( $row, array_flip( $spec->key ) );
					$sql    = $this->target->dialect()->upsert( $this->target->table( $spec->table ), $spec->key, array_keys( $values ) );
					if ( '' !== $spec->identity && 'pgsql' === $this->target->name() ) {
						$sql = (string) preg_replace( '/\) VALUES \(/', ') OVERRIDING SYSTEM VALUE VALUES (', $sql, 1 );
					}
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

	/**
	 * A BIGINT UNSIGNED value between MySQL and PostgreSQL's signed BIGINT: bit 63 set reads as negative there.
	 * Values that agree in both types pass through.
	 *
	 * @param string $value Value as the source returned it.
	 * @return string
	 */
	private function convertSlot( string $value ): string {
		$from = $this->source->name();
		$to   = $this->target->name();
		if ( 'pgsql' === $to && 'pgsql' !== $from ) {
			return SlotValue::toSigned( $value );
		}
		if ( 'pgsql' === $from && 'pgsql' !== $to ) {
			return SlotValue::toUnsigned( $value );
		}
		return $value;
	}
}
