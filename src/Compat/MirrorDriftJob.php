<?php
/**
 * Background job: compare the postmeta mirror with NF's values.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Core\Jobs\JobInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the copies of every mirrored field (core meta rows whose `_<name>` row holds the field key), 100 a step, and
 * counts those that differ from NF's value (changed by raw SQL, which the meta API interception cannot see). With
 * `fix` set it rewrites them from NF; otherwise it only reports. The result is kept in `nfields_mirror_drift`.
 *
 * Arguments: `fix` (bool, default false).
 */
final class MirrorDriftJob implements JobInterface {

	/**
	 * Copies looked at per step.
	 */
	public const BATCH = 100;

	/**
	 * Constructor.
	 *
	 * @param PostmetaMirror $mirror The mirror.
	 */
	public function __construct( private PostmetaMirror $mirror ) {}

	/**
	 * Job type.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'mirror_drift';
	}

	/**
	 * Initial state.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		return array(
			'keys'    => $this->mirror->mirroredKeys(),
			'fix'     => ! empty( $args['fix'] ),
			'k'       => 0,
			'target'  => 1,
			'after'   => 0,
			'checked' => 0,
			'drifted' => 0,
			'fixed'   => 0,
			'done'    => false,
		);
	}

	/**
	 * Check one batch.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		$keys = array_values( array_map( 'strval', (array) ( $state['keys'] ?? array() ) ) );
		$k    = absint( $state['k'] ?? 0 );
		if ( ! isset( $keys[ $k ] ) ) {
			return $this->finish( $state );
		}
		$batch            = $this->mirror->checkBatch( $keys[ $k ], absint( $state['target'] ), absint( $state['after'] ), self::BATCH, ! empty( $state['fix'] ) );
		$state['checked'] = absint( $state['checked'] ) + $batch['checked'];
		$state['drifted'] = absint( $state['drifted'] ) + $batch['drifted'];
		$state['fixed']   = absint( $state['fixed'] ) + $batch['fixed'];
		$state['after']   = $batch['last'];
		if ( $batch['more'] ) {
			return $state;
		}
		$state['after'] = 0;
		if ( absint( $state['target'] ) < 4 ) {
			$state['target'] = absint( $state['target'] ) + 1;
			return $state;
		}
		$state['target'] = 1;
		$state['k']      = $k + 1;
		return isset( $keys[ $k + 1 ] ) ? $state : $this->finish( $state );
	}

	/**
	 * Record the result and end the job.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function finish( array $state ): array {
		update_option(
			PostmetaMirror::DRIFT_OPTION,
			array(
				'time'    => time(),
				'fix'     => ! empty( $state['fix'] ),
				'checked' => absint( $state['checked'] ),
				'drifted' => absint( $state['drifted'] ),
				'fixed'   => absint( $state['fixed'] ),
			),
			false
		);
		$state['done'] = true;
		return $state;
	}
}
