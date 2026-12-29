<?php
/**
 * Download a content package from the admin (WP 4.6f).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Install\Upgrader;
use NFields\Migration\ContentPackage;
use NFields\Rest\AdminCollectionsController;

defined( 'ABSPATH' ) || exit;

/**
 * `admin-post.php?action=nfields_content_export`: builds the same package as `wp nfields content export` and sends it as a
 * download. Administrators only, with a nonce. The zip is written to a temporary file and removed after sending.
 */
final class ContentDownload {

	/**
	 * Admin-post action and nonce action.
	 */
	public const ACTION = 'nfields_content_export';

	/**
	 * Hook the handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Download link with a nonce, for the Tools screen's script (raw `&`, not wp_nonce_url()'s HTML-escaped `&amp;`,
	 * which would hide the nonce from the request).
	 *
	 * @return string
	 */
	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * File name of the download: site name, "nfields-content" and the date.
	 *
	 * @return string
	 */
	public static function filename(): string {
		$site = sanitize_title( (string) get_bloginfo( 'name' ) );
		return ( '' !== $site ? $site : 'site' ) . '-nfields-content-' . gmdate( 'Y-m-d' ) . '.zip';
	}

	/**
	 * Collection keys asked for (`collections`, comma separated); every collection when none.
	 *
	 * @return string[]
	 */
	public static function chosen(): array {
		$raw = isset( $_GET['collections'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['collections'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in prepare() before use.
		return array_values( array_filter( array_map( 'sanitize_key', explode( ',', $raw ) ) ) );
	}

	/**
	 * Check the caller, then build the package into a temporary file.
	 *
	 * @return string Path of the zip file.
	 */
	public function prepare(): string {
		if ( ! current_user_can( AdminCollectionsController::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to export content.', 'normalized-fields' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		// A full package (every collection) carries definitions that serve the whole network.
		if ( is_multisite() && array() === self::chosen() && ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Only a network administrator can export everything. Choose collections to export.', 'normalized-fields' ), '', array( 'response' => 403 ) );
		}
		if ( ! Upgrader::isCurrent() ) {
			wp_die( esc_html__( 'The NF database is behind. Update it first.', 'normalized-fields' ), '', array( 'response' => 409 ) );
		}
		$zip = wp_tempnam( 'nfields-content.zip' );
		try {
			ContentPackage::build( $zip, array(), self::chosen() );
		} catch ( \RuntimeException $e ) {
			wp_delete_file( $zip );
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 500 ) );
		}
		return $zip;
	}

	/**
	 * Action `admin_post_nfields_content_export`: send the package and end the request.
	 *
	 * @return void
	 */
	public function handle(): void {
		$zip = $this->prepare();
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'Content-Length: ' . (string) filesize( $zip ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $zip );
		exit;
	}
}
