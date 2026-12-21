<?php
/**
 * Schema diff (WP 4.5b).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\SchemaIO;

use NF\Acf\TypeMap;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the collections of a read file with the collections on this site. Pure: no reads or writes; stored value
 * counts come from a callable the caller passes in.
 */
final class SchemaDiff {

	/**
	 * Field keys that say where a field sits or what it is, not how it is set up.
	 *
	 * @var string[]
	 */
	private const STRUCTURAL = array( 'key', 'name', 'type', 'sub_fields', 'ID', 'parent', 'menu_order', '_name', '_valid', 'prefix' );

	/**
	 * Compare a file with the site.
	 *
	 * @param array<int,array<string,mixed>>    $incoming Collections of a {@see SchemaReader} result.
	 * @param array<string,array<string,mixed>> $current  Collections on the site, by key.
	 * @param callable(string):(int|null)|null  $counter  Stored value count for a field key; null when unknown.
	 * @return array{collections:array<int,array<string,mixed>>,collisions:array<int,array<string,string>>,totals:array<string,int>}
	 */
	public static function compare( array $incoming, array $current, ?callable $counter = null ): array {
		$out    = array();
		$totals = array(
			'new'       => 0,
			'changed'   => 0,
			'unchanged' => 0,
			'moves'     => 0,
		);
		foreach ( $incoming as $group ) {
			$key = (string) ( $group['key'] ?? '' );
			if ( ! isset( $current[ $key ] ) ) {
				$out[] = array(
					'key'    => $key,
					'title'  => (string) ( $group['title'] ?? '' ),
					'status' => 'new',
					'added'  => array_keys( self::flatten( (array) ( $group['fields'] ?? array() ) ) ),
				);
				++$totals['new'];
				continue;
			}
			$entry            = self::collection( $group, $current[ $key ], $counter );
			$totals['moves'] += count( array_filter( array_column( $entry['type_changes'], 'moves_data' ) ) );
			++$totals[ $entry['status'] ];
			$out[] = $entry;
		}
		return array(
			'collections' => $out,
			'collisions'  => self::collisions( $incoming, $current ),
			'totals'      => $totals,
		);
	}

	/**
	 * Diff one collection that exists on both sides.
	 *
	 * @param array<string,mixed> $after   Incoming.
	 * @param array<string,mixed> $old     On the site.
	 * @param callable|null       $counter Value counter.
	 * @return array<string,mixed>
	 */
	private static function collection( array $after, array $old, ?callable $counter ): array {
		$n       = self::flatten( (array) ( $after['fields'] ?? array() ) );
		$o       = self::flatten( (array) ( $old['fields'] ?? array() ) );
		$added   = array_keys( array_diff_key( $n, $o ) );
		$removed = array_keys( array_diff_key( $o, $n ) );
		$renamed = array();
		$changed = array();
		$retyped = array();
		foreach ( array_intersect_key( $n, $o ) as $fkey => $field ) {
			$before = $o[ $fkey ];
			if ( (string) ( $field['name'] ?? '' ) !== (string) ( $before['name'] ?? '' ) ) {
				$renamed[] = array(
					'key'  => $fkey,
					'from' => (string) ( $before['name'] ?? '' ),
					'to'   => (string) ( $field['name'] ?? '' ),
				);
			}
			if ( (string) ( $field['type'] ?? '' ) !== (string) ( $before['type'] ?? '' ) || self::storage( $field ) !== self::storage( $before ) ) {
				$retyped[] = self::typeChange( $fkey, $before, $field, $counter );
			}
			$settings = self::settingsChanged( $field, $before );
			if ( array() !== $settings ) {
				$changed[] = array(
					'key'      => $fkey,
					'settings' => $settings,
				);
			}
		}
		$group = array();
		foreach ( array( 'title', 'location', 'menu_order', 'position', 'style', 'active', 'nf' ) as $setting ) {
			if ( self::normal( $after[ $setting ] ?? null ) !== self::normal( $old[ $setting ] ?? null ) ) {
				$group[] = $setting;
			}
		}
		$same = array() === $added && array() === $removed && array() === $renamed && array() === $changed && array() === $retyped && array() === $group;
		return array(
			'key'          => (string) $after['key'],
			'title'        => (string) ( $after['title'] ?? '' ),
			'status'       => $same ? 'unchanged' : 'changed',
			'added'        => $added,
			'removed'      => $removed,
			'renamed'      => $renamed,
			'changed'      => $changed,
			'type_changes' => $retyped,
			'group'        => $group,
		);
	}

