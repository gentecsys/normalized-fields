<?php
/**
 * Settings of the AI features, kept in the `nfields_ai_settings` option.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * AI is off by default. When on, the admin picks the post types the features may touch and the fields to leave out.
 */
final class AiSettings {

	/**
	 * Option key.
	 */
	public const OPTION = 'nfields_ai_settings';

	/**
	 * Whether the AI features are on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return '1' === $this->all()['enabled'];
	}

	/**
	 * Post types the AI features may read and fill.
	 *
	 * @return string[]
	 */
	public function allowedPostTypes(): array {
		return $this->all()['post_types'];
	}

	/**
	 * Field names the admin excluded.
	 *
	 * @return string[]
	 */
	public function excludedFields(): array {
		return $this->all()['exclude'];
	}

	/**
	 * Stored settings, every key present.
	 *
	 * @return array{enabled:string,post_types:string[],exclude:string[]}
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		return $this->sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Merge and store settings; unknown keys are dropped.
	 *
	 * @param array<string,mixed> $changes Changes by key.
	 * @return array{enabled:string,post_types:string[],exclude:string[]} The stored settings.
	 */
	public function update( array $changes ): array {
		$merged = $this->sanitize( array_merge( $this->all(), $changes ) );
		update_option( self::OPTION, $merged, false );
		return $merged;
	}

	/**
	 * Keep only the known keys in their expected shape.
	 *
	 * @param array<string,mixed> $input Raw settings.
	 * @return array{enabled:string,post_types:string[],exclude:string[]}
	 */
	public function sanitize( array $input ): array {
		return array(
			'enabled'    => in_array( $input['enabled'] ?? '0', array( '1', 1, true ), true ) ? '1' : '0',
			'post_types' => $this->keys( $input['post_types'] ?? array(), 'sanitize_key' ),
			'exclude'    => $this->keys( $input['exclude'] ?? array(), 'sanitize_text_field' ),
		);
	}

	/**
	 * A list of short unique strings.
	 *
	 * @param mixed    $value    Raw list.
	 * @param callable $sanitize Per-item sanitiser.
	 * @return string[]
	 */
	private function keys( mixed $value, callable $sanitize ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$clean = mb_substr( (string) $sanitize( (string) $item ), 0, 100 );
			if ( '' !== $clean ) {
				$out[ $clean ] = $clean;
			}
		}
		return array_values( $out );
	}
}
