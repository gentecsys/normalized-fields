<?php
/**
 * WP-CLI: wp nfields pivot.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Pivot;

use NFields\Install\Upgrader;
use NFields\Migration\AcfSource;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Pivot set and slot maintenance from the command line (a trusted context).
 */
final class PivotCommand {

	/**
	 * Create pivot sets for post types with NF fields and assign slots to eligible fields.
	 *
	 * Existing slots never move. A set that got new slots is rebuilt from the typed tables.
	 *
	 * ## OPTIONS
	 *
	 * [--rebuild]
	 * : Also rebuild sets that got no new slots (use after an interrupted sync; new slots stay hidden from queries until their rebuild finishes).
	 *
	 * [--dry-run]
	 * : Print the sets and slots that would be assigned; write nothing.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function sync( array $args, array $assoc ): void {
		unset( $args );
		$dry = isset( $assoc['dry-run'] );
		if ( ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind; run wp nfields upgrade first.' );
		}
		$source = new AcfSource();
		if ( ! $source->available() ) {
			\WP_CLI::error( 'ACF (or Secure Custom Fields) is not active.' );
		}
		$by_type = SlotAssigner::fieldsByTarget( $source->groups() );
		$assign  = new SlotAssigner( new Pivot( Plugin::db(), Plugin::fields(), Plugin::store() ), Plugin::fields() );
		$changed = 0;
		foreach ( $by_type as $target => $fields ) {
			$label = rtrim( (string) $target, ':' );
			try {
				$res = $assign->assign( (string) $target, $fields, $dry );
			} catch ( \InvalidArgumentException $e ) {
				\WP_CLI::warning( sprintf( '%s: %s', $label, $e->getMessage() ) );
				continue;
			}
			if ( $res['created'] ) {
				\WP_CLI::log( sprintf( '%s: new query table%s', $label, $dry ? ' (dry run)' : '' ) );
			}
			foreach ( $res['assigned'] as $key => $slot ) {
				\WP_CLI::log( sprintf( '%s: %s => %s%s', $label, $key, $slot, $dry ? ' (dry run)' : '' ) );
			}
			foreach ( $res['skipped'] as $key ) {
				\WP_CLI::warning( sprintf( '%s: no free slot for %s; it stays on the typed-table probe path.', $label, $key ) );
			}
			foreach ( $res['rows'] as $key => $slot ) {
				\WP_CLI::log( sprintf( '%s: %s => row %s%s', $label, $key, $slot, $dry ? ' (dry run)' : '' ) );
			}
			foreach ( $res['rows_skipped'] as $key ) {
				\WP_CLI::warning( sprintf( '%s: no free row slot for %s; whereRow() cannot use it.', $label, $key ) );
			}
			if ( ! $dry && ( $res['created'] || array() !== $res['assigned'] || array() !== $res['rows'] || isset( $assoc['rebuild'] ) ) && null !== $res['pivot_id'] ) {
				++$changed;
				$this->rebuild( $res['pivot_id'] );
			}
		}
		\WP_CLI::success( $dry ? 'Dry run finished.' : sprintf( 'Synced %d pivot set(s).', $changed ) );
	}

	/**
	 * Start the rebuild job for a set and run it to the end.
	 *
	 * @param int $pivot_id Pivot set id.
	 * @return void
	 */
	private function rebuild( int $pivot_id ): void {
		$runner = Plugin::jobs();
		$id     = $runner->start( 'pivot_rebuild', array( 'pivot_id' => $pivot_id ) );
		if ( '' === $id ) {
			\WP_CLI::warning( "Could not start the rebuild for set {$pivot_id}." );
			return;
		}
		$status = 'queued';
		for ( $i = 0; 'queued' === $status && $i < 10000; $i++ ) {
			$status = $runner->run( $id );
		}
		if ( 'done' !== $status ) {
			\WP_CLI::warning( "Rebuild of set {$pivot_id} ended as {$status}." );
		}
	}
}
