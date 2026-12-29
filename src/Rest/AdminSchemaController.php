<?php
/**
 * `nfields/v1/admin/tools/schema/*`: export and import collections from the admin.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Acf\LocalRegistry;
use NFields\Collections\CollectionRepository;
use NFields\Plugin;
use NFields\SchemaIO\SchemaApplier;
use NFields\SchemaIO\SchemaExporter;
use NFields\SchemaIO\SchemaReader;
use NFields\SchemaIO\StoredValueCounter;

/**
 * The same reader, diff, applier and exporter as `wp nfields schema`. Administrators only.
 */
final class AdminSchemaController {

	/**
	 * Export formats: media type and file extension.
	 */
	private const FORMATS = array(
		'nfields' => array( 'application/json', 'json' ),
		'acf'     => array( 'application/json', 'json' ),
		'php'     => array( 'text/x-php', 'php' ),
	);

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Collections and fields as registered.
	 */
	public function __construct( private readonly LocalRegistry $registry ) {}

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
		$ns = CollectionsController::NAMESPACE;
		register_rest_route(
			$ns,
			'/admin/tools/schema/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/tools/schema/collections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'collections' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/tools/schema/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/tools/schema/import',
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
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * The collections an export can include: key and title, from the same source as the export.
	 *
	 * @return \WP_REST_Response
	 */
	public function collections(): \WP_REST_Response {
		$groups = Plugin::standalone() ? SchemaExporter::fromRegistry( $this->registry ) : SchemaExporter::fromAcf();
		$out    = array();
		foreach ( $groups as $group ) {
			$out[] = array(
				'key'    => (string) ( $group['key'] ?? '' ),
				'title'  => (string) ( $group['title'] ?? '' ),
				'fields' => count( (array) ( $group['fields'] ?? array() ) ),
			);
		}
		return $this->respond( array( 'collections' => $out ) );
	}

	/**
	 * A file with the site's collections.
	 *
	 * @param \WP_REST_Request $request Request: format (nfields, acf, php), collections (comma separated keys).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function export( \WP_REST_Request $request ) {
		$format = sanitize_key( (string) ( $request['format'] ?? 'nfields' ) );
		if ( ! isset( self::FORMATS[ $format ] ) ) {
			return new \WP_Error( 'nfields_bad_format', __( 'The format must be nfields, acf or php.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$only   = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $request['collections'] ?? '' ) ) ) ) );
		$groups = Plugin::standalone() ? SchemaExporter::fromRegistry( $this->registry, $only ) : SchemaExporter::fromAcf( $only );
		if ( 'php' === $format ) {
			$text = SchemaExporter::php( $groups );
		} elseif ( 'acf' === $format ) {
			$text = SchemaExporter::encode( SchemaExporter::acf( $groups )['groups'] );
		} else {
			$text = SchemaExporter::encode( SchemaExporter::nfields( $groups ) );
		}
		return $this->respond(
			array(
				'format'   => $format,
				'count'    => count( $groups ),
				'mime'     => self::FORMATS[ $format ][0],
				'filename' => sprintf( 'nfields-collections-%1$s.%2$s', $format, self::FORMATS[ $format ][1] ),
				'content'  => $text,
			)
		);
	}

	/**
	 * Validate a file and show what an import would do. Changes nothing.
	 *
	 * @param \WP_REST_Request $request Request: json (file text), mode.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( \WP_REST_Request $request ) {
		$read = $this->read( $request );
		if ( $read instanceof \WP_Error ) {
			return $read;
		}
		$repository = new CollectionRepository();
		$counter    = new StoredValueCounter( nfields_db(), Plugin::fields() );
		$plan       = ( new SchemaApplier( $repository, $counter ) )->apply( $read['collections'], array(), $this->mode( $request ), true );
		if ( $plan instanceof \WP_Error ) {
			return $plan;
		}
		return $this->respond(
			array(
				'ok'          => $read['ok'],
				'errors'      => $read['errors'],
				'warnings'    => $read['warnings'],
				'skipped'     => $read['skipped'],
				'diff'        => $plan['diff'],
				'plan'        => $plan['results'],
				'collections' => array_map(
					static fn( array $c ): array => array(
						'key'   => (string) $c['key'],
						'title' => (string) ( $c['title'] ?? '' ),
					),
					$read['collections']
				),
			)
		);
	}

	/**
	 * Import a file.
	 *
	 * @param \WP_REST_Request $request Request: json, mode, modes (mode per collection key), collections (keys to import), allow_data_changes.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import( \WP_REST_Request $request ) {
		$read = $this->read( $request );
		if ( $read instanceof \WP_Error ) {
			return $read;
		}
		if ( array() !== $read['errors'] ) {
			return new \WP_Error( 'nfields_schema_invalid', __( 'The file has problems. Fix them first.', 'normalized-fields' ), array( 'status' => 422 ) );
		}
		$collections = $read['collections'];
		$body        = $request->get_json_params();
		$body        = is_array( $body ) ? $body : array();
		if ( isset( $body['collections'] ) && is_array( $body['collections'] ) ) {
			$only        = array_map( 'strval', array_filter( $body['collections'], 'is_scalar' ) );
			$collections = array_values( array_filter( $collections, static fn( array $g ): bool => in_array( (string) $g['key'], $only, true ) ) );
		}
		if ( array() === $collections ) {
			return new \WP_Error( 'nfields_schema_empty', __( 'Nothing to import.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$modes = array();
		if ( isset( $body['modes'] ) && is_array( $body['modes'] ) ) {
			foreach ( $body['modes'] as $key => $mode ) {
				if ( is_string( $mode ) ) {
					$modes[ (string) $key ] = sanitize_key( $mode );
				}
			}
		}
		$result = ( new SchemaApplier( new CollectionRepository(), new StoredValueCounter( nfields_db(), Plugin::fields() ) ) )
			->apply( $collections, $modes, $this->mode( $request ), false, ! empty( $body['allow_data_changes'] ) );
		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		return $this->respond(
			array(
				'results' => $result['results'],
				'written' => $result['written'],
			)
		);
	}

	/**
	 * Read the file text of a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>|\WP_Error SchemaReader result.
	 */
	private function read( \WP_REST_Request $request ) {
		$body = $request->get_json_params();
		$json = is_array( $body ) && is_string( $body['json'] ?? null ) ? $body['json'] : ''; // JSON text: not sanitised as text, only decoded.
		if ( '' === $json ) {
			return new \WP_Error( 'nfields_schema_no_file', __( 'Choose a JSON file first.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return ( new SchemaReader() )->read( $json );
	}

	/**
	 * The default import mode of a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private function mode( \WP_REST_Request $request ): string {
		$body = $request->get_json_params();
		return is_array( $body ) && is_string( $body['mode'] ?? null ) ? sanitize_key( $body['mode'] ) : 'update';
	}

	/**
	 * Response that is never cached.
	 *
	 * @param array<string,mixed> $data Data.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
