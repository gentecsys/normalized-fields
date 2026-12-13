<?php
/**
 * Collections built in the NF admin, kept in the database.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * Stores collection definitions (an ACF-format field group array with nested `fields`) in one non-autoloaded option.
 * The option is the source of truth on every host; the registry loads from here on native sites.
 */
final class CollectionRepository {

	/**
	 * Option holding every admin-built collection, keyed by collection key.
	 */
	public const OPTION = 'nf_collections';

	/**
	 * Every stored collection, in creation order.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $key => $group ) {
			if ( is_array( $group ) && is_string( $key ) && '' !== $key ) {
				$out[ $key ] = $group;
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
	 * @param bool                $notify Fire `nf/collections/saved` (the JSON sync listens); false when reading a file back.
	 * @return void
	 */
	public function save( array $group, bool $notify = true ): void {
		$all                           = $this->all();
		$all[ (string) $group['key'] ] = $group;
		update_option( self::OPTION, $all, false );
		if ( $notify ) {
			/**
			 * Fires after a collection is stored in the database.
			 *
			 * @param array<string,mixed> $group Stored collection.
			 */
			do_action( 'nf/collections/saved', $group ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
	}

	/**
	 * Delete a collection.
	 *
	 * @param string $key Collection key.
	 * @return bool Whether it existed.
	 */
	public function delete( string $key ): bool {
		$all = $this->all();
		if ( ! isset( $all[ $key ] ) ) {
			return false;
		}
		unset( $all[ $key ] );
		update_option( self::OPTION, $all, false );
		/**
		 * Fires after a collection is deleted from the database.
		 *
		 * @param string $key Collection key.
		 */
		do_action( 'nf/collections/deleted', $key ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
			$group['nf_source'] = 'database';
			$out[]              = $group;
		}
		return $out;
	}
}
