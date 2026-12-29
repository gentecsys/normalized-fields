<?php
/**
 * Native sites: locally registered collections reach the field map and pivot slots (WP 3.12a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Pivot;

use NFields\Acf\FieldRegistrar;
use NFields\Acf\LocalRegistry;
use NFields\Install\Upgrader;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * With no ACF loaded, collections come from PHP registration (`acf_add_local_field_group()`, `nfields_register_collection()`)
 * or NF JSON, all held by the local registry. From a trusted context (an administrator in the admin, or WP-CLI) a
 * changed set of definitions is written to `nfields_fields` and its post types, taxonomies and users get default pivot sets and slots. Visitors,
 * REST and cron requests never write, and nothing runs while the schema is behind.
 */
final class LocalSync {

	/**
	 * Option holding the hash of the last synced definitions.
	 */
	public const OPTION = 'nfields_local_sync_hash';

	/**
	 * Version of the slot rules, part of the hash: a new number syncs every site once more. 2 = Series sub-fields get row slots, 3 = sets for terms and users, 4 = sets for collections of text fields alone.
	 */
	private const RULES = '4';

	/**
	 * Option listing fields the last sync skipped because their storage type changed (key => name).
	 */
	public const CONFLICTS = 'nfields_storage_conflicts';

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Local field registry.
	 */
	public function __construct( private LocalRegistry $registry ) {}

	/**
	 * Hook the trigger: late on `init`, once registrations have run.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'onInit' ), 99 );
		add_action( 'nfields/upgraded', array( $this, 'onUpgraded' ) );
	}

	/**
	 * `init` callback.
	 *
	 * @return void
	 */
	public function onInit(): void {
		$this->maybeSync();
	}

	/**
	 * After a manual schema upgrade: sync regardless of the stored hash.
	 *
	 * @return void
	 */
	public function onUpgraded(): void {
		delete_option( self::OPTION );
		$this->maybeSync();
	}

	/**
	 * Sync when the definitions changed since the last sync.
	 *
	 * @param bool $callerChecked The caller already checked the user (a REST route's capability check): REST
	 *                            requests are not is_admin(), so SlotSync::trusted() cannot see it.
	 * @return bool Whether a sync ran.
	 */
	public function maybeSync( bool $callerChecked = false ): bool {
		if ( ! Plugin::standalone() || ! ( $callerChecked || SlotSync::trusted() ) ) {
			return false;
		}
		if ( \NFields\Migration\Backend\CopyGuard::writesPaused() ) {
			return false; // A backend cutover: nothing may land in the copy target. The sync runs once writes resume.
		}
		$groups = $this->groups();
		if ( array() === $groups ) {
			return false;
		}
		if ( ! Upgrader::isCurrent() ) {
			do_action( 'nfields/pivot/slots_skipped', '' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return false;
		}
		$hash = md5( self::RULES . (string) wp_json_encode( $groups ) );
		if ( get_option( self::OPTION ) === $hash ) {
			return false;
		}
		$this->sync( $groups );
		update_option( self::OPTION, $hash, false );
		return true;
	}

	/**
	 * Register every field in the field map and assign slots per post type, taxonomy and for users.
	 *
	 * @param array<int,array<string,mixed>> $groups Groups with their fields.
	 * @return array<string,string[]> Target (SlotAssigner::targets()) => slots assigned.
	 */
	public function sync( array $groups ): array {
		$registrar = new FieldRegistrar( Plugin::fields() );
		$conflicts = array();
		foreach ( $groups as $group ) {
			foreach ( (array) $group['fields'] as $field ) {
				if ( ! is_array( $field ) || empty( $field['key'] ) ) {
					continue;
				}
				try {
					$registrar->ensure( $field );
				} catch ( \InvalidArgumentException | \RuntimeException $e ) {
					// Type changes are applied by the registrar; anything it still cannot register or retype is listed, not fatal.
					$conflicts[ (string) $field['key'] ] = (string) ( $field['name'] ?? '' );
				}
			}
		}
		update_option( self::CONFLICTS, $conflicts, false );
		if ( array() !== $conflicts ) {
			/**
			 * Fires when fields could not be registered because their storage type changed.
			 *
			 * @param array<string,string> $conflicts Field key => name.
			 */
			do_action( 'nfields/pivot/storage_conflicts', $conflicts ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		return ( new SlotSync() )->syncGroups( $groups );
	}

	/**
	 * Local groups with their nested fields, active ones only.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function groups(): array {
		$out = array();
		foreach ( $this->registry->groups() as $group ) {
			if ( empty( $group['active'] ) ) {
				continue;
			}
			$group['fields'] = $this->registry->fields( (string) $group['key'] );
			$out[]           = $group;
		}
		return $out;
	}
}
