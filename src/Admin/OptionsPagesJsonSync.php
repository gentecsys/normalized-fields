<?php
/**
 * Optional JSON sync for options pages stored in the database.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Collections\JsonSync;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors the stored options pages to `options-pages.json` in the collection JSON folder, and reads a changed file back.
 * On only while collection JSON sync is on. The file is read back only on an administrator's admin request or from WP-CLI,
 * never on a visitor, REST or cron request.
 */
final class OptionsPagesJsonSync {

	/**
	 * File name inside the JSON folder.
	 */
	public const FILE = 'options-pages.json';

	/**
	 * Option with the hash of the file as last synced.
	 */
	public const HASH = 'nfields_json_sync_options_pages_hash';

	/**
	 * Create the sync.
	 *
	 * @param OptionsPageRegistry $pages Page definitions.
	 * @param JsonSync            $sync  Collection sync: on/off switch and folder.
	 */
	public function __construct( private readonly OptionsPageRegistry $pages, private readonly JsonSync $sync ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nfields/options_pages/saved', array( $this, 'onSaved' ) );
		add_action( 'admin_init', array( $this, 'maybeImport' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nfields options-pages sync', array( $this, 'cli' ) );
		}
	}

	/**
	 * Write the file after the pages changed.
	 *
	 * @return void
	 */
	public function onSaved(): void {
		if ( $this->sync->enabled() ) {
			$this->write();
		}
	}

	/**
	 * Import on an administrator's admin request.
	 *
	 * @return void
	 */
	public function maybeImport(): void {
		if ( $this->sync->enabled() && ! wp_doing_ajax() && ! wp_doing_cron() && current_user_can( 'manage_options' ) ) {
			$this->import();
		}
	}

	/**
	 * Path of the file.
	 *
	 * @return string
	 */
	public function file(): string {
		return $this->sync->dir() . '/' . self::FILE;
	}

	/**
	 * File content for the stored pages.
	 *
	 * @param array<string,array<string,mixed>> $stored Pages by slug.
	 * @return string Empty when it cannot be encoded.
	 */
	public static function content( array $stored ): string {
		$pages = array();
		foreach ( $stored as $page ) {
			$pages[] = array_diff_key( $page, array( 'source' => 1 ) );
		}
		$json = wp_json_encode(
			array(
				'nfields_schema_version' => JsonSync::SCHEMA_VERSION,
				'options_pages'          => $pages,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		return false === $json ? '' : $json . "\n";
	}

	/**
	 * Write the file. With no stored page, an existing file is removed.
	 *
	 * @return bool Whether the state on disk matches the database afterwards.
	 */
	public function write(): bool {
		$stored = $this->pages->stored();
		$file   = $this->file();
		if ( array() === $stored ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
			delete_option( self::HASH );
			return true;
		}
		$dir = $this->sync->dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$content = self::content( $stored );
		if ( '' === $content || false === file_put_contents( $file, $content, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return false;
		}
		update_option( self::HASH, md5( $content ), false );
		return true;
	}

	/**
	 * Read the file back when it was edited. A file that matches what was last synced is not an edit. When the database
	 * changed since the last sync too, the file is a conflict and is left alone; so is a file with a page that is not valid.
	 *
	 * @return string One of `none`, `imported`, `conflict`, `error`.
	 */
	public function import(): string {
		$file = $this->file();
		if ( ! is_file( $file ) ) {
			return 'none';
		}
		$size = filesize( $file );
		if ( false === $size || $size > JsonSync::MAX_BYTES ) {
			return 'error';
		}
		$raw    = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$hash   = md5( $raw );
		$synced = (string) get_option( self::HASH, '' );
		if ( $hash === $synced ) {
			return 'none';
		}
		$stored = $this->pages->stored();
		$db     = md5( self::content( $stored ) );
		if ( $db === $hash ) {
			update_option( self::HASH, $hash, false );
			return 'none';
		}
		if ( array() !== $stored && $db !== $synced ) {
			return 'conflict';
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ! is_array( $data['options_pages'] ?? null ) ) {
			return 'error';
		}
		$result = $this->pages->replaceAll( array_values( $data['options_pages'] ) );
		if ( array() !== $result['errors'] ) {
			return 'error';
		}
		$this->write(); // The sanitised form goes back to the file and its hash is remembered.
		return 'imported';
	}

	/**
	 * Read an edited options-pages.json back, or write it from the stored pages.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields options-pages sync
	 *
	 * @return void
	 */
	public function cli(): void {
		if ( ! $this->sync->enabled() ) {
			\WP_CLI::error( 'JSON sync is off. Set the nfields_json_sync option to 1.' );
		}
		$state = $this->import();
		if ( 'conflict' === $state ) {
			\WP_CLI::error( 'The file and the database both changed. Nothing was written.' );
		}
		if ( 'error' === $state ) {
			\WP_CLI::error( 'The file is not valid. Nothing was read or written.' );
		}
		if ( 'none' === $state && ! $this->write() ) {
			\WP_CLI::error( 'The file could not be written.' );
		}
		\WP_CLI::success( sprintf( '%s %d options pages.', 'imported' === $state ? 'Read' : 'Wrote', count( $this->pages->stored() ) ) );
	}
}
