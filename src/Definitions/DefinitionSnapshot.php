<?php
/**
 * Last-good copy of the active definitions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Backend\BackendFactory;

defined( 'ABSPATH' ) || exit;

/**
 * A copy of the active definitions, kept in a non-autoloaded WordPress option of the site. It matters only when NF's
 * backend is not the WordPress database (PostgreSQL): when that backend cannot be reached, WordPress still can, and
 * registration uses the copy. With the WordPress database as the backend, an outage stops WordPress too, so no copy
 * is kept. The copy is written after a definitions write and after an upgrade, never on a read.
 */
final class DefinitionSnapshot {

	/**
	 * Option holding the copy: by kind, then key, the settings.
	 */
	public const OPTION = 'nfields_definitions_snapshot';

	/**
	 * Whether this site keeps a copy.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		try {
			$pgsql = BackendFactory::isPgsql();
		} catch ( \InvalidArgumentException $e ) {
			$pgsql = false; // An unusable PostgreSQL setting: the backend is reported elsewhere.
		}
		/**
		 * Filters whether NF keeps a last-good copy of its definitions for when its backend cannot be reached.
		 *
		 * @param bool $keep True when the backend is PostgreSQL.
		 */
		return (bool) apply_filters( 'nfields/definitions/keep_snapshot', $pgsql ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Keep this copy of the active definitions.
	 *
	 * @param array<string,array<string,array<string,mixed>>> $active By kind, then key: settings.
	 * @return void
	 */
	public static function save( array $active ): void {
		update_option( self::OPTION, $active, false );
	}

	/**
	 * The last copy, or null when there is none.
	 *
	 * @return array<string,array<string,array<string,mixed>>>|null
	 */
	public static function load(): ?array {
		$copy = get_option( self::OPTION, null );
		return is_array( $copy ) ? $copy : null;
	}

	/**
	 * Delete the copy of the current site.
	 *
	 * @return void
	 */
	public static function delete(): void {
		delete_option( self::OPTION );
	}
}
