<?php
/**
 * Feeds NF field content into Yoast SEO and Rank Math content analysis.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the editor script that adds NF text, textarea and editor fields (also inside Series and Groups) to the content
 * the SEO plugin analyses. Reads nothing from the database and writes nothing.
 */
final class SeoAnalysisAdapter implements AdapterInterface {

	public const HANDLE = 'nfields-seo-analysis';

	/**
	 * Plugin folders of the Yoast add-on that feeds ACF fields to Yoast through `window.acf`.
	 */
	private const YOAST_ACF_ADDON = 'acf-content-analysis-for-yoast-seo';

	/**
	 * Active plugin files (`folder/file.php`) when known; null reads the options.
	 *
	 * @var string[]|null
	 */
	private ?array $plugins;

	/**
	 * Constructor.
	 *
	 * @param string[]|null $plugins Active plugin files, or null to read them.
	 */
	public function __construct( ?array $plugins = null ) {
		$this->plugins = $plugins;
	}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'seo-analysis';
	}

	/**
	 * Whether Yoast SEO or Rank Math is active.
	 */
	public function targetActive(): bool {
		return $this->yoast() || $this->rankMath();
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 30 );
	}

	/**
	 * Settings handed to the script.
	 *
	 * Yoast is left to its ACF add-on when that is active, so a field is not counted twice.
	 *
	 * @return array{yoast:bool,rankMath:bool}
	 */
	public function settings(): array {
		return array(
			'yoast'    => $this->yoast() && ! $this->has( self::YOAST_ACF_ADDON ),
			'rankMath' => $this->rankMath(),
		);
	}

	/**
	 * Load the script on the post edit screens that carry NF's edit form.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! wp_script_is( 'nfields-edit-form', 'enqueued' ) ) {
			return;
		}
		$dir  = dirname( __DIR__, 2 ) . '/admin/build/';
		$file = $dir . 'seo-analysis.asset.php';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$asset = require $file;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( self::HANDLE, $url . 'seo-analysis.js', $asset['dependencies'], (string) $asset['version'], true );
		wp_add_inline_script( self::HANDLE, 'window.nfieldsSeoAnalysis = ' . wp_json_encode( $this->settings() ) . ';', 'before' );
	}

	/**
	 * Whether Yoast SEO is active.
	 */
	private function yoast(): bool {
		return $this->has( 'wordpress-seo' ) || $this->has( 'wordpress-seo-premium' );
	}

	/**
	 * Whether Rank Math is active.
	 */
	private function rankMath(): bool {
		return $this->has( 'seo-by-rank-math' ) || $this->has( 'seo-by-rank-math-pro' );
	}

	/**
	 * Whether a plugin folder is among the active plugins.
	 *
	 * @param string $folder Plugin folder.
	 */
	private function has( string $folder ): bool {
		$plugins = $this->plugins;
		if ( null === $plugins ) {
			$plugins = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
			if ( is_multisite() ) {
				$plugins = array_merge( $plugins, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
			}
		}
		foreach ( $plugins as $file ) {
			if ( str_starts_with( strtolower( $file ), $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}
}
