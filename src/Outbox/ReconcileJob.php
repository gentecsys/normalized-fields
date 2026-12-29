<?php
/**
 * Reconcile job: values and pivot rows left behind by deleted objects.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

use Closure;
use NFields\Backend\BackendInterface;
use NFields\Core\Jobs\JobInterface;
use NFields\Install\Upgrader;
use NFields\Pivot\Pivot;
use NFields\Storage\Archive;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * When NF data is on PostgreSQL a delete of a post, term or comment in MySQL and the removal of its NF rows are two
 * separate writes. If the second fails, values stay behind. This job walks the object IDs that hold NF data
 * (values, then each pivot set), asks WordPress core which of them still exist, and removes the rest. An object with
 * a write waiting in the outbox is left alone. With `fix` off it only counts. The result is kept in `nfields_reconcile`.
 *
 * Arguments: `fix` (bool, default true).
 */
final class ReconcileJob implements JobInterface {

	/**
	 * Object IDs looked at per step.
	 */
	public const BATCH = 200;

	/**
	 * Option that holds the result of the last finished run.
	 */
	public const RESULT_OPTION = 'nfields_reconcile';

	/**
	 * Object types that live in per-site core tables. User values are network-wide and are not walked here.
	 */
	private const TYPES = array( ObjectType::Post, ObjectType::Term, ObjectType::Comment );

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db      NF backend (the PostgreSQL one when this job runs).
	 * @param Store            $store   Store.
	 * @param Pivot            $pivot   Pivot.
	 * @param Archive          $archive Archive.
	 * @param OutboxStore      $outbox  Outbox.
	 * @param Closure|null     $exists  `fn( ObjectType $type, int[] $ids ): int[]`: the IDs that still exist in core. Default: core tables.
	 */
	public function __construct(
		private BackendInterface $db,
		private Store $store,
		private Pivot $pivot,
		private Archive $archive,
		private OutboxStore $outbox,
		private ?Closure $exists = null
	) {}

	/**
	 * Job type.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'pgsql_reconcile';
	}

	/**
	 * Initial state: the list of scans.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		$scans = array();
		foreach ( self::TYPES as $type ) {
			$scans[] = array(
				'kind' => 'values',
				'type' => $type->value,
				'set'  => 0,
			);
		}
		foreach ( $this->pivot->definitions() as $id => $set ) {
			if ( null !== ObjectType::tryFrom( $set['type'] ) && in_array( ObjectType::from( $set['type'] ), self::TYPES, true ) ) {
				$scans[] = array(
					'kind' => 'pivot',
					'type' => $set['type'],
					'set'  => (int) $id,
				);
			}
		}
		return array(
			'fix'     => ! array_key_exists( 'fix', $args ) || ! empty( $args['fix'] ),
			'scans'   => $scans,
			's'       => 0,
			'after'   => 0,
			'checked' => 0,
			'orphans' => 0,
			'removed' => 0,
			'waiting' => 0,
			'failed'  => 0,
			'done'    => false,
		);
	}

	/**
	 * Check one batch of object IDs.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		if ( ! Upgrader::isCurrent() ) {
			// The outbox cannot be read, so nothing may be deleted. End without a result; the next daily run tries again.
			do_action( 'nfields/reconcile/schema_behind' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$state['done'] = true;
			return $state;
		}
		$scans = array_values( (array) ( $state['scans'] ?? array() ) );
		$s     = absint( $state['s'] ?? 0 );
		if ( ! isset( $scans[ $s ] ) ) {
			return $this->finish( $state );
		}
		$scan = (array) $scans[ $s ];
		$type = ObjectType::tryFrom( absint( $scan['type'] ?? 0 ) );
		if ( null === $type ) {
			$state['s']     = $s + 1;
			$state['after'] = 0;
			return $state;
		}
		$ids = 'pivot' === ( $scan['kind'] ?? '' )
			? $this->pivotIds( absint( $scan['set'] ?? 0 ), absint( $state['after'] ) )
			: $this->valueIds( $type, absint( $state['after'] ) );
		if ( array() === $ids ) {
			$state['s']     = $s + 1;
			$state['after'] = 0;
			return isset( $scans[ $s + 1 ] ) ? $state : $this->finish( $state );
		}
		$alive = array_flip( $this->existing( $type, $ids ) );
		foreach ( $ids as $id ) {
			++$state['checked'];
			if ( isset( $alive[ $id ] ) ) {
				continue;
			}
			if ( $this->outbox->hasPending( $type->value, $id ) ) {
				++$state['waiting'];
				continue;
			}
			++$state['orphans'];
			if ( empty( $state['fix'] ) ) {
				continue;
			}
			try {
				$this->remove( $scan, $type, $id );
				++$state['removed'];
			} catch ( \Throwable $e ) {
				++$state['failed'];
			}
		}
		$state['after'] = (int) end( $ids );
		return $state;
	}

	/**
	 * Remove one orphan.
	 *
	 * @param array<string,mixed> $scan Scan.
	 * @param ObjectType          $type Object type.
	 * @param int                 $id   Object ID.
	 * @return void
	 */
	private function remove( array $scan, ObjectType $type, int $id ): void {
		if ( 'pivot' === ( $scan['kind'] ?? '' ) ) {
			$this->pivot->remove( absint( $scan['set'] ), $id );
			return;
		}
		$this->store->deleteObject( $type, $id );
		$this->archive->delete( $type, $id );
		$this->archive->deleteForParent( $type, $id );
	}

