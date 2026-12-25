<?php
/**
 * Last-good copy of the active definitions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Definitions;

defined( 'ABSPATH' ) || exit;

/**
 * Every successful read of the active definitions leaves a copy behind, in the object cache and in a PHP file under
 * `uploads/nf/` (one per site). When the backend cannot be reached, registration uses that copy. The file starts with
 * `<?php exit; ?>`, so a web server that executes it prints nothing, and the directory gets an `index.php` and an
 * `.htaccess` that denies access.
 */
final class DefinitionSnapshot {

	/**
	 * Object cache key.
	 */
	private const CACHE_KEY = 'snapshot';

	/**
	 * First line of the file.
	 */
	private const GUARD = "<?php exit; ?>\n";

	/**
	 * Keep a copy of the active definitions, written only when it changed.
	 *
	 * @param array<string,array<string,array<string,mixed>>> $active By kind, then key: settings.
	 * @return void
	 */
	public static function save( array $active ): void {
		$json = wp_json_encode( $active );
		if ( ! is_string( $json ) ) {
			return;
		}
		$hash = md5( $json );
		if ( wp_using_ext_object_cache() && wp_cache_get( self::CACHE_KEY . ':hash', DefinitionReader::GROUP ) === $hash ) {
			return;
		}
		wp_cache_set( self::CACHE_KEY, $active, DefinitionReader::GROUP, DAY_IN_SECONDS );
		$path = self::path();
		if ( '' === $path ) {
			return;
		}
		$body = self::GUARD . $json;
		if ( is_readable( $path ) && file_get_contents( $path ) === $body ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			wp_cache_set( self::CACHE_KEY . ':hash', $hash, DefinitionReader::GROUP, DAY_IN_SECONDS );
			return;
		}
		if ( ! self::prepareDirectory( dirname( $path ) ) ) {
			return;
		}
		$tmp = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return;
		}
		if ( rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			wp_cache_set( self::CACHE_KEY . ':hash', $hash, DefinitionReader::GROUP, DAY_IN_SECONDS );
		} else {
			wp_delete_file( $tmp );
		}
	}

	/**
	 * The last copy, or null when there is none.
	 *
	 * @return array<string,array<string,array<string,mixed>>>|null
	 */
	public static function load(): ?array {
		$hit = wp_cache_get( self::CACHE_KEY, DefinitionReader::GROUP );
		if ( is_array( $hit ) ) {
			return $hit;
		}
		$path = self::path();
		if ( '' === $path || ! is_readable( $path ) ) {
			return null;
		}
		$body = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $body ) || ! str_starts_with( $body, self::GUARD ) ) {
			return null;
		}
		$data = json_decode( substr( $body, strlen( self::GUARD ) ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Delete the copy of the current site.
	 *
	 * @return void
	 */
	public static function delete(): void {
		wp_cache_delete( self::CACHE_KEY, DefinitionReader::GROUP );
		wp_cache_delete( self::CACHE_KEY . ':hash', DefinitionReader::GROUP );
		$path = self::path();
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * File of the current site; empty when uploads are unavailable.
	 *
	 * @return string
	 */
	public static function path(): string {
		$uploads = wp_upload_dir( null, false );
		$base    = is_array( $uploads ) ? (string) ( $uploads['basedir'] ?? '' ) : '';
		if ( '' === $base ) {
			return '';
		}
		return $base . '/nf/definitions-' . absint( get_current_blog_id() ) . '.php';
	}

	/**
	 * Create the directory with the files that keep it private.
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	private static function prepareDirectory( string $dir ): bool {
		if ( ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || ! is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return false;
		}
		if ( ! is_file( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! is_file( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return true;
	}
}
