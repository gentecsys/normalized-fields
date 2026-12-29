<?php
/**
 * Collections built in the NF admin, kept in the database.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;

defined( 'ABSPATH' ) || exit;

/**
 * Stores collection definitions (an ACF-format field group array with nested `fields`) in the definitions table (kind `collection`).
 * The table is the source of truth on every host; the registry loads from here on native sites.
 */
final class CollectionRepository {

	/**
	 * Option earlier versions kept every admin-built collection in; read only until the definitions are moved.
	 */
	public const OPTION = 'nfields_collections';

	/**
	 * Every stored collection, in creation order.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function all(): array {
		$stored = DefinitionReader::all( DefinitionKind::Collection, false );
		$out    = array();
		foreach ( $stored as $key => $group ) {
			if ( '' !== (string) $key ) {
				$out[ (string) $key ] = $group;
			}
		}
		return $out;
	}

	/**
	 * One collection.
	 *
	 * @param string $key Collection key.
	 * @return array<string,mixed>|null
	 */
	public function get( string $key ): ?array {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Create or replace a collection.
	 *
	 * @param array<string,mixed> $group  Sanitised collection, with a `key`.
	 * @param bool                $notify Fire `nfields/collections/saved` (the JSON sync listens); false when reading a file back.
	 * @return bool False when the table could not be written (schema behind); the hook does not fire then.
	 */
	public function save( array $group, bool $notify = true ): bool {
		if ( isset( $group['fields'] ) ) {
			$group['fields'] = \NFields\Acf\FieldHooks::update( $group['fields'] );
		}
		if ( ! DefinitionReader::put( DefinitionKind::Collection, (string) $group['key'], $group ) ) {
			return false;
		}
		if ( $notify ) {
			/**
			 * Fires after a collection is stored in the database.
			 *
			 * @param array<string,mixed> $group Stored collection.
			 */
			do_action( 'nfields/collections/saved', $group ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		return true;
	}

	/**
	 * Make the table hold exactly these collections (not atomic across rows; unchanged rows are not written).
	 *
	 * @param array<string,array<string,mixed>> $groups Collections by key.
	 * @return bool False when a write failed.
	 */
	public function replaceAll( array $groups ): bool {
		return DefinitionReader::replace( DefinitionKind::Collection, $groups );
	}

	/**
	 * Delete a collection.
	 *
	 * @param string $key Collection key.
	 * @return bool Whether it existed.
	 */
	public function delete( string $key ): bool {
		if ( ! DefinitionReader::remove( DefinitionKind::Collection, $key ) ) {
			return false;
		}
		/**
		 * Fires after a collection is deleted from the database.
		 *
		 * @param string $key Collection key.
		 */
		do_action( 'nfields/collections/deleted', $key ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return true;
	}

	/**
	 * Active groups for the registry, marked as database-held.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function groups(): array {
		$out = array();
		foreach ( $this->all() as $group ) {
			$group['nfields_source'] = 'database';
			$out[]                   = $group;
		}
		return $out;
	}
}
