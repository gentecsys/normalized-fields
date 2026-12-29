<?php
/**
 * Pushes definitions from one site of a network to other sites.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Install\Upgrader;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Exports chosen definitions on the current site and previews or applies them on each chosen site with `Bundle`.
 * Network administrators only. A site whose schema is behind is skipped and reported, never written.
 */
final class NetworkSync {

	/**
	 * Most sites one push may name.
	 */
	public const MAX_SITES = 200;

	/**
	 * Constructor.
	 *
	 * @param \Closure $bundleFactory Returns a fresh `Bundle`; called once per site, after the switch, so the registries read that site's tables.
	 */
	public function __construct( private readonly \Closure $bundleFactory ) {}

	/**
	 * Say what a push would do on each site, without writing.
	 *
	 * @param array<string,mixed> $bundle  Decoded bundle.
	 * @param int[]               $siteIds Target sites.
	 * @return array<int,array<string,mixed>>|\WP_Error One report per site, in the order given.
	 */
	public function preview( array $bundle, array $siteIds ): array|\WP_Error {
		return $this->run( $bundle, $siteIds, array(), true );
	}

	/**
	 * Push the bundle to each site.
	 *
	 * @param array<string,mixed>            $bundle  Decoded bundle.
	 * @param int[]                          $siteIds Target sites.
	 * @param array<int,array<string,mixed>> $choices Site id => (`kind:key` => `skip`, `replace` or `new_key`), as `Bundle::apply()`.
	 * @param bool                           $dryRun  Only preview.
	 * @return array<int,array<string,mixed>>|\WP_Error One report per site: `site`, `status` (`ok`, `dry_run`, `failed`, `skipped`), `message`, and the `Bundle` result.
	 */
	public function push( array $bundle, array $siteIds, array $choices = array(), bool $dryRun = false ): array|\WP_Error {
		return $this->run( $bundle, $siteIds, $choices, $dryRun );
	}

	/**
	 * Shared worker.
	 *
	 * @param array<string,mixed>            $bundle  Decoded bundle.
	 * @param int[]                          $siteIds Target sites.
	 * @param array<int,array<string,mixed>> $choices Choices per site.
	 * @param bool                           $dryRun  Only preview.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private function run( array $bundle, array $siteIds, array $choices, bool $dryRun ): array|\WP_Error {
		if ( ! is_multisite() ) {
			return new \WP_Error( 'nfields_sync_not_multisite', __( 'Network sync needs a multisite network.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'manage_network' ) ) {
			return new \WP_Error( 'nfields_sync_forbidden', __( 'Only network administrators can sync definitions.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $siteIds ) ) ) );
		if ( array() === $ids ) {
			return new \WP_Error( 'nfields_sync_no_sites', __( 'Choose at least one site.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( count( $ids ) > self::MAX_SITES ) {
			return new \WP_Error( 'nfields_sync_too_many_sites', __( 'Too many sites in one push.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$own     = $this->ownRegistrations( $bundle );
		$reports = array();
		foreach ( $ids as $id ) {
			$reports[] = $this->site( $bundle, $id, (array) ( $choices[ $id ] ?? array() ), $dryRun, $own );
		}
		return $reports;
	}

	/**
	 * Run one site.
	 *
	 * @param array<string,mixed> $bundle  Decoded bundle.
	 * @param int                 $id      Site id.
	 * @param array<string,mixed> $choices Choices for this site.
	 * @param bool                $dryRun  Only preview.
	 * @param string[]            $own     `kind:key` of items this site's NF registers (see ownRegistrations()).
	 * @return array<string,mixed>
	 */
	private function site( array $bundle, int $id, array $choices, bool $dryRun, array $own ): array {
		if ( null === get_site( $id ) ) {
			return $this->report( $id, 'skipped', __( 'The site does not exist.', 'normalized-fields' ) );
		}
		if ( get_current_blog_id() === $id ) {
			return $this->report( $id, 'skipped', __( 'This is the site the definitions come from.', 'normalized-fields' ) );
		}
		switch_to_blog( $id );
		try {
			if ( ! Upgrader::isCurrent() ) {
				return $this->report( $id, 'skipped', __( 'The NF database on this site needs an update first.', 'normalized-fields' ) );
			}
			$target = ( $this->bundleFactory )();
			$result = $dryRun ? $target->preview( $bundle, $own ) : $target->apply( $bundle, $choices, $own );
			if ( is_wp_error( $result ) ) {
				return $this->report( $id, 'failed', $result->get_error_message() );
			}
			$failed = ! $dryRun && array() !== $result['errors'];
			if ( $dryRun ) {
				$status = 'dry_run';
			} else {
				$status = $failed ? 'failed' : 'ok';
			}
			return $this->report( $id, $status, '', $result );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Post types and taxonomies of the bundle that this (the source) site stores. NF registers them on this site, and
	 * switch_to_blog() keeps those registrations, so on the target they would look taken by code; they are not.
	 *
	 * @param array<string,mixed> $bundle Decoded bundle.
	 * @return string[] `kind:key`.
	 */
	private function ownRegistrations( array $bundle ): array {
		$registries = array(
			'post_types' => new PostTypeRegistry(),
			'taxonomies' => new TaxonomyRegistry(),
		);
		$out        = array();
		foreach ( $registries as $kind => $registry ) {
			foreach ( is_array( $bundle[ $kind ] ?? null ) ? $bundle[ $kind ] : array() as $def ) {
				$key = is_array( $def ) && is_string( $def['key'] ?? null ) ? $def['key'] : '';
				if ( '' !== $key && null !== $registry->find( $key ) ) {
					$out[] = $kind . ':' . $key;
				}
			}
		}
		return $out;
	}

	/**
	 * Build one site's report.
	 *
	 * @param int                 $id      Site id.
	 * @param string              $status  Status.
	 * @param string              $message Message for the admin.
	 * @param array<string,mixed> $result  Bundle result.
	 * @return array<string,mixed>
	 */
	private function report( int $id, string $status, string $message, array $result = array() ): array {
		return array(
			'site'    => $id,
			'status'  => $status,
			'message' => $message,
			'result'  => $result,
		);
	}
}
