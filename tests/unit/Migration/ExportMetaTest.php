<?php
/**
 * NF values in WordPress (WXR) exports (WP 4.6c).
 *
 * @package NF
 */

use NF\Migration\ExportMeta;

/**
 * The export output gets wp:postmeta rows for meta that only NF holds.
 */
class ExportMetaTest extends WP_UnitTestCase {

	/**
	 * Post whose full-array read is faked.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * Fake the meta API's full-array read: one key core holds, two that only NF holds.
	 */
	public function set_up() {
		parent::set_up();
		$this->post_id = self::factory()->post->create();
		update_post_meta( $this->post_id, 'held', 'in core' );
		$id    = $this->post_id;
		$calls = 0;
		add_filter(
			'get_post_metadata',
			static function ( $check, $object_id, $key ) use ( $id, &$calls ) {
				// ExportMeta reads the full array first, then core's own rows: only the first read is faked.
				if ( $object_id !== $id || '' !== $key ) {
					return $check;
				}
				++$calls;
				if ( 0 === $calls % 2 ) {
					return $check;
				}
				return array(
					'held'   => array( 'in core' ),
					'title'  => array( 'a]]>b' ),
					'_title' => array( 'field_x' ),
				);
			},
			10,
			3
		);
	}

	/**
	 * A sample item as core prints it.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private function item( int $id ): string {
		return "\t<item>\n\t\t<title>T</title>\n\t\t<wp:post_id>$id</wp:post_id>\n\t\t<wp:postmeta>\n\t\t\t<wp:meta_key>held</wp:meta_key>\n\t\t\t<wp:meta_value>in core</wp:meta_value>\n\t\t</wp:postmeta>\n\t</item>\n";
	}

	/**
	 * Only keys wp_postmeta lacks are added, once, inside the item.
	 */
	public function test_adds_nf_only_rows(): void {
		$out = ( new ExportMeta() )->addTo( $this->item( $this->post_id ) );
		$this->assertSame( 1, substr_count( $out, '<wp:meta_key><![CDATA[title]]>' ) );
		$this->assertSame( 1, substr_count( $out, '<wp:meta_key><![CDATA[_title]]>' ) );
		$this->assertStringContainsString( 'field_x', $out );
		$this->assertSame( 1, substr_count( $out, '>held<' ) );
		$this->assertStringContainsString( 'a]]]]><![CDATA[>b', $out );
		$this->assertStringEndsWith( "</wp:postmeta>\n\t</item>\n", $out );
	}

	/**
	 * Keys the site asks the exporter to skip stay out.
	 */
	public function test_skip_filter_is_honoured(): void {
		add_filter( 'wxr_export_skip_postmeta', static fn( $skip, $key ) => '_title' === $key ? true : $skip, 10, 2 );
		$out = ( new ExportMeta() )->addTo( $this->item( $this->post_id ) );
		$this->assertStringNotContainsString( '[_title]]>', $out );
		$this->assertStringContainsString( '[title]]>', $out );
	}

	/**
	 * Output arriving in pieces, even cut inside an item, ends up the same as one block.
	 */
	public function test_chunks_are_joined_at_item_ends(): void {
		$all   = "<channel>\n" . $this->item( $this->post_id ) . $this->item( $this->post_id ) . '</channel>';
		$whole = ( new ExportMeta() )->addTo( $all );
		$svc   = new ExportMeta();
		$out   = '';
		foreach ( str_split( $all, 37 ) as $i => $piece ) {
			$out .= $svc->filter( $piece, 0 );
		}
		$out .= $svc->filter( '', PHP_OUTPUT_HANDLER_FINAL );
		$this->assertSame( $whole, $out );
		$this->assertSame( 2, substr_count( $out, '[title]]>' ) );
	}

	/**
	 * An item without a post ID, or output with no items, passes through unchanged.
	 */
	public function test_other_output_is_unchanged(): void {
		$svc = new ExportMeta();
		$this->assertSame( '<rss></rss>', $svc->addTo( '<rss></rss>' ) );
		$this->assertSame( "\t<item>\n\t</item>\n", $svc->addTo( "\t<item>\n\t</item>\n" ) );
	}
}
