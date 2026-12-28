<?php
/**
 * Tests for moving an ACF field group into NF.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Collections\AcfAdopter;
use NF\Collections\CollectionSanitizer;

/**
 * Adopter and sanitizer HTML tests.
 */
class AcfAdopterTest extends WP_UnitTestCase {

	/**
	 * Names and keys the sanitizer would change are listed, through sub fields.
	 */
	public function test_unsafe_fields_lists_names_and_keys(): void {
		$fields = array(
			array(
				'key'  => 'field_ok',
				'name' => 'fine_name',
			),
			array(
				'key'        => 'field_group1',
				'name'       => 'Outer',
				'sub_fields' => array(
					array(
						'key'  => 'Bad Key',
						'name' => 'inner',
					),
				),
			),
		);
		$this->assertSame( array( 'Outer', 'Bad Key' ), AcfAdopter::unsafeFields( $fields ) );
		$this->assertSame( array(), AcfAdopter::unsafeFields( array( $fields[0] ) ) );
	}

	/**
	 * Message, instructions and wysiwyg defaults keep allowed HTML and lose scripts.
	 */
	public function test_sanitizer_keeps_allowed_html(): void {
		$group = ( new CollectionSanitizer() )->sanitize(
			array(
				'title'  => 'T',
				'fields' => array(
					array(
						'key'          => 'field_msg',
						'name'         => 'msg',
						'type'         => 'message',
						'message'      => '<p>Hi <strong>there</strong></p><script>x()</script>',
						'instructions' => 'See <a href="https://example.com">docs</a>',
					),
					array(
						'key'           => 'field_wys',
						'name'          => 'wys',
						'type'          => 'wysiwyg',
						'default_value' => '<em>start</em>',
					),
				),
			),
			'group_html'
		);
		$this->assertIsArray( $group );
		$this->assertStringStartsWith( '<p>Hi <strong>there</strong></p>', $group['fields'][0]['message'] );
		$this->assertStringNotContainsString( '<script', $group['fields'][0]['message'] );
		$this->assertStringContainsString( '<a href="https://example.com">docs</a>', $group['fields'][0]['instructions'] );
		$this->assertSame( '<em>start</em>', $group['fields'][1]['default_value'] );
	}
}