	/**
	 * Next object IDs that hold a value or Series row.
	 *
	 * @param ObjectType $type  Object type.
	 * @param int        $after Last ID seen.
	 * @return int[] Ascending.
	 */
	private function valueIds( ObjectType $type, int $after ): array {
		$parts  = array();
		$params = array();
		$tables = array( 'nfields_rows' );
		foreach ( DataTable::cases() as $table ) {
			if ( $table->hasValues() ) {
				$tables[] = $table->table();
			}
		}
		foreach ( $tables as $table ) {
			$parts[] = '(SELECT object_id FROM ' . $this->db->table( $table ) . ' WHERE object_type = ? AND object_id > ? ORDER BY object_id LIMIT ' . self::BATCH . ')';
			$params  = array_merge( $params, array( $type->value, $after ) );
		}
		$rows = $this->db->select( implode( ' UNION ', $parts ) . ' ORDER BY object_id LIMIT ' . self::BATCH, $params );
		return array_map( 'intval', array_column( $rows, 'object_id' ) );
	}

	/**
	 * Next object IDs in a pivot set.
	 *
	 * @param int $set   Pivot set ID.
	 * @param int $after Last ID seen.
	 * @return int[] Ascending.
	 */
	private function pivotIds( int $set, int $after ): array {
		$rows = $this->db->select(
			'SELECT object_id FROM ' . $this->db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ? AND object_id > ? ORDER BY object_id LIMIT ' . self::BATCH,
			array( $set, $after )
		);
		return array_map( 'intval', array_column( $rows, 'object_id' ) );
	}

	/**
	 * The IDs that still exist in WordPress core.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  IDs.
	 * @return int[]
	 */
	private function existing( ObjectType $type, array $ids ): array {
		if ( null !== $this->exists ) {
			return array_map( 'intval', ( $this->exists )( $type, $ids ) );
		}
		global $wpdb;
		$map = array(
			ObjectType::Post->value    => array( $wpdb->posts, 'ID' ),
			ObjectType::Term->value    => array( $wpdb->terms, 'term_id' ),
			ObjectType::Comment->value => array( $wpdb->comments, 'comment_ID' ),
		);
		if ( ! isset( $map[ $type->value ] ) ) {
			return $ids;
		}
		list( $table, $column ) = $map[ $type->value ];
		$marks                  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table and column come from $wpdb and a fixed map.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE {$column} IN ({$marks})", $ids ) ) );
	}

	/**
	 * Record the result and end the job.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function finish( array $state ): array {
		update_option(
			self::RESULT_OPTION,
			array(
				'time'    => time(),
				'fix'     => ! empty( $state['fix'] ),
				'checked' => absint( $state['checked'] ),
				'orphans' => absint( $state['orphans'] ),
				'removed' => absint( $state['removed'] ),
				'waiting' => absint( $state['waiting'] ),
				'failed'  => absint( $state['failed'] ),
			),
			false
		);
		$state['done'] = true;
		return $state;
	}
}
