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
		$json = wp_json_encode( self::document( $group ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			return false;
		}
		return false !== file_put_contents( $this->file( $key ), $json . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Write every stored collection.
	 *
	 * @return int Files written.
	 */
	public function exportAll(): int {
		$n = 0;
		foreach ( $this->repository->all() as $group ) {
			$n += $this->write( $group ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Read changed files back into the database. A new file is added; a file whose collection differs replaces it.
	 * Invalid files are skipped and reported.
	 *
	 * @return array{imported:string[],errors:string[]}
	 */
	public function import(): array {
		$result = array(
			'imported' => array(),
			'errors'   => array(),
		);
		foreach ( glob( $this->dir() . '/group_*.json' ) ?: array() as $path ) {
			$data  = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$group = is_array( $data ) && is_array( $data['collections'][0] ?? null ) ? $data['collections'][0] : null;
			$name  = basename( $path );
			if ( null === $group || ! isset( $group['key'] ) || basename( $path, '.json' ) !== $group['key'] ) {
				$result['errors'][] = $name;
				continue;
			}
			$current = $this->repository->get( (string) $group['key'] );
			if ( null !== $current && json_decode( (string) wp_json_encode( self::document( $current ) ), true ) == $data ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Same content, any key order.
				continue;
			}
			$clean = ( new CollectionSanitizer() )->sanitize( $group, (string) $group['key'] );
			if ( $clean instanceof \WP_Error ) {
				$result['errors'][] = $name;
				continue;
			}
			$this->repository->save( $clean, false );
			$result['imported'][] = (string) $clean['key'];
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
		$out  = $this->exportAll();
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
