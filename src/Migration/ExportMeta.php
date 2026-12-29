<?php
/**
 * Add NF field values to WordPress (WXR) exports.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Acf\MetaInterceptor;

defined( 'ABSPATH' ) || exit;

/**
 * The core exporter reads wp_postmeta directly, so values that live only in NF's tables would be missing from an
 * export. While the exporter runs, its output goes through a buffer, and each item gets a `wp:postmeta` element for
 * each NF meta key (value in ACF's raw format, with the `_field_key` reference rows) that wp_postmeta does not already
 * hold. The file therefore imports into an ACF site as well as into NF.
 *
 * Core calls setup_postdata() (action `the_post`) for each post just before it prints the post's item. At that point
 * the buffer holds exactly the previous item, so it is flushed there and the rows go before that item's own closing
 * tag. Nothing in the output is searched for item boundaries, so text inside a post, comment or meta value cannot
 * move the rows. Flushes by other code are held back until the item is complete.
 *
 * The values come from the meta API's full-array read, so exactly the fields NF owns are added. Nothing is written.
 */
final class ExportMeta {

	/**
	 * Output buffer level of the export buffer while it is open, else 0.
	 *
	 * @var int
	 */
	private int $level = 0;

	/**
	 * Post whose item the buffer holds (0: none yet).
	 *
	 * @var int
	 */
	private int $current = 0;

	/**
	 * Whether the buffer is being flushed at an item boundary.
	 *
	 * @var bool
	 */
	private bool $boundary = false;

	/**
	 * Output held back from a flush that came mid-item.
	 *
	 * @var string
	 */
	private string $pending = '';

	/**
	 * Start of the export: begin filtering the output.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'export_wp', array( $this, 'start' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			// The `wp export` command writes the file with its own code, which never fires `export_wp`.
			\WP_CLI::add_hook(
				'before_invoke:export',
				static function (): void {
					\WP_CLI::warning( __( 'Normalized Fields values are not included by "wp export". Use Tools > Export in the admin, or "wp nfields content export".', 'normalized-fields' ) );
				}
			);
		}
	}

	/**
	 * Action `export_wp`: buffer the export's output and follow its posts.
	 *
	 * @return void
	 */
	public function start(): void {
		if ( 0 !== $this->level ) {
			return;
		}
		$this->current  = 0;
		$this->pending  = '';
		$this->boundary = false;
		ob_start( array( $this, 'filter' ) );
		$this->level = ob_get_level();
		add_action( 'the_post', array( $this, 'next' ), PHP_INT_MAX );
	}

	/**
	 * Action `the_post`: the exporter is about to print this post's item, so the previous one is complete.
	 *
	 * A `the_post` from code running inside an item (the buffer does not end with a closed item) is ignored.
	 *
	 * @param mixed $post Post being set up.
	 * @return void
	 */
	public function next( mixed $post ): void {
		if ( ! $post instanceof \WP_Post || 0 === $this->level || ob_get_level() !== $this->level ) {
			return;
		}
		if ( 0 !== $this->current && ! str_ends_with( rtrim( $this->pending . (string) ob_get_contents() ), '</item>' ) ) {
			return;
		}
		$this->boundary = true;
		ob_flush();
		$this->boundary = false;
		$this->current  = (int) $post->ID;
	}

	/**
	 * Output handler: the held item gets its NF meta rows once it is complete.
	 *
	 * @param string $chunk Output so far.
	 * @param int    $phase Output handler flags.
	 * @return string
	 */
	public function filter( string $chunk, int $phase = 0 ): string {
		$final = ( $phase & PHP_OUTPUT_HANDLER_FINAL ) !== 0;
		if ( ! $final && ! $this->boundary ) {
			$this->pending .= $chunk;
			return '';
		}
		$ready         = $this->pending . $chunk;
		$this->pending = '';
		if ( 0 !== $this->current ) {
			$ready = $this->addTo( $ready, $this->current );
		}
		if ( $final ) {
			$this->level   = 0;
			$this->current = 0;
			remove_action( 'the_post', array( $this, 'next' ), PHP_INT_MAX );
		}
		return $ready;
	}

	/**
	 * Put a post's NF rows before the closing tag of its item, the last item in the block.
	 *
	 * @param string $xml     Output ending with the post's item (and, at the end, the feed's closing tags).
	 * @param int    $post_id Post the item is for.
	 * @return string
	 */
	public function addTo( string $xml, int $post_id ): string {
		$close = strrpos( $xml, '</item>' );
		$id    = strrpos( $xml, '<wp:post_id>' . $post_id . '</wp:post_id>' );
		if ( false === $close || false === $id || $id > $close ) {
			return $xml;
		}
		$rows = $this->rows( $post_id );
		if ( '' === $rows ) {
			return $xml;
		}
		$line = strrpos( substr( $xml, 0, $close ), "\n" );
		$at   = false === $line || $line < $id ? $close : $line;
		return substr( $xml, 0, $at ) . $rows . substr( $xml, $at );
	}

	/**
	 * The `wp:postmeta` elements for the NF-only meta of one post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function rows( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		$all = get_metadata( 'post', $post_id );
		if ( ! is_array( $all ) || array() === $all ) {
			return '';
		}
		$core = MetaInterceptor::core( 'post', $post_id );
		$xml  = '';
		foreach ( $all as $key => $values ) {
			$key = (string) $key;
			if ( isset( $core[ $key ] ) || ! is_array( $values ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				$meta = (object) array(
					'post_id'    => $post_id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				);
				/** This filter is documented in wp-admin/includes/export.php */
				if ( apply_filters( 'wxr_export_skip_postmeta', false, $key, $meta ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
					continue;
				}
				$xml .= "\n\t\t<wp:postmeta>\n\t\t\t<wp:meta_key>" . $this->cdata( $key ) . "</wp:meta_key>\n\t\t\t<wp:meta_value>" . $this->cdata( (string) $value ) . "</wp:meta_value>\n\t\t</wp:postmeta>";
			}
		}
		return $xml;
	}

	/**
	 * Wrap text in CDATA as core's exporter does.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function cdata( string $text ): string {
		if ( function_exists( 'wxr_cdata' ) ) {
			return wxr_cdata( $text );
		}
		return '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', $text ) . ']]>';
	}
}
