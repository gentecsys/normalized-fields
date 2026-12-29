<?php
/**
 * Schema diff (WP 4.5b).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\SchemaIO;

use NFields\Acf\TypeMap;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the collections of a read file with the collections on this site. Pure: no reads or writes; stored value
 * counts come from a callable the caller passes in.
 *
 * Only settings the file holds are compared. One it leaves out keeps the site's value on import, so it is no change;
 * this also keeps defaults that ACF fills in on load (`wrapper`, `aria-label`, ...) from showing up everywhere.
 */
final class SchemaDiff {

	/**
	 * Field keys that say where a field sits or what it is, or that ACF adds on load; not compared as settings.
	 *
	 * @var string[]
	 */
	private const FIELD_IGNORED = array( 'key', 'name', 'type', 'sub_fields', 'ID', 'parent', 'menu_order', '_name', '_valid', 'prefix', 'local', 'id', 'class', 'value', '_prepare' );

	/**
	 * Collection keys that are not settings, or that change on every save.
	 *
	 * @var string[]
	 */
	private const GROUP_IGNORED = array( 'key', 'fields', 'ID', 'local', '_valid', 'nfields_source', 'modified', 'nfields_hash', 'local_file' );

	/**
	 * Settings whose key order is what editors see.
	 *
	 * @var string[]
	 */
	private const ORDERED = array( 'choices' );

	/**
	 * Field settings ACF and the registry fill in when a stored field leaves them out: absent compares as these.
	 *
	 * @var array<string,mixed>
	 */
	private const FIELD_DEFAULTS = array(
		'required'          => 0,
		'conditional_logic' => 0,
	);