	/**
	 * One type change, with whether stored values move between tables.
	 *
	 * @param string              $key     Field key.
	 * @param array<string,mixed> $before  On the site.
	 * @param array<string,mixed> $after   Incoming.
	 * @param callable|null       $counter Value counter.
	 * @return array<string,mixed>
	 */
	private static function typeChange( string $key, array $before, array $after, ?callable $counter ): array {
		$moves = self::storage( $before ) !== self::storage( $after );
		return array(
			'key'         => $key,
			'from'        => (string) ( $before['type'] ?? '' ),
			'to'          => (string) ( $after['type'] ?? '' ),
			'moves_data'  => $moves,
			'value_count' => ( $moves && null !== $counter ) ? $counter( $key ) : null,
		);
	}

	/**
	 * Settings of a field that differ, by name.
	 *
	 * @param array<string,mixed> $after Incoming.
	 * @param array<string,mixed> $old   On the site.
	 * @return string[]
	 */
	private static function settingsChanged( array $after, array $old ): array {
		$names = array_diff( array_unique( array_merge( array_keys( $after ), array_keys( $old ) ) ), self::STRUCTURAL );
		$out   = array();
		foreach ( $names as $name ) {
			if ( self::normal( $after[ $name ] ?? null ) !== self::normal( $old[ $name ] ?? null ) ) {
				$out[] = (string) $name;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Storage of a field as a comparable string.
	 *
	 * @param array<string,mixed> $field Field.
	 * @return string
	 */
	private static function storage( array $field ): string {
		if ( ! isset( $field['type'] ) ) {
			return '';
		}
		[ $table, $multi ] = TypeMap::storage( $field );
		return $table->value . ( $multi ? '*' : '' );
	}

	/**
	 * Every field of a list, sub fields included, by key.
	 *
	 * @param array<mixed> $fields Fields.
	 * @return array<string,array<string,mixed>>
	 */
	private static function flatten( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ! is_string( $field['key'] ?? null ) ) {
				continue;
			}
			$out[ $field['key'] ] = $field;
			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$out = array_merge( $out, self::flatten( $field['sub_fields'] ) );
			}
		}
		return $out;
	}

	/**
	 * Field keys the file puts in one collection while another collection on the site already owns them.
	 *
	 * @param array<int,array<string,mixed>>    $incoming Incoming collections.
	 * @param array<string,array<string,mixed>> $current  Collections on the site.
	 * @return array<int,array<string,string>> Each: field, file (collection in the file), site (collection that owns it).
	 */
	private static function collisions( array $incoming, array $current ): array {
		$owner = array();
		foreach ( $current as $gkey => $group ) {
			foreach ( array_keys( self::flatten( (array) ( $group['fields'] ?? array() ) ) ) as $fkey ) {
				$owner[ $fkey ] = (string) $gkey;
			}
		}
		$out = array();
		foreach ( $incoming as $group ) {
			$gkey = (string) ( $group['key'] ?? '' );
			foreach ( array_keys( self::flatten( (array) ( $group['fields'] ?? array() ) ) ) as $fkey ) {
				if ( isset( $owner[ $fkey ] ) && $owner[ $fkey ] !== $gkey ) {
					$out[] = array(
						'field' => $fkey,
						'file'  => $gkey,
						'site'  => $owner[ $fkey ],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * A value in a form that compares the way ACF does: numbers and their strings, and on/off, are the same.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function normal( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'normal' ), $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		return null === $value ? '' : (string) $value;
	}
}
