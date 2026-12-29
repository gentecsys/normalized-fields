<?php
/**
 * The model call through core's WordPress AI Client.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * Providers and keys come from WordPress Connectors; NF stores none.
 */
final class CoreModel implements FileModelInterface {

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
		return $this->run( $prompt, $schema, null, '' );
	}

	/**
	 * Run a prompt with one file attached, through core's AI Client.
	 *
	 * @param string              $prompt Prompt text.
	 * @param array<string,mixed> $schema JSON schema of the answer.
	 * @param string              $path   Absolute path of the file.
	 * @param string              $mime   MIME type of the file.
	 * @return array{text:string,tokens:?int}|\WP_Error
	 */
	public function generateFromFile( string $prompt, array $schema, string $path, string $mime ): array|\WP_Error {
		return $this->run( $prompt, $schema, $path, $mime );
	}

	/**
	 * Shared call.
	 *
	 * @param string              $prompt Prompt text.
	 * @param array<string,mixed> $schema JSON schema of the answer.
	 * @param string|null         $path   File path or null.
	 * @param string              $mime   File MIME type.
	 * @return array{text:string,tokens:?int}|\WP_Error
	 */
	private function run( string $prompt, array $schema, ?string $path, string $mime ): array|\WP_Error {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error( 'nfields_ai_unavailable', __( 'The WordPress AI Client is not available.', 'normalized-fields' ) );
		}
		$builder = wp_ai_client_prompt( $prompt );
		$builder->as_json_response( $schema );
		if ( null !== $path ) {
			$data = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload file.
			// Core's builder offers `with_file` through `__call`, so method_exists() would not see it.
			if ( false === $data || ! is_callable( array( $builder, 'with_file' ) ) ) {
				return new \WP_Error( 'nfields_ai_file_unsupported', __( 'This AI provider cannot read files.', 'normalized-fields' ), array( 'status' => 503 ) );
			}
			$builder->with_file( 'data:' . $mime . ';base64,' . base64_encode( $data ), $mime ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- file input encoding.
		}
		// Without a connected provider core only answers "invalid argument"; say what is actually missing.
		if ( ! $builder->is_supported_for_text_generation() ) {
			return new \WP_Error( 'nfields_ai_unavailable', __( 'No AI provider is connected. Connect one under Settings, Connectors in WordPress.', 'normalized-fields' ), array( 'status' => 503 ) );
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
