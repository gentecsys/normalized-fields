<?php
/**
 * Prints the WordPress debug log (run with `wp eval-file`).
 *
 * @package NormalizedFields
 */

$nfields_log = WP_CONTENT_DIR . '/debug.log';
if ( file_exists( $nfields_log ) ) {
	echo file_get_contents( $nfields_log ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
}
