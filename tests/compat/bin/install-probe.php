<?php
/**
 * Copies the probe mu-plugin into place, or removes it with the argument `remove` (run with `wp eval-file`).
 *
 * @package NormalizedFields
 */

global $args;
$nfields_dir  = WP_CONTENT_DIR . '/mu-plugins';
$nfields_file = $nfields_dir . '/nfields-compat-probe.php';
if ( isset( $args[0] ) && 'remove' === $args[0] ) {
	if ( file_exists( $nfields_file ) ) {
		unlink( $nfields_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
	return;
}
if ( ! is_dir( $nfields_dir ) ) {
	mkdir( $nfields_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
}
copy( WP_PLUGIN_DIR . '/normalized-fields/tests/compat/mu-plugins/nfields-compat-probe.php', $nfields_file );
