<?php
/**
 * Rewrite the object references inside one field value after an import.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Acf\TypeMap;

/**
 * Walks a value by its ACF field definition and maps every reference through the old-to-new ID tables: post
 * references (image, file, gallery, relationship, post object, page link), users, terms, the post of an internal
 * link, and the same inside Group sub-fields (nested Groups too) and Series rows.
 */
final class ReferenceMap {

	/**
	 * Field types whose values are post IDs.
	 */
	public const POST_TYPES = array( 'image', 'file', 'gallery', 'relationship', 'post_object', 'page_link' );

	/**
	 * How deep Groups and Series may nest before the walk stops.
	 */
	private const MAX_DEPTH = 8;

	/**
	 * Map one value.
	 *
	 * @param array<string,mixed>                  $field ACF field definition, with `sub_fields` for Groups and Series.
	 * @param mixed                                $value Stored or exported value.
	 * @param array<string,array<int,int>>         $maps  Old to new IDs by kind: `post`, `user`, `term`; a kind left out is not mapped.
	 * @param array<int,array{old:int,sub:string}> $miss  Out: references with no match, with the sub-field path below the field.
	 * @param string                               $path  Sub-field path so far.
	 * @param int                                  $depth Nesting so far.
	 * @return mixed Same shape as the input.
	 */
	public static function value( array $field, mixed $value, array $maps, array &$miss, string $path = '', int $depth = 0 ): mixed {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'repeater' === $type ) {
			return self::rows( $field, $value, $maps, $miss, $path, $depth );
		}
		if ( 'group' === $type || TypeMap::isGroupClone( $field ) ) {
			return self::group( $field, $value, $maps, $miss, $path, $depth );
		}
		if ( 'link' === $type ) {
			return self::link( $value, $maps, $miss, $path );
		}
		$kind = self::kind( $type );
		if ( null === $kind || ! isset( $maps[ $kind ] ) ) {
			return $value;
		}
		$lost = array();
		$out  = ImportRemapper::mapValue( $value, $maps[ $kind ], $lost );
		foreach ( $lost as $old ) {
			$miss[] = array(
				'old' => $old,
				'sub' => $path,
			);
		}
		return $out;
	}

	/**
	 * Whether a field (or any sub-field at any depth) can hold a reference of one of the given kinds.
	 *
	 * @param array<string,mixed> $field ACF field definition.
	 * @param string[]            $kinds Kinds: post, user, term.
	 * @param int                 $depth Nesting so far.
	 * @return bool
	 */
	public static function holds( array $field, array $kinds, int $depth = 0 ): bool {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'link' === $type ) {
			return in_array( 'post', $kinds, true );
		}
		if ( 'repeater' === $type || 'group' === $type || TypeMap::isGroupClone( $field ) ) {
			if ( $depth >= self::MAX_DEPTH ) {
				return false;
			}
			foreach ( self::subs( $field ) as $sub ) {
				if ( self::holds( $sub, $kinds, $depth + 1 ) ) {
					return true;
				}
			}
			return false;
		}
		return in_array( self::kind( $type ), $kinds, true );
	}

	/**
	 * Kind of object a plain reference field points at.
	 *
	 * @param string $type Field type.
	 * @return string|null
	 */
	private static function kind( string $type ): ?string {
		if ( in_array( $type, self::POST_TYPES, true ) ) {
			return 'post';
		}
		if ( 'user' === $type ) {
			return 'user';
		}
		if ( 'taxonomy' === $type ) {
			return 'term';
		}
		return null;
	}

	/**
	 * Series rows: each row's sub-fields.
	 *
	 * @param array<string,mixed>                  $field Field.
	 * @param mixed                                $value Rows.
	 * @param array<string,array<int,int>>         $maps  Maps.
	 * @param array<int,array{old:int,sub:string}> $miss  Misses.
	 * @param string                               $path  Path.
	 * @param int                                  $depth Depth.
	 * @return mixed
	 */
	private static function rows( array $field, mixed $value, array $maps, array &$miss, string $path, int $depth ): mixed {
		if ( ! is_array( $value ) || $depth >= self::MAX_DEPTH ) {
			return $value;
		}
		foreach ( $value as $i => $row ) {
			if ( is_array( $row ) ) {
				$value[ $i ] = self::children( $field, $row, $maps, $miss, $path, $depth );
			}
		}
		return $value;
	}

	/**
	 * A Group: its sub-fields, keyed by name.
	 *
	 * @param array<string,mixed>                  $field Field.
	 * @param mixed                                $value Group value.
	 * @param array<string,array<int,int>>         $maps  Maps.
	 * @param array<int,array{old:int,sub:string}> $miss  Misses.
	 * @param string                               $path  Path.
	 * @param int                                  $depth Depth.
	 * @return mixed
	 */
	private static function group( array $field, mixed $value, array $maps, array &$miss, string $path, int $depth ): mixed {
		if ( ! is_array( $value ) || $depth >= self::MAX_DEPTH ) {
			return $value;
		}
		return self::children( $field, $value, $maps, $miss, $path, $depth );
	}

	/**
	 * Map the sub-field values of one Group value or Series row.
	 *
	 * @param array<string,mixed>                  $field Parent field.
	 * @param array<int|string,mixed>              $value Values by sub-field name.
	 * @param array<string,array<int,int>>         $maps  Maps.
	 * @param array<int,array{old:int,sub:string}> $miss  Misses.
	 * @param string                               $path  Path.
	 * @param int                                  $depth Depth.
	 * @return array<int|string,mixed>
	 */
	private static function children( array $field, array $value, array $maps, array &$miss, string $path, int $depth ): array {
		foreach ( self::subs( $field ) as $sub ) {
			$name = (string) ( $sub['name'] ?? '' );
			if ( '' === $name || ! array_key_exists( $name, $value ) ) {
				continue;
			}
			$value[ $name ] = self::value( $sub, $value[ $name ], $maps, $miss, '' === $path ? $name : $path . '.' . $name, $depth + 1 );
		}
		return $value;
	}

	/**
	 * An internal link's post.
	 *
	 * @param mixed                                $value Link value.
	 * @param array<string,array<int,int>>         $maps  Maps.
	 * @param array<int,array{old:int,sub:string}> $miss  Misses.
	 * @param string                               $path  Path.
	 * @return mixed
	 */
	private static function link( mixed $value, array $maps, array &$miss, string $path ): mixed {
		if ( ! is_array( $value ) || 'internal' !== ( $value['type'] ?? '' ) || ! isset( $maps['post'] ) ) {
			return $value;
		}
		$lost             = array();
		$value['post_id'] = ImportRemapper::mapValue( $value['post_id'] ?? null, $maps['post'], $lost );
		foreach ( $lost as $old ) {
			$miss[] = array(
				'old' => $old,
				'sub' => $path,
			);
		}
		return $value;
	}

	/**
	 * Sub-field definitions of a Group or Series.
	 *
	 * @param array<string,mixed> $field Field.
	 * @return array<int,array<string,mixed>>
	 */
	private static function subs( array $field ): array {
		return array_values( array_filter( (array) ( $field['sub_fields'] ?? array() ), 'is_array' ) );
	}
}
