<?php
/**
 * The model call through core's WordPress AI Client.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Ai;

/**
 * Providers and keys come from WordPress Connectors; NF stores none.
 */
final class CoreModel implements ModelInterface {

	/**
	 * Whether core's AI Client exists and a connected provider can generate text. The AI Client existing is not
	 * enough: without a provider every call fails.
	 *
	 * @return bool
	 */
	public static function connected(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return false;
		}
		return (bool) wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation();
	}

	/**
	 * Run a prompt that must answer in JSON matching a schema.
	 *
	 * @param string              $prompt Prompt text.
	 * @param array<string,mixed> $schema JSON schema of the answer.
	 * @return array{text:string,tokens:?int}|\WP_Error
	 */
	public function generate( string $prompt, array $schema ): array|\WP_Error {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error( 'nf_ai_unavailable', __( 'The WordPress AI Client is not available.', 'normalized-fields' ) );
		}
		$builder = wp_ai_client_prompt( $prompt );
		$builder->as_json_response( $schema );
		// Without a connected provider core only answers "invalid argument"; say what is actually missing.
		if ( ! $builder->is_supported_for_text_generation() ) {
			return new \WP_Error( 'nf_ai_unavailable', __( 'No AI provider is connected. Connect one under Settings, Connectors in WordPress.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		$text = $builder->generate_text();
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		return array(
			'text'   => is_string( $text ) ? $text : '',
			'tokens' => null,
		);
	}
}
