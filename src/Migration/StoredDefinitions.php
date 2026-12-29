<?php
/**
 * Reads ACF field group definitions without ACF running (WP 3.12c).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Field groups live in `acf-field-group` posts, their fields in `acf-field` posts (serialized settings in
 * `post_content`, the key in `post_name`, the parent in `post_parent`), and optionally in `acf-json/*.json` files in
 * the theme. This reads both into the nested shape the local registry uses, so NF can register them with ACF
 * inactive. Core tables, so `$wpdb` (ADR-0009). Nothing is written. Groups holding a flexible content field are
 * skipped and reported.
 */
class StoredDefinitions {

	/**
	 * Keys of groups skipped because they hold unsupported fields.
	 *
	 * @var string[]
	 */
	private array $skipped = array();

	/**
	 * Groups with nested fields: database first, then JSON files for keys the database lacks.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function groups(): array {
		$groups = $this->fromDatabase();
		$have   = array_column( $groups, 'key' );
		foreach ( $this->fromJson() as $group ) {
			if ( ! in_array( $group['key'], $have, true ) ) {
				$groups[] = $group;
			}
		}
		return $this->filter( $groups );
	}

	/**
	 * Keys of groups left out.
	 *
	 * @return string[]
	 */
	public function skipped(): array {
		return $this->skipped;
	}

	/**
	 * Build groups from `acf-field-group` and `acf-field` rows.
	 *
	 * @param array<int,array<string,mixed>> $group_rows Rows with ID, post_name, post_title, post_content, post_status.
	 * @param array<int,array<string,mixed>> $field_rows Rows with the same columns plus post_excerpt (the name), post_parent and menu_order.
	 * @return array<int,array<string,mixed>>
	 */
	public static function assemble( array $group_rows, array $field_rows ): array {
		$by_parent = array();
		foreach ( $field_rows as $row ) {
			$data = DefinitionReader::decode( (string) $row['post_content'] );
			if ( null === $data || '' === (string) $row['post_name'] ) {
				continue;
			}
			$data['key']        = (string) $row['post_name'];
			$data['name']       = '' !== (string) ( $row['post_excerpt'] ?? '' ) ? (string) $row['post_excerpt'] : (string) ( $data['name'] ?? '' ); // ACF keeps the name in post_excerpt.
			$data['label']      = (string) ( $data['label'] ?? $row['post_title'] );
			$data['menu_order'] = (int) $row['menu_order'];
			$data['_id']        = (int) $row['ID'];

			$by_parent[ (int) $row['post_parent'] ][] = $data;
		}
		$out = array();
		foreach ( $group_rows as $row ) {
			$data = DefinitionReader::decode( (string) $row['post_content'] );
			if ( null === $data || '' === (string) $row['post_name'] ) {
				continue;
			}
			$data['key']    = (string) $row['post_name'];
			$data['title']  = (string) ( $data['title'] ?? $row['post_title'] );
			$data['active'] = 'publish' === $row['post_status'] && ( ! isset( $data['active'] ) || (bool) $data['active'] );
			$data['fields'] = self::tree( $by_parent, (int) $row['ID'] );
			$out[]          = $data;
		}
		return $out;
	}

	/**
	 * Normalise a decoded `acf-json` group file.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return array<string,mixed>|null Null when it is not a group.
	 */
	public static function fromJsonData( mixed $data ): ?array {
		if ( ! is_array( $data ) || ! isset( $data['key'] ) || ! is_string( $data['key'] ) || ! str_starts_with( $data['key'], 'group_' ) ) {
			return null;
		}
		$data['active'] = ! isset( $data['active'] ) || (bool) $data['active'];
		$data['fields'] = array_values( array_filter( (array) ( $data['fields'] ?? array() ), 'is_array' ) );
		return $data;
	}

	/**
	 * Whether a field list holds a flexible content field, at any depth.
	 *
	 * @param array<int,mixed> $fields Fields.
	 * @return bool
	 */
	public static function hasFlexible( array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( 'flexible_content' === ( $field['type'] ?? '' ) || self::hasFlexible( (array) ( $field['sub_fields'] ?? array() ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Children of a parent id, ordered, with `sub_fields` filled in.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $by_parent Fields keyed by parent post id.
	 * @param int                                       $parent_id Parent post id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function tree( array $by_parent, int $parent_id ): array {
		$list = $by_parent[ $parent_id ] ?? array();
		usort( $list, static fn( array $a, array $b ): int => $a['menu_order'] <=> $b['menu_order'] );
		foreach ( $list as $i => $field ) {
			$id = (int) $field['_id'];
			unset( $list[ $i ]['_id'] );
			if ( isset( $by_parent[ $id ] ) ) {
				$list[ $i ]['sub_fields'] = self::tree( $by_parent, $id );
			}
		}
		return array_values( $list );
	}

	/**
	 * Drop groups with flexible content and remember them.
	 *
	 * @param array<int,array<string,mixed>> $groups Groups.
	 * @return array<int,array<string,mixed>>
	 */
	private function filter( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			if ( self::hasFlexible( (array) $group['fields'] ) ) {
				$this->skipped[] = (string) $group['key'];
				continue;
			}
			$out[] = $group;
		}
		return $out;
	}

	/**
	 * Groups stored as posts.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fromDatabase(): array {
		global $wpdb;
		$cols   = 'ID, post_name, post_title, post_excerpt, post_content, post_status, post_parent, menu_order';
		$groups = (array) $wpdb->get_results( "SELECT {$cols} FROM {$wpdb->posts} WHERE post_type = 'acf-field-group' AND post_status IN ('publish','acf-disabled') ORDER BY menu_order ASC, ID ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$fields = (array) $wpdb->get_results( "SELECT {$cols} FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND post_status = 'publish' ORDER BY menu_order ASC, ID ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out    = self::assemble( $groups, $fields );
		foreach ( $out as $i => $group ) {
			$out[ $i ]['nfields_source'] = 'acf'; // Held by ACF's posts: listed as such, and can be moved to NF.
		}
		return $out;
	}

	/**
	 * Groups saved as `acf-json` files in the child and parent theme.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fromJson(): array {
		$out  = array();
		$dirs = array_unique( array( get_stylesheet_directory(), get_template_directory() ) );
		foreach ( $dirs as $dir ) {
			$files = glob( trailingslashit( $dir ) . 'acf-json/group_*.json' );
			foreach ( is_array( $files ) ? $files : array() as $file ) {
				$json = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$data = false === $json ? null : self::fromJsonData( json_decode( $json, true ) );
				if ( null !== $data ) {
					$out[] = $data;
				}
			}
		}
		return $out;
	}
}
