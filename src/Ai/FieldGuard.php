<?php
/**
 * Decides which fields may be sent to a model.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * Password, user and email fields, and any field the admin excluded, never reach a model.
 */
final class FieldGuard {

	/**
	 * Field types that are never sent.
	 */
	public const BLOCKED_TYPES = array( 'password', 'user', 'email' );

	/**
	 * Constructor.
	 *
	 * @param AiSettings $settings AI settings.
	 */
	public function __construct( private readonly AiSettings $settings ) {}

	/**
	 * Whether a field may be sent to a model.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return bool
	 */
	public function allows( array $field ): bool {
		$type = (string) ( $field['type'] ?? '' );
		$name = (string) ( $field['name'] ?? '' );
		if ( '' === $name || in_array( $type, self::BLOCKED_TYPES, true ) ) {
			return false;
		}
		if ( ! empty( $field['nfields_ai_exclude'] ) ) {
			return false;
		}
		return ! in_array( $name, $this->settings->excludedFields(), true );
	}

	/**
	 * Whether the AI features may touch a post type.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public function allowsPostType( string $post_type ): bool {
		return $this->settings->enabled() && in_array( $post_type, $this->settings->allowedPostTypes(), true );
	}

	/**
	 * The fields of a collection that may be sent.
	 *
	 * @param array<int,array<string,mixed>> $fields Field definitions.
	 * @return array<int,array<string,mixed>>
	 */
	public function filter( array $fields ): array {
		return array_values( array_filter( $fields, fn( $field ) => is_array( $field ) && $this->allows( $field ) ) );
	}
}
