<?php
/**
 * Maintained list of plugins that touch custom fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Which active plugins need which kind of cover, for the compatibility scanner.
 *
 * Each entry names plugin files (as in `active_plugins`, matched by folder), an area, the way the plugin reads fields and the cover that serves it:
 * `meta` (meta API interception), `shim` (ACF identity), `adapter` (a first-party adapter), `mirror` (raw SQL readers).
 */
final class KnownIntegrations {

	public const AREA_SEO         = 'seo';
	public const AREA_TRANSLATION = 'translation';
	public const AREA_SEARCH      = 'search';
	public const AREA_IMPORT      = 'import';
	public const AREA_EDITING     = 'editing';
	public const AREA_BUILDER     = 'builder';
	public const AREA_COMMERCE    = 'commerce';

	/**
	 * The list.
	 *
	 * @return array<string,array{label:string,area:string,folders:string[],cover:string[],adapter:string}>
	 */
	public static function all(): array {
		return array(
			'yoast'             => self::entry( 'Yoast SEO', self::AREA_SEO, array( 'wordpress-seo', 'wordpress-seo-premium' ), array( 'meta', 'adapter' ), 'seo-analysis' ),
			'yoast-acf'         => self::entry( 'ACF Content Analysis for Yoast SEO', self::AREA_SEO, array( 'acf-content-analysis-for-yoast-seo' ), array( 'shim', 'adapter' ), 'seo-analysis' ),
			'rank-math'         => self::entry( 'Rank Math', self::AREA_SEO, array( 'seo-by-rank-math', 'seo-by-rank-math-pro' ), array( 'meta', 'adapter' ), 'seo-analysis' ),
			'aioseo'            => self::entry( 'All in One SEO', self::AREA_SEO, array( 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro' ), array( 'meta' ), '' ),
			'seopress'          => self::entry( 'SEOPress', self::AREA_SEO, array( 'wp-seopress', 'wp-seopress-pro' ), array( 'meta' ), '' ),
			'seo-framework'     => self::entry( 'The SEO Framework', self::AREA_SEO, array( 'autodescription' ), array( 'meta' ), '' ),
			'wpml'              => self::entry( 'WPML', self::AREA_TRANSLATION, array( 'sitepress-multilingual-cms', 'acfml' ), array( 'meta', 'shim', 'adapter' ), 'translation' ),
			'polylang'          => self::entry( 'Polylang', self::AREA_TRANSLATION, array( 'polylang', 'polylang-pro' ), array( 'meta', 'adapter' ), 'translation' ),
			'facetwp'           => self::entry( 'FacetWP', self::AREA_SEARCH, array( 'facetwp' ), array( 'meta', 'adapter' ), 'faceted-search' ),
			'searchwp'          => self::entry( 'SearchWP', self::AREA_SEARCH, array( 'searchwp' ), array( 'meta', 'adapter' ), 'search-index' ),
			'relevanssi'        => self::entry( 'Relevanssi', self::AREA_SEARCH, array( 'relevanssi', 'relevanssi-premium' ), array( 'meta', 'adapter' ), 'search-index' ),
			'search-filter'     => self::entry( 'Search & Filter Pro', self::AREA_SEARCH, array( 'search-filter-pro' ), array( 'meta', 'mirror' ), '' ),
			'elasticpress'      => self::entry( 'ElasticPress', self::AREA_SEARCH, array( 'elasticpress' ), array( 'meta', 'adapter' ), 'search-index' ),
			'wp-all-import'     => self::entry( 'WP All Import', self::AREA_IMPORT, array( 'wp-all-import', 'wp-all-import-pro', 'wp-all-export', 'wp-all-export-pro' ), array( 'meta', 'adapter' ), 'bulk-import' ),
			'woocommerce'       => self::entry( 'WooCommerce', self::AREA_COMMERCE, array( 'woocommerce' ), array( 'meta' ), '' ),
			'gravityforms'      => self::entry( 'Gravity Forms', self::AREA_COMMERCE, array( 'gravityforms', 'gravityformsadvancedpostcreation' ), array( 'meta' ), '' ),
			'admin-columns'     => self::entry( 'Admin Columns Pro', self::AREA_EDITING, array( 'admin-columns-pro', 'codepress-admin-columns' ), array( 'meta', 'shim' ), '' ),
			'duplicate-post'    => self::entry( 'Yoast Duplicate Post', self::AREA_EDITING, array( 'duplicate-post' ), array( 'meta' ), '' ),
			'elementor'         => self::entry( 'Elementor Pro', self::AREA_BUILDER, array( 'elementor-pro' ), array( 'meta', 'shim' ), '' ),
			'bricks'            => self::entry( 'Bricks', self::AREA_BUILDER, array( 'bricks' ), array( 'meta' ), '' ),
			'generateblocks'    => self::entry( 'GenerateBlocks Pro', self::AREA_BUILDER, array( 'generateblocks-pro' ), array( 'meta' ), '' ),
		);
	}

	/**
	 * Entries whose plugin folder appears among the active plugin files.
	 *
	 * @param string[] $active_plugins Plugin files as stored in `active_plugins` (`folder/file.php`).
	 * @return array<string,array{label:string,area:string,folders:string[],cover:string[],adapter:string}> Matches, keyed like all().
	 */
	public static function detect( array $active_plugins ): array {
		$folders = array();
		foreach ( $active_plugins as $file ) {
			$folders[ strtolower( (string) strtok( (string) $file, '/' ) ) ] = true;
		}
		$found = array();
		foreach ( self::all() as $key => $entry ) {
			foreach ( $entry['folders'] as $folder ) {
				if ( isset( $folders[ $folder ] ) ) {
					$found[ $key ] = $entry;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Build an entry.
	 *
	 * @param string   $label   Plugin name.
	 * @param string   $area    Area constant.
	 * @param string[] $folders Plugin folder names.
	 * @param string[] $cover   Kinds of cover.
	 * @param string   $adapter Adapter id, or '' when no adapter is planned.
	 * @return array{label:string,area:string,folders:string[],cover:string[],adapter:string}
	 */
	private static function entry( string $label, string $area, array $folders, array $cover, string $adapter ): array {
		return array(
			'label'   => $label,
			'area'    => $area,
			'folders' => $folders,
			'cover'   => $cover,
			'adapter' => $adapter,
		);
	}
}
