<?php
/**
 * Opt-in history of options page saves.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Admin;

use NF\Backend\BackendInterface;
use NF\Core\PluginSettings;
use NF\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * One row per options page save in `nf_options_history`: who, when, and each changed field with its old and new value.
 * Off by default. Never records a password field. Recording skips while the schema is behind; reads then return nothing.
 */
final class OptionsHistory {

	/**
	 * Constructor.
	 *
	 * @param PluginSettings        $settings Plugin settings (on / off, how many saves to keep).
	 * @param BackendInterface|null $db       Backend; defaults to nf_db().
	 */
	public function __construct( private readonly PluginSettings $settings, private readonly ?BackendInterface $db = null ) {}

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
		$db = $this->db();
		$db->execute(
			'INSERT INTO ' . $db->table( 'nf_options_history' ) . ' (page, user_id, created, changes) VALUES (?, ?, ?, ?)',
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
		$table = $db->table( 'nf_options_history' );
		$rows  = $db->select( 'SELECT history_id FROM ' . $table . ' WHERE page = ? ORDER BY history_id DESC LIMIT 1 OFFSET ' . $keep, array( $page ) );
		if ( array() !== $rows ) {
			$db->execute( 'DELETE FROM ' . $table . ' WHERE page = ? AND history_id <= ?', array( $page, (int) $rows[0]['history_id'] ) );
		}
	}

	/**
	 * Saves of a page, newest first.
	 *
	 * @param string $page Options page slug.
	 * @return array<int,array<string,mixed>> Entries (`id`, `page`, `user_id`, `user`, `created`, `fields`).
	 */
	public function entries( string $page ): array {
		if ( ! Upgrader::isCurrent() ) {
			return array();
		}
		$db   = $this->db();
		$rows = $db->select(
			'SELECT history_id, page, user_id, created, changes FROM ' . $db->table( 'nf_options_history' ) . ' WHERE page = ? ORDER BY history_id DESC LIMIT ' . PluginSettings::HISTORY_KEEP_MAX,
			array( $page )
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
			'SELECT history_id, page, user_id, created, changes FROM ' . $db->table( 'nf_options_history' ) . ' WHERE history_id = ?',
			array( $id )
		);
		return array() === $rows ? null : $this->shape( $rows[0] );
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
		return $db->execute( 'DELETE FROM ' . $db->table( 'nf_options_history' ) );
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
			'fields'  => $fields,
		);
	}

	/**
	 * Backend.
	 *
	 * @return BackendInterface
	 */
	private function db(): BackendInterface {
		return $this->db ?? nf_db();
	}
}
