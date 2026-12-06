<?php
/**
 * Registers the nf/v1 REST routes.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

/**
 * REST service: later WPs add their controllers here.
 */
final class Server {

	/**
	 * Constructor.
	 *
	 * @param CollectionsController $collections Collections routes.
	 */
	public function __construct( private readonly CollectionsController $collections ) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register every controller's routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		$this->collections->registerRoutes();
	}
}
