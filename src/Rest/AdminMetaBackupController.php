<?php
/**
 * `nfields/v1/admin/tools/meta-backups`: list, restore and delete the meta rows moved out at standalone.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Install\Upgrader;
use NFields\Migration\MetaBackup;

/**
 * The admin side of `wp nfields meta-backup`. Administrators only.
 */
final class AdminMetaBackupController {

	/**
	 * Most skipped rows named in a restore answer; the total is always given.
	 */
	private const SKIPPED_SHOWN = 50;

	/**
	 * Constructor.
	 *
	 * @param MetaBackup $backup The backup.
	 */
	public function __construct( private readonly MetaBackup $backup = new MetaBackup() ) {}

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
		$args = array(
			'collection' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/tools/meta-backups',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/tools/meta-backups/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => $args,
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/tools/meta-backups/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Whether the caller may use the tools.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * The backups, one per collection.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		return $this->respond( $this->listing() );
	}

	/**
	 * Put a collection's rows back.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( \WP_REST_Request $request ) {
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_schema_behind', __( 'The NF database needs an update first.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$collection = $this->known( (string) $request['collection'] );
		if ( null === $collection ) {
			return new \WP_Error( 'nfields_backup_not_found', __( 'There is no backup for that collection.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$report = $this->backup->restore( $collection );
		if ( null === $report ) {
			return new \WP_Error( 'nfields_schema_behind', __( 'The NF database needs an update first.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$skipped = array();
		foreach ( array_slice( $report['skipped'], 0, self::SKIPPED_SHOWN ) as $row ) {
			$skipped[] = array(
				'object_type' => $row['object_type'],
				'object_id'   => $row['object_id'],
				'meta_key'    => $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'reason'      => $row['reason'],
			);
		}
		return $this->respond(
			array(
				'restored'      => $report['restored'],
				'skipped_total' => count( $report['skipped'] ),
				'skipped'       => $skipped,
				'backups'       => $this->listing(),
			)
		);
	}

	/**
	 * Delete a collection's backup for good.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_schema_behind', __( 'The NF database needs an update first.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$collection = $this->known( (string) $request['collection'] );
		if ( null === $collection ) {
			return new \WP_Error( 'nfields_backup_not_found', __( 'There is no backup for that collection.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		return $this->respond(
			array(
				'deleted' => $this->backup->purge( $collection ),
				'backups' => $this->listing(),
			)
		);
	}

	/**
	 * The collection key when it has a backup.
	 *
	 * @param string $collection Requested key.
	 * @return string|null
	 */
	private function known( string $collection ): ?string {
		foreach ( $this->backup->lists() as $row ) {
			if ( $row['collection'] === $collection ) {
				return $collection;
			}
		}
		return null;
	}

	/**
	 * The backups with the collection's title (empty when it is no longer stored) and who took them.
	 *
	 * @return array<int,array{collection:string,title:string,rows:int,taken:string,taken_by:string}>
	 */
	private function listing(): array {
		$out   = array();
		$repo  = new \NFields\Collections\CollectionRepository();
		$known = $repo->all();
		foreach ( $this->backup->lists() as $row ) {
			$user  = $row['taken_by'] > 0 ? get_userdata( $row['taken_by'] ) : false;
			$out[] = array(
				'collection' => $row['collection'],
				'title'      => (string) ( $known[ $row['collection'] ]['title'] ?? '' ),
				'rows'       => $row['rows'],
				'taken'      => $row['taken'],
				'taken_by'   => $user ? $user->display_name : '',
			);
		}
		return $out;
	}

	/**
	 * Build a private response.
	 *
	 * @param array<int|string,mixed> $data Body.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
