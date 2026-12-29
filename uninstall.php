<?php
/**
 * Uninstall. Never drops field data; removes NF's own options, scheduled events and the capabilities it granted to
 * roles, on every site of a network.
 *
 * @package NF
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/PostTypes/PostTypeCaps.php';

$nfields_uninstall = static function (): void {
	global $wpdb;
	$options = array(
		'nfields_version',
		'nfields_db_version',
		'nfields_upgrade_lock',
		'nfields_upgrade_failed',
		'nfields_compat_disabled_adapters',
		'nfields_needs_resync',
		'nfields_count_cleanup_at',
		'nfields_menu_items_hold',
		'nfields_offtype_fields',
		'nfields_array_fields',
		'nfields_empty_series_fields',
		'nfields_borrowed_fields',
		'nfields_definitions_snapshot', // A copy for outages; the definitions themselves stay.
		'nfields_code_registered', // Which definitions moved to theme code; that code checks for an existing registration itself.
		'nfields_code_snapshots',
		'nfields_import_unresolved',
		'nfields_ai_log',
	);
	array_map( 'delete_option', $options );
	// Counters, job records, and the progress and replaced values of AI bulk fill runs.
	foreach ( array( 'nfields_counts_ready_', 'nfields_job_', 'nfields_ai_bulk_', 'nfields_ai_undo_' ) as $prefix ) {
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		array_map( 'delete_option', $names );
	}
	foreach ( array( 'nfields_run_job', 'nfields_mirror_drift_check', 'nfields_reconcile_check', 'nfields_outbox_replay' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
	// Roles keep no capabilities for post types that are gone with the plugin.
	\NFields\PostTypes\PostTypeCaps::revokeAll();
};

if ( is_multisite() ) {
	$nfields_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $nfields_sites as $nfields_site ) {
		switch_to_blog( (int) $nfields_site );
		$nfields_uninstall();
		restore_current_blog();
	}
} else {
	$nfields_uninstall();
}
