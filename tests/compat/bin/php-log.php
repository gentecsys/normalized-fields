<?php
/**
 * Prints the WordPress debug log (run with `wp eval-file`).
 *
 * @package NormalizedFields
 */

$nf_log = WP_CONTENT_DIR . '/debug.log';
if ( file_exists( $nf_log ) ) {
	echo file_get_contents( $nf_log ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
}
