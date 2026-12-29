<?php
/**
 * Validation and sanitising of a collection definition received from the admin.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * Turns request input into a safe collection array. Keys are restricted to `[a-z0-9_]`, strings are sanitised,
 * nesting and field count are capped, and flexible content is refused (no flexible content field in NF).
 */
final class CollectionSanitizer {

	public const MAX_FIELDS = 500;
	public const MAX_DEPTH  = 8;

	/**
	 * Field types a collection may hold (no flexible content, ADR-0008). Filter `nfields/collections/field_types` adds more.
	 */
	public const TYPES = array(
		'text',
		'textarea',
		'number',
		'range',
		'email',
		'url',
		'password',
		'image',
		'file',
		'wysiwyg',
		'oembed',
		'gallery',
		'select',
		'checkbox',
		'radio',
		'button_group',
		'true_false',
		'link',
		'post_object',
		'page_link',
		'relationship',
		'taxonomy',
		'user',
		'google_map',
		'date_picker',
		'date_time_picker',
		'time_picker',
		'color_picker',
		'message',
		'accordion',
		'tab',
		'group',
		'repeater',
		'clone',
	);

	/**
	 * Field keys seen in the current run, to refuse a key used twice.
	 *
	 * @var array<string,true>
	 */
	private array $seen = array();

	/**
	 * Count of fields seen in the current run.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Whether the current run refuses bad keys and unknown types (admin saves) or repairs them (imports, duplicates).
	 *
	 * @var bool
	 */
	private bool $strict = false;

