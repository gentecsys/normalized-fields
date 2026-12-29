<?php
/**
 * Background job: delete expired and old-version count cache rows.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core\Jobs;

use NFields\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes expired rows of `nfields_count_cache`. Rows from before the set's last write stay: they hold the last known total.
 * No arguments. One step.
 */
final class CountCacheCleanupJob implements JobInterface {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db Backend.
	 */
	public function __construct( private BackendInterface $db ) {}

	/**
	 * Job type.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'count_cache_cleanup';
	}

	/**
	 * Initial state.
	 *
	 * @param array<string,mixed> $args Arguments (unused).
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		return array(
			'deleted' => 0,
			'done'    => false,
		);
	}

	/**
	 * Delete stale rows.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		$t                = $this->db->table( 'nfields_count_cache' );
		$expired          = $this->db->execute( "DELETE FROM {$t} WHERE expires <= ?", array( gmdate( 'Y-m-d H:i:s' ) ) );
		$state['deleted'] = absint( $state['deleted'] ) + $expired;
		$state['done']    = true;
		return $state;
	}
}
