<?php
/**
 * Moves a field group ACF keeps in the database into NF's own storage.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

use NFields\Migration\StoredDefinitions;

defined( 'ABSPATH' ) || exit;

/**
 * With ACF off, a group stored as `acf-field-group` and `acf-field` posts is read-only. Adopting copies it into the
 * collection repository with the same group and field keys (so saved values stay attached), then moves the posts to
 * the trash, not deleted: ACF can restore them. All or nothing. The posts are core data, so `$wpdb` (ADR-0009).
 */
final class AcfAdopter {

	/**
	 * Constructor.
	 *
	 * @param CollectionRepository $repository Database store for collections.
	 */
	public function __construct( private readonly CollectionRepository $repository ) {}

	/**
	 * Adopt one group.
	 *
	 * @param string $key Group key.
	 * @return array<string,mixed>|\WP_Error The stored collection.
	 */
	public function adopt( string $key ): array|\WP_Error {
		if ( null !== $this->repository->get( $key ) ) {
			return new \WP_Error( 'nfields_collection_exists', __( 'A collection with that key already exists.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$ids = $this->postIds( $key );
		if ( array() === $ids ) {
			return new \WP_Error( 'nfields_collection_not_adoptable', __( 'Only field groups ACF keeps in the database can be moved.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) {
			return new \WP_Error( 'nfields_adopt_no_trash', __( 'The trash is switched off on this site, so the ACF field group could not be kept. Nothing was changed.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$source = null;
		foreach ( ( new StoredDefinitions() )->groups() as $group ) {
			if ( ( $group['key'] ?? '' ) === $key ) {
				$source = $group;
				break;
			}
		}
		if ( null === $source ) {
			return new \WP_Error( 'nfields_collection_not_adoptable', __( 'This field group cannot be moved: it holds unsupported fields.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$changed = self::unsafeFields( (array) ( $source['fields'] ?? array() ) );
		if ( array() !== $changed ) {
			return new \WP_Error(
				'nfields_adopt_names',
				sprintf(
					/* translators: %s: comma separated field names or keys. */
					__( 'This field group cannot be moved without renaming fields (names must be unaccented letters, digits, underscores and hyphens; keys start with field_ and are used once): %s. Nothing was changed.', 'normalized-fields' ),
					implode( ', ', $changed )
				),
				array( 'status' => 409 )
			);
		}
		$group = ( new CollectionSanitizer() )->sanitize( $source, $key );
		if ( $group instanceof \WP_Error ) {
			return $group;
		}
		foreach ( $this->repository->all() as $other_key => $other ) {
			if ( $other_key !== $key && array() !== array_intersect( CollectionSanitizer::fieldKeys( $group ), CollectionSanitizer::fieldKeys( $other ) ) ) {
				return new \WP_Error( 'nfields_field_key_taken', __( 'A field key is already used by another collection.', 'normalized-fields' ), array( 'status' => 409 ) );
			}
		}
		if ( ! $this->repository->save( $group ) ) {
			return new \WP_Error( 'nfields_adopt_save_failed', __( 'The collection could not be saved. Nothing was changed.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		$trashed = array();
		foreach ( $ids as $id ) {
			$status = (string) get_post_status( $id );
			if ( ! wp_trash_post( $id ) instanceof \WP_Post ) {
				foreach ( $trashed as $done => $was ) {
					wp_untrash_post( $done );
					wp_update_post(
						array(
							'ID'          => $done,
							'post_status' => $was,
						)
					); // Untrash restores to draft; put the original status back.
				}
				$this->repository->delete( $key );
				return new \WP_Error( 'nfields_adopt_failed', __( 'The field group could not be moved. Nothing was changed.', 'normalized-fields' ), array( 'status' => 500 ) );
			}
			$trashed[ $id ] = $status;
		}
		return $group;
	}

	/**
	 * Fields whose name or key the sanitizer would change, through sub fields; a key used twice counts too.
	 *
	 * @param array<mixed>       $fields ACF field arrays.
	 * @param array<string,true> $seen   Keys met so far.
	 * @return string[] Name (or key) of each such field.
	 */
	public static function unsafeFields( array $fields, array &$seen = array() ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$name = (string) ( $field['name'] ?? '' );
			$fkey = (string) ( $field['key'] ?? '' );
			if ( CollectionSanitizer::fieldName( $name ) !== $name ) {
				$out[] = $name;
			}
			if ( '' !== $fkey && ( isset( $seen[ $fkey ] ) || 1 !== preg_match( '/^field_[a-z0-9_]{1,60}$/', $fkey ) ) ) {
				$out[] = $fkey;
			}
			$seen[ $fkey ] = true;
			$out           = array_merge( $out, self::unsafeFields( (array) ( $field['sub_fields'] ?? array() ), $seen ) );
		}
		return $out;
	}

	/**
	 * IDs of the group post and every field post under it, through nested fields.
	 *
	 * @param string $key Group key.
	 * @return int[] Empty when ACF holds no such group in the database.
	 */
	private function postIds( string $key ): array {
		global $wpdb;
		$group = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'acf-field-group' AND post_name = %s AND post_status IN ('publish','acf-disabled') LIMIT 1", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 0 === $group ) {
			return array();
		}
		$rows = (array) $wpdb->get_results( "SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND post_status = 'publish'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$kids = array();
		foreach ( $rows as $row ) {
			$kids[ (int) $row['post_parent'] ][] = (int) $row['ID'];
		}
		$ids   = array( $group );
		$queue = array( $group );
		while ( array() !== $queue ) {
			foreach ( $kids[ array_shift( $queue ) ] ?? array() as $id ) {
				$ids[]   = $id;
				$queue[] = $id;
			}
		}
		return $ids;
	}
}