	/**
	 * Sanitise a collection.
	 *
	 * @param array<string,mixed> $input Raw collection.
	 * @param string|null         $key   Fixed key (update), or null to take or generate one.
	 * @param bool                $strict Refuse blank labels, invalid or duplicate field keys and unknown types; false regenerates keys and accepts any type.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function sanitize( array $input, ?string $key = null, bool $strict = false ): array|\WP_Error {
		$this->strict = $strict;
		$this->count  = 0;
		$this->seen   = array();
		$title        = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		if ( '' === $title ) {
			return new \WP_Error( 'nfields_collection_title', __( 'A collection needs a title.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$key = $key ?? ( isset( $input['key'] ) ? (string) $input['key'] : '' );
		if ( '' === $key ) {
			$key = 'group_' . strtolower( wp_generate_password( 13, false ) );
		}
		if ( 1 !== preg_match( '/^group_[a-z0-9_]{1,60}$/', $key ) ) {
			return new \WP_Error( 'nfields_collection_key', __( 'A collection key starts with group_ and holds lowercase letters, digits and underscores.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$fields = $this->fields( $input['fields'] ?? array(), 1 );
		if ( $fields instanceof \WP_Error ) {
			return $fields;
		}
		$group = $this->clean( $input, 1 );
		unset( $group['ID'], $group['local'], $group['_valid'], $group['nfields_source'] );
		$group['key']      = $key;
		$group['title']    = $title;
		$group['fields']   = $fields;
		$group['active']   = ! isset( $input['active'] ) || filter_var( $input['active'], FILTER_VALIDATE_BOOLEAN );
		$group['location'] = is_array( $group['location'] ?? null ) ? $group['location'] : array();
		return array_merge( $group, Presentation::of( $group ) );
	}

	/**
	 * Every field key in a sanitised collection, through `sub_fields`.
	 *
	 * @param array<string,mixed> $group Sanitised collection.
	 * @return string[]
	 */
	public static function fieldKeys( array $group ): array {
		$out   = array();
		$stack = (array) ( $group['fields'] ?? array() );
		while ( array() !== $stack ) {
			$field = array_pop( $stack );
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( isset( $field['key'] ) ) {
				$out[] = (string) $field['key'];
			}
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				$stack[] = $sub;
			}
		}
		return $out;
	}

	/**
	 * A field name: letters of either case, digits, underscores and hyphens. Case is kept, as in ACF, because templates
	 * ask for a field by its exact name.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	public static function fieldName( string $name ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $name );
	}

	/**
	 * Text that may hold markup: allowed tags stay and scripts go. Text without tags stays as typed:
	 * wp_kses_post() would turn "A & B" into "A &amp; B", and sanitize_textarea_field() "5 < 10" into "5 &lt; 10".
	 *
	 * @param string $text Text or HTML.
	 * @return string
	 */
	public static function html( string $text ): string {
		return 1 === preg_match( '/<[a-z!\/]/i', $text ) ? wp_kses_post( $text ) : trim( wp_check_invalid_utf8( $text ) );
	}

	/**
	 * A Message field's text as HTML, following its "Show HTML as text" and "New lines" settings.
	 *
	 * @param array<mixed> $field Message field.
	 * @return string
	 */
	private static function messageHtml( array $field ): string {
		$text = is_string( $field['message'] ?? null ) ? $field['message'] : '';
		$html = empty( $field['esc_html'] ) ? wp_kses_post( $text ) : esc_html( $text );
		return match ( $field['new_lines'] ?? 'wpautop' ) {
			'wpautop' => wpautop( $html ),
			'br'      => nl2br( $html ),
			default   => $html,
		};
	}

	/**
	 * Fields as the edit form may show them: it draws tags in instructions and messages, so those are sanitised here
	 * whatever registered the field, through `sub_fields`.
	 *
	 * @param array<mixed> $fields Fields.
	 * @return array<mixed>
	 */
	public static function forDisplay( array $fields ): array {
		foreach ( $fields as $i => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			foreach ( array( 'message', 'instructions' ) as $name ) {
				if ( isset( $field[ $name ] ) && is_string( $field[ $name ] ) ) {
					$field[ $name ] = self::html( $field[ $name ] );
				}
			}
			if ( 'message' === ( $field['type'] ?? '' ) ) {
				$field['message_html'] = self::messageHtml( $field );
			}
			if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$field['sub_fields'] = self::forDisplay( $field['sub_fields'] );
			}
			$fields[ $i ] = $field;
		}
		return $fields;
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
				return new \WP_Error( 'nfields_collection_too_big', __( 'The collection has too many fields or levels.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$type = sanitize_key( (string) ( $field['type'] ?? '' ) );
			if ( '' === $type ) {
				return new \WP_Error( 'nfields_field_type', __( 'Every field needs a type.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			if ( 'flexible_content' === $type ) {
				return new \WP_Error( 'nfields_field_flexible', __( 'Flexible content is not supported.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			/**
			 * Filters the field types a collection may hold.
			 *
			 * @param string[] $types Type slugs.
			 */
			$types = (array) apply_filters( 'nfields/collections/field_types', self::TYPES ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( $this->strict && ! in_array( $type, $types, true ) ) {
				return new \WP_Error( 'nfields_field_type_unknown', __( 'Unknown field type.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			if ( $this->strict && '' === trim( sanitize_text_field( (string) ( $field['label'] ?? '' ) ) ) ) {
				return new \WP_Error( 'nfields_field_label', __( 'Every field needs a label.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$subs = $this->fields( $field['sub_fields'] ?? array(), $depth + 1 );
			if ( $subs instanceof \WP_Error ) {
				return $subs;
			}
			$clean = $this->clean( $field, 1 );
			unset( $clean['ID'], $clean['parent'], $clean['menu_order'] );
			$fkey = (string) ( $clean['key'] ?? '' );
			$bad  = '' !== $fkey && 1 !== preg_match( '/^field_[a-z0-9_]{1,60}$/', $fkey );
			if ( $bad && $this->strict ) {
				return new \WP_Error( 'nfields_field_key', __( 'A field key starts with field_ and holds lowercase letters, digits and underscores.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			if ( isset( $this->seen[ $fkey ] ) && $this->strict ) {
				return new \WP_Error( 'nfields_field_key_duplicate', __( 'A field key is used twice in this collection.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			if ( '' === $fkey || $bad || isset( $this->seen[ $fkey ] ) ) {
				do {
					$fkey = 'field_' . strtolower( wp_generate_password( 13, false ) );
				} while ( isset( $this->seen[ $fkey ] ) );
			}
			$this->seen[ $fkey ] = true;
			$clean['key']        = $fkey;
			$clean['name']       = self::fieldName( (string) ( $clean['name'] ?? '' ) );
			$clean['type']       = $type;
			foreach ( array( 'message', 'instructions' ) as $html ) {
				if ( isset( $field[ $html ] ) && is_string( $field[ $html ] ) ) {
					$clean[ $html ] = self::html( $field[ $html ] );
				}
			}
			if ( 'wysiwyg' === $type && isset( $field['default_value'] ) && is_string( $field['default_value'] ) ) {
				$clean['default_value'] = self::html( $field['default_value'] );
			}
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
				$k = preg_replace( '/[^a-z0-9_-]/i', '', $k ); // Hyphens stay: ACF settings such as `aria-label` use them.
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
