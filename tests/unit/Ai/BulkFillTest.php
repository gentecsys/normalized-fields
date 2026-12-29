<?php
/**
 * AI bulk fill: dry run, budget, limit, pause, undo and refusals.
 *
 * @package NF
 */

use NFields\Ai\AiService;
use NFields\Ai\AiSettings;
use NFields\Ai\BulkFill;
use NFields\Ai\BulkFillJob;
use NFields\Ai\BulkFillSource;
use NFields\Ai\CallLog;
use NFields\Ai\FieldGuard;
use NFields\Ai\FillService;
use NFields\Ai\ModelInterface;
use NFields\Ai\ResponseValidator;
use NFields\Ai\SchemaBuilder;
use NFields\Core\Jobs\JobRunner;

/**
 * Bulk fill with a mock model and an in-memory source.
 */
class BulkFillTest extends WP_UnitTestCase {

	/**
	 * Mock model.
	 *
	 * @var object
	 */
	private object $model;

	/**
	 * In-memory source.
	 *
	 * @var object
	 */
	private object $source;

	/**
	 * Job runner.
	 *
	 * @var JobRunner
	 */
	private JobRunner $runner;

	/**
	 * Service under test.
	 *
	 * @var BulkFill
	 */
	private BulkFill $bulk;

	/**
	 * Administrator ID.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Build the service with AI on for posts.
	 */
	public function set_up(): void {
		parent::set_up();
		// The job runner starts jobs only on a current schema; do not rely on an earlier test having set it.
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		set_current_screen( 'edit-post' );
		$settings = new AiSettings();
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		$this->model  = new class() implements ModelInterface {
			/**
			 * Calls made.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Return a fixed summary.
			 *
			 * @param string              $prompt Prompt.
			 * @param array<string,mixed> $schema Schema.
			 * @return array{text:string,tokens:?int}
			 */
			public function generate( string $prompt, array $schema ): array {
				++$this->calls;
				return array(
					'text'   => '{"summary":"AI summary"}',
					'tokens' => null,
				);
			}
		};
		$this->source = new class() implements BulkFillSource {
			/**
			 * Post IDs.
			 *
			 * @var int[]
			 */
			public array $posts = array( 11, 12, 13, 14, 15, 16, 17 );

			/**
			 * Stored values by post and field key.
			 *
			 * @var array<int,array<string,mixed>>
			 */
			public array $values = array();

			/**
			 * Writes made.
			 *
			 * @var int
			 */
			public int $writes = 0;

			/**
			 * IDs after a given ID.
			 *
			 * @param string $post_type Post type.
			 * @param int    $after     After.
			 * @param int    $limit     Limit.
			 * @return int[]
			 */
			public function ids( string $post_type, int $after, int $limit ): array {
				return array_slice( array_values( array_filter( $this->posts, fn( $id ) => $id > $after ) ), 0, $limit );
			}

			/**
			 * Fields.
			 *
			 * @param int $post_id Post ID.
			 * @return array<string,array<string,mixed>>
			 */
			public function fields( int $post_id ): array {
				return array(
					'field_t' => array(
						'key'  => 'field_t',
						'name' => 'topic',
						'type' => 'text',
					),
					'field_s' => array(
						'key'  => 'field_s',
						'name' => 'summary',
						'type' => 'text',
					),
					'field_x' => array(
						'key'                => 'field_x',
						'name'               => 'private_note',
						'type'               => 'text',
						'nfields_ai_exclude' => 1,
					),
				);
			}

			/**
			 * Read.
			 *
			 * @param int    $post_id   Post ID.
			 * @param string $field_key Key.
			 * @return mixed
			 */
			public function read( int $post_id, string $field_key ): mixed {
				return $this->values[ $post_id ][ $field_key ] ?? ( 'field_t' === $field_key ? 'topic ' . $post_id : ( 'field_x' === $field_key ? 'SECRET' : null ) );
			}

			/**
			 * Accept values for known keys.
			 *
			 * @param int                 $post_id Post ID.
			 * @param array<string,mixed> $values  Values.
			 * @return array<string,mixed>
			 */
			public function check( int $post_id, array $values ): array {
				return $values;
			}

			/**
			 * Clear a value.
			 *
			 * @param int    $post_id   Post ID.
			 * @param string $field_key Key.
			 * @return void
			 */
			public function clear( int $post_id, string $field_key ): void {
				unset( $this->values[ $post_id ][ $field_key ] );
			}

			/**
			 * Write.
			 *
			 * @param int                 $post_id Post ID.
			 * @param array<string,mixed> $values  Values.
			 * @return void
			 */
			public function write( int $post_id, array $values ): void {
				++$this->writes;
				foreach ( $values as $key => $value ) {
					$this->values[ $post_id ][ $key ] = $value;
				}
			}
		};
		$guard        = new FieldGuard( $settings );
		$fill         = new FillService( new AiService( $settings, $guard, new SchemaBuilder(), new ResponseValidator(), new CallLog(), $this->model ), $guard );
		$this->runner = new JobRunner( array( new BulkFillJob( $fill, $this->source, $guard ) ), null, 0 );
		$this->bulk   = new BulkFill( $fill, $this->source, $settings, $guard, $this->runner );
	}

