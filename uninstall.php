<?php
/**
 * Uninstall. Never drops field data; removes NF's own options and the capabilities it granted to roles.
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

// The definitions table is NF's own configuration, not field data. The options of earlier versions are normally gone already.
foreach ( array( 'nf_collections', 'nf_post_types', 'nf_post_types_compiled', 'nf_post_types_flush', 'nf_taxonomies', 'nf_taxonomies_compiled', 'nf_taxonomies_flush', 'nf_options_pages' ) as $nf_option ) {
	delete_option( $nf_option );
}
$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS `' . $GLOBALS['wpdb']->prefix . 'nf_definitions`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

// Roles keep no capabilities for post types that are gone with the plugin.
require_once __DIR__ . '/src/PostTypes/PostTypeCaps.php';
\NF\PostTypes\PostTypeCaps::revokeAll();
