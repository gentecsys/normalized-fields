<?php
/**
 * Internal and external link values (WP 4.3c2).
 *
 * @package NF
 */

use NFields\Acf\ComplexFormatters;
use NFields\Acf\LinkValue;

/**
 * LinkValue and the link formatter.
 */
class LinkValueTest extends WP_UnitTestCase {

	/**
	 * An internal link stores the post ID and the current permalink; an external one drops both extras.
	 */
	public function test_normalize(): void {
		$id    = self::factory()->post->create();
		$inner = LinkValue::normalize(
			array(
				'url'     => 'https://stale.example',
				'title'   => 'T',
				'target'  => '',
				'type'    => 'internal',
				'post_id' => (string) $id,
			)
		);
		$this->assertSame( get_permalink( $id ), $inner['url'] );
		$this->assertSame( $id, $inner['post_id'] );
		$this->assertSame( 'internal', $inner['type'] );

		$outer = LinkValue::normalize(
			array(
				'url'     => 'https://example.org',
				'type'    => 'external',
				'post_id' => $id,
			)
		);
		$this->assertSame(
			array(
				'url'     => 'https://example.org',
				'type'    => null,
				'post_id' => null,
			),
			$outer
		);

		$missing = LinkValue::normalize(
			array(
				'url'     => 'https://example.org',
				'type'    => 'internal',
				'post_id' => 999999,
			)
		);
		$this->assertNull( $missing['post_id'] );
		$this->assertNull( $missing['type'] );
	}

	/**
	 * Reading follows a slug change and fills an empty title from the post.
	 */
	public function test_internal_link_follows_slug(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$id     = self::factory()->post->create(
			array(
				'post_title' => 'Hello',
				'post_name'  => 'before',
			)
		);
		$stored = LinkValue::normalize(
			array(
				'url'     => '',
				'title'   => '',
				'target'  => '',
				'type'    => 'internal',
				'post_id' => $id,
			)
		);
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => 'after',
			)
		);
		$fmt   = new ComplexFormatters();
		$value = $fmt->link( $stored, 0, array( 'return_format' => 'array' ) );
		$this->assertSame( get_permalink( $id ), $value['url'] );
		$this->assertStringContainsString( 'after', $value['url'] );
		$this->assertSame( 'Hello', $value['title'] );
		$this->assertSame( 'internal', $value['type'] );
		$this->assertSame( get_permalink( $id ), $fmt->link( $stored, 0, array( 'return_format' => 'url' ) ) );
	}

	/**
	 * An external link reads exactly as ACF returns it.
	 */
	public function test_external_link_unchanged(): void {
		$link = array(
			'title'  => 'T',
			'url'    => 'https://example.org',
			'target' => '_blank',
		);
		$this->assertSame( $link, ( new ComplexFormatters() )->link( $link, 0, array( 'return_format' => 'array' ) ) );
	}

	/**
	 * "Link to" and the post type setting are enforced.
	 */
	public function test_error(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$link = array(
			'url'     => 'x',
			'type'    => 'internal',
			'post_id' => $page,
		);
		$this->assertNull( LinkValue::error( array( 'link_to' => 'both' ), $link ) );
		$this->assertNotNull( LinkValue::error( array( 'link_to' => 'external' ), $link ) );
		$this->assertNotNull( LinkValue::error( array( 'link_to' => 'internal' ), array( 'url' => 'https://example.org' ) ) );
		$this->assertNotNull( LinkValue::error( array( 'post_type' => array( 'post' ) ), $link ) );
		$this->assertNull( LinkValue::error( array( 'post_type' => array( 'page' ) ), $link ) );
		$this->assertNull( LinkValue::error( array(), '' ) );
	}
}
