<?php
/**
 * ACF value hooks and scalar field type formatting in standalone mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Core\PluginSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers what ACF registers for reading values when ACF is not loaded:
 * - the `/type=`, `/name=` and `/key=` variations of `acf/load_value` and `acf/format_value`;
 * - `load_value` and `format_value` callbacks of the scalar field types, on their `/type=` hooks;
 * - the `acf` kses context and the `acf_the_content` filter chain used by WYSIWYG fields.
 */
final class Formatters {

	/**
	 * Field types that escape their own HTML in format_value (ACF's `escaping_html` support).
	 *
	 * @var string[]
	 */
	private const ESCAPING = array( 'url', 'wysiwyg', 'oembed' );

	/**
	 * Filters with variations, and the argument index of the field array.
	 *
	 * @var array<string,int>
	 */
	private const VARIATIONS = array(
		'acf/load_value'   => 2,
		'acf/format_value' => 2,
	);

	/**
	 * Default oEmbed size, as ACF's field type.
	 */
	private const OEMBED_WIDTH  = 640;
	private const OEMBED_HEIGHT = 390;

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( array_keys( self::VARIATIONS ) as $filter ) {
			add_filter( $filter, array( $this, 'variations' ), 10, 10 );
		}
		$formats = array(
			'textarea'         => 'textarea',
			'url'              => 'url',
			'true_false'       => 'trueFalse',
			'select'           => 'choices',
			'radio'            => 'choices',
			'button_group'     => 'choices',
			'checkbox'         => 'checkbox',
			'date_picker'      => 'datePicker',
			'date_time_picker' => 'date',
			'time_picker'      => 'date',
			'color_picker'     => 'color',
			'wysiwyg'          => 'wysiwyg',
			'oembed'           => 'oembed',
		);
		foreach ( $formats as $type => $method ) {
			add_filter( 'acf/format_value/type=' . $type, array( $this, $method ), 10, 4 );
		}
		add_filter( 'acf/load_value/type=select', array( $this, 'loadSelect' ), 10, 3 );
		add_filter( 'acf/load_value/type=radio', array( $this, 'loadRadio' ) );
		add_filter( 'acf/load_value/type=button_group', array( $this, 'loadRadio' ) );
		add_filter( 'wp_kses_allowed_html', array( self::class, 'ksesContext' ), 0, 2 );
		self::addContentFilters();
	}

	/**
	 * Whether a field type escapes its own HTML when asked (`acf_field_type_supports( $type, 'escaping_html' )`).
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	public static function escapesHtml( string $type ): bool {
		return in_array( $type, self::ESCAPING, true );
	}

	/**
	 * `acf_esc_html()`: HTML filtered to the tags allowed in post content; false for non-scalars.
	 *
	 * @param mixed $value Value.
	 * @return string|false
	 */
	public static function escHtml( mixed $value = '' ): string|false {
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		return wp_kses( (string) $value, 'acf' );
	}

	/**
	 * Escape a formatted value, mapping arrays deeply, as ACF does for field types that don't escape themselves.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function escDeep( mixed $value ): mixed {
		return is_array( $value ) ? map_deep( $value, array( self::class, 'escHtml' ) ) : self::escHtml( $value );
	}

	/**
	 * Filter wp_kses_allowed_html: the `acf` context allows the tags of post content.
	 *
	 * @param mixed  $tags    Allowed tags.
	 * @param string $context Context.
	 * @return mixed
	 */
	public static function ksesContext( mixed $tags, $context = '' ): mixed {
		global $allowedposttags;
		return 'acf' === $context ? $allowedposttags : $tags;
	}

	/**
	 * Apply the `/type=`, `/name=` and `/key=` variations of the current filter, in that order.
	 *
	 * @param mixed ...$args Filter arguments; the field array sits at the filter's index.
	 * @return mixed
	 */
	public function variations( ...$args ): mixed {
		global $wp_filter;
		$filter = (string) current_filter();
		$field  = $args[ self::VARIATIONS[ $filter ] ?? 2 ] ?? null;
		if ( ! is_array( $field ) ) {
			return $args[0] ?? null;
		}
		foreach ( array( 'type', 'name', 'key' ) as $variation ) {
			if ( isset( $field[ "_$variation" ] ) ) {
				$value = $field[ "_$variation" ];
			} elseif ( isset( $field[ $variation ] ) ) {
				$value = $field[ $variation ];
			} else {
				continue;
			}
			if ( ! isset( $wp_filter[ "$filter/$variation=$value" ] ) && ! isset( $wp_filter['all'] ) ) {
				continue; // Most have no callback.
			}
			$args[0] = apply_filters_ref_array( "$filter/$variation=$value", $args ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- ACF hook names.
		}
		return $args[0];
	}

	/**
	 * Select load_value: a list when multiple, otherwise the first element of a list.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function loadSelect( mixed $value, mixed $post_id, array $field ): mixed {
		if ( ! empty( $field['multiple'] ) ) {
			return self::isEmpty( $value ) ? array() : (array) $value;
		}
		return is_array( $value ) ? reset( $value ) : $value;
	}

	/**
	 * Radio and button group load_value: the last element of a list.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public function loadRadio( mixed $value ): mixed {
		return is_array( $value ) ? array_pop( $value ) : $value;
	}

	/**
	 * Textarea: paragraphs or line breaks per `new_lines`.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function textarea( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $value ) || ! is_string( $value ) ) {
			return $value;
		}
		$lines = $field['new_lines'] ?? '';
		if ( 'wpautop' === $lines ) {
			return wpautop( $value );
		}
		return 'br' === $lines ? nl2br( $value ) : $value;
	}

	/**
	 * URL: escaped when HTML-safe output is asked for.
	 *
	 * @param mixed               $value       Value.
	 * @param mixed               $post_id     ACF post ID.
	 * @param array<string,mixed> $field       Field.
	 * @param bool                $escape_html Escape.
	 * @return mixed
	 */
	public function url( mixed $value, mixed $post_id, array $field, $escape_html = false ): mixed {
		return $escape_html ? esc_url( (string) $value ) : $value;
	}

	/**
	 * True / false: a boolean.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public function trueFalse( mixed $value ): bool {
		return ! empty( $value );
	}

	/**
	 * Select, radio and button group: value, label or both per `return_format`, element by element for lists.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function choices( mixed $value, mixed $post_id, array $field ): mixed {
		if ( ! is_array( $value ) ) {
			return self::choice( $value, $field );
		}
		foreach ( $value as $i => $item ) {
			$value[ $i ] = self::choice( $item, $field );
		}
		return $value;
	}

	/**
	 * Checkbox: always a list, then formatted as select values.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function checkbox( mixed $value, mixed $post_id, array $field ): mixed {
		if ( self::isEmpty( $value ) ) {
			return array();
		}
		return $this->choices( (array) $value, $post_id, $field );
	}

	/**
	 * Date picker: formatted per `return_format` (raw when the legacy `save_format` is set).
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function datePicker( mixed $value, mixed $post_id, array $field ): mixed {
		if ( ! empty( $field['save_format'] ) ) {
			return $value;
		}
		return self::formatDate( $value, ( new PluginSettings() )->format( $field + array( 'type' => 'date_picker' ) ) );
	}

	/**
	 * Date-time and time pickers: formatted per `return_format`.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function date( mixed $value, mixed $post_id, array $field ): mixed {
		$field['type'] = 'time_picker' === ( $field['type'] ?? '' ) ? 'time_picker' : 'date_time_picker';
		return self::formatDate( $value, ( new PluginSettings() )->format( $field ) );
	}

	/**
	 * Colour picker: the string, or red/green/blue/alpha when `return_format` is `array`.
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function color( mixed $value, mixed $post_id, array $field ): mixed {
		if ( 'array' !== ( $field['return_format'] ?? 'string' ) ) {
			return $value;
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( 1 === preg_match( '/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $value, $m ) ) {
			return self::rgba( hexdec( $m[1] ), hexdec( $m[2] ), hexdec( $m[3] ), 1.0 );
		}
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i', $value, $m ) ) {
			return self::rgba( hexdec( $m[1] . $m[1] ), hexdec( $m[2] . $m[2] ), hexdec( $m[3] . $m[3] ), 1.0 );
		}
		if ( 1 === preg_match( '/^rgba?\(([0-9,.]+)\)/i', $value, $m ) ) {
			$parts = explode( ',', $m[1] );
			if ( 4 === count( $parts ) || 3 === count( $parts ) ) {
				return self::rgba( (int) $parts[0], (int) $parts[1], (int) $parts[2], (float) ( $parts[3] ?? 1 ) );
			}
		}
		return self::rgba( 0, 0, 0, 0.0 );
	}

	/**
	 * WYSIWYG: run through `acf_the_content` (escaped first when asked), with `]]>` made safe.
	 *
	 * @param mixed               $value       Value.
	 * @param mixed               $post_id     ACF post ID.
	 * @param array<string,mixed> $field       Field.
	 * @param bool                $escape_html Escape.
	 * @return mixed
	 */
	public function wysiwyg( mixed $value, mixed $post_id, array $field, $escape_html = false ): mixed {
		if ( empty( $value ) || ! is_string( $value ) ) {
			return $value;
		}
		$escape = array( self::class, 'escHtml' );
		if ( $escape_html ) {
			add_filter( 'acf_the_content', $escape, 1 );
		}
		$value = apply_filters( 'acf_the_content', $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- ACF's hook.
		if ( $escape_html ) {
			remove_filter( 'acf_the_content', $escape, 1 );
		}
		return str_replace( ']]>', ']]&gt;', (string) $value );
	}

	/**
	 * The oEmbed HTML for the URL, at the field's size (640 × 390 when unset).
	 *
	 * @param mixed               $value   Value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function oembed( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $value ) ) {
			return $value;
		}
		$size  = array(
			'width'  => ! empty( $field['width'] ) ? $field['width'] : self::OEMBED_WIDTH,
			'height' => ! empty( $field['height'] ) ? $field['height'] : self::OEMBED_HEIGHT,
		);
		$embed = wp_oembed_get( (string) $value, $size );
		if ( ! $embed && isset( $GLOBALS['wp_embed'] ) && $GLOBALS['wp_embed'] instanceof \WP_Embed ) {
			$embed = $GLOBALS['wp_embed']->shortcode( $size, (string) $value );
		}
		return $embed;
	}

	/**
	 * Mirror the `the_content` filters on `acf_the_content`, once.
	 *
	 * @return void
	 */
	private static function addContentFilters(): void {
		if ( false !== has_filter( 'acf_the_content', 'wpautop' ) ) {
			return;
		}
		$filters = array(
			array( 'capital_P_dangit', 11 ),
			array( 'wptexturize', 10 ),
			array( 'convert_smilies', 20 ),
			array( 'wpautop', 10 ),
			array( 'shortcode_unautop', 10 ),
			array( 'wp_filter_content_tags', 10 ),
			array( 'do_shortcode', 11 ),
		);
		foreach ( $filters as [ $callback, $priority ] ) {
			add_filter( 'acf_the_content', $callback, $priority );
		}
		if ( isset( $GLOBALS['wp_embed'] ) && $GLOBALS['wp_embed'] instanceof \WP_Embed ) {
			add_filter( 'acf_the_content', array( $GLOBALS['wp_embed'], 'run_shortcode' ), 8 );
			add_filter( 'acf_the_content', array( $GLOBALS['wp_embed'], 'autoembed' ), 8 );
		}
	}

	/**
	 * One choice per `return_format`.
	 *
	 * @param mixed               $value Value.
	 * @param array<string,mixed> $field Field.
	 * @return mixed
	 */
	private static function choice( mixed $value, array $field ): mixed {
		if ( self::isEmpty( $value ) ) {
			return $value;
		}
		$choices = isset( $field['choices'] ) && is_array( $field['choices'] ) ? $field['choices'] : array();
		$label   = ( is_int( $value ) || is_string( $value ) ) && isset( $choices[ $value ] ) ? $choices[ $value ] : $value;
		$format  = $field['return_format'] ?? 'value';
		if ( 'label' === $format ) {
			return $label;
		}
		if ( 'array' === $format ) {
			return array(
				'value' => $value,
				'label' => $label,
			);
		}
		return $value;
	}

	/**
	 * Date formats seen, and whether they are only digits of the date (no time, no month or day names).
	 *
	 * @var array<string,bool>
	 */
	private static array $plain = array();

	/**
	 * Format a date as `acf_format_date()` does: an 8-digit `Ymd` or date string through strtotime, other numbers as timestamps.
	 *
	 * @param mixed  $value  Value.
	 * @param string $format Date format.
	 * @return mixed
	 */
	private static function formatDate( mixed $value, string $format ): mixed {
		if ( ! $value || ( ! is_string( $value ) && ! is_int( $value ) ) ) {
			return $value;
		}
		$timestamp = is_numeric( $value ) && 8 !== strlen( (string) $value ) ? (int) $value : strtotime( (string) $value );
		if ( is_int( $timestamp ) && ! has_filter( 'date_i18n' ) && ! has_filter( 'wp_date' ) ) {
			if ( ! isset( self::$plain[ $format ] ) ) {
				self::$plain[ $format ] = 1 === preg_match( '/^[dYmyjnLN\s\/.,:_-]+$/', $format );
			}
			if ( self::$plain[ $format ] ) {
				return gmdate( $format, $timestamp ); // Digits only: the same in every language and time zone.
			}
		}
		// An unparsable string gives false, which date_i18n() reads as "now", as in ACF.
		return date_i18n( $format, false === $timestamp ? false : $timestamp );
	}

	/**
	 * Whether a value is empty for ACF (`acf_is_empty()`): falsy and not numeric.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function isEmpty( mixed $value ): bool {
		return ! $value && ! is_numeric( $value );
	}

	/**
	 * Colour parts.
	 *
	 * @param int|float $red   Red.
	 * @param int|float $green Green.
	 * @param int|float $blue  Blue.
	 * @param float     $alpha Alpha.
	 * @return array{red:int|float,green:int|float,blue:int|float,alpha:float}
	 */
	private static function rgba( int|float $red, int|float $green, int|float $blue, float $alpha ): array {
		return array(
			'red'   => $red,
			'green' => $green,
			'blue'  => $blue,
			'alpha' => $alpha,
		);
	}
}
