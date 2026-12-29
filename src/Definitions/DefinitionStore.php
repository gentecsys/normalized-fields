<?php
/**
 * Store for NF definitions (collections, post types, taxonomies, options pages).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use Closure;
use NFields\Backend\BackendInterface;
use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * One row per (kind, key) in `nfields_definitions`, reached only through the backend adapter. The settings array is stored
 * as JSON text and read back as the same array, including integer keys and nested maps.
 *
 * Every write replaces a version token, kept as the row (`meta`, `version`) of the same table, in the same transaction, so a cache can key on `version()`. While the
 * schema is behind nothing is read or written: reads are empty, writes return false and fire
 * `nfields/definitions/write_skipped`.
 */
class DefinitionStore {

	/**
	 * Kind and key of the row holding the version token. It is inactive and never listed.
	 */
	public const VERSION_KIND = 'meta';

	/**
	 * Key of the version row.
	 */
	public const VERSION_KEY = 'version';

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db      Backend.
	 * @param Closure|null     $current Returns whether the schema is current; defaults to Upgrader::isCurrent().
	 */
	public function __construct( private BackendInterface $db, private ?Closure $current = null ) {}

	/**
	 * Every definition of one kind, active or not.
	 *
	 * @param DefinitionKind $kind Kind.
	 * @return array<string,array{active:bool,settings:array<mixed>,updated:string,updated_by:int}> By key.
	 */
	public function all( DefinitionKind $kind ): array {
		if ( ! $this->isCurrent() ) {
			return array();
		}
		$rows = $this->db->select(
			'SELECT def_key, active, settings, updated, updated_by FROM ' . $this->db->table( 'nfields_definitions' ) . ' WHERE kind = ? ORDER BY def_key',
			array( $kind->value )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['def_key'] ] = $this->shape( $row );
		}
		return $out;
	}

	/**
	 * Every active definition of every kind, in one query.
	 *
	 * @return array<string,array<string,array{active:bool,settings:array<mixed>,updated:string,updated_by:int}>> By kind, then key.
	 */
	public function allActive(): array {
		$out = array();
		foreach ( DefinitionKind::cases() as $kind ) {
			$out[ $kind->value ] = array();
		}
		if ( ! $this->isCurrent() ) {
			return $out;
		}
		$rows = $this->db->select(
			'SELECT kind, def_key, active, settings, updated, updated_by FROM ' . $this->db->table( 'nfields_definitions' ) . ' WHERE active = 1 ORDER BY kind, def_key'
		);
		foreach ( $rows as $row ) {
			$kind = (string) $row['kind'];
			if ( isset( $out[ $kind ] ) ) {
				$out[ $kind ][ (string) $row['def_key'] ] = $this->shape( $row );
			}
		}
		return $out;
	}

	/**
	 * One definition.
	 *
	 * @param DefinitionKind $kind Kind.
	 * @param string         $key  Key.
	 * @return array{active:bool,settings:array<mixed>,updated:string,updated_by:int}|null
	 */
	public function get( DefinitionKind $kind, string $key ): ?array {
		if ( ! $this->isCurrent() ) {
			return null;
		}
		$rows = $this->db->select(
			'SELECT def_key, active, settings, updated, updated_by FROM ' . $this->db->table( 'nfields_definitions' ) . ' WHERE kind = ? AND def_key = ?',
			array( $kind->value, $key )
		);
		return isset( $rows[0] ) ? $this->shape( $rows[0] ) : null;
	}

	/**
	 * Insert or replace a definition.
	 *
	 * @param DefinitionKind $kind      Kind.
	 * @param string         $key       Key (up to 191 characters).
	 * @param array<mixed>   $settings  Settings.
	 * @param bool           $active    Whether the definition is active.
	 * @param int|null       $updatedBy User id; defaults to the current user.
	 * @return bool False when the write was skipped (schema behind, bad key) or failed.
	 */
	public function put( DefinitionKind $kind, string $key, array $settings, bool $active = true, ?int $updatedBy = null ): bool {
		if ( '' === $key || strlen( $key ) > 191 ) {
			return false;
		}
		if ( ! $this->isCurrent() ) {
			do_action( 'nfields/definitions/write_skipped', $kind->value, $key ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		$json = wp_json_encode( $settings );
		if ( ! is_string( $json ) ) {
			return false;
		}
		$by = max( 0, $updatedBy ?? get_current_user_id() );
		try {
			$this->db->transaction(
				function () use ( $kind, $key, $json, $active, $by ): void {
					$this->db->execute(
						$this->db->dialect()->upsert( $this->db->table( 'nfields_definitions' ), array( 'kind', 'def_key' ), array( 'active', 'settings', 'updated', 'updated_by' ) ),
						array( $kind->value, $key, $active ? 1 : 0, $json, gmdate( 'Y-m-d H:i:s' ), $by )
					);
					$this->bump();
				}
			);
		} catch ( \RuntimeException $e ) {
			return false;
		}
		return true;
	}

	/**
	 * Delete a definition.
	 *
	 * @param DefinitionKind $kind Kind.
	 * @param string         $key  Key.
	 * @return bool True when a row was deleted.
	 */
	public function delete( DefinitionKind $kind, string $key ): bool {
		if ( ! $this->isCurrent() ) {
			do_action( 'nfields/definitions/write_skipped', $kind->value, $key ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		try {
			return (bool) $this->db->transaction(
				function () use ( $kind, $key ): bool {
					$n = $this->db->execute(
						'DELETE FROM ' . $this->db->table( 'nfields_definitions' ) . ' WHERE kind = ? AND def_key = ?',
						array( $kind->value, $key )
					);
					if ( $n > 0 ) {
						$this->bump();
					}
					return $n > 0;
				}
			);
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Version token: changes on every write, so a cache keyed by it never serves stale definitions. Empty before the
	 * first write.
	 *
	 * @return string
	 */
	public function version(): string {
		if ( ! $this->isCurrent() ) {
			return '';
		}
		$rows  = $this->db->select(
			'SELECT settings FROM ' . $this->db->table( 'nfields_definitions' ) . ' WHERE kind = ? AND def_key = ?',
			array( self::VERSION_KIND, self::VERSION_KEY )
		);
		$token = isset( $rows[0]['settings'] ) ? json_decode( (string) $rows[0]['settings'], true ) : '';
		return is_string( $token ) ? $token : '';
	}

	/**
	 * Replace the version token (inside the writer's transaction). A random token, stored as a JSON string
	 * because the PostgreSQL column is `json`; two writers can never end on the same value.
	 *
	 * @return void
	 */
	private function bump(): void {
		$this->db->execute(
			$this->db->dialect()->upsert( $this->db->table( 'nfields_definitions' ), array( 'kind', 'def_key' ), array( 'active', 'settings', 'updated', 'updated_by' ) ),
			array( self::VERSION_KIND, self::VERSION_KEY, 0, '"' . bin2hex( random_bytes( 8 ) ) . '"', gmdate( 'Y-m-d H:i:s' ), 0 )
		);
	}

	/**
	 * Whether the schema is current.
	 *
	 * @return bool
	 */
	private function isCurrent(): bool {
		return null !== $this->current ? (bool) ( $this->current )() : Upgrader::isCurrent();
	}

	/**
	 * Row to the public shape.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array{active:bool,settings:array<mixed>,updated:string,updated_by:int}
	 */
	private function shape( array $row ): array {
		$settings = json_decode( (string) ( $row['settings'] ?? '' ), true );
		return array(
			'active'     => 1 === (int) $row['active'],
			'settings'   => is_array( $settings ) ? $settings : array(),
			'updated'    => (string) $row['updated'],
			'updated_by' => (int) $row['updated_by'],
		);
	}
}
