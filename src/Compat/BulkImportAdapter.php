<?php
/**
 * WP All Import: hold NF's pivot sync until the import batch ends.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * WP All Import saves posts without WordPress's importer actions, so NF's bulk path would not start. WP All Import runs
 * an import in several requests, and its only per-request signal is the per-record action, so the bulk path starts on
 * the import's first action and on each record (starting is idempotent) and ends only when the whole import completes.
 * Each batch request in between is synced once at shutdown (past the per-request cap, as rebuild jobs), never record by
 * record. Values still go through the ACF API (update_field), so they land in NF.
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
		add_action( 'pmxi_before_xml_import', array( $this, 'start' ), 10, 0 );
		add_action( 'pmxi_before_post_import', array( $this, 'start' ), 10, 0 ); // Fires per record: keeps later batch requests in bulk.
		add_action( 'pmxi_after_xml_import', array( $this, 'finish' ), 20, 0 ); // Once, when the whole import is complete.
	}

	/**
	 * Import or record started.
	 */
	public function start(): void {
		( $this->begin )();
	}

	/**
	 * Whole import ended.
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