	/**
	 * Arguments.
	 *
	 * @param array<string,mixed> $extra Overrides.
	 * @return array<string,mixed>
	 */
	private function args( array $extra = array() ): array {
		return array_merge(
			array(
				'post_type' => 'post',
				'fields'    => array( 'summary' ),
				'template'  => 'About {topic}. Note: {private_note}',
			),
			$extra
		);
	}

	/**
	 * Run a job to its end.
	 *
	 * @param string $id Job id.
	 * @return array<string,mixed>
	 */
	private function finish( string $id ): array {
		for ( $i = 0; $i < 20; $i++ ) {
			$this->runner->run( $id );
			$record = $this->runner->record( $id );
			if ( in_array( $record['status'], array( 'done', 'failed' ), true ) ) {
				return $record['state'];
			}
		}
		return $this->runner->record( $id )['state'];
	}

	/**
	 * A dry run shows five posts and writes nothing.
	 */
	public function test_dry_run_writes_nothing(): void {
		$rows = $this->bulk->dryRun( $this->args() );
		$this->assertCount( 5, $rows );
		$this->assertSame( array( 'field_s' => 'AI summary' ), $rows[0]['values'] );
		$this->assertSame( 0, $this->source->writes );
		$this->assertSame( array(), BulkFillJob::undoOptions( 'x' ) );
	}

	/**
	 * Replaced values are kept in one option per range of post IDs, and all of them are put back.
	 */
	public function test_undo_values_are_kept_in_parts(): void {
		$this->assertNotSame( BulkFillJob::undoOption( 'x', 199 ), BulkFillJob::undoOption( 'x', 200 ) );
		update_option( BulkFillJob::undoOption( 'x', 1 ), array( 1 => array( 'field_s' => 'one' ) ), false );
		update_option( BulkFillJob::undoOption( 'x', 900 ), array( 900 => array( 'field_s' => 'two' ) ), false );
		update_option( BulkFillJob::undoOption( 'xy', 1 ), array( 1 => array( 'field_s' => 'other run' ) ), false );
		$this->assertSame( 2, $this->bulk->undo( 'x' ) );
		$this->assertSame( 'one', $this->source->values[1]['field_s'] );
		$this->assertSame( 'two', $this->source->values[900]['field_s'] );
		$this->assertSame( array(), BulkFillJob::undoOptions( 'x' ) );
		$this->assertCount( 1, BulkFillJob::undoOptions( 'xy' ) );
	}

	/**
	 * When the old values cannot be stored, the post is left as it is.
	 */
	public function test_no_write_without_undo_values(): void {
		$refuse = static fn( $value, $name, $old ) => str_starts_with( (string) $name, 'nfields_ai_undo_' ) ? $old : $value;
		add_filter( 'pre_update_option', $refuse, 10, 3 );
		$state  = $this->finish( (string) $this->bulk->start( $this->args() ) );
		remove_filter( 'pre_update_option', $refuse, 10 );
		$this->assertSame( 0, $this->source->writes );
		$this->assertSame( 0, $state['filled'] );
		$this->assertGreaterThan( 0, $state['failed'] );
	}

