<?php
/**
 * Block editor support for ACF-style blocks: the field form route and the editor script.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Acf\Blocks;
use NFields\Acf\LocalRegistry;
use NFields\Collections\CollectionSanitizer;

/**
 * Hands the block editor the fields of each ACF block (the collections whose location is that block) and loads the
 * script that draws them in the inspector, with a server-rendered preview.
 */
final class BlockEditor {

	/**
	 * Constructor.
	 *
	 * @param Blocks        $blocks   Block types.
	 * @param LocalRegistry $registry Collection registry.
	 * @param Headers       $headers  Cache headers.
	 */
	public function __construct(
		private readonly Blocks $blocks,
		private readonly LocalRegistry $registry,
		private readonly Headers $headers
	) {}

	/**
	 * Hook the route and the enqueue.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/blocks/(?P<namespace>[a-z0-9-]+)/(?P<block>[a-z0-9-]+)/form',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'form' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
			)
		);
	}

	/**
	 * GET handler: the collections whose location is this block, with their fields.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function form( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$name = sanitize_key( (string) $request['namespace'] ) . '/' . sanitize_key( (string) $request['block'] );
		if ( ! in_array( $name, $this->blocks->names(), true ) ) {
			return new \WP_Error( 'nfields_rest_block_not_found', __( 'Block not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		return $this->headers->respond(
			array(
				'name'        => $name,
				'collections' => $this->collections( $name ),
			),
			array(),
			true
		);
	}

	/**
	 * Active collections located on the block.
	 *
	 * @param string $name Block name.
	 * @return array<int,array<string,mixed>>
	 */
	public function collections( string $name ): array {
		$out = array();
		foreach ( $this->registry->groups( array( 'block' => $name ) ) as $group ) {
			if ( isset( $group['active'] ) && ! $group['active'] ) {
				continue;
			}
			$out[] = array(
				'key'    => (string) $group['key'],
				'title'  => (string) ( $group['title'] ?? '' ),
				'fields' => CollectionSanitizer::forDisplay( $this->registry->loadedFields( (string) $group['key'] ) ),
			);
		}
		return $out;
	}

	/**
	 * Enqueue the editor script when it is built and the site has ACF-style blocks.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'acf-blocks.asset.php';
		$names     = $this->blocks->names();
		if ( array() === $names || ! is_readable( $assetFile ) || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( 'nfields-acf-blocks', $url . 'acf-blocks.js', (array) $asset['dependencies'], (string) $asset['version'], true );
		if ( is_readable( $dir . 'acf-blocks.css' ) ) {
			wp_enqueue_style( 'nfields-acf-blocks', $url . 'acf-blocks.css', array( 'wp-components' ), (string) $asset['version'] );
		}
		$modes = array();
		foreach ( $names as $name ) {
			$type           = $this->blocks->get( $name );
			$modes[ $name ] = (string) ( $type['mode'] ?? 'preview' );
		}
		wp_add_inline_script( 'nfields-acf-blocks', 'window.nfieldsAcfBlocks = ' . wp_json_encode( array( 'modes' => (object) $modes ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_set_script_translations( 'nfields-acf-blocks', 'normalized-fields' );
	}
}
