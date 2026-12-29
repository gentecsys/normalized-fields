<?php
/**
 * The model call through core's AI Client.
 *
 * @package NF
 */

/**
 * With no AI provider connected, the call says so instead of passing on core's generic error.
 */
class AiCoreModelTest extends WP_UnitTestCase {

	/**
	 * No provider is connected in the test site, so the call reports nfields_ai_unavailable and does not send.
	 */
	public function test_no_provider_is_reported(): void {
		$result = ( new NFields\Ai\CoreModel() )->generate(
			'An event with a price',
			array(
				'type'       => 'object',
				'properties' => array( 'title' => array( 'type' => 'string' ) ),
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'nfields_ai_unavailable', $result->get_error_code() );
	}

	/**
	 * Core's builder takes a file through its magic `with_file`, so a file call reaches the provider check
	 * (nfields_ai_unavailable here) instead of being refused as unsupported.
	 */
	public function test_file_call_uses_cores_file_input(): void {
		$path = wp_tempnam( 'nfields-ai.pdf' );
		file_put_contents( $path, "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n%%EOF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = ( new NFields\Ai\CoreModel() )->generateFromFile(
			'An event with a price',
			array(
				'type'       => 'object',
				'properties' => array( 'title' => array( 'type' => 'string' ) ),
			),
			$path,
			'application/pdf'
		);
		wp_delete_file( $path );
		$this->assertWPError( $result );
		$this->assertSame( 'nfields_ai_unavailable', $result->get_error_code() );
	}
}
