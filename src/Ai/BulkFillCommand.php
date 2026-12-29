<?php
/**
 * WP-CLI: wp nfields ai (WP 4.16b).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

use NFields\Core\Jobs\JobRunner;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Bulk AI fill from the command line (a trusted context). Runs as an administrator and never on a web request.
 */
final class BulkFillCommand {

	/**
	 * Constructor.
	 *
	 * @param BulkFill  $bulk Bulk fill entry points.
	 * @param JobRunner $jobs Job runner.
	 */
	public function __construct( private readonly BulkFill $bulk, private readonly JobRunner $jobs ) {}

	/**
	 * Fill fields of many posts with AI. A dry run is the default: it shows what the model would write for 5 posts and saves nothing.
	 *
	 * A run fills only fields that are empty on the post. Pass --overwrite to replace existing values. A run with the same arguments carries on after the last post it finished until it is undone.
	 *
	 * ## OPTIONS
	 *
	 * <post_type>
	 * : Post type to fill.
	 *
	 * --fields=<names>
	 * : Comma separated names of the fields to fill.
	 *
	 * --template=<text>
	 * : Prompt template. {field_name}, {post_title} and {post_content} are replaced with the post's values.
	 *
	 * [--apply]
	 * : Start the run and work through the posts now. Without it nothing is saved.
	 *
	 * [--limit=<posts>]
	 * : Stop after this many posts. Default: all.
	 *
	 * [--token-budget=<tokens>]
	 * : Stop when this many tokens are used (estimated from text length when the provider reports none). Default: no budget.
	 *
	 * [--overwrite]
	 * : Replace values that are already set.
	 *
	 * The run is made as the administrator given by WP-CLI's global --user, else the first administrator.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields ai fill book --fields=summary --template="Summarise: {post_content}"
	 *     wp nfields ai fill book --fields=summary --template="Summarise: {post_content}" --apply --limit=50
	 *
	 * @param string[]            $args  Positional arguments.
	 * @param array<string,mixed> $assoc Flags.
	 * @return void
	 */
	public function fill( array $args, array $assoc ): void {
		$this->requireUser();
		$run = array(
			'post_type'    => (string) ( $args[0] ?? '' ),
			'fields'       => array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc['fields'] ?? '' ) ) ) ) ),
			'template'     => (string) ( $assoc['template'] ?? '' ),
			'limit'        => (int) ( $assoc['limit'] ?? 0 ),
			'token_budget' => (int) ( $assoc['token-budget'] ?? 0 ),
			'overwrite'    => $this->flag( $assoc, 'overwrite' ),
		);
		if ( ! $this->flag( $assoc, 'apply' ) ) {
			$rows = $this->bulk->dryRun( $run );
			if ( $rows instanceof \WP_Error ) {
				\WP_CLI::error( $rows->get_error_message() );
			}
			$this->printDryRun( $rows );
			\WP_CLI::success( 'Dry run only: nothing was saved. Add --apply to start the run.' );
			return;
		}
		if ( ! Plugin::standalone() ) {
			\WP_CLI::error( 'AI bulk fill needs NF to run standalone (ACF off).' );
		}
		$id = $this->bulk->start( $run );
		if ( $id instanceof \WP_Error ) {
			\WP_CLI::error( $id->get_error_message() );
		}
		\WP_CLI::line( 'Job ' . $id );
		$this->work( $id );
	}

	/**
	 * Pause a run; it stops after the post it is on.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id printed by fill.
	 *
	 * @param string[] $args Positional arguments.
	 * @return void
	 */
	public function pause( array $args ): void {
		$this->requireUser();
		$id = (string) ( $args[0] ?? '' );
		if ( null === $this->jobs->record( $id ) || ! $this->bulk->pause( $id ) ) {
			\WP_CLI::error( 'No such AI bulk fill job.' );
		}
		\WP_CLI::success( 'Pause requested. The run stops after its current post.' );
	}

	/**
	 * Resume a paused run from the post after the last one it finished, and work through the posts now.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id printed by fill.
	 *
	 * @param string[] $args Positional arguments.
	 * @return void
	 */
	public function resume( array $args ): void {
		$this->requireUser();
		$id = (string) ( $args[0] ?? '' );
		if ( ! $this->bulk->resume( $id ) ) {
			\WP_CLI::error( 'No such AI bulk fill job.' );
		}
		$this->work( $id );
	}

	/**
	 * Put back the values a run replaced, exactly as they were.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id printed by fill.
	 *
	 * @param string[] $args Positional arguments.
	 * @return void
	 */
	public function undo( array $args ): void {
		$this->requireUser();
		$count = $this->bulk->undo( (string) ( $args[0] ?? '' ) );
		if ( $count instanceof \WP_Error ) {
			\WP_CLI::error( $count->get_error_message() );
		}
		\WP_CLI::success( sprintf( 'Restored %d posts.', $count ) );
	}

	/**
	 * Show the progress of a run.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job id printed by fill.
	 *
	 * @param string[] $args Positional arguments.
	 * @return void
	 */
	public function status( array $args ): void {
		$this->requireUser();
		$status = $this->bulk->status( (string) ( $args[0] ?? '' ) );
		if ( null === $status ) {
			\WP_CLI::error( 'No progress saved for this job.' );
		}
		\WP_CLI::line( $this->summary( $status ) );
	}

	/**
	 * Run the job's steps to the end in this process.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	private function work( string $id ): void {
		$status = 'queued';
		for ( $i = 0; $i < 100000; $i++ ) {
			$status = $this->jobs->run( $id );
			if ( in_array( $status, array( 'done', 'failed', 'blocked', 'missing' ), true ) ) {
				break;
			}
			if ( 'running' === $status ) {
				sleep( 1 );
			}
		}
		if ( in_array( $status, array( 'blocked', 'missing' ), true ) ) {
			\WP_CLI::error( 'The job cannot run. Update the NF database first (wp nfields upgrade).' );
		}
		if ( ! in_array( $status, array( 'done', 'failed' ), true ) ) {
			\WP_CLI::warning( 'The run has not finished. Use wp nfields ai resume ' . $id . ' to carry on.' );
		}
		$progress = $this->bulk->status( $id );
		if ( is_array( $progress ) ) {
			\WP_CLI::line( $this->summary( $progress ) );
		}
		if ( 'failed' === $status ) {
			\WP_CLI::error( 'The job failed. See wp nfields job status ' . $id . '.' );
		}
		$stopped = is_array( $progress ) ? (string) ( $progress['stopped'] ?? '' ) : '';
		if ( in_array( $stopped, BulkFillJob::STOPPING, true ) ) {
			\WP_CLI::error( 'The run stopped: AI cannot be used (' . $stopped . '). Nothing more was sent. Fix it, then run wp nfields ai resume ' . $id . '.' );
		}
		if ( 'paused' === $stopped ) {
			\WP_CLI::success( 'Paused. Run wp nfields ai resume ' . $id . ' to carry on.' );
			return;
		}
		if ( is_array( $progress ) && (int) ( $progress['filled'] ?? 0 ) < 1 ) {
			\WP_CLI::success( 'Run ended. No post was filled, so there is nothing to undo.' );
			return;
		}
		\WP_CLI::success( 'Run ended. Undo with wp nfields ai undo ' . $id . '.' );
	}

	/**
	 * One line of progress.
	 *
	 * @param array<string,mixed> $progress Saved progress.
	 * @return string
	 */
	private function summary( array $progress ): string {
		return sprintf(
			'%d seen, %d filled, %d skipped (already had a value), %d failed, about %d tokens%s',
			(int) ( $progress['seen'] ?? 0 ),
			(int) ( $progress['filled'] ?? 0 ),
			(int) ( $progress['skipped'] ?? 0 ),
			(int) ( $progress['failed'] ?? 0 ),
			(int) ( $progress['tokens'] ?? 0 ),
			'' !== (string) ( $progress['stopped'] ?? '' ) ? ', stopped: ' . (string) $progress['stopped'] : ''
		);
	}

	/**
	 * Print a dry run, one block per post.
	 *
	 * @param array<int,array<string,mixed>> $rows Dry run rows.
	 * @return void
	 */
	private function printDryRun( array $rows ): void {
		if ( array() === $rows ) {
			\WP_CLI::line( 'No posts of this type.' );
			return;
		}
		foreach ( $rows as $row ) {
			\WP_CLI::line( 'Post ' . (int) $row['post_id'] );
			foreach ( (array) ( $row['values'] ?? array() ) as $key => $value ) {
				\WP_CLI::line( '  ' . $key . ': ' . ( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) ) );
			}
			foreach ( (array) ( $row['skipped'] ?? array() ) as $name ) {
				\WP_CLI::line( '  ' . $name . ': skipped (already has a value; use --overwrite to replace it)' );
			}
			if ( null === ( $row['values'] ?? null ) && BulkFillJob::NOT_EMPTY !== ( $row['error'] ?? '' ) ) {
				\WP_CLI::line( '  nothing written: ' . (string) ( $row['error'] ?? '' ) );
			}
		}
	}

	/**
	 * Whether a flag is on. WP-CLI gives false for --no-<flag>, which isset() would count as set.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @param string              $name  Flag name.
	 * @return bool
	 */
	private function flag( array $assoc, string $name ): bool {
		return isset( $assoc[ $name ] ) && false !== $assoc[ $name ];
	}

	/**
	 * Run as an administrator: WP-CLI's own --user, or the first administrator.
	 *
	 * @return void
	 */
	private function requireUser(): void {
		$id = get_current_user_id();
		if ( $id < 1 ) {
			$admins = get_users(
				array(
					'role'    => 'administrator',
					'number'  => 1,
					'orderby' => 'ID',
					'fields'  => 'ID',
				)
			);
			$id     = (int) ( $admins[0] ?? 0 );
			if ( $id > 0 ) {
				// The AI call log names this user, so say who it is.
				\WP_CLI::log( sprintf( 'Running as administrator %s (user %d). Pass --user to choose another.', (string) get_userdata( $id )->user_login, $id ) );
			}
		}
		if ( $id < 1 || ! user_can( $id, 'manage_options' ) ) {
			\WP_CLI::error( 'No administrator to run as. Pass --user=<id> of an administrator.' );
		}
		wp_set_current_user( $id );
	}
}
