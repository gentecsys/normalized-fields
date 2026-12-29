<?php
/**
 * Writes collections as NF JSON or ACF JSON (WP 4.5c).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\SchemaIO;

use NFields\Acf\LocalRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Pure transforms from collections to export documents; nothing is read from or written to the site. NF JSON keeps
 * every setting. ACF JSON removes the `nfields` blocks and NF's own collection keys so ACF and SCF import it unchanged,
 * and downgrades NF-only field types with a warning. Both drop what ACF adds when it loads a collection, as ACF's own
 * export does; every other key is passed through untouched.
 */
final class SchemaExporter {

	/**
	 * Schema version written into NF JSON.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Collection keys that belong to NF only.
	 */
	private const NFIELDS_GROUP_KEYS = array( 'nfields', 'nfields_hash' );

	/**
	 * Collection keys added on load, which ACF's export removes too; `nfields_source` says where NF read it from.
	 */
	private const LOADED_GROUP_KEYS = array( 'ID', 'local', '_valid', 'nfields_source', 'local_file' );

	/**
	 * Field keys added on load (`acf_prepare_field_for_export()`), and `local`, which says where it was registered.
	 */
	private const LOADED_FIELD_KEYS = array( 'ID', 'prefix', 'value', 'menu_order', 'id', 'class', 'parent', '_name', '_prepare', '_valid', 'local' );

	/**
	 * On/off settings in an `nfields` block, written as true or false (the builder stores 1).
	 */
	private const NFIELDS_FLAGS = array( 'filterable', 'rest_filterable', 'count', 'count_date' );

	/**
	 * NF JSON bundle.
	 *
	 * @param array<int,array<string,mixed>> $collections   Collections, as stored.
	 * @param array<string,mixed[]>          $definitions   Optional `post_types`, `taxonomies` and `options_pages`.
	 * @param int|null                       $time          Export time (Unix); now when null.
	 * @return array<string,mixed>
	 */
	public static function nfields( array $collections, array $definitions = array(), ?int $time = null ): array {
		unset( $definitions['collections'], $definitions['nfields_schema_version'], $definitions['exported'] );
		$bundle = array(
			'nfields_schema_version' => self::SCHEMA_VERSION,
			'exported'               => gmdate( 'Y-m-d\TH:i:s\Z', $time ?? time() ),
			'collections'            => array(),
		);
		foreach ( $collections as $group ) {
			$bundle['collections'][] = self::group( $group, true );
		}
		foreach ( array( 'post_types', 'taxonomies', 'options_pages' ) as $section ) {
			if ( ! empty( $definitions[ $section ] ) ) {
				$bundle[ $section ] = array_values( $definitions[ $section ] );
			}
		}
		return $bundle;
	}

	/**
	 * ACF JSON: the list ACF's Tools export writes.
	 *
	 * @param array<int,array<string,mixed>> $collections Collections, as stored.
	 * @return array{groups:array<int,array<string,mixed>>,warnings:array<int,array{code:string,path:string,message:string}>}
	 */
	public static function acf( array $collections ): array {
		$groups   = array();
		$warnings = array();
		foreach ( $collections as $group ) {
			$key   = (string) ( $group['key'] ?? '' );
			$group = self::group( $group, false );
			foreach ( self::NFIELDS_GROUP_KEYS as $nfields_key ) {
				unset( $group[ $nfields_key ] );
			}
			if ( isset( $group['fields'] ) && is_array( $group['fields'] ) ) {
				$group['fields'] = self::fields( $group['fields'], $key, $warnings );
			}
			$groups[] = $group;
		}
		return array(
			'groups'   => $groups,
			'warnings' => $warnings,
		);
	}

	/**
	 * Collections of the local registry, each with its fields, optionally only some keys.
	 *
	 * @param LocalRegistry $registry Registry (it keeps fields apart from their collection).
	 * @param string[]      $only     Collection keys to keep; empty for all.
	 * @return array<int,array<string,mixed>>
	 */
	public static function fromRegistry( LocalRegistry $registry, array $only = array() ): array {
		$groups = array();
		foreach ( $registry->groups() as $group ) {
			$key = (string) ( $group['key'] ?? '' );
			if ( array() !== $only && ! in_array( $key, $only, true ) ) {
				continue;
			}
			$group['fields'] = $registry->fields( $key );
			$groups[]        = $group;
		}
		return $groups;
	}

