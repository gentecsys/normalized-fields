<?php
/**
 * Moves a release candidate's data to the names used since 1.0.0.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install;

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Up to 1.0.0-rc.2 the tables, options, scheduled events and setting keys started with `nf`; since 1.0.0 they start
 * with `nfields`. The upgrade (activation, the update button, `wp nfields upgrade`) renames them; values are not copied
 * or rewritten. Other plugins use `nf_` too, so only names NF is known to have used are touched, and only on a site
 * whose `nf_fields` table is NF's own.
 *
 * Safe to run again after a failure: what already has its new name is left alone, and the old schema version option is
 * deleted by finish() only, after the rest of the upgrade succeeded.
 */
final class PrefixMove {

	/**
	 * Schema version option of the release candidates.
	 */
	public const OLD_VERSION = 'nf_db_version';

	/**
	 * Tables, without prefix. `nf_fields` is last: it is what pending() looks for.
	 */
	private const TABLES = array( 'rows', 'text', 'json', 'str', 'int', 'dec', 'date', 'pivot_sets', 'pivot_slots', 'pivot', 'row_pivot', 'count', 'count_cache', 'dict', 'archive', 'options_history', 'definitions', 'outbox', 'meta_backup', 'fields' );

	/**
	 * Options, without prefix.
	 */
	private const OPTIONS = array( 'ai_log', 'ai_settings', 'array_fields', 'backend', 'borrowed_fields', 'code_registered', 'code_snapshots', 'collection_stages', 'collections', 'compat_disabled_adapters', 'count_cleanup_at', 'empty_series_fields', 'import_unresolved', 'json_sync', 'json_sync_hashes', 'json_sync_options_pages_hash', 'json_sync_pending', 'json_sync_post_types_hash', 'local_sync_hash', 'menu_items_hold', 'mirror_drift', 'mirror_fields', 'needs_resync', 'offtype_fields', 'options_pages', 'outbox_queued', 'pgsql_location', 'pgsql_schema', 'post_type_caps', 'post_types', 'post_types_compiled', 'post_types_flush', 'reconcile', 'rest_anonymous_mode', 'settings', 'site_mode', 'storage_conflicts', 'switch_decisions', 'taxonomies', 'taxonomies_compiled', 'taxonomies_flush', 'upgraded_pending', 'version', 'write_both' );

	/**
	 * Options with a changing end, without prefix.
	 */
	private const OPTION_STARTS = array( 'counts_ready_', 'pivot_pending_', 'job_', 'ai_bulk_', 'ai_undo_' );

	/**
	 * Options (without prefix) that hold definitions, whose setting keys change too.
	 */
	private const DEFINITION_OPTIONS = array( 'collections', 'post_types', 'post_types_compiled', 'taxonomies', 'taxonomies_compiled', 'options_pages', 'code_snapshots' );

	/**
	 * Scheduled events, without prefix.
	 */
	private const EVENTS = array( 'run_job', 'mirror_drift_check', 'reconcile_check', 'outbox_replay' );

	/**
	 * Setting keys inside a definition.
	 */
	private const KEYS = array(
		'nf'            => 'nfields',
		'nf_hash'       => 'nfields_hash',
		'nf_sort'       => 'nfields_sort',
		'nf_source'     => 'nfields_source',
		'nf_ai_exclude' => 'nfields_ai_exclude',
	);

	/**
	 * Settings whose keys are the user's own values.
	 */
	private const USER_KEYED = array( 'choices', 'default_value' );

	/**
	 * Posts read per batch.
	 */
	private const BATCH = 200;

	/**
	 * Whether this site still has data under the old names.
	 *
	 * @return bool
	 */
	public static function pending(): bool {
		if ( self::isOurs( 'nf_fields' ) ) {
			return true;
		}
		// Half done, or a site on PostgreSQL without NF's MySQL tables.
		return false !== get_option( self::OLD_VERSION, false ) && ( self::isOurs( 'nfields_fields' ) || false !== get_option( 'nf_pgsql_schema', false ) );
	}

