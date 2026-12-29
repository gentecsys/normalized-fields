<?php
/**
 * Opt-in history of options page saves.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Backend\BackendInterface;
use NFields\Core\PluginSettings;
use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * One row per options page save in `nfields_options_history`: who, when, and each changed field with its old and new value.
 * Off by default. Never records a password field. Recording skips while the schema is behind; reads then return nothing.
 */
final class OptionsHistory {

	/**
	 * Constructor.
	 *
	 * @param PluginSettings        $settings Plugin settings (on / off, how many saves to keep).
	 * @param BackendInterface|null $db       Backend; defaults to nfields_db().
	 */
	public function __construct( private readonly PluginSettings $settings, private readonly ?BackendInterface $db = null ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nfields/options_pages/renamed', array( $this, 'onRenamed' ), 10, 2 );
	}

	/**
	 * Follow a page that got a new menu slug.
	 *
	 * @param mixed $from Old slug.
	 * @param mixed $to   New slug.
	 * @return void
	 */
	public function onRenamed( mixed $from, mixed $to ): void {
		if ( ! is_string( $from ) || ! is_string( $to ) || ! Upgrader::isCurrent() ) {
			return;
		}
		$db = $this->db();
		$db->execute( 'UPDATE ' . $db->table( 'nfields_options_history' ) . ' SET page = ? WHERE page = ?', array( self::page( $to ), self::page( $from ) ) );
	}

	/**
	 * The name a page's saves are kept under. The default page has two: `acf-options` in the menu, `option` in the form.
	 *
	 * @param string $slug Options page slug.
	 * @return string
	 */
	public static function page( string $slug ): string {
		return OptionsPageRegistry::DEFAULT_SLUG === $slug ? 'option' : $slug;
	}

	/**
	 * Whether saves are recorded.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return '1' === $this->settings->all()['options_history'];
	}

	/**
	 * Record one save, then prune the page to the retention setting.
	 *
	 * @param string                            $page    Options page slug.
	 * @param int                               $user_id Saving user.
	 * @param array<string,array<string,mixed>> $changes Field key => `label`, `old`, `new`.
	 * @return int History ID, or 0 when nothing was recorded.
	 */
	public function record( string $page, int $user_id, array $changes ): int {
		if ( array() === $changes || ! $this->enabled() || ! Upgrader::isCurrent() ) {
			return 0;
		}
		$json = wp_json_encode( $changes );
		if ( false === $json ) {
			return 0;
		}
		$page = self::page( $page );
		$db   = $this->db();
		$db->execute(
			'INSERT INTO ' . $db->table( 'nfields_options_history' ) . ' (page, user_id, created, changes) VALUES (?, ?, ?, ?)',
			array( $page, $user_id, gmdate( 'Y-m-d H:i:s' ), $json )
		);
		$id = $db->insertId();
		$this->prune( $page );
		return $id;
	}

	/**
	 * Delete the oldest saves of a page beyond the retention setting.
	 *
	 * @param string $page Options page slug.
	 * @return void
	 */
	public function prune( string $page ): void {
		$keep  = (int) $this->settings->all()['options_history_keep'];
		$db    = $this->db();
		$table = $db->table( 'nfields_options_history' );
		$rows  = $db->select( 'SELECT history_id FROM ' . $table . ' WHERE page = ? ORDER BY history_id DESC LIMIT 1 OFFSET ' . $keep, array( $page ) );
		if ( array() !== $rows ) {
			$db->execute( 'DELETE FROM ' . $table . ' WHERE page = ? AND history_id <= ?', array( $page, (int) $rows[0]['history_id'] ) );
		}
	}

	/**
	 * Saves of a page, newest first.
	 *
	 * @param string $page   Options page slug.
	 * @param int    $limit  Most saves to return.
	 * @param int    $before Only saves older than this history ID (0 for the newest).
	 * @return array<int,array<string,mixed>> Entries (`id`, `page`, `user_id`, `user`, `created`, `date` in the site's format and timezone, `fields`).
	 */
	public function entries( string $page, int $limit = PluginSettings::HISTORY_KEEP_MAX, int $before = 0 ): array {
		if ( ! Upgrader::isCurrent() ) {
			return array();
		}
		$db   = $this->db();
		$rows = $db->select(
			'SELECT history_id, page, user_id, created, changes FROM ' . $db->table( 'nfields_options_history' ) . ' WHERE page = ? AND history_id < ? ORDER BY history_id DESC LIMIT ' . max( 1, $limit ),
			array( self::page( $page ), $before > 0 ? $before : PHP_INT_MAX )
		);
		return array_map( array( $this, 'shape' ), $rows );
	}

