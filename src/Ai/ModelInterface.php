<?php
/**
 * A model call, so tests can use a mock provider.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * Sends one prompt and returns the raw JSON text and the token count when known.
 */
interface ModelInterface {

	/**
	 * Run a prompt that must answer in JSON matching a schema.
	 *
	 * @param string              $prompt Prompt text.
	 * @param array<string,mixed> $schema JSON schema of the answer.
	 * @return array{text:string,tokens:?int}|\WP_Error
	 */
	public function generate( string $prompt, array $schema ): array|\WP_Error;
}
