<?php
/**
 * Replays queued PostgreSQL writes.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

use NFields\Backend\BackendInterface;
use NFields\Backend\Pgsql\PgsqlUnavailableException;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Applies `nfields_outbox` entries to the NF database in id order and stops at the first failure, so a later write of an
 * object never lands before an earlier one. An entry that fails because PostgreSQL is down or its circuit breaker is
 * open waits; an entry that fails for any other reason counts an attempt and is retried later with a longer wait.
 * Nothing is ever dropped. After an entry replays, and no further entry waits for the same object, the action
 * `nfields/store/changed` fires so the pivot and the caches catch up (the write that was queued skipped them).
 */
final class OutboxReplayer {

	/**
	 * Seconds to wait before the next try, by attempts so far. The last value repeats.
	 *
	 * @var int[]
	 */
	public const BACKOFF = array( 60, 300, 900 );

	/**
	 * Wait after the circuit breaker refused a call, in seconds.
	 */
	public const BREAKER_WAIT = 30;

	/**
	 * Lock name, held while a replay runs.
	 */
	private const LOCK = 'nfields_outbox_replay';

	/**
	 * Entries read per batch.
	 */
	private const BATCH = 50;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db     The NF backend (PostgreSQL).
	 * @param OutboxStore      $outbox The outbox.
	 */
	public function __construct( private BackendInterface $db, private OutboxStore $outbox ) {}

	/**
	 * Replay entries until one fails, the outbox is empty or the time is spent.
	 *
	 * @param int $budget Seconds to work.
	 * @return array{replayed:int,remaining:int,wait:int,error:string} `wait` is the seconds until the next try, 0 when nothing remains.
	 */
	public function run( int $budget = 15 ): array {
		// One replay at a time: a second run could apply an older entry after a newer one.
		if ( ! $this->db->tryLock( self::LOCK ) ) {
			return array(
				'replayed'  => 0,
				'remaining' => $this->outbox->count(),
				'wait'      => self::BREAKER_WAIT,
				'error'     => 'Another replay is running.',
			);
		}
		try {
			return $this->drain( $budget );
		} finally {
			$this->db->unlock( self::LOCK );
		}
	}

	/**
	 * Replay under the lock.
	 *
	 * @param int $budget Seconds to work.
	 * @return array{replayed:int,remaining:int,wait:int,error:string}
	 */
	private function drain( int $budget ): array {
		$until    = microtime( true ) + max( 0, $budget );
		$replayed = 0;
		$error    = '';
		$wait     = 0;
		$stopped  = false;
		while ( ! $stopped && microtime( true ) < $until ) {
			$batch = $this->outbox->pending( self::BATCH );
			if ( array() === $batch ) {
				break;
			}
			foreach ( $batch as $entry ) {
				try {
					$this->apply( $entry );
				} catch ( PgsqlUnavailableException $e ) {
					$error   = $e->getMessage();
					$wait    = $e->circuitOpen ? self::BREAKER_WAIT : self::delay( $entry['attempts'] + 1 );
					$stopped = true;
					if ( ! $e->circuitOpen ) {
						$this->outbox->recordFailure( $entry['id'], $error );
					}
					break;
				} catch ( \Throwable $e ) {
					$error   = $e->getMessage();
					$wait    = self::delay( $entry['attempts'] + 1 );
					$stopped = true;
					$this->outbox->recordFailure( $entry['id'], $error );
					break;
				}
				try {
					$this->outbox->delete( $entry['id'] );
					++$replayed;
					$this->announce( $entry );
				} catch ( \Throwable $e ) {
					// The write reached PostgreSQL; a repeat is harmless. Stop and try again later.
					$error   = $e->getMessage();
					$wait    = self::delay( 1 );
					$stopped = true;
					break;
				}
				if ( microtime( true ) >= $until ) {
					break;
				}
			}
		}
		$remaining = $this->outbox->count();
		if ( 0 === $remaining ) {
			delete_option( OutboxStore::QUEUED_OPTION );
			$wait = 0;
		} elseif ( 0 === $wait ) {
			$wait = 5; // Out of time with entries left: come back soon.
		}
		return array(
			'replayed'  => $replayed,
			'remaining' => $remaining,
			'wait'      => $wait,
			'error'     => $error,
		);
	}

	/**
	 * Seconds to wait after a failed attempt.
	 *
	 * @param int $attempts Attempts made so far (1 after the first failure).
	 * @return int
	 */
	public static function delay( int $attempts ): int {
		return self::BACKOFF[ min( max( $attempts, 1 ), count( self::BACKOFF ) ) - 1 ];
	}

	/**
	 * Run one entry's statements in a transaction, on the site that queued it. The statements are upserts and
	 * deletes by key, so running them twice leaves the same rows.
	 *
	 * @param array{id:int,op:array<mixed>,object_type:int,object_id:int,created:string,attempts:int,last_error:string} $entry Entry.
	 * @return void
	 * @throws \RuntimeException When the entry has no statements.
	 */
	private function apply( array $entry ): void {
		$statements = $entry['op']['statements'] ?? null;
		if ( 'sql' !== ( $entry['op']['kind'] ?? '' ) || ! is_array( $statements ) || array() === $statements ) {
			throw new \RuntimeException( 'Outbox entry has no statements to replay.' );
		}
		$this->onSite(
			(int) ( $entry['op']['blog'] ?? 0 ),
			function () use ( $statements ): void {
				$this->db->transaction(
					function () use ( $statements ): void {
						foreach ( $statements as $statement ) {
							$this->db->execute( (string) $statement[0], (array) ( $statement[1] ?? array() ) );
						}
					}
				);
			}
		);
	}

	/**
	 * Fire the change action for an object once its last waiting entry has replayed.
	 *
	 * @param array{id:int,op:array<mixed>,object_type:int,object_id:int,created:string,attempts:int,last_error:string} $entry Entry just replayed.
	 * @return void
	 */
	private function announce( array $entry ): void {
		if ( $this->outbox->hasPending( $entry['object_type'], $entry['object_id'] ) || null === ObjectType::tryFrom( $entry['object_type'] ) ) {
			return;
		}
		$this->onSite(
			(int) ( $entry['op']['blog'] ?? 0 ),
			function () use ( $entry ): void {
				\NFields\Storage\ValueCache::changed( $this->db, \NFields\Storage\ObjectType::from( $entry['object_type'] ), $entry['object_id'] );
				do_action( 'nfields/store/changed', $entry['object_type'], $entry['object_id'] ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			}
		);
	}

	/**
	 * Run a callback with the site that queued the entry as the current blog.
	 *
	 * @param int      $blog     Blog ID, 0 for the current one.
	 * @param callable $callback Callback.
	 * @return void
	 */
	private function onSite( int $blog, callable $callback ): void {
		$switch = $blog > 0 && is_multisite() && get_current_blog_id() !== $blog;
		if ( $switch ) {
			switch_to_blog( $blog );
		}
		try {
			$callback();
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}
}