	/**
	 * Excluded fields are never put into the prompt.
	 */
	public function test_excluded_source_field_is_left_out_of_the_template(): void {
		$job  = new BulkFillJob( new FillService( new AiService( new AiSettings(), new FieldGuard( new AiSettings() ), new SchemaBuilder(), new ResponseValidator(), new CallLog(), $this->model ), new FieldGuard( new AiSettings() ) ), $this->source, new FieldGuard( new AiSettings() ) );
		$ref  = new ReflectionMethod( $job, 'render' );
		$text = $ref->invoke( $job, 'About {topic}. Note: {private_note}', 11, $this->source->fields( 11 ) );
		$this->assertSame( 'About topic 11. Note: ', $text );
	}

	/**
	 * A full run fills every post and undo puts every old value back.
	 */
	public function test_run_and_undo_restore_exact_values(): void {
		$this->source->values[12]['field_s'] = 'old twelve';
		$id                                  = $this->bulk->start( $this->args( array( 'overwrite' => true ) ) );
		$state                               = $this->finish( $id );
		$this->assertSame( 'complete', $state['stopped'] );
		$this->assertSame( 7, $state['filled'] );
		$this->assertSame( 'AI summary', $this->source->values[12]['field_s'] );
		$this->assertSame( 7, $this->bulk->undo( $id ) );
		$this->assertSame( 'old twelve', $this->source->values[12]['field_s'] );
		$this->assertArrayNotHasKey( 'field_s', $this->source->values[13] );
		$this->assertWPError( $this->bulk->undo( $id ) );
	}

	/**
	 * A run keeps values that are already set unless it is asked to overwrite them.
	 */
	public function test_existing_values_are_kept_without_overwrite(): void {
		$this->source->values[12]['field_s'] = 'written by a person';
		$state                               = $this->finish( $this->bulk->start( $this->args() ) );
		$this->assertSame( 6, $state['filled'] );
		$this->assertSame( 1, $state['skipped'] );
		$this->assertSame( 0, $state['failed'] );
		$this->assertSame( 'written by a person', $this->source->values[12]['field_s'] );
		$this->assertSame( 'AI summary', $this->source->values[13]['field_s'] );
		$this->assertSame( 6, $this->model->calls );
	}

	/**
	 * With overwrite the same post is replaced, and a different job id is used.
	 */
	public function test_overwrite_replaces_existing_values(): void {
		$this->source->values[12]['field_s'] = 'written by a person';
		$keep                                = $this->bulk->start( $this->args() );
		$replace                             = $this->bulk->start( $this->args( array( 'overwrite' => true ) ) );
		$this->assertNotSame( $keep, $replace );
		$this->finish( $replace );
		$this->assertSame( 'AI summary', $this->source->values[12]['field_s'] );
	}

	/**
	 * The dry run says which fields it would skip and does not ask the model about them.
	 */
	public function test_dry_run_lists_skipped_fields(): void {
		$this->source->values[11]['field_s'] = 'kept';
		$rows                                = $this->bulk->dryRun( $this->args() );
		$this->assertNull( $rows[0]['values'] );
		$this->assertSame( array( 'summary' ), $rows[0]['skipped'] );
		$this->assertSame( BulkFillJob::NOT_EMPTY, $rows[0]['error'] );
		$this->assertSame( 4, $this->model->calls );
		$this->assertSame( 0, $this->source->writes );
	}

	/**
	 * The post limit stops the run.
	 */
	public function test_limit_stops_the_run(): void {
		$state = $this->finish( $this->bulk->start( $this->args( array( 'limit' => 4 ) ) ) );
		$this->assertSame( 'limit', $state['stopped'] );
		$this->assertSame( 4, $state['filled'] );
		$this->assertSame( 4, $this->source->writes );
	}

