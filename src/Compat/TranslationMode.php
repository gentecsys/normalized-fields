<?php
/**
 * What a translation plugin does with one field when a post is translated.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Per-field translation mode. The values match the ACF Multilingual `wpml_cf_preferences` field setting.
 */
enum TranslationMode: string {

	case Ignore    = 'ignore';
	case Copy      = 'copy';
	case CopyOnce  = 'copy_once';
	case Translate = 'translate';

	/**
	 * Mode from a field definition: the `wpml_cf_preferences` setting (0 ignore, 1 copy, 2 translate, 3 copy once) or
	 * an NF `translations` setting naming the mode. Anything else is `ignore`.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return self
	 */
	public static function fromField( array $field ): self {
		$named = $field['translations'] ?? null;
		if ( is_string( $named ) && null !== self::tryFrom( $named ) ) {
			return self::from( $named );
		}
		return match ( (int) ( $field['wpml_cf_preferences'] ?? 0 ) ) {
			1       => self::Copy,
			2       => self::Translate,
			3       => self::CopyOnce,
			default => self::Ignore,
		};
	}
}
