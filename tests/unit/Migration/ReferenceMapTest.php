<?php
/**
 * Reference mapping inside field values (imports).
 *
 * @package NF
 */

use NFields\Migration\ReferenceMap;

/**
 * Posts, users and terms, internal links, Groups (nested) and Series rows.
 */
class ReferenceMapTest extends WP_UnitTestCase {

	/**
	 * Old to new IDs.
	 *
	 * @var array<string,array<int,int>>
	 */
	private const MAPS = array(
		'post' => array(
			10 => 110,
			11 => 111,
		),
		'user' => array( 5 => 55 ),
		'term' => array( 7 => 77 ),
	);

	/**
	 * A Group with an image, a nested Group with a relationship and a link, and a Series of Groups.
	 *
	 * @return array<string,mixed>
	 */
	private function hero(): array {
		return array(
			'name'       => 'hero',
			'type'       => 'group',
			'sub_fields' => array(
				array(
					'name' => 'image',
					'type' => 'image',
				),
				array(
					'name' => 'caption',
					'type' => 'text',
				),
				array(
					'name'       => 'more',
					'type'       => 'group',
					'sub_fields' => array(
						array(
							'name' => 'related',
							'type' => 'relationship',
						),
						array(
							'name' => 'cta',
							'type' => 'link',
						),
					),
				),
				array(
					'name'       => 'cards',
					'type'       => 'repeater',
					'sub_fields' => array(
						array(
							'name'       => 'box',
							'type'       => 'group',
							'sub_fields' => array(
								array(
									'name' => 'pic',
									'type' => 'image',
								),
								array(
									'name' => 'owner',
									'type' => 'user',
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Every reference inside a Group is mapped, at any depth; misses carry the sub-field path.
	 */
	public function test_group_references_at_any_depth(): void {
		$value = array(
			'image'   => 10,
			'caption' => '11',
			'more'    => array(
				'related' => array( 11, 99 ),
				'cta'     => array(
					'url'     => 'https://old.example/contact',
					'title'   => 'Contact',
					'type'    => 'internal',
					'post_id' => 10,
				),
			),
			'cards'   => array(
				array(
					'box' => array(
						'pic'   => 11,
						'owner' => 5,
					),
				),
				array(
					'box' => array(
						'pic'   => 98,
						'owner' => 5,
					),
				),
			),
		);
		$miss  = array();
		$out   = ReferenceMap::value( $this->hero(), $value, self::MAPS, $miss );
		$this->assertSame( 110, $out['image'] );
		$this->assertSame( '11', $out['caption'], 'Text is never touched.' );
		$this->assertSame( array( 111, 99 ), $out['more']['related'] );
		$this->assertSame( 110, $out['more']['cta']['post_id'] );
		$this->assertSame( 'Contact', $out['more']['cta']['title'] );
		$this->assertSame( 111, $out['cards'][0]['box']['pic'] );
		$this->assertSame( 55, $out['cards'][0]['box']['owner'] );
		$this->assertSame( 98, $out['cards'][1]['box']['pic'] );
		$this->assertSame(
			array(
				array(
					'old' => 99,
					'sub' => 'more.related',
				),
				array(
					'old' => 98,
					'sub' => 'cards.box.pic',
				),
			),
			$miss
		);
	}

	/**
	 * Only internal links are mapped; an external link keeps its parts, and a missing post is listed.
	 */
	public function test_links(): void {
		$link     = array(
			'name' => 'cta',
			'type' => 'link',
		);
		$external = array(
			'url'     => 'https://example.org/',
			'type'    => null,
			'post_id' => 10,
		);
		$miss     = array();
		$this->assertSame( $external, ReferenceMap::value( $link, $external, self::MAPS, $miss ) );
		$out = ReferenceMap::value(
			$link,
			array(
				'type'    => 'internal',
				'post_id' => 42,
			),
			self::MAPS,
			$miss
		);
		$this->assertSame( 42, $out['post_id'] );
		$this->assertSame(
			array(
				array(
					'old' => 42,
					'sub' => '',
				),
			),
			$miss
		);
	}

	/**
	 * A kind without a map is left as it is (the WXR import maps posts only); holds() finds nested references.
	 */
	public function test_unmapped_kinds_and_holds(): void {
		$miss = array();
		$user = array(
			'name' => 'owner',
			'type' => 'user',
		);
		$this->assertSame( 5, ReferenceMap::value( $user, 5, array( 'post' => self::MAPS['post'] ), $miss ) );
		$this->assertSame( array(), $miss );
		$this->assertTrue( ReferenceMap::holds( $this->hero(), array( 'post' ) ) );
		$this->assertFalse( ReferenceMap::holds( $user, array( 'post' ) ) );
		$this->assertFalse(
			ReferenceMap::holds(
				array(
					'type'       => 'group',
					'sub_fields' => array(
						array(
							'name' => 'a',
							'type' => 'text',
						),
					),
				),
				array( 'post' )
			)
		);
	}
}
