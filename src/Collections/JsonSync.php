<?php
/**
 * Optional JSON sync for database-held collections.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors each database-held collection to `<key>.json` in a folder (NF JSON, one collection per file) and reads
 * changed files back. Off by default (option `nfields_json_sync`). Files are read back only from a trusted context: an
 * administrator in wp-admin, or WP-CLI. Never on a visitor, REST or cron request.
 */
final class JsonSync {

	/**
	 * Option that turns the sync on (`1`) or off.
	 */
	public const OPTION = 'nfields_json_sync';

	/**
	 * Schema version written into each file.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Option with the hash of each file as last synced.
	 */
	public const HASHES = 'nfields_json_sync_hashes';

	/**
	 * Largest file read back, in bytes.
	 */
	public const MAX_BYTES = 1048576;

	/**
	 * Option with the files held back for confirmation: key => `{reason, hash, fields}`.
	 */
	public const PENDING = 'nfields_json_sync_pending';

	/**
	 * Admin-post action that accepts or discards a held-back file.
	 */
	public const RESOLVE_ACTION = 'nfields_json_sync_resolve';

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
		add_action( 'nfields/collections/saved', array( $this, 'onSaved' ) );
		add_action( 'nfields/collections/deleted', array( $this, 'onDeleted' ) );
		add_action( 'admin_init', array( $this, 'maybeImport' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_' . self::RESOLVE_ACTION, array( $this, 'handleResolve' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nfields collections sync', array( $this, 'cli' ) );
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
		 * Folder for collection JSON files. Defaults to `nfields-json` in the active theme.
		 *
		 * @param string $dir Absolute path.
		 */
		$dir = (string) apply_filters( 'nfields/collections/json_dir', trailingslashit( get_stylesheet_directory() ) . 'nfields-json' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
	 * @return array{imported:string[],errors:string[],pending:string[]}
	 */
	public function import(): array {
		$result = array(
			'imported' => array(),
			'errors'   => array(),
			'pending'  => array(),
		);
		$check  = new ChangeCheck( $this->repository );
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
				if ( ( $hashes[ $key ] ?? null ) !== $db ) {
					$result['errors'][] = $name; // Conflict: the database changed too.
					continue;
				}
			}
			$clean = null !== $group && ( $group['key'] ?? null ) === $key ? ( new CollectionSanitizer() )->sanitize( $group, $key ) : null;
			if ( ! is_array( $clean ) ) {
				$result['errors'][] = $name;
				continue;
			}
			// A key used by another collection, or a type change that removes saved values, is never applied silently.
			$held = $this->hold( $check, $clean, $current, $hash );
			if ( null !== $held ) {
				$this->setPending( $key, $held );
				$result['pending'][] = $key;
				continue;
			}
			if ( ! $this->repository->save( $clean, false ) ) {
				$result['errors'][] = $name; // Not stored: leave the values and the file alone.
				continue;
			}
			$this->setPending( $key, null );
			$check->apply( $clean, $current );
			$this->write( $clean ); // Sanitised form back to the file; remembers its hash.
			$result['imported'][] = $key;
		}
		return $result;
	}

	/**
	 * The reason a file cannot be imported without confirmation, or null when it can.
	 *
	 * @param ChangeCheck              $check   Checker.
	 * @param array<string,mixed>      $clean   Sanitised collection from the file.
	 * @param array<string,mixed>|null $current Stored collection.
	 * @param string                   $hash    Hash of the file.
	 * @return array{reason:string,hash:string,fields:array<int,array{key:string,label:string,values:int,flag?:bool}>}|null
	 */
	private function hold( ChangeCheck $check, array $clean, ?array $current, string $hash ): ?array {
		if ( $check->keyTaken( $clean ) ) {
			return array(
				'reason' => 'key',
				'hash'   => $hash,
				'fields' => array(),
			);
		}
		$fields = array();
		foreach ( $check->lossy( $clean, $current ) as $field_key => $c ) {
			$fields[] = array(
				'key'    => (string) $field_key,
				'label'  => $c['label'],
				'values' => $c['values'],
				'flag'   => $c['flag'],
			);
		}
		return array() === $fields ? null : array(
			'reason' => 'type',
			'hash'   => $hash,
			'fields' => $fields,
		);
	}

