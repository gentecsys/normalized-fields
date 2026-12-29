<?php
/**
 * Background job: copy the NF tables of the current site between MySQL and PostgreSQL, then verify the copy.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration\Backend;

use NFields\Backend\BackendInterface;
use NFields\Core\Jobs\JobInterface;

defined( 'ABSPATH' ) || exit;

/**
 * One batch of one table per step, so the job resumes after any interruption and a repeated batch changes nothing.
 * Phase `copy` walks every table (identity tables first), phase `verify` then compares row by row and counts. The
 * target must be empty. Run it once per site of a network. Whether writes are paused is the caller's concern.
 *
 * Arguments: direction (`from-mysql` copies MySQL to the configured PostgreSQL, `to-mysql` the other way), chunk (int, optional).
 */
final class BackendCopyJob implements JobInterface {

	public const CHUNK    = 500;
	public const MAX_LIST = 100;

	public const FROM_MYSQL = 'from-mysql';
	public const TO_MYSQL   = 'to-mysql';

	/**
	 * Constructor.
	 *
	 * @param \Closure       $backends fn( string $direction ): array{0:BackendInterface,1:BackendInterface}|null, source and target; null when PostgreSQL is not configured.
	 * @param CopyGuard|null $guard    Preconditions checked before the first batch; null skips them (engine tests).
	 */
	public function __construct( private \Closure $backends, private ?CopyGuard $guard = null ) {}

	/**
	 * Job type.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'backend_copy';
	}

	/**
	 * Initial state.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		$direction = self::TO_MYSQL === ( $args['direction'] ?? '' ) ? self::TO_MYSQL : self::FROM_MYSQL;
		return array(
			'direction'  => $direction,
			'chunk'      => max( 1, min( 5000, absint( $args['chunk'] ?? self::CHUNK ) ) ),
			'phase'      => 'copy',
			'table'      => 0,
			'cursor'     => null,
			'copied'     => array(),
			'verified'   => array(),
			'mismatches' => 0,
			'list'       => array(),
			'error'      => '',
			'done'       => false,
		);
	}

	/**
	 * Logical names of the tables, in copy order.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array_map( static fn( TableSpec $s ): string => $s->table, array_merge( TableSpec::structural(), TableSpec::keyed() ) );
	}

	/**
	 * Run the next batch.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		$pair = ( $this->backends )( (string) $state['direction'] );
		if ( null === $pair ) {
			$state['error'] = 'pgsql_not_configured';
			$state['done']  = true;
			return $state;
		}
		list( $source, $target ) = $pair;
		$names                   = self::tables();
		$index                   = absint( $state['table'] );
		$spec                    = isset( $names[ $index ] ) ? TableSpec::find( $names[ $index ] ) : null;
		if ( null === $spec ) {
			$state['done'] = true;
			return $state;
		}
		$cursor = is_array( $state['cursor'] ) ? $state['cursor'] : null;
		$chunk  = max( 1, absint( $state['chunk'] ) );
		if ( 'copy' === $state['phase'] && 0 === $index && null === $cursor && array() === (array) $state['copied'] && null !== $this->guard ) {
			$refused = $this->guard->check( $target );
			if ( '' !== $refused ) {
				$state['error'] = $refused;
				$state['done']  = true;
				return $state;
			}
		} elseif ( null !== $this->guard && ! $this->guard->paused() ) {
			// Writes during the copy or verify would land in one side only.
			$state['error'] = CopyGuard::PAUSE_ENDED;
			$state['done']  = true;
			return $state;
		}
		if ( 'copy' === $state['phase'] ) {
			$res    = ( new TableCopier( $source, $target ) )->copy( $spec, $cursor, $chunk );
			$copied = absint( $state['copied'][ $spec->table ] ?? 0 ) + $res['copied'];

			$state['copied'][ $spec->table ] = $copied;
			$state['cursor']                 = $res['cursor'];
			if ( $res['done'] ) {
				( new TableCopier( $source, $target ) )->finish( $spec );
				\NFields\Storage\ValueCache::reset( $target );
				$state = $this->advance( $state, count( $names ), 'verify' );
			}
			return $state;
		}
		$verifier = new CopyVerifier( $source, $target );
		$res      = $verifier->compare( $spec, $cursor, $chunk );
		$seen     = absint( $state['verified'][ $spec->table ] ?? 0 ) + $res['rows'];

		$state['verified'][ $spec->table ] = $seen;
		$state['cursor']                   = $res['cursor'];
		foreach ( $res['problems'] as $problem ) {
			$state = $this->record( $state, $spec->table . ': ' . $problem['kind'] . ' ' . $problem['key'] );
		}
		if ( $res['done'] ) {
			$have = $verifier->count( $source, $spec );
			$got  = $verifier->count( $target, $spec );
			if ( $have !== $got ) {
				$state = $this->record( $state, sprintf( '%s: count %d in source, %d in target', $spec->table, $have, $got ) );
			}
			$state = $this->advance( $state, count( $names ), '' );
		}
		return $state;
	}

	/**
	 * Move to the next table, or to the next phase (or the end) after the last one.
	 *
	 * @param array<string,mixed> $state     State.
	 * @param int                 $total     Number of tables.
	 * @param string              $nextPhase Phase after the last table; empty to finish.
	 * @return array<string,mixed>
	 */
	private function advance( array $state, int $total, string $nextPhase ): array {
		$state['cursor'] = null;
		$state['table']  = absint( $state['table'] ) + 1;
		if ( $state['table'] >= $total ) {
			$state['table'] = 0;
			if ( '' === $nextPhase ) {
				$state['done'] = true;
			} else {
				$state['phase'] = $nextPhase;
			}
		}
		return $state;
	}

	/**
	 * Count a mismatch and keep the first MAX_LIST.
	 *
	 * @param array<string,mixed> $state State.
	 * @param string              $line  Description (table, kind, key).
	 * @return array<string,mixed>
	 */
	private function record( array $state, string $line ): array {
		$state['mismatches'] = absint( $state['mismatches'] ) + 1;
		if ( count( (array) $state['list'] ) < self::MAX_LIST ) {
			$state['list'][] = $line;
		}
		return $state;
	}
}