	/**
	 * ACF's field groups, each with its fields, when ACF holds the collections; optionally only some keys.
	 *
	 * @param string[] $only Group keys to keep; empty for all.
	 * @return array<int,array<string,mixed>>
	 */
	public static function fromAcf( array $only = array() ): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}
		$groups = array();
		foreach ( (array) acf_get_field_groups() as $group ) {
			$key = is_array( $group ) ? (string) ( $group['key'] ?? '' ) : '';
			if ( '' === $key || ( array() !== $only && ! in_array( $key, $only, true ) ) ) {
				continue;
			}
			$group['fields'] = (array) acf_get_fields( $group );
			$groups[]        = $group;
		}
		return $groups;
	}

	/**
	 * PHP file that registers each collection with `acf_add_local_field_group()`, which ACF and NF both answer.
	 *
	 * @param array<int,array<string,mixed>> $collections Collections, as stored.
	 * @return string
	 */
	public static function php( array $collections ): string {
		$out = "<?php\n// Collections exported by Normalized Fields.\n\nif ( ! function_exists( 'acf_add_local_field_group' ) ) {\n\treturn;\n}\n";
		foreach ( self::acf( $collections )['groups'] as $group ) {
			$out .= "\nacf_add_local_field_group(\n\t" . self::literal( $group, 1 ) . "\n);\n";
		}
		return $out;
	}

	/**
	 * A PHP array literal in WordPress style (tabs, `array( ... )`).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Indent level.
	 * @return string
	 */
	private static function literal( mixed $value, int $depth ): string {
		$pad = str_repeat( "\t", $depth );
		if ( is_array( $value ) ) {
			if ( array() === $value ) {
				return 'array()';
			}
			$list = array_is_list( $value );
			$out  = "array(\n";
			foreach ( $value as $k => $v ) {
				$out .= $pad . "\t" . ( $list ? '' : self::literal( $k, 0 ) . ' => ' ) . self::literal( $v, $depth + 1 ) . ",\n";
			}
			return $out . $pad . ')';
		}
		if ( is_string( $value ) ) {
			return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value ) . "'";
		}
		return is_bool( $value ) ? ( $value ? 'true' : 'false' ) : ( null === $value ? 'null' : (string) $value );
	}

	/**
	 * JSON text for a document, formatted like ACF's own files.
	 *
	 * @param array<mixed> $document NF bundle or ACF group list.
	 * @return string Empty when it cannot be encoded.
	 */
	public static function encode( array $document ): string {
		$json = wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return false === $json ? '' : $json . "\n";
	}

	/**
	 * Field types ACF does not have, and the type each is written as.
	 *
	 * @return array<string,string>
	 */
	public static function downgrades(): array {
		/**
		 * NF-only field types and the ACF type each is exported as in ACF JSON.
		 *
		 * @param array<string,string> $map NF type => ACF type.
		 */
		$map = apply_filters( 'nfields/schema/acf_downgrades', array() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return array_filter( (array) $map, static fn( $to, $from ): bool => is_string( $to ) && is_string( $from ) && '' !== $to, ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * A collection without what ACF adds on load, at every depth.
	 *
	 * @param array<string,mixed> $group Collection.
	 * @param bool                $nf    Whether `nfields` blocks stay (their on/off settings as booleans).
	 * @return array<string,mixed>
	 */
	private static function group( array $group, bool $nf ): array {
		$group = array_diff_key( $group, array_flip( self::LOADED_GROUP_KEYS ) );
		if ( isset( $group['fields'] ) && is_array( $group['fields'] ) ) {
			$group['fields'] = self::loaded( $group['fields'], $nf );
		}
		return $group;
	}

	/**
	 * Fields without what ACF adds on load, recursively.
	 *
	 * @param array<mixed> $fields Fields.
	 * @param bool         $nf     Whether `nfields` blocks stay.
	 * @return array<mixed>
	 */
	private static function loaded( array $fields, bool $nf ): array {
		foreach ( $fields as $i => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$field = array_diff_key( $field, array_flip( self::LOADED_FIELD_KEYS ) );
			if ( $nf && is_array( $field['nfields'] ?? null ) ) {
				foreach ( array_intersect( self::NFIELDS_FLAGS, array_keys( $field['nfields'] ) ) as $flag ) {
					$field['nfields'][ $flag ] = (bool) $field['nfields'][ $flag ];
				}
			}
			if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$field['sub_fields'] = self::loaded( $field['sub_fields'], $nf );
			}
			$fields[ $i ] = $field;
		}
		return $fields;
	}

	/**
	 * Strip NF settings from fields, recursively.
	 *
	 * @param array<mixed>                    $fields   Fields.
	 * @param string                          $path     Collection key.
	 * @param array<int,array<string,string>> $warnings Warnings, added to.
	 * @return array<mixed>
	 */
	private static function fields( array $fields, string $path, array &$warnings ): array {
		$map = self::downgrades();
		foreach ( $fields as $i => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			unset( $field['nfields'] );
			$type = $field['type'] ?? null;
			if ( is_string( $type ) && isset( $map[ $type ] ) ) {
				$warnings[]    = array(
					'code'    => 'downgraded_type',
					'path'    => $path . '/' . (string) ( $field['key'] ?? '' ),
					/* translators: 1: NF field type, 2: ACF field type. */
					'message' => sprintf( __( 'The field type "%1$s" does not exist in ACF and is exported as "%2$s".', 'normalized-fields' ), $type, $map[ $type ] ),
				);
				$field['type'] = $map[ $type ];
			}
			if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$field['sub_fields'] = self::fields( $field['sub_fields'], $path, $warnings );
			}
			$fields[ $i ] = $field;
		}
		return $fields;
	}
}