	/**
	 * The token budget stops the run.
	 */
	public function test_token_budget_stops_the_run(): void {
		$state = $this->finish( $this->bulk->start( $this->args( array( 'token_budget' => 1 ) ) ) );
		$this->assertSame( 'budget', $state['stopped'] );
		$this->assertLessThan( 7, $state['filled'] );
		$this->assertGreaterThan( 0, $state['filled'] );
	}

	/**
	 * Pause stops before the next post; resume carries on after the last post done.
	 */
	public function test_pause_and_resume(): void {
		$id = $this->bulk->start( $this->args() );
		$this->runner->run( $id );
		$this->assertTrue( $this->bulk->pause( $id ) );
		wp_cache_delete( BulkFillJob::pauseOption( $id ), 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$state = $this->finish( $id );
		$this->assertSame( 'paused', $state['stopped'] );
		$done = $this->source->writes;
		$this->assertLessThan( 7, $done );
		$this->assertTrue( $this->bulk->resume( $id ) );
		$state = $this->finish( $id );
		$this->assertSame( 'complete', $state['stopped'] );
		$this->assertSame( 7, $this->source->writes );
	}

	/**
	 * AI switched off after the run started: the run stops at the first post instead of failing every post, keeps that
	 * post, and a resume after AI is back on fills them all.
	 */
	public function test_run_stops_when_ai_is_switched_off_and_resumes(): void {
		$id       = $this->bulk->start( $this->args() );
		$settings = new AiSettings();
		$settings->update(
			array(
				'enabled'    => '',
				'post_types' => array( 'post' ),
			)
		);
		$state = $this->finish( $id );
		$this->assertSame( 'nfields_ai_off', $state['stopped'] );
		$this->assertSame( 0, $state['seen'] );
		$this->assertSame( 0, $state['failed'] );
		$this->assertSame( 0, $this->model->calls );
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		$this->assertTrue( $this->bulk->resume( $id ) );
		$state = $this->finish( $id );
		$this->assertSame( 'complete', $state['stopped'] );
		$this->assertSame( 7, $this->source->writes );
	}

	/**
	 * Refusals: AI off, post type not allowed, no capability, a logged-out visitor. None starts a job or calls the model.
	 */
	public function test_refusals_never_start_or_call_the_model(): void {
		( new AiSettings() )->update(
			array(
				'enabled'    => '',
				'post_types' => array( 'post' ),
			)
		);
		$this->assertWPError( $this->bulk->start( $this->args() ) );
		( new AiSettings() )->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'page' ),
			)
		);
		$this->assertWPError( $this->bulk->start( $this->args() ) );
		( new AiSettings() )->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertWPError( $this->bulk->start( $this->args() ) );
		$this->assertWPError( $this->bulk->dryRun( $this->args() ) );
		wp_set_current_user( 0 );
		$this->assertWPError( $this->bulk->start( $this->args() ) );
		$this->assertFalse( $this->bulk->pause( 'ai_bulk_fill-x' ) );
		$this->assertSame( 0, $this->model->calls );
		$this->assertSame( 0, $this->source->writes );
	}

	/**
	 * A job whose user lost the capability does not run.
	 */
	public function test_job_stops_when_the_user_is_no_longer_an_administrator(): void {
		$id = $this->bulk->start( $this->args() );
		wp_update_user(
			array(
				'ID'   => $this->admin,
				'role' => 'subscriber',
			)
		);
		$state = $this->finish( $id );
		$this->assertSame( 'no_user', $state['stopped'] );
		$this->assertSame( 0, $this->model->calls );
	}

	/**
	 * Undo is refused while the run is still queued.
	 */
	public function test_undo_refused_while_active(): void {
		$id = $this->bulk->start( $this->args() );
		$this->runner->run( $id );
		$this->assertWPError( $this->bulk->undo( $id ) );
	}

	/**
	 * Field names keep their case; blanks and values that are not text are dropped.
	 */
	public function test_names_keep_their_case(): void {
		$this->assertSame( array( 'heroTitle', 'sub-title' ), \NFields\Ai\BulkFill::names( array( 'heroTitle', ' ', array( 'x' ), 'sub-title' ) ) );
		$this->assertSame( array(), \NFields\Ai\BulkFill::names( null ) );
	}
}
