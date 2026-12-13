<?php
/**
 * Optional JSON sync for database-held collections.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors each database-held collection to `<key>.json` in a folder (NF JSON, one collection per file) and reads
 * changed files back. Off by default (option `nf_json_sync`). Files are read back only from a trusted context: an
 * administrator in wp-admin, or WP-CLI. Never on a visitor, REST or cron request.
 */
final class JsonSync {

	/**
	 * Option that turns the sync on (`1`) or off.
	 */
	public const OPTION = 'nf_json_sync';

	/**
	 * Schema version written into each file.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Option with the hash of each file as last synced.
	 */
	public const HASHES = 'nf_json_sync_hashes';

	/**
	 * Largest file read back, in bytes.
	 */
	public const MAX_BYTES = 1048576;

	/**
	 * Create the sync.
	 *
	 * @param CollectionRepository $repository Database store.
	 */
	public function __construct( private readonly CollectionRepository $repository ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nf/collections/saved', array( $this, 'onSaved' ) );
		add_action( 'nf/collections/deleted', array( $this, 'onDeleted' ) );
		add_action( 'admin_init', array( $this, 'maybeImport' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nf collections sync', array( $this, 'cli' ) );
		}
	}

	/**
	 * Whether the sync is on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return '1' === (string) get_option( self::OPTION, '0' );
	}

	/**
	 * The folder holding the files.
	 *
	 * @return string Absolute path without a trailing slash.
	 */
	public function dir(): string {
		/**
		 * Folder for collection JSON files. Defaults to `nf-json` in the active theme.
		 *
		 * @param string $dir Absolute path.
		 */
		$dir = (string) apply_filters( 'nf/collections/json_dir', trailingslashit( get_stylesheet_directory() ) . 'nf-json' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return untrailingslashit( $dir );
	}

	/**
	 * Write a collection's file after a save.
	 *
	 * @param mixed $group Stored collection.
	 * @return void
	 */
	public function onSaved( mixed $group ): void {
		if ( $this->enabled() && is_array( $group ) ) {
			$this->write( $group );
		}
	}

	/**
	 * Remove a collection's file after a delete.
	 *
	 * @param mixed $key Collection key.
	 * @return void
	 */
	public function onDeleted( mixed $key ): void {
		if ( $this->enabled() && is_string( $key ) && $this->validKey( $key ) ) {
			$file = $this->file( $key );
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
			$this->remember( $key, null );
		}
	}

	/**
	 * Write one collection to its file.
	 *
	 * @param array<string,mixed> $group Collection with a `key`.
	 * @return bool Whether the file was written.
	 */
	public function write( array $group ): bool {
		$key = (string) ( $group['key'] ?? '' );
		if ( ! $this->validKey( $key ) ) {
			return false;
		}
		$dir = $this->dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$content = self::content( $group );
		if ( '' === $content || false === file_put_contents( $this->file( $key ), $content, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return false;
		}
		$this->remember( $key, md5( $content ) );
		return true;
	}

	/**
	 * File content for a collection.
	 *
	 * @param array<string,mixed> $group Collection.
	 * @return string Empty when it cannot be encoded.
	 */
	public static function content( array $group ): string {
		$json = wp_json_encode( self::document( $group ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return false === $json ? '' : $json . "\n";
	}

	/**
	 * Hash of the content last written or read for each key.
	 *
	 * @return array<string,string>
	 */
	private function hashes(): array {
		$stored = get_option( self::HASHES, array() );
		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * Remember the synced hash of a key; null forgets it.
	 *
	 * @param string      $key  Collection key.
	 * @param string|null $hash Hash.
	 * @return void
	 */
	private function remember( string $key, ?string $hash ): void {
		$all = $this->hashes();
		if ( null === $hash ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $hash;
		}
		update_option( self::HASHES, $all, false );
	}

	/**
	 * Write every stored collection. With `$onlyClean`, a collection whose file is a conflict or an unread edit is left alone.
	 *
	 * @param bool $onlyClean Skip files that differ from what was last synced.
	 * @return int Files written.
	 */
	public function exportAll( bool $onlyClean = false ): int {
		$n      = 0;
		$hashes = $this->hashes();
		foreach ( $this->repository->all() as $key => $group ) {
			$file = $this->file( (string) $key );
			if ( $onlyClean && is_file( $file ) && md5( (string) file_get_contents( $file ) ) !== ( $hashes[ $key ] ?? null ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				continue;
			}
			$n += $this->write( $group ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Read changed files back into the database. Only a file that differs from what was last synced counts as an edit.
	 * When the database also changed since, the file is reported as a conflict and left alone; so is a file for a
	 * collection that exists with other content and has never been synced. Invalid files are reported too.
	 *
	 * @return array{imported:string[],errors:string[]}
	 */
	public function import(): array {
		$result = array(
			'imported' => array(),
			'errors'   => array(),
		);
		if ( ! is_dir( $this->dir() ) ) {
			return $result;
		}
		$hashes = $this->hashes();
		$names  = scandir( $this->dir() );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( 1 !== preg_match( '/^(group_[a-z0-9_]{1,60})\.json$/', $name, $m ) ) {
				continue;
			}
			$key  = $m[1];
			$path = $this->dir() . '/' . $name;
			$size = is_file( $path ) ? filesize( $path ) : false;
			if ( false === $size || $size > self::MAX_BYTES ) {
				$result['errors'][] = $name;
				continue;
			}
			$raw  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$hash = md5( $raw );
			if ( ( $hashes[ $key ] ?? null ) === $hash ) {
				continue;
			}
			$data    = json_decode( $raw, true );
			$group   = is_array( $data ) && is_array( $data['collections'][0] ?? null ) ? $data['collections'][0] : null;
			$current = $this->repository->get( $key );
			if ( null !== $current ) {
				$db = md5( self::content( $current ) );
				if ( $db === $hash ) {
					$this->remember( $key, $hash );
					continue;
				}
				if ( $db !== ( $hashes[ $key ] ?? null ) ) {
					$result['errors'][] = $name; // Conflict: the database changed too.
					continue;
				}
			}
			$clean = null !== $group && ( $group['key'] ?? null ) === $key ? ( new CollectionSanitizer() )->sanitize( $group, $key ) : null;
			if ( ! is_array( $clean ) ) {
				$result['errors'][] = $name;
				continue;
			}
			$this->repository->save( $clean, false );
			$this->write( $clean ); // Sanitised form back to the file; remembers its hash.
			$result['imported'][] = $key;
		}
		return $result;
	}

	/**
	 * Import on an administrator's admin request.
	 *
	 * @return void
	 */
	public function maybeImport(): void {
		if ( $this->enabled() && ! wp_doing_ajax() && ! wp_doing_cron() && current_user_can( 'manage_options' ) ) {
			$this->import();
		}
	}

	/**
	 * Export database collections to files, then read changed files back.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nf collections sync
	 *
	 * @return void
	 */
	public function cli(): void {
		if ( ! $this->enabled() ) {
			\WP_CLI::error( 'JSON sync is off. Set the nf_json_sync option to 1.' );
		}
		$read = $this->import();
		$out  = $this->exportAll( true );
		\WP_CLI::success( sprintf( 'Read %d, wrote %d, skipped %d.', count( $read['imported'] ), $out, count( $read['errors'] ) ) );
	}

	/**
	 * NF JSON document for one collection.
	 *
	 * @param array<string,mixed> $group Collection.
	 * @return array<string,mixed>
	 */
	public static function document( array $group ): array {
		unset( $group['nf_source'] );
		return array(
			'nf_schema_version' => self::SCHEMA_VERSION,
			'collections'       => array( $group ),
		);
	}

	/**
	 * Path of a collection's file.
	 *
	 * @param string $key Valid collection key.
	 * @return string
	 */
	private function file( string $key ): string {
		return $this->dir() . '/' . $key . '.json';
	}

	/**
	 * Whether a key is safe as a file name.
	 *
	 * @param string $key Collection key.
	 * @return bool
	 */
	private function validKey( string $key ): bool {
		return 1 === preg_match( '/^group_[a-z0-9_]{1,60}$/', $key );
	}
}
