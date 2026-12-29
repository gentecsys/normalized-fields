<?php
/**
 * Tests for collection presentation settings.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Collections\CollectionSanitizer;
use NFields\Collections\Presentation;

/**
 * Presentation tests.
 */
class PresentationTest extends WP_UnitTestCase {

	/**
	 * Unknown values fall back to the defaults; known ones are kept.
	 */
	public function test_of_normalises(): void {
		$this->assertSame(
			array(
				'position'              => 'normal',
				'style'                 => 'default',
				'label_placement'       => 'top',
				'instruction_placement' => 'label',
				'menu_order'            => 0,
				'hide_on_screen'        => array(),
			),
			Presentation::of( array( 'position' => 'floating' ) )
		);
		$look = Presentation::of(
			array(
				'position'       => 'side',
				'style'          => 'seamless',
				'menu_order'     => '4',
				'hide_on_screen' => array( 'tags', '<script>', 'the_content' ),
			)
		);
		$this->assertSame( 'side', $look['position'] );
		$this->assertSame( 'seamless', $look['style'] );
		$this->assertSame( 4, $look['menu_order'] );
		$this->assertSame( array( 'the_content', 'tags' ), $look['hide_on_screen'] );
	}

	/**
	 * Boxes sort by order, then title.
	 */
	public function test_sort(): void {
		$sorted = Presentation::sort(
			array(
				array(
					'title'      => 'B',
					'menu_order' => 1,
				),
				array(
					'title'      => 'C',
					'menu_order' => 0,
				),
				array( 'title' => 'A' ),
			)
		);
		$this->assertSame( array( 'A', 'C', 'B' ), array_column( $sorted, 'title' ) );
	}

	/**
	 * Saving a collection stores valid presentation keys.
	 */
	public function test_sanitizer_stores_presentation(): void {
		$group = ( new CollectionSanitizer() )->sanitize(
			array(
				'title'           => 'Shown',
				'fields'          => array(),
				'position'        => 'side',
				'label_placement' => 'wide',
				'menu_order'      => 7,
			)
		);
		$this->assertIsArray( $group );
		$this->assertSame( 'side', $group['position'] );
		$this->assertSame( 'top', $group['label_placement'] );
		$this->assertSame( 7, $group['menu_order'] );
	}

	/**
	 * Setting keys with a hyphen, such as ACF's `aria-label`, keep their name when a collection is saved.
	 */
	public function test_sanitizer_keeps_hyphenated_setting_keys(): void {
		$group = ( new CollectionSanitizer() )->sanitize(
			array(
				'title'  => 'Hyphens',
				'fields' => array(
					array(
						'key'        => 'field_aria',
						'name'       => 'aria',
						'label'      => 'Aria',
						'type'       => 'text',
						'aria-label' => 'Search terms',
					),
				),
			)
		);
		$this->assertIsArray( $group );
		$this->assertSame( 'Search terms', $group['fields'][0]['aria-label'] ?? null );
		$this->assertArrayNotHasKey( 'arialabel', $group['fields'][0] );
	}
}
