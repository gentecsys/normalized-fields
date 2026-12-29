<?php
/**
 * Entry point of the AI features: context checks, schema, call, validation and log.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * AI calls run only from a capability-checked admin request, WP-CLI, or a job queued from one. Never from an
 * anonymous or front-end request.
 */
final class AiService {

	/**
	 * Constructor.
	 *
	 * @param AiSettings        $settings  AI settings.
	 * @param FieldGuard        $guard     Field filter.
	 * @param SchemaBuilder     $schema    Schema builder.
	 * @param ResponseValidator $validator Output validator.
	 * @param CallLog           $log       Call log.
	 * @param ModelInterface    $model     Model call.
	 */
	public function __construct(
		private readonly AiSettings $settings,
		private readonly FieldGuard $guard,
		private readonly SchemaBuilder $schema,
		private readonly ResponseValidator $validator,
		private readonly CallLog $log,
		private readonly ModelInterface $model
	) {}

	/**
	 * Ask the model for values of some fields of one object.
	 *
	 * @param string                              $feature   Feature slug, for the log.
	 * @param string                              $post_type Post type of the object.
	 * @param string                              $target    Object label for the log, such as `post:12`.
	 * @param string                              $prompt    Prompt text. Never include excluded values.
	 * @param array<int,array<string,mixed>>      $fields    Target field definitions.
	 * @param bool                                $queued    True when run by a job a capable user queued.
	 * @param array{path:string,mime:string}|null $file      Optional file the model reads along with the prompt.
	 * @return array<string,mixed>|\WP_Error Validated values by field name.
	 */
	public function fill( string $feature, string $post_type, string $target, string $prompt, array $fields, bool $queued = false, ?array $file = null ): array|\WP_Error {
		$error = $this->precheck( $post_type, $queued );
		if ( null === $error ) {
			$allowed = $this->guard->filter( $fields );
			$schema  = $this->schema->forFields( $allowed );
			if ( array() === $schema['properties'] ) {
				$error = new \WP_Error( 'nfields_ai_no_fields', __( 'None of the fields can be filled by AI.', 'normalized-fields' ) );
			}
		}
		if ( null !== $error ) {
			// Refusals are not logged: a denied or anonymous request must not write.
			return $error;
		}
		if ( null !== $file && ! $this->model instanceof FileModelInterface ) {
			return new \WP_Error( 'nfields_ai_file_unsupported', __( 'This AI provider cannot read files.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		$result = null !== $file && $this->model instanceof FileModelInterface
			? $this->model->generateFromFile( $prompt, $schema, $file['path'], $file['mime'] )
			: $this->model->generate( $prompt, $schema );
		if ( is_wp_error( $result ) ) {
			$this->log->record( $feature, get_current_user_id(), $target, null, $result->get_error_code() );
			return $result;
		}
		$values = $this->validator->parse( $result['text'], $schema );
		if ( ! is_wp_error( $values ) ) {
			$values = $this->validator->markup( $values, $allowed );
		}
		$this->log->record( $feature, get_current_user_id(), $target, $result['tokens'], is_wp_error( $values ) ? $values->get_error_code() : 'ok' );
		return $values;
	}

	/**
	 * Context and permission checks.
	 *
	 * @param string $post_type Post type.
	 * @param bool   $queued    Run by a queued job.
	 * @return \WP_Error|null
	 */
	private function precheck( string $post_type, bool $queued ): ?\WP_Error {
		if ( ! $this->settings->enabled() ) {
			return new \WP_Error( 'nfields_ai_off', __( 'AI features are off.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		if ( ! $this->guard->allowsPostType( $post_type ) ) {
			return new \WP_Error( 'nfields_ai_post_type', __( 'AI features are not allowed for this post type.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		$cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( ! $cli && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'nfields_ai_forbidden', __( 'You are not allowed to use AI features.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		if ( ! $cli && ! $queued && ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return new \WP_Error( 'nfields_ai_context', __( 'AI features run only from the admin.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		return null;
	}
}
