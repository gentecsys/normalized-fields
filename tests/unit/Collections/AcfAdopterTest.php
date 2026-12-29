<?php
/**
 * Tests for moving an ACF field group into NF.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Collections\AcfAdopter;
use NFields\Collections\CollectionSanitizer;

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
				'name'       => 'Prénom',
				'sub_fields' => array(
					array(
						'key'  => 'Bad Key',
						'name' => 'inner',
					),
				),
			),
		);
		$this->assertSame( array( 'Prénom', 'Bad Key' ), AcfAdopter::unsafeFields( $fields ) );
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

	/**
	 * Text without tags stays as typed; the edit form gets allowed tags only, through sub fields.
	 */
	public function test_plain_text_stays_and_display_is_filtered(): void {
		foreach ( array( 'Bed & breakfast', '5 < 10 > 3', '5 < 10', "Two\nlines" ) as $text ) {
			$this->assertSame( $text, CollectionSanitizer::html( $text ) );
		}
		$this->assertStringNotContainsString( 'onerror', CollectionSanitizer::html( '<img src=x onerror=alert(1)>a' ) );
		$shown = CollectionSanitizer::forDisplay(
			array(
				array(
					'instructions' => 'A & B',
					'sub_fields'   => array( array( 'message' => '<a href="javascript:x()" onclick="y()">Terms</a>' ) ),
				),
			)
		);
		$this->assertSame( 'A & B', $shown[0]['instructions'] );
		$this->assertStringContainsString( 'Terms</a>', $shown[0]['sub_fields'][0]['message'] );
		$this->assertStringNotContainsString( 'onclick', $shown[0]['sub_fields'][0]['message'] );
		$this->assertStringNotContainsString( 'javascript:', $shown[0]['sub_fields'][0]['message'] );
	}

	/**
	 * A key used twice, also in a sub field, is listed: the sanitizer would give the second one a new key.
	 */
	public function test_unsafe_fields_lists_repeated_keys(): void {
		$fields = array(
			array(
				'key'  => 'field_a',
				'name' => 'a',
			),
			array(
				'key'        => 'field_b',
				'name'       => 'b',
				'sub_fields' => array(
					array(
						'key'  => 'field_a',
						'name' => 'c',
					),
				),
			),
		);
		$this->assertSame( array( 'field_a' ), AcfAdopter::unsafeFields( $fields ) );
	}

	/**
	 * A Message field gets its text as HTML, following its settings; scripts never pass.
	 */
	public function test_message_html_follows_the_field_settings(): void {
		$html = static fn( array $more ): string => CollectionSanitizer::forDisplay( array( array( 'type' => 'message' ) + $more ) )[0]['message_html'];
		$this->assertSame( "<p>A &amp; <b>B</b></p>\n", $html( array( 'message' => 'A & <b>B</b>' ) ) );
		$this->assertSame(
			'&lt;b&gt;B&lt;/b&gt;',
			$html(
				array(
					'message'   => '<b>B</b>',
					'esc_html'  => 1,
					'new_lines' => '',
				)
			)
		);
		$this->assertStringContainsString(
			'<br />',
			$html(
				array(
					'message'   => "One\nTwo",
					'new_lines' => 'br',
				)
			)
		);
		$this->assertStringNotContainsString( '<script', $html( array( 'message' => '<script>x()</script>Hi' ) ) );
	}
}
