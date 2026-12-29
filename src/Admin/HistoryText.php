<?php
/**
 * Field values as short text for the options page history.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Core\PluginSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a raw value into what people know it by: a title instead of a post ID, a label instead of a choice key. For a
 * Series or a group, only the rows and sub fields that differ from the other value are named.
 */
final class HistoryText {

	/**
	 * Longest text returned.
	 */
	private const MAX = 240;

	/**
	 * Constructor.
	 *
	 * @param PluginSettings $settings Plugin settings (date formats).
	 */
	public function __construct( private readonly PluginSettings $settings ) {}

	/**
	 * Both sides of a change as text.
	 *
	 * @param array<string,mixed> $field Field definition; an empty one when the field is gone.
	 * @param mixed               $before   Raw value before.
	 * @param mixed               $after   Raw value after.
	 * @return array{0:string,1:string} Texts; '' for an empty value.
	 */
	public function pair( array $field, mixed $before, mixed $after ): array {
		return array( self::shorten( $this->text( $field, $before, $after ) ), self::shorten( $this->text( $field, $after, $before ) ) );
	}

	/**
	 * Whether two raw values are the same for a person: every kind of empty value is the same.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $a     Raw value.
	 * @param mixed               $b     Raw value.
	 * @return bool
	 */
	public static function same( array $field, mixed $a, mixed $b ): bool {
		$empty = static fn( mixed $v ): bool => in_array( $v, array( null, '', false, array() ), true ) || ( 'true_false' === ( $field['type'] ?? '' ) && in_array( $v, array( 0, '0' ), true ) );
		return ( $empty( $a ) && $empty( $b ) ) || wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/**
	 * A whole value as text, not shortened; passwords inside a Series or group are left out.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Raw value.
	 * @return string
	 */
	public function full( array $field, mixed $value ): string {
		return $this->text( $field, $value, null );
	}

	/**
	 * One value as text.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Raw value.
	 * @param mixed               $other The value on the other side of the change.
	 * @return string
	 */
	private function text( array $field, mixed $value, mixed $other ): string {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'true_false' === $type ) {
			return empty( $value ) ? __( 'No', 'normalized-fields' ) : __( 'Yes', 'normalized-fields' );
		}
		if ( in_array( $value, array( null, '', false, array() ), true ) ) {
			return '';
		}
		if ( 'repeater' === $type && is_array( $value ) ) {
			return $this->rows( $field, array_values( $value ), is_array( $other ) ? array_values( $other ) : array() );
		}
		if ( 'group' === $type && is_array( $value ) ) {
			return $this->parts( $field, $value, is_array( $other ) ? $other : array() );
		}
		if ( 'link' === $type && is_array( $value ) ) {
			return trim( (string) ( $value['title'] ?? '' ) . ' ' . (string) ( $value['url'] ?? '' ) );
		}
		if ( 'google_map' === $type && is_array( $value ) ) {
			return (string) ( $value['address'] ?? '' );
		}
		if ( in_array( $type, array( 'date_picker', 'date_time_picker', 'time_picker' ), true ) && is_string( $value ) ) {
			return $this->date( $field, $value );
		}
		$out = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			if ( is_scalar( $item ) ) {
				$out[] = $this->item( $type, $field, (string) $item );
			}
		}
		$text = implode( ', ', $out );
		if ( ! is_string( $value ) ) {
			return $text;
		}
		$plain = trim( wp_strip_all_tags( $text, true ) );
		// A change of markup alone would read as no change without the tags.
		return '' === $plain || ( is_string( $other ) && trim( wp_strip_all_tags( $other, true ) ) === $plain ) ? $text : $plain;
	}

	/**
	 * One scalar: a title, a name or a choice label where the type stores an ID or a key.
	 *
	 * @param string              $type  Field type.
	 * @param array<string,mixed> $field Field definition.
	 * @param string              $item  Stored value.
	 * @return string
	 */
	private function item( string $type, array $field, string $item ): string {
		if ( in_array( $type, array( 'select', 'checkbox', 'radio', 'button_group' ), true ) ) {
			$label = is_array( $field['choices'] ?? null ) ? ( $field['choices'][ $item ] ?? $item ) : $item;
			return is_scalar( $label ) ? wp_strip_all_tags( (string) $label ) : $item;
		}
		if ( ! ctype_digit( $item ) ) {
			return $item;
		}
		$id   = (int) $item;
		$name = '';
		switch ( $type ) {
			case 'image':
			case 'file':
			case 'gallery':
			case 'post_object':
			case 'page_link':
			case 'relationship':
				$post = get_post( $id );
				// The title of a post this user may not read stays out.
				if ( $post instanceof \WP_Post && ( 'attachment' === $post->post_type || is_post_publicly_viewable( $post ) || current_user_can( 'read_post', $id ) ) ) {
					$name = $post->post_title;
				}
				break;
			case 'user':
				$user = get_userdata( $id );
				$name = $user ? $user->display_name : '';
				break;
			case 'taxonomy':
			case 'nav_menu':
				$term = get_term( $id );
				$name = $term instanceof \WP_Term ? $term->name : '';
				break;
			default:
				return $item;
		}
		return '' === $name ? '#' . $item : $name;
	}

	/**
	 * A stored date in the field's display format.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param string              $value Stored date.
	 * @return string
	 */
	private function date( array $field, string $value ): string {
		$stored = array(
			'date_picker'      => '!Ymd',
			'date_time_picker' => '!Y-m-d H:i:s',
			'time_picker'      => '!H:i:s',
		);
		$date   = \DateTimeImmutable::createFromFormat( $stored[ (string) $field['type'] ], $value, new \DateTimeZone( 'UTC' ) );
		return false === $date ? $value : (string) wp_date( $this->settings->format( $field, 'display' ), $date->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * The rows of a Series that differ, after the number of rows.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param array<int,mixed>    $rows  Rows.
	 * @param array<int,mixed>    $other Rows on the other side.
	 * @return string
	 */
	private function rows( array $field, array $rows, array $other ): string {
		/* translators: %d: number of rows. */
		$out = array( sprintf( _n( '%d row', '%d rows', count( $rows ), 'normalized-fields' ), count( $rows ) ) );
		foreach ( $rows as $i => $row ) {
			$there = $other[ $i ] ?? null;
			if ( ! is_array( $row ) || wp_json_encode( $row ) === wp_json_encode( $there ) ) {
				continue;
			}
			$parts = $this->parts( $field, $row, is_array( $there ) ? $there : array() );
			if ( '' !== $parts ) {
				/* translators: 1: row number, 2: the row's values. */
				$out[] = sprintf( __( 'Row %1$d: %2$s', 'normalized-fields' ), $i + 1, $parts );
			}
		}
		return implode( '. ', $out );
	}

	/**
	 * The sub fields of a row or group that differ, each with its label.
	 *
	 * @param array<string,mixed> $field Series or group definition.
	 * @param array<mixed>        $row   Values by sub field key or name.
	 * @param array<mixed>        $other Values on the other side.
	 * @return string
	 */
	private function parts( array $field, array $row, array $other ): string {
		$out = array();
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
			if ( ! is_array( $sub ) || 'password' === ( $sub['type'] ?? '' ) ) {
				continue;
			}
			$here  = $row[ (string) $sub['key'] ] ?? ( $row[ (string) $sub['name'] ] ?? null );
			$there = $other[ (string) $sub['key'] ] ?? ( $other[ (string) $sub['name'] ] ?? null );
			if ( self::same( $sub, $here, $there ) ) {
				continue;
			}
			$text  = $this->text( $sub, $here, $there );
			$out[] = (string) ( $sub['label'] ?? $sub['name'] ) . ': ' . ( '' === $text ? __( '(empty)', 'normalized-fields' ) : $text );
		}
		return implode( ', ', $out );
	}

	/**
	 * Cut a long text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function shorten( string $text ): string {
		return mb_strlen( $text ) > self::MAX ? mb_substr( $text, 0, self::MAX - 1 ) . '…' : $text;
	}
}
