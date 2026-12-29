<?php
/**
 * Manifest of the popular plugins checked by the compatibility run.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Compat;

/**
 * Lists every plugin of the compatibility run with its area and where it can run.
 */
final class PluginManifest {

	public const SCENARIOS = array( 'acf-stage', 'acf-verify', 'long-term-bridge', 'bridge-standalone', 'nfields-only' );

	/**
	 * Plugins: id => area, name, wordpress.org slug (null for premium).
	 *
	 * @return array<string, array{area: string, name: string, slug: string|null}>
	 */
	public static function plugins(): array {
		return array(
			'yoast-seo'             => array( 'area' => 'SEO', 'name' => 'Yoast SEO', 'slug' => 'wordpress-seo' ),
			'yoast-acf-analysis'    => array( 'area' => 'SEO', 'name' => 'ACF Content Analysis for Yoast SEO', 'slug' => 'acf-content-analysis-for-yoast-seo' ),
			'rank-math'             => array( 'area' => 'SEO', 'name' => 'Rank Math', 'slug' => 'seo-by-rank-math' ),
			'aioseo'                => array( 'area' => 'SEO', 'name' => 'All in One SEO', 'slug' => 'all-in-one-seo-pack' ),
			'seopress'              => array( 'area' => 'SEO', 'name' => 'SEOPress', 'slug' => 'wp-seopress' ),
			'seo-framework'         => array( 'area' => 'SEO', 'name' => 'The SEO Framework', 'slug' => 'autodescription' ),
			'wpml'                  => array( 'area' => 'Translation', 'name' => 'WPML with ACF Multilingual', 'slug' => null ),
			'polylang'              => array( 'area' => 'Translation', 'name' => 'Polylang', 'slug' => 'polylang' ),
			'polylang-pro'          => array( 'area' => 'Translation', 'name' => 'Polylang Pro', 'slug' => null ),
			'facetwp'               => array( 'area' => 'Search and filtering', 'name' => 'FacetWP', 'slug' => null ),
			'searchwp'              => array( 'area' => 'Search and filtering', 'name' => 'SearchWP', 'slug' => null ),
			'relevanssi'            => array( 'area' => 'Search and filtering', 'name' => 'Relevanssi', 'slug' => 'relevanssi' ),
			'search-filter-pro'     => array( 'area' => 'Search and filtering', 'name' => 'Search & Filter Pro', 'slug' => null ),
			'elasticpress'          => array( 'area' => 'Search and filtering', 'name' => 'ElasticPress', 'slug' => 'elasticpress' ),
			'gravity-forms'         => array( 'area' => 'Forms', 'name' => 'Gravity Forms with Advanced Post Creation', 'slug' => null ),
			'admin-columns-pro'     => array( 'area' => 'Admin and editing', 'name' => 'Admin Columns Pro', 'slug' => null ),
			'duplicate-post'        => array( 'area' => 'Admin and editing', 'name' => 'Yoast Duplicate Post', 'slug' => 'duplicate-post' ),
			'elementor-pro'         => array( 'area' => 'Page builders', 'name' => 'Elementor Pro', 'slug' => null ),
			'bricks'                => array( 'area' => 'Page builders', 'name' => 'Bricks', 'slug' => null ),
			'generateblocks-pro'    => array( 'area' => 'Page builders', 'name' => 'GenerateBlocks Pro', 'slug' => null ),
			'wp-all-import'         => array( 'area' => 'Import, export and migration', 'name' => 'WP All Import / Export with the ACF add-on', 'slug' => 'wp-all-import' ),
			'wp-migrate'            => array( 'area' => 'Import, export and migration', 'name' => 'WP Migrate', 'slug' => 'wp-migrate-db' ),
			'better-search-replace' => array( 'area' => 'Import, export and migration', 'name' => 'Better Search Replace', 'slug' => 'better-search-replace' ),
			'updraftplus'           => array( 'area' => 'Backup', 'name' => 'UpdraftPlus', 'slug' => 'updraftplus' ),
			'all-in-one-migration'  => array( 'area' => 'Backup', 'name' => 'All-in-One WP Migration', 'slug' => 'all-in-one-wp-migration' ),
			'duplicator'            => array( 'area' => 'Backup', 'name' => 'Duplicator', 'slug' => 'duplicator' ),
			'redis-cache'           => array( 'area' => 'Caching', 'name' => 'Redis Object Cache', 'slug' => 'redis-cache' ),
			'wp-rocket'             => array( 'area' => 'Caching', 'name' => 'WP Rocket', 'slug' => null ),
			'litespeed-cache'       => array( 'area' => 'Caching', 'name' => 'LiteSpeed Cache', 'slug' => 'litespeed-cache' ),
			'w3-total-cache'        => array( 'area' => 'Caching', 'name' => 'W3 Total Cache', 'slug' => 'w3-total-cache' ),
			'timber'                => array( 'area' => 'Templating and debugging', 'name' => 'Timber', 'slug' => 'timber-library' ),
			'query-monitor'         => array( 'area' => 'Templating and debugging', 'name' => 'Query Monitor', 'slug' => 'query-monitor' ),
		);
	}

	/**
	 * Whether a plugin can be installed from wordpress.org, so it may run in CI.
	 *
	 * @param string $id Plugin id.
	 */
	public static function isFree( string $id ): bool {
		$plugins = self::plugins();
		return isset( $plugins[ $id ] ) && null !== $plugins[ $id ]['slug'];
	}

	/**
	 * Ids of the plugins that may run in CI.
	 *
	 * @return string[]
	 */
	public static function freeIds(): array {
		return array_values( array_filter( array_keys( self::plugins() ), array( self::class, 'isFree' ) ) );
	}

	/**
	 * Ids of the premium plugins, which are checked by hand on a local site and never in CI.
	 *
	 * @return string[]
	 */
	public static function premiumIds(): array {
		return array_values( array_filter( array_keys( self::plugins() ), static fn( string $id ): bool => ! self::isFree( $id ) ) );
	}

	/**
	 * Free plugins that need an outside service (a search server, a Redis server), so wp-env cannot run them.
	 */
	public const NEEDS_SERVICE = array( 'elasticpress', 'redis-cache' );

	/**
	 * Free plugins that are no longer distributed on wordpress.org (Timber is a Composer package, covered by the Timber CI job).
	 */
	public const COMPOSER_ONLY = array( 'timber' );

	/**
	 * Ids the wp-env harness never installs, with the reason in the constant that lists them.
	 *
	 * @return string[]
	 */
	public static function notRunnable(): array {
		return array_merge( self::NEEDS_SERVICE, self::COMPOSER_ONLY );
	}

	/**
	 * Free plugins of the given areas that the wp-env harness can run, with their wordpress.org slug.
	 *
	 * @param string[] $areas Area names from the manifest.
	 * @return array<string, string> Plugin id => slug.
	 */
	public static function runnable( array $areas ): array {
		$out = array();
		foreach ( self::plugins() as $id => $plugin ) {
			if ( null !== $plugin['slug'] && in_array( $plugin['area'], $areas, true ) && ! in_array( $id, self::notRunnable(), true ) ) {
				$out[ $id ] = $plugin['slug'];
			}
		}
		return $out;
	}
}