	/**
	 * Files held back for confirmation.
	 *
	 * @return array<string,array{reason:string,hash:string,fields:array<int,array{key:string,label:string,values:int,flag?:bool}>}>
	 */
	public function pending(): array {
		$stored = get_option( self::PENDING, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Record or forget a held-back file.
	 *
	 * @param string                   $key  Collection key.
	 * @param array<string,mixed>|null $held Entry; null forgets it.
	 * @return void
	 */
	private function setPending( string $key, ?array $held ): void {
		$all = $this->pending();
		if ( null === $held ) {
			if ( ! isset( $all[ $key ] ) ) {
				return;
			}
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $held;
		}
		update_option( self::PENDING, $all, false );
	}

	/**
	 * Accept or discard a held-back file. Accepting a file with a key clash is refused; a type change goes ahead,
	 * removing the values of the changed fields (or all but the first of each list when a field only stops allowing
	 * several), as the collection editor does after its confirmation.
	 *
	 * @param string $key    Collection key.
	 * @param bool   $accept True to apply the file; false to write the database version back over it.
	 * @return bool Whether it was resolved.
	 */
	public function resolve( string $key, bool $accept ): bool {
		$held = $this->pending()[ $key ] ?? null;
		if ( null === $held || ! $this->validKey( $key ) ) {
			return false;
		}
		$current = $this->repository->get( $key );
		if ( $accept ) {
			$path = $this->file( $key );
			$raw  = is_file( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = json_decode( $raw, true );
			$grp  = is_array( $data ) && is_array( $data['collections'][0] ?? null ) ? $data['collections'][0] : null;
			$new  = null !== $grp && ( $grp['key'] ?? null ) === $key ? ( new CollectionSanitizer() )->sanitize( $grp, $key ) : null;
			$chk  = new ChangeCheck( $this->repository );
			if ( ! is_array( $new ) || md5( $raw ) !== $held['hash'] || $chk->keyTaken( $new ) ) {
				return false; // The file changed since, or the key is still taken: leave it held.
			}
			$again = $this->hold( $chk, $new, $current, $held['hash'] );
			if ( null !== $again && 'type' === $again['reason'] && $again['fields'] !== $held['fields'] ) {
				$this->setPending( $key, $again ); // What would be removed differs from what was shown: confirm again.
				return false;
			}
			if ( ! $this->repository->save( $new, false ) ) {
				return false; // Not stored: the values stay and the file stays held.
			}
			$chk->apply( $new, $current );
			$this->write( $new );
		} elseif ( null !== $current ) {
			$this->write( $current );
		} else {
			$file = $this->file( $key );
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
			$this->remember( $key, null );
		}
		$this->setPending( $key, null );
		return true;
	}

	/**
	 * Admin notice listing the files that wait for confirmation, with accept and discard buttons.
	 *
	 * @return void
	 */
	public function notice(): void {
		$pending = $this->pending();
		if ( array() === $pending || ! $this->enabled() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Collection files need your confirmation.', 'normalized-fields' ) . '</strong></p>';
		foreach ( $pending as $key => $held ) {
			echo '<p>';
			if ( 'key' === $held['reason'] ) {
				printf(
					/* translators: %s: file name. */
					esc_html__( '%s uses a field key that another collection already has. Change the key in the file, or discard the file.', 'normalized-fields' ),
					'<code>' . esc_html( $key ) . '.json</code>'
				);
			} else {
				$list = array(
					'type' => array(),
					'flag' => array(),
				);
				foreach ( $held['fields'] as $f ) {
					$list[ empty( $f['flag'] ) ? 'type' : 'flag' ][] = sprintf(
						/* translators: 1: field label, 2: number of saved values. */
						_n( '%1$s (%2$d saved value)', '%1$s (%2$d saved values)', $f['values'], 'normalized-fields' ),
						$f['label'],
						$f['values']
					);
				}
				$file = '<code>' . esc_html( $key ) . '.json</code>';
				if ( array() !== $list['type'] ) {
					printf(
						/* translators: 1: file name, 2: list of fields. */
						esc_html__( '%1$s changes the type of fields that hold values, which removes them: %2$s.', 'normalized-fields' ),
						$file, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
						esc_html( implode( ', ', $list['type'] ) )
					);
					echo ' ';
				}
				if ( array() !== $list['flag'] ) {
					printf(
						/* translators: 1: file name, 2: list of fields. */
						esc_html__( '%1$s stops fields from allowing several values, which keeps only the first of each list: %2$s.', 'normalized-fields' ),
						$file, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
						esc_html( implode( ', ', $list['flag'] ) )
					);
				}
			}
			echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:1em">';
			wp_nonce_field( self::RESOLVE_ACTION . $key );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::RESOLVE_ACTION ) . '" /><input type="hidden" name="key" value="' . esc_attr( (string) $key ) . '" />';
			if ( 'type' === $held['reason'] ) {
				$only_flag = array() === array_filter( $held['fields'], static fn( array $f ): bool => empty( $f['flag'] ) );
				echo '<button type="submit" name="decision" value="accept" class="button button-primary">' . ( $only_flag ? esc_html__( 'Apply the file and keep the first values', 'normalized-fields' ) : esc_html__( 'Apply the file and remove the values', 'normalized-fields' ) ) . '</button> ';
			}
			echo '<button type="submit" name="decision" value="discard" class="button">' . esc_html__( 'Discard the file', 'normalized-fields' ) . '</button></form>';
		}
		echo '</div>';
	}

	/**
	 * Handle the notice's form.
	 *
	 * @return void
	 */
	public function handleResolve(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'normalized-fields' ), '', array( 'response' => 403 ) );
		}
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['key'] ) ) : '';
		check_admin_referer( self::RESOLVE_ACTION . $key );
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( (string) $_POST['decision'] ) ) : '';
		if ( $this->enabled() && in_array( $decision, array( 'accept', 'discard' ), true ) ) {
			$this->resolve( $key, 'accept' === $decision );
		}
		wp_safe_redirect( wp_get_referer() ? (string) wp_get_referer() : admin_url() );
		exit;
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
	 *     wp nfields collections sync
	 *     wp nfields collections sync --accept=group_events
	 *     wp nfields collections sync --discard=group_events
	 *
	 * ## OPTIONS
	 *
	 * [--accept=<key>]
	 * : Apply a file held back for confirmation, removing the values of fields whose type changed.
	 *
	 * [--discard=<key>]
	 * : Drop a file held back for confirmation and write the database version over it.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function cli( array $args = array(), array $assoc = array() ): void {
		if ( ! $this->enabled() ) {
			\WP_CLI::error( 'JSON sync is off. Set the nfields_json_sync option to 1.' );
		}
		foreach ( array( 'accept', 'discard' ) as $verb ) {
			if ( isset( $assoc[ $verb ] ) ) {
				if ( ! $this->resolve( sanitize_text_field( (string) $assoc[ $verb ] ), 'accept' === $verb ) ) {
					\WP_CLI::error( 'Nothing to resolve for that key, the file changed since, or its field key is still taken.' );
				}
				\WP_CLI::success( 'Done.' );
				return;
			}
		}
		$read = $this->import();
		$out  = $this->exportAll( true );
		\WP_CLI::success( sprintf( 'Read %d, wrote %d, skipped %d, waiting for confirmation %d (accept with `wp nfields collections sync --accept=<key>`, discard with `--discard=<key>`).', count( $read['imported'] ), $out, count( $read['errors'] ), count( $read['pending'] ) ) );
	}

	/**
	 * NF JSON document for one collection.
	 *
	 * @param array<string,mixed> $group Collection.
	 * @return array<string,mixed>
	 */
	public static function document( array $group ): array {
		unset( $group['nfields_source'] );
		return array(
			'nfields_schema_version' => self::SCHEMA_VERSION,
			'collections'            => array( $group ),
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
