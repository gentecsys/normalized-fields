<?php
/**
 * Copies the probe mu-plugin into place, or removes it with the argument `remove` (run with `wp eval-file`).
 *
 * @package NormalizedFields
 */

global $args;
$nf_dir  = WP_CONTENT_DIR . '/mu-plugins';
$nf_file = $nf_dir . '/nf-compat-probe.php';
if ( isset( $args[0] ) && 'remove' === $args[0] ) {
	if ( file_exists( $nf_file ) ) {
		unlink( $nf_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
	return;
}
if ( ! is_dir( $nf_dir ) ) {
	mkdir( $nf_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
}
copy( WP_PLUGIN_DIR . '/normalized-fields/tests/compat/mu-plugins/nf-compat-probe.php', $nf_file );
