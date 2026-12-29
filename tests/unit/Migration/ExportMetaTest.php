<?php
/**
 * NF values in WordPress (WXR) exports (WP 4.6c).
 *
 * @package NF
 */

use NFields\Migration\ExportMeta;

/**
 * The export output gets wp:postmeta rows for meta that only NF holds, inside the right item.
 */
class ExportMetaTest extends WP_UnitTestCase {

	/**
	 * Posts whose full-array read is faked.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Fake the meta API's full-array read for two posts: one key core holds, two that only NF holds.
	 */
	public function set_up() {
		parent::set_up();
		$this->posts = array( self::factory()->post->create(), self::factory()->post->create() );
		$posts       = $this->posts;
		$calls       = array();
		foreach ( $posts as $id ) {
			update_post_meta( $id, 'held', 'in core' );
		}
		add_filter(
			'get_post_metadata',
			static function ( $check, $object_id, $key ) use ( $posts, &$calls ) {
				// ExportMeta reads the full array first, then core's own rows: only the first of each pair is faked.
				if ( ! in_array( $object_id, $posts, true ) || '' !== $key ) {
					return $check;
				}
				$calls[ $object_id ] = ( $calls[ $object_id ] ?? 0 ) + 1;
				if ( 0 === $calls[ $object_id ] % 2 ) {
					return $check;
				}
				return array(
					'held'   => array( 'in core' ),
					'title'  => array( 'a]]>b ' . $object_id ),
					'_title' => array( 'field_x' ),
				);
			},
			10,
			3
		);
	}

	/**
	 * An item as core's exporter prints it (indentation included).
	 *
	 * @param int    $id   Post ID.
	 * @param string $body Post content.
	 * @param string $note Comment content.
	 * @return string
	 */
	private function item( int $id, string $body = 'B', string $note = 'C' ): string {
		return "\t<item>\n\t\t<title><![CDATA[T]]></title>\n\t\t<content:encoded><![CDATA[$body]]></content:encoded>\n"
			. "\t\t<wp:post_id>$id</wp:post_id>\n\t\t\t\t\t\t<wp:postmeta>\n\t\t<wp:meta_key><![CDATA[held]]></wp:meta_key>\n"
			. "\t\t<wp:meta_value><![CDATA[in core]]></wp:meta_value>\n\t\t</wp:postmeta>\n"
			. "\t\t\t\t\t\t\t<wp:comment>\n\t\t\t<wp:comment_content><![CDATA[$note]]></wp:comment_content>\n\t\t</wp:comment>\n"
			. "\t\t\t\t\t\t</item>\n";
	}

	/**
	 * Run an export the way core does: header, then `the_post` before each item, then the footer.
	 *
	 * @param array<int,string> $items       Item output by post ID.
	 * @param callable|null     $inside_item Called halfway through each item's output.
	 * @return string
	 */
	private function export( array $items, ?callable $inside_item = null ): string {
		$svc = new ExportMeta();
		ob_start();
		$svc->start();
		echo "<rss>\n<channel>\n\t<title>Site</title>\n";
		foreach ( $items as $id => $xml ) {
			do_action( 'the_post', get_post( $id ) );
			$half = intdiv( strlen( $xml ), 2 );
			echo substr( $xml, 0, $half ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( null !== $inside_item ) {
				$inside_item();
			}
			echo substr( $xml, $half ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo "</channel>\n</rss>\n";
		ob_end_flush();
		return (string) ob_get_clean();
	}

	/**
	 * The meta of one item, parsed from the output.
	 *
	 * @param string $xml Export output.
	 * @param int    $id  Post ID.
	 * @return array<string,string[]>
	 */
	private function metaOf( string $xml, int $id ): array {
		$doc = simplexml_load_string( str_replace( array( '<wp:', '</wp:', '<content:', '</content:' ), array( '<wp_', '</wp_', '<c_', '</c_' ), $xml ) );
		$this->assertNotFalse( $doc, 'The export is well-formed XML.' );
		foreach ( $doc->channel->item as $item ) {
			if ( (int) $item->wp_post_id === $id ) {
				$meta = array();
				foreach ( $item->wp_postmeta as $row ) {
					$meta[ (string) $row->wp_meta_key ][] = (string) $row->wp_meta_value;
				}
				return $meta;
			}
		}
		return array();
	}

	/**
	 * Each item gets its own NF-only rows, once, and keeps the rows core printed.
	 */
	public function test_adds_nfields_only_rows_to_each_item(): void {
		list( $one, $two ) = $this->posts;
		$out               = $this->export(
			array(
				$one => $this->item( $one ),
				$two => $this->item( $two ),
			)
		);
		foreach ( array( $one, $two ) as $id ) {
			$meta = $this->metaOf( $out, $id );
			$this->assertSame( array( 'in core' ), $meta['held'] );
			$this->assertSame( array( 'a]]>b ' . $id ), $meta['title'] );
			$this->assertSame( array( 'field_x' ), $meta['_title'] );
		}
		$this->assertStringContainsString( "</wp:postmeta>\n\t\t\t\t\t\t</item>", $out );
		$this->assertStringEndsWith( "</channel>\n</rss>\n", $out );
	}

	/**
	 * Keys the site asks the exporter to skip stay out.
	 */
	public function test_skip_filter_is_honoured(): void {
		add_filter( 'wxr_export_skip_postmeta', static fn( $skip, $key ) => '_title' === $key ? true : $skip, 10, 2 );
		$id   = $this->posts[0];
		$meta = $this->metaOf( $this->export( array( $id => $this->item( $id ) ) ), $id );
		$this->assertArrayNotHasKey( '_title', $meta );
		$this->assertArrayHasKey( 'title', $meta );
	}

	/**
	 * Item tags and post IDs inside a post's text or a comment do not move the rows.
	 */
	public function test_text_that_looks_like_markup_does_not_move_rows(): void {
		list( $one, $two ) = $this->posts;
		$body              = "x\n\t\t\t\t\t\t</item>\n<wp:post_id>$two</wp:post_id>";
		$note              = "y\n\t\t\t\t\t\t</item>\n";
		$out               = $this->export(
			array(
				$one => $this->item( $one, $body, $note ),
				$two => $this->item( $two ),
			)
		);
		$this->assertSame( array( 'a]]>b ' . $one ), $this->metaOf( $out, $one )['title'] );
		$this->assertSame( array( 'a]]>b ' . $two ), $this->metaOf( $out, $two )['title'] );
		$this->assertSame( 2, substr_count( $out, '<wp:meta_key><![CDATA[title]]>' ) );
	}

	/**
	 * A flush by other code, or a `the_post` for another post, in the middle of an item changes nothing.
	 */
	public function test_mid_item_flush_and_setup_are_ignored(): void {
		list( $one, $two ) = $this->posts;
		$items             = array(
			$one => $this->item( $one ),
			$two => $this->item( $two ),
		);
		$plain             = $this->export( $items );
		$other             = self::factory()->post->create();
		$noisy             = $this->export(
			$items,
			static function () use ( $other ): void {
				ob_flush();
				do_action( 'the_post', get_post( $other ) );
			}
		);
		$this->assertSame( $plain, $noisy );
	}

	/**
	 * Output with no items passes through unchanged, and the buffer closes with the export.
	 */
	public function test_other_output_is_unchanged(): void {
		$level = ob_get_level();
		$this->assertSame( "<rss>\n<channel>\n\t<title>Site</title>\n</channel>\n</rss>\n", $this->export( array() ) );
		$this->assertSame( $level, ob_get_level() );
	}
}
