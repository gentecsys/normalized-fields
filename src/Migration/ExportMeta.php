<?php
/**
 * Add NF field values to WordPress (WXR) exports.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

use NF\Acf\MetaInterceptor;

defined( 'ABSPATH' ) || exit;

/**
 * The core exporter reads wp_postmeta directly, so values that live only in NF's tables would be missing from an
 * export. While the exporter runs, its output is passed through a buffer that, for every item, appends a
 * `wp:postmeta` element for each NF meta key (value in ACF's raw format, with the `_field_key` reference rows) that
 * wp_postmeta does not already hold. The file therefore imports into an ACF site as well as into NF.
 *
 * The values come from the meta API's full-array read, so exactly the fields NF owns are added. Nothing is written.
 */
final class ExportMeta {

	/**
	 * What closes an item in core's WXR output.
	 */
	private const CLOSE = "\n\t</item>";

	/**
	 * Output kept back until a whole item has arrived.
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
	}

	/**
	 * Action `export_wp`: buffer the export's output.
	 *
	 * @return void
	 */
	public function start(): void {
		$this->pending = '';
		ob_start( array( $this, 'filter' ), 65536 );
	}

	/**
	 * Output handler: complete items get their NF meta rows.
	 *
	 * @param string $chunk Output so far.
	 * @param int    $phase Output handler flags.
	 * @return string
	 */
	public function filter( string $chunk, int $phase = 0 ): string {
		$this->pending .= $chunk;
		if ( ( $phase & PHP_OUTPUT_HANDLER_FINAL ) !== 0 ) {
			$ready         = $this->pending;
			$this->pending = '';
		} else {
			$end = strrpos( $this->pending, self::CLOSE );
			if ( false === $end ) {
				return '';
			}
			$cut           = $end + strlen( self::CLOSE );
			$ready         = substr( $this->pending, 0, $cut );
			$this->pending = substr( $this->pending, $cut );
		}
		return $this->addTo( $ready );
	}

	/**
	 * Append the NF rows to each item in a block of output.
	 *
	 * @param string $xml Output holding whole items.
	 * @return string
	 */
	public function addTo( string $xml ): string {
		$out = preg_replace_callback(
			'#<wp:post_id>(\d+)</wp:post_id>(.*?)(\n\t</item>)#s',
			fn( array $m ): string => '<wp:post_id>' . $m[1] . '</wp:post_id>' . $m[2] . $this->rows( (int) $m[1] ) . $m[3],
			$xml
		);
		return is_string( $out ) ? $out : $xml;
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
