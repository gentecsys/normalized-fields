<?php
/**
 * Registers the nfields/v1 REST routes.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * REST service: later WPs add their controllers here.
 */
final class Server {

	/**
	 * Constructor.
	 *
	 * @param CollectionsController  $collections Collections routes.
	 * @param ObjectFieldsController $objects     Object field routes.
	 * @param QueryController        $query       Query route.
	 */
	public function __construct(
		private readonly CollectionsController $collections,
		private readonly ObjectFieldsController $objects,
		private readonly QueryController $query
	) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
		( new UrlOnlyReads() )->register();
		( new AnonymousPolicy( $this->query ) )->register();
		( new CoreExtension( $this->objects, $this->query ) )->register();
		( new QueryLoop( $this->query ) )->register();
		( new QueryLoopEditor( $this->query ) )->register();
	}

	/**
	 * Register every controller's routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		$this->collections->registerRoutes();
		$this->objects->registerRoutes();
		$this->query->registerRoutes();
	}
}
