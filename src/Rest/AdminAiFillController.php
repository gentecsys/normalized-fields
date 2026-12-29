<?php
/**
 * `POST /nfields/v1/admin/objects/post/{id}/ai-fill`: values for a post's fields from pasted text. It answers and never saves.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Ai\FillService;
use NFields\Ai\PdfSource;

/**
 * Editors who can edit the post and manage the site. Each returned value is checked with the form's own validation;
 * a value that fails is dropped and named in `dropped`.
 */
final class AdminAiFillController {

	/**
	 * Constructor.
	 *
	 * @param AdminObjectFormController $form    Edit form controller: target, fields and validation.
	 * @param FillService               $service Fill service.
	 * @param PdfSource                 $pdf     PDF checks.
	 */
	public function __construct( private readonly AdminObjectFormController $form, private readonly FillService $service, private readonly PdfSource $pdf = new PdfSource() ) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/objects/(?P<type>post)/(?P<id>\d+)/ai-fill',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'fill' ),
				'permission_callback' => array( $this, 'canFill' ),
			)
		);
	}

	/**
	 * Whether the caller may edit the post and use the AI features.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function canFill( \WP_REST_Request $request ): bool|\WP_Error {
		if ( is_user_logged_in() && current_user_can( 'edit_post', absint( $request['id'] ) ) && current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'normalized-fields' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * POST handler.
	 *
	 * @param \WP_REST_Request $request Request: `text`, or `attachment_id` of a PDF.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function fill( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$target = $this->form->target( 'post', (string) $request['id'] );
		$post   = null === $target ? null : get_post( (int) $target['id'] );
		if ( null === $target || ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'nfields_rest_object_not_found', __( 'Object not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$body   = $request->get_json_params();
		$text   = is_array( $body ) && is_string( $body['text'] ?? null ) ? $body['text'] : '';
		$fields = $this->form->fieldsOf( $target );
		$file   = null;
		if ( is_array( $body ) && isset( $body['attachment_id'] ) ) {
			$file = $this->pdf->resolve( absint( $body['attachment_id'] ) );
			if ( $file instanceof \WP_Error ) {
				return $file;
			}
			$text = '';
		}
		$made = $this->service->fill( $post->post_type, $post->ID, $text, $fields, $file );
		if ( $made instanceof \WP_Error ) {
			return $made;
		}
		$values  = array();
		$dropped = array();
		foreach ( $made['values'] as $key => $value ) {
			$checked = $this->form->check( $target, array( $key => $value ) );
			if ( $checked instanceof \WP_Error ) {
				$dropped[] = (string) ( $fields[ $key ]['name'] ?? $key );
				continue;
			}
			$values[ $key ] = $checked[ $key ];
		}
		$response = new \WP_REST_Response(
			array(
				'values'  => (object) $values,
				'dropped' => $dropped,
				'skipped' => $made['skipped'],
				'saved'   => false,
			),
			200
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