	/**
	 * Compare a file with the site.
	 *
	 * @param array<int,array<string,mixed>>    $incoming Collections of a {@see SchemaReader} result.
	 * @param array<string,array<string,mixed>> $current  Collections on the site, by key.
	 * @param callable(string):(int|null)|null  $counter  Stored value count for a field key; null when unknown.
	 * @return array{collections:array<int,array<string,mixed>>,collisions:array<int,array<string,string>>,totals:array<string,int>}
	 *         Per collection: key, title, status (new, changed, unchanged), added, removed, renamed (key, from, to),
	 *         moved (key, from, to: parent field key or '' for the top level, value_count), changed (key, settings),
	 *         type_changes (key, from, to, moves_data, value_count), group (collection settings, and `field_order`).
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
			$totals['moves'] += count( array_filter( array_column( $entry['type_changes'], 'moves_data' ) ) ) + count( $entry['moved'] );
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
	 * @param array<string,mixed> $file     Incoming.
	 * @param array<string,mixed> $site     On the site.
	 * @param callable|null       $counter Value counter.
	 * @return array<string,mixed>
	 */
	private static function collection( array $file, array $site, ?callable $counter ): array {
		$n       = self::flatten( (array) ( $file['fields'] ?? array() ) );
		$o       = self::flatten( (array) ( $site['fields'] ?? array() ) );
		$added   = array_keys( array_diff_key( $n, $o ) );
		$removed = array_keys( array_diff_key( $o, $n ) );
		$renamed = array();
		$moved   = array();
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
			if ( $field['_parent'] !== $before['_parent'] ) { // Into or out of a Series or group: the values mean something else.
				$moved[] = array(
					'key'         => $fkey,
					'from'        => $before['_parent'],
					'to'          => $field['_parent'],
					'value_count' => null === $counter ? null : $counter( $fkey ),
				);
			}
			if ( (string) ( $field['type'] ?? '' ) !== (string) ( $before['type'] ?? '' ) || self::storage( $field ) !== self::storage( $before ) ) {
				$retyped[] = self::typeChange( $fkey, $before, $field, $counter );
			}
			$settings = self::settingsChanged( $field, $before, self::FIELD_IGNORED );
			if ( array() !== $settings ) {
				$changed[] = array(
					'key'      => $fkey,
					'settings' => $settings,
				);
			}
		}
		$group = self::settingsChanged( $file, $site, self::GROUP_IGNORED );
		if ( self::order( $n, $o ) ) {
			$group[] = 'field_order';
		}
		$same = array() === $added && array() === $removed && array() === $renamed && array() === $moved && array() === $changed && array() === $retyped && array() === $group;
		return array(
			'key'          => (string) $file['key'],
			'title'        => (string) ( $file['title'] ?? '' ),
			'status'       => $same ? 'unchanged' : 'changed',
			'added'        => $added,
			'removed'      => $removed,
			'renamed'      => $renamed,
			'moved'        => $moved,
			'changed'      => $changed,
			'type_changes' => $retyped,
			'group'        => $group,
		);
	}

	/**
	 * Whether fields that stay under the same parent come in another order.
	 *
	 * @param array<string,array<string,mixed>> $n Incoming fields, flattened.
	 * @param array<string,array<string,mixed>> $o Fields on the site, flattened.
	 * @return bool
	 */
	private static function order( array $n, array $o ): bool {
		$kept = static fn( array $a, array $b ): array => array_keys(
			array_filter( $a, static fn( array $f, string $k ): bool => isset( $b[ $k ] ) && $b[ $k ]['_parent'] === $f['_parent'], ARRAY_FILTER_USE_BOTH )
		);
		return $kept( $n, $o ) !== $kept( $o, $n );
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
	 * Settings the file holds that differ from the site's, by name.
	 *
	 * @param array<string,mixed> $file     Incoming.
	 * @param array<string,mixed> $site     On the site.
	 * @param string[]            $ignored Keys that are not settings.
	 * @return string[]
	 */
	private static function settingsChanged( array $file, array $site, array $ignored ): array {
		$out = array();
		foreach ( $file as $name => $value ) {
			$name = (string) $name;
			if ( in_array( $name, $ignored, true ) || '_parent' === $name ) {
				continue;
			}
			$have = array_key_exists( $name, $site ) ? $site[ $name ] : ( self::FIELD_IGNORED === $ignored ? ( self::FIELD_DEFAULTS[ $name ] ?? null ) : null );
			if ( self::setting( $value, $name ) !== self::setting( $have, $name ) ) {
				$out[] = $name;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * A setting in comparable form; no conditional logic reads the same as 0, false or an empty list.
	 *
	 * @param mixed  $value Value.
	 * @param string $name  Setting name.
	 * @return mixed
	 */
	private static function setting( mixed $value, string $name ): mixed {
		$out = self::normal( $value, $name );
		return 'conditional_logic' === $name && in_array( $out, array( '', '0' ), true ) ? '' : $out;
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
	 * Every field of a list, sub fields included, by key, each with `_parent` (the parent field key, '' at the top).
	 *
	 * @param array<mixed> $fields Fields.
	 * @param string       $under Parent field key.
	 * @return array<string,array<string,mixed>>
	 */
	private static function flatten( array $fields, string $under = '' ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ! is_string( $field['key'] ?? null ) ) {
				continue;
			}
			$out[ $field['key'] ] = array( '_parent' => $under ) + $field;
			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$out += self::flatten( $field['sub_fields'], $field['key'] );
			}
		}
		return $out;
	}

	/**
	 * Field keys the file puts in one collection while a collection on the site that the file leaves alone owns them.
	 *
	 * @param array<int,array<string,mixed>>    $incoming Incoming collections.
	 * @param array<string,array<string,mixed>> $current  Collections on the site.
	 * @return array<int,array<string,string>> Each: field, file (collection in the file), site (collection that owns it).
	 */
	private static function collisions( array $incoming, array $current ): array {
		$owner = array();
		$file  = array_flip( array_map( static fn( array $g ): string => (string) ( $g['key'] ?? '' ), $incoming ) );
		foreach ( array_diff_key( $current, $file ) as $gkey => $group ) { // A collection in the file gives up what it no longer lists.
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
	 * A value in a form that compares the way ACF reads it: numbers and their strings are the same, so are on/off and
	 * 1/0, an empty value and a list of empty values (`wrapper`), and objects in any key order except choices.
	 *
	 * @param mixed  $value Value.
	 * @param string $name  Setting name.
	 * @return mixed
	 */
	private static function normal( mixed $value, string $name = '' ): mixed {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = self::normal( $v );
			}
			if ( array() === array_filter( $out, static fn( mixed $v ): bool => '' !== $v ) ) {
				return '';
			}
			if ( ! array_is_list( $out ) && ! in_array( $name, self::ORDERED, true ) ) {
				ksort( $out );
			}
			return $out;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		return null === $value ? '' : (string) $value;
	}
}