	/**
	 * One save.
	 *
	 * @param int $id History ID.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		if ( ! Upgrader::isCurrent() ) {
			return null;
		}
		$db   = $this->db();
		$rows = $db->select(
			'SELECT history_id, page, user_id, created, changes FROM ' . $db->table( 'nfields_options_history' ) . ' WHERE history_id = ?',
			array( $id )
		);
		return array() === $rows ? null : $this->shape( $rows[0] );
	}

	/**
	 * Number of recorded saves, all pages together.
	 *
	 * @return int
	 */
	public function count(): int {
		if ( ! Upgrader::isCurrent() ) {
			return 0;
		}
		$db = $this->db();
		return (int) ( $db->select( 'SELECT COUNT(*) AS n FROM ' . $db->table( 'nfields_options_history' ) )[0]['n'] ?? 0 );
	}

	/**
	 * Whether a field is a password field or holds one. Its stored values are incomplete, so they cannot be put back.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return bool
	 */
	public static function holdsPassword( array $field ): bool {
		if ( 'password' === ( $field['type'] ?? '' ) ) {
			return true;
		}
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
			if ( is_array( $sub ) && self::holdsPassword( $sub ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete every recorded save.
	 *
	 * @return int Rows deleted.
	 */
	public function deleteAll(): int {
		if ( ! Upgrader::isCurrent() ) {
			return 0;
		}
		$db = $this->db();
		return $db->execute( 'DELETE FROM ' . $db->table( 'nfields_options_history' ) );
	}

	/**
	 * Remove password-type fields (also inside Series rows and groups) from a value set before it is stored.
	 *
	 * @param array<int,array<string,mixed>> $fields Field definitions (ACF format, with `sub_fields`).
	 * @param array<string,mixed>            $values Values by field key (top level) or by sub field key or name (rows).
	 * @return array<string,mixed>
	 */
	public static function redact( array $fields, array $values ): array {
		foreach ( $fields as $field ) {
			$key  = (string) ( $field['key'] ?? '' );
			$name = (string) ( $field['name'] ?? '' );
			$hit  = array_values( array_filter( array( $key, $name ), static fn( string $k ): bool => '' !== $k && array_key_exists( $k, $values ) ) );
			foreach ( $hit as $k ) {
				if ( 'password' === ( $field['type'] ?? '' ) ) {
					unset( $values[ $k ] );
				} elseif ( ! empty( $field['sub_fields'] ) && is_array( $values[ $k ] ) ) {
					$subs         = (array) $field['sub_fields'];
					$tree         = $values[ $k ];
					$values[ $k ] = array_is_list( $tree )
						? array_map( static fn( mixed $row ): mixed => is_array( $row ) ? self::redact( $subs, $row ) : $row, $tree )
						: self::redact( $subs, $tree );
				}
			}
		}
		return $values;
	}

	/**
	 * Decode a stored row.
	 *
	 * @param array<string,mixed> $row Table row.
	 * @return array<string,mixed>
	 */
	private function shape( array $row ): array {
		$user    = get_userdata( (int) $row['user_id'] );
		$changes = json_decode( (string) $row['changes'], true );
		$fields  = array();
		foreach ( is_array( $changes ) ? $changes : array() as $key => $change ) {
			$fields[] = array(
				'key'   => (string) $key,
				'label' => (string) ( $change['label'] ?? $key ),
				'old'   => $change['old'] ?? null,
				'new'   => $change['new'] ?? null,
			);
		}
		return array(
			'id'      => (int) $row['history_id'],
			'page'    => (string) $row['page'],
			'user_id' => (int) $row['user_id'],
			'user'    => $user ? (string) $user->display_name : '',
			'created' => str_replace( ' ', 'T', (string) $row['created'] ) . 'Z',
			'date'    => (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $row['created'] . ' UTC' ) ),
			'fields'  => $fields,
		);
	}

	/**
	 * Backend.
	 *
	 * @return BackendInterface
	 */
	private function db(): BackendInterface {
		return $this->db ?? nfields_db();
	}
}
