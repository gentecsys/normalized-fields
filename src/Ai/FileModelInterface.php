<?php
/**
 * A model call that can also read one file.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * Sends a prompt with one file attached, through the provider's own file input.
 */
interface FileModelInterface extends ModelInterface {

	/**
	 * Run a prompt with a file that must answer in JSON matching a schema.
	 *
	 * @param string              $prompt Prompt text.
	 * @param array<string,mixed> $schema JSON schema of the answer.
	 * @param string              $path   Absolute path of the file.
	 * @param string              $mime   MIME type of the file.
	 * @return array{text:string,tokens:?int}|\WP_Error
	 */
	public function generateFromFile( string $prompt, array $schema, string $path, string $mime ): array|\WP_Error;
}
