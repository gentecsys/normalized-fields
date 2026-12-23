<?php
/**
 * WP All Import: hold NF's pivot sync until the import batch ends.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * WP All Import saves posts without WordPress's importer actions, so NF's bulk path would not start. This adapter starts
 * it on the plugin's own before and after actions; pivots and rollups are then rebuilt once at the end. Values still go
 * through the ACF API (update_field), so they land in NF. A request that stops early is flushed on shutdown.
 */
final class BulkImportAdapter implements AdapterInterface {

	/**
	 * Constructor.
	 *
	 * @param callable      $begin   Starts the bulk path.
	 * @param callable      $end     Ends it and syncs once.
	 * @param string[]|null $plugins Active plugin files, or null to read them.
	 */
	public function __construct( private $begin, private $end, private ?array $plugins = null ) {}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'bulk-import';
	}

	/**
	 * Whether WP All Import (free or Pro) is active.
	 */
	public function targetActive(): bool {
		return $this->has( 'wp-all-import' ) || $this->has( 'wp-all-import-pro' );
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_action( 'pmxi_before_post_import', array( $this, 'start' ), 10, 0 );
		add_action( 'pmxi_after_post_import', array( $this, 'finish' ), 20, 0 );
	}

	/**
	 * Import started.
	 */
	public function start(): void {
		( $this->begin )();
	}

	/**
	 * Import ended.
	 */
	public function finish(): void {
		( $this->end )();
	}

	/**
	 * Whether a plugin folder is among the active plugins.
	 *
	 * @param string $folder Plugin folder.
	 */
	private function has( string $folder ): bool {
		$plugins = $this->plugins ?? array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		foreach ( $plugins as $file ) {
			if ( str_starts_with( $file, $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}
}
