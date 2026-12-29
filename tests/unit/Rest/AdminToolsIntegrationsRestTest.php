<?php
/**
 * `nfields/v1/admin/tools/integrations`.
 *
 * @package NF
 */

use NFields\Compat\AdapterRegistry;
use NFields\Compat\AdapterInterface;
use NFields\Core\Jobs\JobRunner;
use NFields\Migration\ScanReport;
use NFields\Rest\AdminToolsController;

/**
 * The report is read only; approving switches the suggested adapters on.
 */
class AdminToolsIntegrationsRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		delete_option( AdapterRegistry::DISABLED_OPTION );
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * A controller over a registry with one adapter.
	 *
	 * @return AdminToolsController
	 */
	private function controller(): AdminToolsController {
		$adapter = new class() implements AdapterInterface {
			/**
			 * Id.
			 *
			 * @return string
			 */
			public function id(): string {
				return 'facet-index';
			}

			/**
			 * Target active.
			 *
			 * @return bool
			 */
			public function targetActive(): bool {
				return false;
			}

			/**
			 * Register.
			 */
			public function register(): void {}
		};
		return new AdminToolsController( new JobRunner( array() ), new ScanReport(), adapters: new AdapterRegistry( array( $adapter ) ) );
	}

	/**
	 * Listing changes nothing; approving removes the adapter from the disabled list.
	 */
	public function test_report_then_approve(): void {
		update_option( 'active_plugins', array( 'facetwp/index.php' ) );
		update_option( AdapterRegistry::DISABLED_OPTION, array( 'facet-index' ) );
		$controller = $this->controller();
		$report     = $controller->integrations()->get_data();
		$this->assertSame( array( 'facet-index' ), $report['suggested']['adapters_enable'] );
		$this->assertSame( array( 'facet-index' ), get_option( AdapterRegistry::DISABLED_OPTION ) );
		$after = $controller->approveIntegrations()->get_data();
		$this->assertSame( array(), $after['suggested']['adapters_enable'] );
		$this->assertSame( array(), get_option( AdapterRegistry::DISABLED_OPTION ) );
	}
}
