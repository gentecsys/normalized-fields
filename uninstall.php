<?php
/**
 * Uninstall. Never drops field data; only removes the version option.
 *
 * @package NF
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'nf_version' );
delete_option( 'nf_db_version' );
delete_option( 'nf_upgrade_lock' );
delete_option( 'nf_upgrade_failed' );
delete_option( 'nf_compat_disabled_adapters' );
delete_option( 'nf_needs_resync' );
delete_option( 'nf_count_cleanup_at' );
delete_option( 'nf_menu_items_hold' );
delete_option( 'nf_offtype_fields' );
delete_option( 'nf_array_fields' );
delete_option( 'nf_empty_series_fields' );
delete_option( 'nf_borrowed_fields' );
$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE %s", $GLOBALS['wpdb']->esc_like( 'nf_counts_ready_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
