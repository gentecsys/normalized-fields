<?php
/**
 * Validation and sanitising of a collection definition received from the admin.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * Turns request input into a safe collection array. Keys are restricted to `[a-z0-9_]`, strings are sanitised,
 * nesting and field count are capped, and flexible content is refused (no flexible content field in NF).
 */
final class CollectionSanitizer {

	public const MAX_FIELDS = 500;
	public const MAX_DEPTH  = 8;

	/**
	 * Count of fields seen in the current run.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Sanitise a collection.
	 *
	 * @param array<string,mixed> $input Raw collection.
	 * @param string|null         $key   Fixed key (update), or null to take or generate one.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function sanitize( array $input, ?string $key = null ): array|\WP_Error {
		$this->count = 0;
		$title       = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		if ( '' === $title ) {
			return new \WP_Error( 'nf_collection_title', __( 'A collection needs a title.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$key = $key ?? ( isset( $input['key'] ) ? (string) $input['key'] : '' );
		if ( '' === $key ) {
			$key = 'group_' . strtolower( wp_generate_password( 13, false ) );
		}
		if ( 1 !== preg_match( '/^group_[a-z0-9_]{1,60}$/', $key ) ) {
			return new \WP_Error( 'nf_collection_key', __( 'A collection key starts with group_ and holds lowercase letters, digits and underscores.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$fields = $this->fields( $input['fields'] ?? array(), 1 );
		if ( $fields instanceof \WP_Error ) {
			return $fields;
		}
		$group = $this->clean( $input, 1 );
		unset( $group['ID'], $group['local'], $group['_valid'], $group['nf_source'] );
		$group['key']      = $key;
		$group['title']    = $title;
		$group['fields']   = $fields;
		$group['active']   = ! isset( $input['active'] ) || filter_var( $input['active'], FILTER_VALIDATE_BOOLEAN );
		$group['location'] = is_array( $group['location'] ?? null ) ? $group['location'] : array();
		return $group;
	}

	/**
	 * Sanitise a list of fields, recursively through `sub_fields`.
	 *
	 * @param mixed $fields Raw list.
	 * @param int   $depth  Nesting depth.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private function fields( mixed $fields, int $depth ): array|\WP_Error {
		$out = array();
		foreach ( is_array( $fields ) ? array_values( $fields ) : array() as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( $depth > self::MAX_DEPTH || ++$this->count > self::MAX_FIELDS ) {
				return new \WP_Error( 'nf_collection_too_big', __( 'The collection has too many fields or levels.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$type = sanitize_key( (string) ( $field['type'] ?? '' ) );
			if ( '' === $type ) {
				return new \WP_Error( 'nf_field_type', __( 'Every field needs a type.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			if ( 'flexible_content' === $type ) {
				return new \WP_Error( 'nf_field_flexible', __( 'Flexible content is not supported.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$subs = $this->fields( $field['sub_fields'] ?? array(), $depth + 1 );
			if ( $subs instanceof \WP_Error ) {
				return $subs;
			}
			$clean = $this->clean( $field, 1 );
			unset( $clean['ID'], $clean['parent'], $clean['menu_order'] );
			$fkey = (string) ( $clean['key'] ?? '' );
			if ( 1 !== preg_match( '/^field_[a-z0-9_]{1,60}$/', $fkey ) ) {
				$clean['key'] = 'field_' . strtolower( wp_generate_password( 13, false ) );
			}
			$clean['name'] = sanitize_key( (string) ( $clean['name'] ?? '' ) );
			$clean['type'] = $type;
			if ( array() !== $subs ) {
				$clean['sub_fields'] = $subs;
			} else {
				unset( $clean['sub_fields'] );
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * Recursively sanitise a settings array: keys reduced to `[a-z0-9_]`, strings sanitised, `fields` and `sub_fields` dropped.
	 *
	 * @param array<mixed> $data     Raw data.
	 * @param int          $depth    Depth.
	 * @param bool         $userKeys Whether the keys are user data (choice values) and are kept.
	 * @return array<string,mixed>
	 */
	private function clean( array $data, int $depth, bool $userKeys = false ): array {
		$out = array();
		foreach ( $data as $k => $v ) {
			if ( is_string( $k ) && $userKeys ) {
				$k = sanitize_text_field( $k ); // Choice values are the stored values: keep them, only strip markup.
				if ( '' === $k ) {
					continue;
				}
			} elseif ( is_string( $k ) ) {
				if ( 'fields' === $k || 'sub_fields' === $k ) {
					continue;
				}
				$k = preg_replace( '/[^a-z0-9_]/i', '', $k );
				if ( '' === $k || null === $k ) {
					continue;
				}
			}
			if ( is_array( $v ) ) {
				if ( $depth < self::MAX_DEPTH ) {
					$out[ $k ] = $this->clean( $v, $depth + 1, 'choices' === $k );
				}
			} elseif ( is_string( $v ) ) {
				$out[ $k ] = sanitize_textarea_field( $v );
			} elseif ( is_int( $v ) || is_float( $v ) || is_bool( $v ) || null === $v ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}
}
