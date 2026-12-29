<?php
/**
 * Prints the plugins the wp-env compatibility run installs, as JSON: `php tests/compat/bin/runnable.php SEO "Search and filtering"`.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/PluginManifest.php';

$areas = array_slice( $argv, 1 );
echo wp_json_encode_compat( NFields\Tests\Compat\PluginManifest::runnable( $areas ) ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

/**
 * Plain JSON encoding (WordPress is not loaded here).
 *
 * @param array<string, string> $data Data.
 */
function wp_json_encode_compat( array $data ): string {
	return (string) json_encode( $data, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}
