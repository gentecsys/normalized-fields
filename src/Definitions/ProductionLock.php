<?php
/**
 * Keeps post type, taxonomy and options page definitions read-only on production sites.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Core\PluginSettings;

/**
 * On a `production` environment the admin routes that change post types, taxonomies and options pages refuse writes,
 * for the admin screens and the abilities alike, unless the setting that lifts the lock is on. Import and WP-CLI are
 * not routes of this kind and keep working.
 */
final class ProductionLock {

	/**
	 * Error code of a refused write.
	 */
	public const CODE = 'nfields_definitions_locked';

	/**
	 * Routes whose writes are locked.
	 */
	private const ROUTES = '#^/nfields/v1/admin/(post-types|taxonomies|options-pages)(/|$)#';

	/**
	 * Constructor.
	 *
	 * @param PluginSettings|null    $settings    Settings store.
	 * @param callable():string|null $environment Environment type reader; default `wp_get_environment_type()`.
	 */
	public function __construct( private readonly ?PluginSettings $settings = null, private $environment = null ) {}

	/**
	 * Hook the guard.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'guard' ), 10, 3 );
	}

	/**
	 * Whether the definition editors are locked now.
	 *
	 * @return bool
	 */
	public function locked(): bool {
		$env    = is_callable( $this->environment ) ? (string) ( $this->environment )() : wp_get_environment_type();
		$unlock = '1' === ( $this->settings ?? new PluginSettings() )->all()['allow_definition_edits'];
		/**
		 * Whether post types, taxonomies and options pages are read-only in the admin.
		 *
		 * @param bool $locked True on a production site where editing has not been allowed.
		 */
		return (bool) apply_filters( 'nfields/definitions/locked', 'production' === $env && ! $unlock ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Refuse a write to a locked definition route.
	 *
	 * @param mixed            $result  Result so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed A `WP_Error` for a refused write, else the result unchanged.
	 */
	public function guard( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		if ( in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) || 1 !== preg_match( self::ROUTES, $request->get_route() ) ) {
			return $result;
		}
		if ( ! $this->locked() ) {
			return $result;
		}
		return new \WP_Error(
			self::CODE,
			__( 'Post types, taxonomies and options pages are read-only on a production site. Change them in code, import them, use WP-CLI, or allow editing in the NF settings.', 'normalized-fields' ),
			array( 'status' => 403 )
		);
	}
}
