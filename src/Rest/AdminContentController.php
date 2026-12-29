<?php
/**
 * `nfields/v1/admin/tools/content/import`: preview and run a content package import from the admin.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Install\Upgrader;
use NFields\Migration\ContentExporter;
use NFields\Migration\ContentImporter;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The same importer as `wp nfields content import`. Administrators only; a package is uploaded as a zip file.
 */
final class AdminContentController {

	/**
	 * Largest package accepted, in bytes.
	 */
	public const MAX_BYTES = 268435456;

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/tools/content/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'import' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Whether the caller may use the tools.
	 *
	 * @param \WP_REST_Request|null $request Request: `definitions` needs a network admin on multisite.
	 * @return bool
	 */
	public function canManage( ?\WP_REST_Request $request = null ): bool {
		if ( ! current_user_can( AdminCollectionsController::CAPABILITY ) ) {
			return false;
		}
		// A full package also writes collections and definitions, which serve the whole network.
		if ( null !== $request && is_multisite() && rest_sanitize_boolean( (string) ( $request['definitions'] ?? '' ) ) ) {
			return current_user_can( 'manage_network_options' );
		}
		return true;
	}

	/**
	 * Match a package to this site's objects and store its values (or count them only).
	 *
	 * @param \WP_REST_Request $request Request: file (zip upload), types (comma separated), dry_run, definitions (also apply the package's collections and definitions first).
	 * @return \WP_REST_Response|\WP_Error
	 * @throws \RuntimeException Caught here and returned as an error.
	 */
	public function import( \WP_REST_Request $request ) {
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_schema_behind', __( 'The NF database is behind. Update it first.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$files = $request->get_file_params();
		$file  = is_array( $files['file'] ?? null ) ? $files['file'] : array();
		$tmp   = is_string( $file['tmp_name'] ?? null ) ? $file['tmp_name'] : '';
		if ( in_array( (int) ( $file['error'] ?? 0 ), array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return new \WP_Error( 'nfields_content_too_large', __( 'The package is too large for the admin. Use wp nfields content import.', 'normalized-fields' ), array( 'status' => 413 ) );
		}
		if ( '' === $tmp || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_readable( $tmp ) ) {
			return new \WP_Error( 'nfields_content_no_file', __( 'Choose a content package (a zip file) first.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( (int) filesize( $tmp ) > self::MAX_BYTES ) {
			return new \WP_Error( 'nfields_content_too_large', __( 'The package is too large for the admin. Use wp nfields content import.', 'normalized-fields' ), array( 'status' => 413 ) );
		}
		$types = array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) ( $request['types'] ?? '' ) ) ) ) );
		if ( array() !== array_diff( $types, array_keys( ContentExporter::TYPES ) ) ) {
			return new \WP_Error( 'nfields_content_bad_type', __( 'The types must be post, term, user, comment or option.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$dry         = rest_sanitize_boolean( (string) ( $request['dry_run'] ?? '1' ) );
		$definitions = rest_sanitize_boolean( (string) ( $request['definitions'] ?? '' ) );
		if ( $definitions && ! Plugin::standalone() ) {
			return new \WP_Error( 'nfields_content_definitions_acf', __( 'Definitions are imported only while NF runs without ACF.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$dir = trailingslashit( get_temp_dir() ) . 'nfields-content-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'nfields_content_tmp', __( 'Could not create a working directory.', 'normalized-fields' ), array( 'status' => 500 ) );
		}
		$report = null;
		$failed = '';
		try {
			if ( ! ContentImporter::unzip( $tmp, $dir ) ) {
				throw new \RuntimeException( __( 'This file is not a Normalized Fields content package. Export one on the other site (Normalized Fields › Tools, or wp nfields content export).', 'normalized-fields' ) );
			}
			$collections = null;
			$defs        = null;
			if ( $definitions ) {
				// Same order as `wp nfields content import --definitions`: collections, then definitions, then values. The
				// definitions are checked first, so a refused one stops the import before any collection is written.
				if ( ! $dry ) {
					Plugin::definitionsPackage()->import( $dir, true );
				}
				$collections = Plugin::schemaPackage()->import( $dir, $dry );
				$defs        = Plugin::definitionsPackage()->import( $dir, $dry );
			}
			$report = Plugin::contentImporter()->import( $dir, $types, $dry, ! current_user_can( 'unfiltered_html' ) );
			if ( $definitions ) {
				$report['collections'] = $collections;
				$report['definitions'] = $defs;
			}
		} catch ( \RuntimeException $e ) {
			$failed = $e->getMessage();
		} finally {
			foreach ( (array) glob( $dir . '/*' ) as $path ) {
				wp_delete_file( (string) $path );
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( null === $report ) {
			return new \WP_Error( 'nfields_content_invalid', '' !== $failed ? $failed : __( 'The import failed.', 'normalized-fields' ), array( 'status' => 422 ) );
		}
		$response = new \WP_REST_Response( $report, 200 );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
