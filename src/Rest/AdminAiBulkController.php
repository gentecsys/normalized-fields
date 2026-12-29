<?php
/**
 * `nfields/v1/admin/tools/ai-bulk`: options, dry run, start, status, pause, resume and undo of an AI bulk fill.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Ai\BulkFill;
use NFields\Ai\BulkFillJob;
use NFields\Ai\BulkFillSource;
use NFields\Ai\FieldGuard;
use NFields\Core\Jobs\JobRunner;

defined( 'ABSPATH' ) || exit;

/**
 * The admin side of `wp nfields ai`. Administrators only; every write goes through `BulkFill`.
 */
final class AdminAiBulkController {

	/**
	 * Field types a template can fill, as the model sees them (no Series or Group).
	 */
	private const SKIP_TYPES = array( 'repeater', 'group', 'flexible_content', 'clone' );

	/**
	 * Constructor.
	 *
	 * @param BulkFill       $bulk   Bulk fill service.
	 * @param BulkFillSource $source Posts and fields.
	 * @param FieldGuard     $guard  Field filter.
	 * @param JobRunner      $jobs   Job runner.
	 */
	public function __construct(
		private readonly BulkFill $bulk,
		private readonly BulkFillSource $source,
		private readonly FieldGuard $guard,
		private readonly JobRunner $jobs
	) {}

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
		$base = '/admin/tools/ai-bulk';
		$run  = array(
			'post_type'    => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_key',
			),
			'fields'       => array(
				'type'     => 'array',
				'maxItems' => 50,
				'items'    => array( 'type' => 'string' ),
			),
			'template'     => array(
				'type'      => 'string',
				'maxLength' => 4000,
			),
			'limit'        => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'token_budget' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'overwrite'    => array( 'type' => 'boolean' ),
		);
		$id   = array(
			'id' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_key',
			),
		);
		register_rest_route( CollectionsController::NAMESPACE, $base, $this->route( 'GET', 'options', array() ) );
		register_rest_route( CollectionsController::NAMESPACE, $base . '/fields', $this->route( 'GET', 'fields', array( 'post_type' => $run['post_type'] ) ) );
		register_rest_route( CollectionsController::NAMESPACE, $base . '/dry-run', $this->route( 'POST', 'dryRun', $run ) );
		register_rest_route( CollectionsController::NAMESPACE, $base . '/start', $this->route( 'POST', 'start', $run ) );
		register_rest_route( CollectionsController::NAMESPACE, $base . '/(?P<id>[a-z0-9_-]+)', $this->route( 'GET', 'status', $id ) );
		foreach ( array( 'pause', 'resume', 'undo' ) as $action ) {
			register_rest_route( CollectionsController::NAMESPACE, $base . '/(?P<id>[a-z0-9_-]+)/' . $action, $this->route( 'POST', $action, $id ) );
		}
	}

	/**
	 * Whether the caller may use the tools and AI features.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY ) && current_user_can( 'manage_options' );
	}

	/**
	 * Post types the AI settings allow.
	 *
	 * @return \WP_REST_Response
	 */
	public function options(): \WP_REST_Response {
		$types = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $name => $type ) {
			if ( $this->guard->allowsPostType( (string) $name ) ) {
				$types[] = array(
					'name'  => (string) $name,
					'label' => wp_strip_all_tags( (string) ( $type->labels->name ?? $name ) ),
				);
			}
		}
		return $this->respond( array( 'post_types' => $types ) );
	}

	/**
	 * Fields of a post type the model may fill, from its first post.
	 *
	 * @param \WP_REST_Request $request Request: `post_type`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function fields( \WP_REST_Request $request ) {
		$type = sanitize_key( (string) $request['post_type'] );
		if ( ! $this->guard->allowsPostType( $type ) ) {
			return $this->error( 'nfields_ai_post_type', __( 'AI features are not allowed for this post type.', 'normalized-fields' ), 403 );
		}
		$ids = $this->source->ids( $type, 0, 1 );
		$out = array();
		foreach ( array() === $ids ? array() : $this->source->fields( $ids[0] ) as $field ) {
			if ( in_array( (string) ( $field['type'] ?? '' ), self::SKIP_TYPES, true ) || ! $this->guard->allows( $field ) ) {
				continue;
			}
			$out[] = array(
				'name'  => (string) ( $field['name'] ?? '' ),
				'label' => wp_strip_all_tags( (string) ( $field['label'] ?? $field['name'] ?? '' ) ),
				'type'  => (string) ( $field['type'] ?? '' ),
			);
		}
		return $this->respond( array( 'fields' => $out ) );
	}

	/**
	 * Dry run: what the model would write for the first posts. Nothing is saved.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dryRun( \WP_REST_Request $request ) {
		$rows = $this->bulk->dryRun( $this->args( $request ) );
		if ( $rows instanceof \WP_Error ) {
			return $this->fail( $rows );
		}
		foreach ( $rows as $row ) {
			// AI off, no provider or no permission fails every post the same way: say it once, as a preview error.
			$code = (string) $row['error'];
			if ( in_array( $code, BulkFillJob::STOPPING, true ) ) {
				return $this->error( $code, $this->previewMessage( $code ), 'nfields_ai_unavailable' === $code ? 503 : 403 );
			}
		}
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['title'] = wp_strip_all_tags( get_the_title( (int) $row['post_id'] ) );
			$rows[ $i ]['error'] = '' === $row['error'] ? '' : $this->message( (string) $row['error'] );
			$rows[ $i ]['code']  = (string) $row['error'];
		}
		return $this->respond( array( 'rows' => $rows ) );
	}

	/**
	 * Start a run as the current user.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( \WP_REST_Request $request ) {
		$id = $this->bulk->start( $this->args( $request ) );
		return $id instanceof \WP_Error ? $this->fail( $id ) : $this->respond( $this->view( $id ), 202 );
	}

	/**
	 * Progress of a run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function status( \WP_REST_Request $request ) {
		$id = sanitize_key( (string) $request['id'] );
		return $this->known( $id ) ? $this->respond( $this->view( $id ) ) : $this->error( 'nfields_job_not_found', __( 'No such job.', 'normalized-fields' ), 404 );
	}

	/**
	 * Pause a run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function pause( \WP_REST_Request $request ) {
		$id     = sanitize_key( (string) $request['id'] );
		$status = $this->jobs->record( $id )['status'] ?? '';
		if ( ! in_array( $status, array( 'queued', 'running' ), true ) && $this->known( $id ) ) {
			return $this->error( 'nfields_ai_job_ended', __( 'This run has already ended.', 'normalized-fields' ), 409 );
		}
		return $this->known( $id ) && $this->bulk->pause( $id ) ? $this->respond( $this->view( $id ) ) : $this->error( 'nfields_job_not_found', __( 'No such job.', 'normalized-fields' ), 404 );
	}

	/**
	 * Resume a paused or stopped run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resume( \WP_REST_Request $request ) {
		$id = sanitize_key( (string) $request['id'] );
		return $this->known( $id ) && $this->bulk->resume( $id ) ? $this->respond( $this->view( $id ), 202 ) : $this->error( 'nfields_job_not_found', __( 'No such job.', 'normalized-fields' ), 404 );
	}

	/**
	 * Put back the values a run replaced.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( \WP_REST_Request $request ) {
		$count = $this->bulk->undo( sanitize_key( (string) $request['id'] ) );
		return $count instanceof \WP_Error ? $this->fail( $count ) : $this->respond( array( 'restored' => $count ) );
	}

	/**
	 * A route definition.
	 *
	 * @param string              $method   HTTP method.
	 * @param string              $callback Method name of this class.
	 * @param array<string,mixed> $args     Argument schema.
	 * @return array<string,mixed>
	 */
	private function route( string $method, string $callback, array $args ): array {
		return array(
			'methods'             => $method,
			'callback'            => array( $this, $callback ),
			'permission_callback' => array( $this, 'canManage' ),
			'args'                => $args,
		);
	}

	/**
	 * Run arguments from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function args( \WP_REST_Request $request ): array {
		return array(
			'post_type'    => (string) $request['post_type'],
			'fields'       => BulkFill::names( $request['fields'] ),
			'template'     => sanitize_textarea_field( (string) $request['template'] ),
			'limit'        => absint( $request['limit'] ),
			'token_budget' => absint( $request['token_budget'] ),
			'overwrite'    => (bool) $request['overwrite'],
		);
	}

	/**
	 * Whether the id is an AI bulk fill job.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	private function known( string $id ): bool {
		$record = $this->jobs->record( $id );
		return null !== $record && BulkFillJob::KEY === $record['key'];
	}

	/**
	 * Run state for the screen.
	 *
	 * @param string $id Job id.
	 * @return array<string,mixed>
	 */
	private function view( string $id ): array {
		$record   = $this->jobs->record( $id );
		$progress = $this->bulk->status( $id );
		return array(
			'id'       => $id,
			'status'   => null === $record ? 'missing' : $record['status'],
			'paused'   => (bool) get_option( BulkFillJob::pauseOption( $id ), false ),
			'progress' => null === $progress ? new \stdClass() : $progress,
			'stopped'  => null === $progress ? '' : (string) ( $progress['stopped'] ?? '' ),
			'message'  => null === $progress || '' === ( $progress['stopped'] ?? '' ) ? '' : $this->message( (string) $progress['stopped'] ),
			'can_undo' => array() !== BulkFillJob::undoOptions( $id ),
		);
	}

	/**
	 * Plain words for a stop reason or error code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private function message( string $code ): string {
		$map = array(
			'complete'                  => __( 'Every post has been looked at.', 'normalized-fields' ),
			'limit'                     => __( 'Stopped at the post limit.', 'normalized-fields' ),
			'budget'                    => __( 'Stopped at the token budget.', 'normalized-fields' ),
			'paused'                    => __( 'Paused. Resume to carry on after the last finished post.', 'normalized-fields' ),
			'no_user'                   => __( 'Stopped: the person who started the run can no longer manage the site.', 'normalized-fields' ),
			'nfields_ai_off'            => __( 'Stopped: AI features are off. Turn them on in the AI settings, then resume.', 'normalized-fields' ),
			'nfields_ai_forbidden'      => __( 'Stopped: you are not allowed to use AI features.', 'normalized-fields' ),
			'nfields_ai_post_type'      => __( 'Stopped: AI features are not allowed for this post type. Allow it in the AI settings, then resume.', 'normalized-fields' ),
			'nfields_ai_context'        => __( 'Stopped: the AI provider could not be used for this run. Check the AI settings, then resume.', 'normalized-fields' ),
			'nfields_ai_unavailable'    => __( 'Stopped: no AI provider answered. Connect one in WordPress, then resume.', 'normalized-fields' ),
			'nfields_ai_bulk_not_empty' => __( 'Every chosen field already has a value. Turn on "replace existing values" to fill them.', 'normalized-fields' ),
			'nfields_ai_bulk_undo'      => __( 'The old values could not be kept for undo, so nothing was changed.', 'normalized-fields' ),
			'nfields_ai_bulk_nothing'   => __( 'Nothing to fill for this post.', 'normalized-fields' ),
		);
		return $map[ $code ] ?? $code;
	}

	/**
	 * Plain words for an error that stopped a preview.
	 *
	 * @param string $code One of BulkFillJob::STOPPING.
	 * @return string
	 */
	private function previewMessage( string $code ): string {
		$map = array(
			'nfields_ai_off'         => __( 'AI features are off. Turn them on in the AI settings, then preview again.', 'normalized-fields' ),
			'nfields_ai_forbidden'   => __( 'You are not allowed to use AI features.', 'normalized-fields' ),
			'nfields_ai_post_type'   => __( 'AI features are not allowed for this post type. Allow it in the AI settings, then preview again.', 'normalized-fields' ),
			'nfields_ai_context'     => __( 'AI features run only from the admin.', 'normalized-fields' ),
			'nfields_ai_unavailable' => __( 'No AI provider answered. Connect one in WordPress, then preview again.', 'normalized-fields' ),
		);
		return $map[ $code ] ?? $this->message( $code );
	}

	/**
	 * Error response from a service error.
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_Error
	 */
	private function fail( \WP_Error $error ): \WP_Error {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
		return new \WP_Error( $error->get_error_code(), $this->message( $error->get_error_code() ) !== $error->get_error_code() ? $this->message( $error->get_error_code() ) : $error->get_error_message(), array( 'status' => $status ) );
	}

	/**
	 * An error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Build a private response.
	 *
	 * @param array<string,mixed> $data   Body.
	 * @param int                 $status HTTP status.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
