<?php
/**
 * Bulk AI fill: dry run, start, pause, resume and undo.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

use NFields\Collections\CollectionSanitizer;
use NFields\Core\Jobs\JobRunner;

defined( 'ABSPATH' ) || exit;

/**
 * The entry points for a bulk fill. Every one needs a logged-in user who can manage options, or WP-CLI, and AI
 * switched on for the post type; none of them runs for an anonymous or front-end request.
 */
final class BulkFill {

	/**
	 * Posts a dry run shows.
	 */
	public const DRY_RUN_POSTS = 5;

	/**
	 * Constructor.
	 *
	 * @param FillService    $fill   Fill service.
	 * @param BulkFillSource $source Posts, values and writes.
	 * @param AiSettings     $config AI settings.
	 * @param FieldGuard     $guard  Field filter.
	 * @param JobRunner      $jobs   Job runner.
	 */
	public function __construct(
		private readonly FillService $fill,
		private readonly BulkFillSource $source,
		private readonly AiSettings $config,
		private readonly FieldGuard $guard,
		private readonly JobRunner $jobs
	) {}

	/**
	 * Show what the model would write for the first posts. Nothing is saved.
	 *
	 * @param array<string,mixed> $args Job arguments (`post_type`, `fields`, `template`).
	 * @return array<int,array<string,mixed>>|\WP_Error One entry per post: `post_id`, `values`, `error`.
	 */
	public function dryRun( array $args ): array|\WP_Error {
		$error = $this->allowed( $args );
		if ( null !== $error ) {
			return $error;
		}
		$job  = new BulkFillJob( $this->fill, $this->source, $this->guard );
		$rows = array();
		foreach ( $this->source->ids( sanitize_key( (string) $args['post_type'] ), 0, self::DRY_RUN_POSTS ) as $post_id ) {
			$rows[] = $job->preview( $this->normalise( $args ), $post_id );
		}
		return $rows;
	}

	/**
	 * Queue a run as the current user.
	 *
	 * @param array<string,mixed> $args Job arguments (`post_type`, `fields`, `template`, `limit`, `token_budget`, `overwrite`).
	 * @return string|\WP_Error Job id.
	 */
	public function start( array $args ): string|\WP_Error {
		$error = $this->allowed( $args );
		if ( null !== $error ) {
			return $error;
		}
		$args = $this->normalise( $args );
		$id   = $this->jobs->start( BulkFillJob::KEY, $args );
		if ( '' === $id ) {
			return new \WP_Error( 'nfields_ai_job_not_started', __( 'The job could not be started. Update the NF database first.', 'normalized-fields' ) );
		}
		delete_option( BulkFillJob::pauseOption( $id ) );
		return $id;
	}

	/**
	 * Pause a run; it stops after the post it is on.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public function pause( string $id ): bool {
		return $this->may() && update_option( BulkFillJob::pauseOption( $id ), 1, false );
	}

	/**
	 * Resume a paused run from the post after the last one it finished.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public function resume( string $id ): bool {
		$record = $this->may() ? $this->jobs->record( $id ) : null;
		if ( null === $record || BulkFillJob::KEY !== $record['key'] ) {
			return false;
		}
		delete_option( BulkFillJob::pauseOption( $id ) );
		return '' !== $this->jobs->start( BulkFillJob::KEY, $record['args'] );
	}

	/**
	 * Put back the values a run replaced, exactly as they were.
	 *
	 * @param string $id Job id.
	 * @return int|\WP_Error Posts restored.
	 */
	public function undo( string $id ): int|\WP_Error {
		if ( ! $this->may() ) {
			return new \WP_Error( 'nfields_ai_forbidden', __( 'You are not allowed to use AI features.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		$record = $this->jobs->record( $id );
		if ( null !== $record && ! in_array( $record['status'], array( 'done', 'failed' ), true ) ) {
			return new \WP_Error( 'nfields_ai_job_active', __( 'Pause the run and let it stop before undoing it.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$names = BulkFillJob::undoOptions( $id );
		if ( array() === $names ) {
			return new \WP_Error( 'nfields_ai_nothing_to_undo', __( 'Nothing to undo for this run.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$count = 0;
		foreach ( $names as $name ) {
			$saved = get_option( $name, array() );
			foreach ( is_array( $saved ) ? $saved : array() as $post_id => $before ) {
				foreach ( (array) $before as $key => $value ) {
					if ( null === $value ) {
						$this->source->clear( (int) $post_id, (string) $key );
					} else {
						$this->source->write( (int) $post_id, array( (string) $key => $value ) );
					}
				}
				++$count;
			}
			delete_option( $name );
		}
		delete_option( BulkFillJob::progressOption( $id ) );
		delete_option( BulkFillJob::pauseOption( $id ) );
		return $count;
	}

	/**
	 * Progress of a run.
	 *
	 * @param string $id Job id.
	 * @return array<string,mixed>|null
	 */
	public function status( string $id ): ?array {
		if ( ! $this->may() ) {
			return null;
		}
		$progress = get_option( BulkFillJob::progressOption( $id ), null );
		return is_array( $progress ) ? $progress : null;
	}

	/**
	 * Whether the caller may use AI features at all.
	 *
	 * @return bool
	 */
	private function may(): bool {
		$cli = defined( 'WP_CLI' ) && WP_CLI;
		return $cli || ( is_user_logged_in() && current_user_can( 'manage_options' ) && ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) );
	}

	/**
	 * Refuse a call that AI settings or the caller do not allow.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return \WP_Error|null
	 */
	private function allowed( array $args ): ?\WP_Error {
		if ( ! $this->may() ) {
			return new \WP_Error( 'nfields_ai_forbidden', __( 'You are not allowed to use AI features.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		if ( ! $this->config->enabled() ) {
			return new \WP_Error( 'nfields_ai_off', __( 'AI features are off.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		if ( ! $this->guard->allowsPostType( sanitize_key( (string) ( $args['post_type'] ?? '' ) ) ) ) {
			return new \WP_Error( 'nfields_ai_post_type', __( 'AI features are not allowed for this post type.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		if ( array() === (array) ( $args['fields'] ?? array() ) || '' === trim( (string) ( $args['template'] ?? '' ) ) ) {
			return new \WP_Error( 'nfields_ai_bulk_args', __( 'Choose the fields to fill and write a template.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * Field names from a request, without blanks. Case is kept.
	 *
	 * @param mixed $fields Raw list.
	 * @return string[]
	 */
	public static function names( mixed $fields ): array {
		$names = array();
		foreach ( (array) $fields as $name ) {
			$names[] = is_scalar( $name ) ? CollectionSanitizer::fieldName( (string) $name ) : '';
		}
		return array_values( array_filter( $names, static fn( string $name ): bool => '' !== $name ) );
	}

	/**
	 * Arguments as the job stores them, with the current user.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	private function normalise( array $args ): array {
		return array(
			'post_type'    => sanitize_key( (string) $args['post_type'] ),
			'fields'       => self::names( $args['fields'] ),
			'template'     => (string) $args['template'],
			'limit'        => max( 0, (int) ( $args['limit'] ?? 0 ) ),
			'token_budget' => max( 0, (int) ( $args['token_budget'] ?? 0 ) ),
			'overwrite'    => ! empty( $args['overwrite'] ),
			'user'         => get_current_user_id(),
		);
	}
}
