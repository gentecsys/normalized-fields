<?php
/**
 * NF's own plugin settings, kept in the `nfields_settings` option.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core;

/**
 * Global date and time formats. A field's own format wins, then the global one, then the ACF default.
 */
final class PluginSettings {

	/**
	 * Option key.
	 */
	public const OPTION = 'nfields_settings';

	/**
	 * Format settings by kind and use. An empty global value means "ACF default".
	 */
	public const FORMAT_KEYS = array(
		'date'      => array( 'date_display_format', 'date_return_format' ),
		'date_time' => array( 'date_time_display_format', 'date_time_return_format' ),
		'time'      => array( 'time_display_format', 'time_return_format' ),
	);

	/**
	 * ACF's defaults, used when neither the field nor the global setting has a format.
	 */
	public const DEFAULTS = array(
		'date'      => 'd/m/Y',
		'date_time' => 'd/m/Y g:i a',
		'time'      => 'g:i a',
	);

	/**
	 * Default and largest number of saves kept per options page when the history is on.
	 */
	public const HISTORY_KEEP     = 50;
	public const HISTORY_KEEP_MAX = 1000;

	/**
	 * Longest accepted format string.
	 */
	private const MAX_LENGTH = 40;

	/**
	 * Field type to format kind.
	 */
	private const KIND = array(
		'date_picker'      => 'date',
		'date_time_picker' => 'date_time',
		'time_picker'      => 'time',
	);

	/**
	 * Stored settings, every key present.
	 *
	 * @return array<string,string>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		return $this->sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Merge and store settings; unknown keys are dropped.
	 *
	 * @param array<string,mixed> $changes Changes by key.
	 * @return array<string,string> The stored settings.
	 */
	public function update( array $changes ): array {
		$merged = $this->sanitize( array_merge( $this->all(), $changes ) );
		update_option( self::OPTION, $merged, false );
		return $merged;
	}

	/**
	 * Keep only the known keys as short single-line strings. PHP date format characters only need escaping on output.
	 *
	 * @param array<string,mixed> $input Raw settings.
	 * @return array<string,string>
	 */
	public function sanitize( array $input ): array {
		$clean = array();
		foreach ( self::FORMAT_KEYS as $keys ) {
			foreach ( $keys as $key ) {
				$value         = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : '';
				$clean[ $key ] = mb_substr( $value, 0, self::MAX_LENGTH );
			}
		}
		$clean['options_history']        = in_array( $input['options_history'] ?? '0', array( '1', 1, true ), true ) ? '1' : '0';
		$keep                            = isset( $input['options_history_keep'] ) && is_scalar( $input['options_history_keep'] ) ? absint( $input['options_history_keep'] ) : self::HISTORY_KEEP;
		$clean['options_history_keep']   = (string) ( $keep < 1 ? self::HISTORY_KEEP : min( $keep, self::HISTORY_KEEP_MAX ) );
		$clean['allow_guest_forms']      = in_array( $input['allow_guest_forms'] ?? '0', array( '1', 1, true ), true ) ? '1' : '0';
		$clean['allow_definition_edits'] = in_array( $input['allow_definition_edits'] ?? '0', array( '1', 1, true ), true ) ? '1' : '0';
		$clean['ai_writes']              = in_array( $input['ai_writes'] ?? '0', array( '1', 1, true ), true ) ? '1' : '0';
		$clean['ai_schema_writes']       = in_array( $input['ai_schema_writes'] ?? '0', array( '1', 1, true ), true ) ? '1' : '0';
		return $clean;
	}

	/**
	 * Whether AI agents may write field values through the `nfields/update-fields` ability (off by default).
	 *
	 * @return bool
	 */
	public static function aiWritesAllowed(): bool {
		return '1' === ( ( new self() )->all()['ai_writes'] ?? '0' );
	}

	/**
	 * Whether AI agents may create, change and delete post type and taxonomy definitions (off by default, apart from `ai_writes`).
	 *
	 * @return bool
	 */
	public static function aiSchemaWritesAllowed(): bool {
		return '1' === ( ( new self() )->all()['ai_schema_writes'] ?? '0' );
	}

	/**
	 * The global formats with the ACF default filled in, for the admin screens.
	 *
	 * @return array<string,array<string,string>> Kind (`date`, `date_time`, `time`) to `display` and `return` formats.
	 */
	public function effective(): array {
		$all = $this->all();
		$out = array();
		foreach ( self::DEFAULTS as $kind => $default ) {
			foreach ( array( 'display', 'return' ) as $purpose ) {
				$value                    = $all[ $kind . '_' . $purpose . '_format' ];
				$out[ $kind ][ $purpose ] = '' !== $value ? $value : $default;
			}
		}
		return $out;
	}

	/**
	 * Effective format for a date, date-time or time picker field: field override, then global, then ACF default.
	 *
	 * @param array<string,mixed> $field Field settings.
	 * @param string              $purpose `return` or `display`.
	 * @return string Empty for a type that is not a date type.
	 */
	public function format( array $field, string $purpose = 'return' ): string {
		$kind = self::KIND[ (string) ( $field['type'] ?? '' ) ] ?? '';
		if ( '' === $kind ) {
			return '';
		}
		if ( 'display' !== $purpose ) {
			$purpose = 'return';
		}
		$own = $field[ $purpose . '_format' ] ?? '';
		if ( is_string( $own ) && '' !== $own ) {
			return $own;
		}
		$global = $this->all()[ $kind . '_' . $purpose . '_format' ];
		return '' !== $global ? $global : self::DEFAULTS[ $kind ];
	}
}
