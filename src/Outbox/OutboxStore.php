<?php
/**
 * Pending NF writes that could not reach the PostgreSQL database.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

use Closure;
use NFields\Backend\BackendInterface;
use NFields\Backend\MysqlBackend;
use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * The `nfields_outbox` table (contracts/backend.md, "Writes across two databases"). It lives in the WordPress MySQL
 * database even when NF data is on PostgreSQL, so it is always reached through a MySQL backend and never through
 * nfields_db(). Entries replay in id order. While the schema is behind nothing is read or written: reads are empty,
 * enqueue() returns 0, sets Upgrader::NEEDS_RESYNC and fires `nfields/outbox/write_skipped`.
 */
final class OutboxStore {

	/**
	 * Longest error text kept, in bytes (cut on a character boundary).
	 */
	private const ERROR_MAX = 1000;

	/**
	 * Option set when a write was queued after a PostgreSQL failure; the admin notice reads it.
	 */
	public const QUEUED_OPTION = 'nfields_outbox_queued';

	/**
	 * Backend on the MySQL side.
	 *
	 * @var BackendInterface
	 */
	private BackendInterface $db;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface|null $db      MySQL backend; defaults to a new MysqlBackend.
	 * @param Closure|null          $current Returns whether the schema is current; defaults to Upgrader::isCurrent().
	 */
	public function __construct( ?BackendInterface $db = null, private ?Closure $current = null ) {
		$this->db = $db ?? new MysqlBackend();
	}

	/**
	 * Queue one operation.
	 *
	 * @param array<mixed> $op         The operation, JSON-encodable.
	 * @param int          $objectType Object type of the object it writes (ObjectType value).
	 * @param int          $objectId   Object id.
	 * @return int The entry id, or 0 when it was skipped or failed.
	 */
	public function enqueue( array $op, int $objectType, int $objectId ): int {
		if ( ! $this->isCurrent() ) {
			update_option( Upgrader::NEEDS_RESYNC, 1, false );
			do_action( 'nfields/outbox/write_skipped', $objectType, $objectId ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return 0;
		}
		$json = wp_json_encode( $op );
		if ( false === $json ) {
			return 0;
		}
		try {
			$done = $this->db->execute(
				'INSERT INTO ' . $this->db->table( 'nfields_outbox' ) . ' (op, object_type, object_id, created, attempts, last_error) VALUES (?, ?, ?, ?, 0, \'\')',
				array( $json, $objectType, $objectId, gmdate( 'Y-m-d H:i:s' ) )
			);
		} catch ( \Throwable $e ) {
			return 0; // The last-resort path must not break the save.
		}
		return $done > 0 ? $this->db->insertId() : 0;
	}

	/**
	 * Entries waiting to replay, oldest first.
	 *
	 * @param int $limit Most entries to return.
	 * @return array<int,array{id:int,op:array<mixed>,object_type:int,object_id:int,created:string,attempts:int,last_error:string}>
	 */
	public function pending( int $limit = 50 ): array {
		if ( ! $this->isCurrent() ) {
			return array();
		}
		$rows = $this->db->select(
			'SELECT outbox_id, op, object_type, object_id, created, attempts, last_error FROM ' . $this->db->table( 'nfields_outbox' ) . ' ORDER BY outbox_id ASC LIMIT ' . max( 1, $limit )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$op                             = json_decode( (string) $row['op'], true );
			$out[ (int) $row['outbox_id'] ] = array(
				'id'          => (int) $row['outbox_id'],
				'op'          => is_array( $op ) ? $op : array(),
				'object_type' => (int) $row['object_type'],
				'object_id'   => (int) $row['object_id'],
				'created'     => (string) $row['created'],
				'attempts'    => (int) $row['attempts'],
				'last_error'  => (string) $row['last_error'],
			);
		}
		return $out;
	}

	/**
	 * Whether an object has a write waiting. A read of such an object must not trust PostgreSQL alone.
	 *
	 * @param int $objectType Object type.
	 * @param int $objectId   Object id.
	 * @return bool
	 */
	public function hasPending( int $objectType, int $objectId ): bool {
		if ( ! $this->isCurrent() ) {
			return false;
		}
		$rows = $this->db->select(
			'SELECT outbox_id FROM ' . $this->db->table( 'nfields_outbox' ) . ' WHERE object_type = ? AND object_id = ? LIMIT 1',
			array( $objectType, $objectId )
		);
		return array() !== $rows;
	}

	/**
	 * Number of waiting entries.
	 *
	 * @return int
	 */
	public function count(): int {
		if ( ! $this->isCurrent() ) {
			return 0;
		}
		return (int) ( $this->db->select( 'SELECT COUNT(*) AS n FROM ' . $this->db->table( 'nfields_outbox' ) )[0]['n'] ?? 0 );
	}

	/**
	 * Count a failed replay and keep the error.
	 *
	 * @param int    $id    Entry id.
	 * @param string $error Error message (shortened; never put a password or connection string in it).
	 * @return bool True when the entry exists.
	 */
	public function recordFailure( int $id, string $error ): bool {
		if ( ! $this->isCurrent() ) {
			return false;
		}
		return $this->db->execute(
			'UPDATE ' . $this->db->table( 'nfields_outbox' ) . ' SET attempts = attempts + 1, last_error = ? WHERE outbox_id = ?',
			array( mb_strcut( $error, 0, self::ERROR_MAX, 'UTF-8' ), $id )
		) > 0;
	}

	/**
	 * Remove an entry once it has replayed.
	 *
	 * @param int $id Entry id.
	 * @return bool True when a row was deleted.
	 */
	public function delete( int $id ): bool {
		if ( ! $this->isCurrent() ) {
			return false;
		}
		return $this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_outbox' ) . ' WHERE outbox_id = ?', array( $id ) ) > 0;
	}

	/**
	 * Whether the installed schema is current.
	 *
	 * @return bool
	 */
	private function isCurrent(): bool {
		return null !== $this->current ? (bool) ( $this->current )() : Upgrader::isCurrent();
	}
}
