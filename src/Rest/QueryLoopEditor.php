<?php
/**
 * Editor assets of the core Query Loop block: variations and the inspector panel.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Loads the Query Loop editor script and hands it the post types and the fields that may be filtered or sorted.
 */
final class QueryLoopEditor {

	/**
	 * Constructor.
	 *
	 * @param QueryController $query Query grammar and exposure rules.
	 */
	public function __construct( private readonly QueryController $query ) {}

	/**
	 * Hook the enqueue.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Post types that have at least one filterable field, with those fields.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function postTypes(): array {
		$out = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			if ( ! current_user_can( $type->cap->edit_posts ) ) {
				continue;
			}
			$fields = $this->query->filterableFields( $type->name );
			if ( array() === $fields ) {
				continue;
			}
			$out[] = array(
				'name'   => $type->name,
				'label'  => (string) $type->labels->name,
				'fields' => $fields,
			);
		}
		return $out;
	}

	/**
	 * Enqueue the script when it is built and there is something to offer.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'query-loop.asset.php';
		if ( ! is_readable( $assetFile ) ) {
			return;
		}
		$types = $this->postTypes();
		if ( array() === $types ) {
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( 'nfields-query-loop', $url . 'query-loop.js', (array) $asset['dependencies'], (string) $asset['version'], true );
		if ( is_readable( $dir . 'query-loop.css' ) ) {
			wp_enqueue_style( 'nfields-query-loop', $url . 'query-loop.css', array( 'wp-components' ), (string) $asset['version'] );
		}
		wp_add_inline_script( 'nfields-query-loop', 'window.nfieldsQueryLoop = ' . wp_json_encode( array( 'postTypes' => $types ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_set_script_translations( 'nfields-query-loop', 'normalized-fields' );
	}
}