	/**
	 * Rename the tables, options and scheduled events, and the names inside post content.
	 *
	 * @return int Schema version the site had; 0 when unknown.
	 * @throws \RuntimeException When a table can't be renamed.
	 */
	public function run(): int {
		add_option( self::OLD_VERSION, 0 ); // Missing when the plugin was deleted and its tables stayed; pending() needs it.
		$stored = (int) get_option( self::OLD_VERSION, 0 );
		$this->moveTables();
		$this->moveOptions();
		$this->moveEvents();
		$this->moveContent();
		return $stored;
	}

	/**
	 * Last step, once the schema of every backend is current: setting keys inside stored definitions, then the marker.
	 *
	 * @return void
	 * @throws \RuntimeException When a definition can't be saved.
	 */
	public function finish(): void {
		$store = new DefinitionStore( nfields_db(), static fn(): bool => true );
		foreach ( DefinitionKind::cases() as $kind ) {
			foreach ( $store->all( $kind ) as $key => $row ) {
				$settings = self::definition( $row['settings'] );
				if ( $settings === $row['settings'] ) {
					continue;
				}
				if ( ! $store->put( $kind, (string) $key, $settings, (bool) $row['active'], (int) ( $row['updated_by'] ?? 0 ) ) ) {
					throw new \RuntimeException( esc_html( sprintf( 'Could not update the %s definition "%s".', $kind->value, $key ) ) );
				}
			}
		}
		delete_option( 'nf_definitions_snapshot' );
		delete_option( 'nf_upgrade_failed' );
		delete_option( 'nf_upgrade_lock' );
		delete_option( self::OLD_VERSION );
	}

	/**
	 * A definition with today's setting keys. Values, and keys that are the user's own, stay as they are.
	 *
	 * @param array<mixed> $settings Settings.
	 * @return array<mixed>
	 */
	public static function definition( array $settings ): array {
		$out = array();
		foreach ( $settings as $key => $value ) {
			if ( is_array( $value ) && ! in_array( $key, self::USER_KEYED, true ) ) {
				$value = self::definition( $value );
			}
			$out[ self::KEYS[ $key ] ?? $key ] = $value;
		}
		return $out;
	}

