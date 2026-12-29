<?php
/**
 * WP-CLI: wp nfields meta-backup (WP 4.4c3).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * List, restore or delete the core meta rows moved out when a collection went standalone.
 */
final class MetaBackupCommand {

	/**
	 * Constructor (WP-CLI builds it with no arguments).
	 *
	 * @param MetaBackup $backup The backup.
	 */
	public function __construct( private MetaBackup $backup = new MetaBackup() ) {}

	/**
	 * List the backups, put one back, or delete one.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list (default), restore or delete.
	 *
	 * [<collection>]
	 * : Collection (field group) key, for restore and delete.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields meta-backup
	 *     wp nfields meta-backup restore group_5f1a2b
	 *     wp nfields meta-backup delete group_5f1a2b
	 *
	 * @param string[]                  $args  Positional arguments.
	 * @param array<string,string|bool> $assoc Options.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc ): void {
		unset( $assoc );
		$action     = $args[0] ?? 'list';
		$collection = $args[1] ?? '';
		if ( 'list' === $action ) {
			foreach ( $this->backup->lists() as $row ) {
				\WP_CLI::log( sprintf( '%s  %d row(s)  taken %s by user %d', $row['collection'], $row['rows'], $row['taken'], $row['taken_by'] ) );
			}
			return;
		}
		if ( ! in_array( $action, array( 'restore', 'delete' ), true ) || '' === $collection ) {
			\WP_CLI::error( 'Usage: wp nfields meta-backup [list] | restore <collection> | delete <collection>.' );
		}
		if ( 'delete' === $action ) {
			\WP_CLI::success( sprintf( 'Deleted %d backed-up row(s).', $this->backup->purge( $collection ) ) );
			return;
		}
		$report = $this->backup->restore( $collection );
		if ( null === $report ) {
			\WP_CLI::error( 'The NF schema is behind. Run wp nfields upgrade first.' );
		}
		foreach ( $report['skipped'] as $row ) {
			\WP_CLI::warning( sprintf( 'Skipped %s of object %d (type %d): %s.', $row['meta_key'], $row['object_id'], $row['object_type'], 'has_value' === $row['reason'] ? 'the key has a value again' : $row['reason'] ) );
		}
		\WP_CLI::success( sprintf( 'Restored %d row(s), skipped %d.', $report['restored'], count( $report['skipped'] ) ) );
	}
}
