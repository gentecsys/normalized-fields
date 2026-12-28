<?php
/**
 * Uninstall. Never drops field data; removes NF's own options, scheduled events and the capabilities it granted to
 * roles, on every site of a network.
 *
 * @package NF
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/PostTypes/PostTypeCaps.php';

$nf_uninstall = static function (): void {
	global $wpdb;
	$options = array(
		'nf_version',
		'nf_db_version',
		'nf_upgrade_lock',
		'nf_upgrade_failed',
		'nf_compat_disabled_adapters',
		'nf_needs_resync',
		'nf_count_cleanup_at',
		'nf_menu_items_hold',
		'nf_offtype_fields',
		'nf_array_fields',
		'nf_empty_series_fields',
		'nf_borrowed_fields',
		'nf_definitions_snapshot', // A copy for outages; the definitions themselves stay.
		'nf_code_registered', // Which definitions moved to theme code; that code checks for an existing registration itself.
		'nf_code_snapshots',
		'nf_import_unresolved',
		'nf_ai_log',
	);
	array_map( 'delete_option', $options );
	// Counters, job records, and the progress and replaced values of AI bulk fill runs.
	foreach ( array( 'nf_counts_ready_', 'nf_job_', 'nf_ai_bulk_', 'nf_ai_undo_' ) as $prefix ) {
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		array_map( 'delete_option', $names );
	}
	foreach ( array( 'nf_run_job', 'nf_mirror_drift_check', 'nf_reconcile_check', 'nf_outbox_replay' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
	// Roles keep no capabilities for post types that are gone with the plugin.
	\NF\PostTypes\PostTypeCaps::revokeAll();
};

if ( is_multisite() ) {
	$nf_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $nf_sites as $nf_site ) {
		switch_to_blog( (int) $nf_site );
		$nf_uninstall();
		restore_current_blog();
	}
} else {
	$nf_uninstall();
}