	/**
	 * Block markup with today's names: the bindings source, and the settings of NF's Query Loop.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function content( string $content ): string {
		$content = str_replace( '"source":"nf/field"', '"source":"nfields/field"', $content );
		$updated = preg_replace_callback(
			'/<!-- wp:query \{.*?\} -->/s',
			static fn( array $m ): string => str_replace( array( '"namespace":"nf/', '"nf":{' ), array( '"namespace":"nfields/', '"nfields":{' ), $m[0] ),
			$content
		);
		return $updated ?? $content;
	}

	/**
	 * Whether a table exists and is NF's field map (another plugin may have one of the same name).
	 *
	 * @param string $table Table without the site prefix.
	 * @return bool
	 */
	private static function isOurs( string $table ): bool {
		global $wpdb;
		if ( ! self::exists( $table ) ) {
			return false;
		}
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array() === array_diff( array( 'field_id', 'field_key', 'field_name', 'parent_id' ), $columns );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table without the site prefix.
	 * @return bool
	 */
	private static function exists( string $table ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Rename the MySQL tables. An empty table that already has the new name makes way for the one with the data.
	 *
	 * @return void
	 * @throws \RuntimeException When both tables hold rows, or a rename fails.
	 */
	private function moveTables(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			if ( ! self::exists( 'nf_' . $name ) || ( 'fields' === $name && ! self::isOurs( 'nf_fields' ) ) ) {
				continue;
			}
			$old = $wpdb->prefix . 'nf_' . $name;
			$new = $wpdb->prefix . 'nfields_' . $name;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
			if ( self::exists( 'nfields_' . $name ) ) {
				if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $new ) ) ) {
					throw new \RuntimeException( esc_html( sprintf( 'Both %s and %s hold data. Remove one of them, then run the update again.', $old, $new ) ) );
				}
				$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $new ) );
			}
			if ( false === $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) ) ) {
				throw new \RuntimeException( esc_html( sprintf( 'Could not rename %s: %s', $old, $wpdb->last_error ) ) );
			}
			// phpcs:enable
		}
	}

	/**
	 * Rename the options. A value saved under the new name since the update gives way to the old one, except what still
	 * has to be copied from ACF, which is joined.
	 *
	 * @return void
	 */
	private function moveOptions(): void {
		global $wpdb;
		$names = array_map( static fn( string $name ): string => 'nf_' . $name, self::OPTIONS );
		foreach ( self::OPTION_STARTS as $start ) {
			$names = array_merge( $names, $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'nf_' . $start ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( $names as $old ) {
			$value = get_option( $old, null );
			if ( null === $value ) {
				continue;
			}
			$new = 'nfields_' . substr( $old, 3 );
			if ( Upgrader::NEEDS_RESYNC === $new ) {
				$value = self::joinResync( $value, get_option( $new, null ) );
				update_option( $old, $value, false );
			} elseif ( in_array( substr( $old, 3 ), self::DEFINITION_OPTIONS, true ) && is_array( $value ) ) {
				update_option( $old, self::definition( $value ) );
			}
			delete_option( $new );
			$wpdb->update( $wpdb->options, array( 'option_name' => $new ), array( 'option_name' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_cache_delete( $old, 'options' );
			wp_cache_delete( $new, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * What still has to be copied from ACF, from before and after the update.
	 *
	 * @param mixed $old   Value under the old name.
	 * @param mixed $added Value under the new name, or null.
	 * @return mixed
	 */
	private static function joinResync( mixed $old, mixed $added ): mixed {
		if ( ! is_array( $old ) || null === $added ) {
			return $old; // Not a list: everything has to be copied.
		}
		if ( ! is_array( $added ) ) {
			return $added;
		}
		$old['objects']  = array_values( array_unique( array_merge( (array) ( $old['objects'] ?? array() ), (array) ( $added['objects'] ?? array() ) ) ) );
		$old['overflow'] = ! empty( $old['overflow'] ) || ! empty( $added['overflow'] );
		return $old;
	}

	/**
	 * Move scheduled events to their new hooks, with the same time, repetition and arguments.
	 *
	 * @return void
	 */
	private function moveEvents(): void {
		foreach ( _get_cron_array() as $time => $hooks ) {
			foreach ( self::EVENTS as $name ) {
				foreach ( $hooks[ 'nf_' . $name ] ?? array() as $event ) {
					$hook = 'nfields_' . $name;
					if ( false === wp_next_scheduled( $hook, $event['args'] ) ) {
						if ( empty( $event['schedule'] ) ) {
							wp_schedule_single_event( (int) $time, $hook, $event['args'] );
						} else {
							wp_schedule_event( (int) $time, $event['schedule'], $hook, $event['args'] );
						}
					}
				}
			}
		}
		foreach ( self::EVENTS as $name ) {
			wp_unschedule_hook( 'nf_' . $name );
		}
	}

	/**
	 * Update NF's names in block markup: posts, templates, patterns, revisions and block widgets.
	 *
	 * @return void
	 */
	private function moveContent(): void {
		global $wpdb;
		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID LIMIT %d",
					$last,
					'%' . $wpdb->esc_like( '"nf/' ) . '%',
					'%' . $wpdb->esc_like( '"nf":{' ) . '%',
					self::BATCH
				)
			);
			foreach ( $rows as $row ) {
				$last    = (int) $row->ID;
				$content = self::content( $row->post_content );
				if ( $content !== $row->post_content ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					clean_post_cache( $last );
				}
			}
			$more = count( $rows ) === self::BATCH;
		} while ( $more );
		$widgets = get_option( 'widget_block' );
		if ( is_array( $widgets ) ) {
			$new = $widgets;
			foreach ( $new as $i => $widget ) {
				if ( is_array( $widget ) && is_string( $widget['content'] ?? null ) ) {
					$new[ $i ]['content'] = self::content( $widget['content'] );
				}
			}
			if ( $new !== $widgets ) {
				update_option( 'widget_block', $new );
			}
		}
	}
}
