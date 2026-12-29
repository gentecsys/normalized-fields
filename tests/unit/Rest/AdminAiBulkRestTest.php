<?php
/**
 * The AI bulk fill routes: access, options, fields, dry run, start, pause and undo (WP 4.16c).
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
use NFields\Rest\AdminAiBulkController;

/**
 * Calls the routes through the REST server with a mock model and an in-memory source.
 */
class AdminAiBulkRestTest extends WP_UnitTestCase {

	/**
	 * Mock model.
	 *
	 * @var object
	 */
	private object $model;

	/**
	 * Values written by the source.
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
	 * Boot the routes with AI on for posts.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		$settings = new AiSettings();
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		$this->model               = new class() implements ModelInterface {
			/**
			 * Calls made.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Error to answer with instead, as a provider that is not there.
			 *
			 * @var WP_Error|null
			 */
			public ?WP_Error $fail = null;

			/**
			 * Fixed answer.
			 *
			 * @param string              $prompt Prompt.
			 * @param array<string,mixed> $schema Schema.
			 * @return array{text:string,tokens:?int}|WP_Error
			 */
			public function generate( string $prompt, array $schema ): array|WP_Error {
				++$this->calls;
				if ( null !== $this->fail ) {
					return $this->fail;
				}
				return array(
					'text'   => '{"summary":"AI summary"}',
					'tokens' => null,
				);
			}
		};
		$this->source              = new class() implements BulkFillSource {
			/**
			 * Writes made.
			 *
			 * @var int
			 */
			public int $writes = 0;

			/**
			 * One post.
			 *
			 * @param string $post_type Post type.
			 * @param int    $after     After.
			 * @param int    $limit     Limit.
			 * @return int[]
			 */
			public function ids( string $post_type, int $after, int $limit ): array {
				return $after < 11 ? array( 11 ) : array();
			}

			/**
			 * A text field, a Series and a hidden field.
			 *
			 * @param int $post_id Post ID.
			 * @return array<string,array<string,mixed>>
			 */
			public function fields( int $post_id ): array {
				return array(
					'field_s' => array(
						'key'   => 'field_s',
						'name'  => 'summary',
						'label' => 'Summary',
						'type'  => 'text',
					),
					'field_r' => array(
						'key'  => 'field_r',
						'name' => 'rows',
						'type' => 'repeater',
					),
					'field_x' => array(
						'key'                => 'field_x',
						'name'               => 'secret',
						'type'               => 'text',
						'nfields_ai_exclude' => 1,
					),
				);
			}

			/**
			 * Always empty.
			 *
			 * @param int    $post_id   Post ID.
			 * @param string $field_key Key.
			 * @return mixed
			 */
			public function read( int $post_id, string $field_key ): mixed {
				return null;
			}

			/**
			 * Accept.
			 *
			 * @param int                 $post_id Post ID.
			 * @param array<string,mixed> $values  Values.
			 * @return array<string,mixed>
			 */
			public function check( int $post_id, array $values ): array {
				return $values;
			}

			/**
			 * Count writes.
			 *
			 * @param int                 $post_id Post ID.
			 * @param array<string,mixed> $values  Values.
			 * @return void
			 */
			public function write( int $post_id, array $values ): void {
				++$this->writes;
			}

			/**
			 * Nothing to clear.
			 *
			 * @param int    $post_id   Post ID.
			 * @param string $field_key Key.
			 * @return void
			 */
			public function clear( int $post_id, string $field_key ): void {}
		};
		$guard                     = new FieldGuard( $settings );
		$fill                      = new FillService( new AiService( $settings, $guard, new SchemaBuilder(), new ResponseValidator(), new CallLog(), $this->model ), $guard );
		$this->runner              = new JobRunner( array( new BulkFillJob( $fill, $this->source, $guard ) ) );
		$bulk                      = new BulkFill( $fill, $this->source, $settings, $guard, $this->runner );
		$GLOBALS['wp_rest_server'] = null;
		// The booted plugin registers the real routes first; only the test's controller may answer.
		remove_all_actions( 'rest_api_init' );
		( new AdminAiBulkController( $bulk, $this->source, $guard, $this->runner ) )->register();
		rest_get_server();
	}

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		delete_option( AiSettings::OPTION );
		delete_option( CallLog::OPTION );
		parent::tear_down();
	}

	/**
	 * Send a request.
	 *
	 * @param string              $method Method.
	 * @param string              $path   Path after the base.
	 * @param array<string,mixed> $body   JSON body or query.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/tools/ai-bulk' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} elseif ( array() !== $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A valid run body.
	 *
	 * @return array<string,mixed>
	 */
	private function body(): array {
		return array(
			'post_type' => 'post',
			'fields'    => array( 'summary' ),
			'template'  => 'Summarise {post_title}',
		);
	}

	/**
	 * Visitors and editors are refused and the model is never called.
	 */
	public function test_only_administrators(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'GET', '' )->get_status() );
		$this->assertSame( 401, $this->call( 'POST', '/dry-run', $this->body() )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/start', $this->body() )->get_status() );
		$this->assertSame( 0, $this->model->calls );
	}

	/**
	 * Options list the allowed post types; fields leave out Series and excluded fields.
	 */
	public function test_options_and_fields(): void {
		$options = $this->call( 'GET', '' );
		$this->assertSame( array( 'post' ), wp_list_pluck( $options->get_data()['post_types'], 'name' ) );
		$this->assertSame( 'private, no-store', $options->get_headers()['Cache-Control'] );
		$fields = $this->call( 'GET', '/fields', array( 'post_type' => 'post' ) );
		$this->assertSame( array( 'summary' ), wp_list_pluck( $fields->get_data()['fields'], 'name' ) );
		$this->assertSame( 403, $this->call( 'GET', '/fields', array( 'post_type' => 'page' ) )->get_status() );
	}

	/**
	 * A dry run shows the values and writes nothing; a missing template is refused.
	 */
	public function test_dry_run_writes_nothing(): void {
		$response = $this->call( 'POST', '/dry-run', $this->body() );
		$this->assertSame( 200, $response->get_status() );
		$rows = $response->get_data()['rows'];
		$this->assertSame( 11, $rows[0]['post_id'] );
		$this->assertSame( 0, $this->source->writes );
		$this->assertSame( 400, $this->call( 'POST', '/dry-run', array( 'post_type' => 'post' ) )->get_status() );
	}

	/**
	 * With no provider every post would fail alike: the preview is one 503 with plain words, not five failed rows.
	 */
	public function test_dry_run_without_provider_is_one_error(): void {
		$this->model->fail = new WP_Error( 'nfields_ai_unavailable', 'No provider.' );
		$response          = $this->call( 'POST', '/dry-run', $this->body() );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'nfields_ai_unavailable', $response->get_data()['code'] );
		$this->assertStringContainsString( 'preview again', $response->get_data()['message'] );
		$this->assertSame( 0, $this->source->writes );
	}

	/**
	 * Start, status, pause and resume; an unknown job is a 404.
	 */
	public function test_start_status_pause(): void {
		$started = $this->call( 'POST', '/start', $this->body() );
		$this->assertSame( 202, $started->get_status() );
		$id = $started->get_data()['id'];
		$this->assertSame( 200, $this->call( 'GET', '/' . $id )->get_status() );
		$this->assertTrue( $this->call( 'POST', '/' . $id . '/pause' )->get_data()['paused'] );
		$this->assertSame( 404, $this->call( 'GET', '/nope' )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/nope/pause' )->get_status() );
		$this->assertSame( 202, $this->call( 'POST', '/' . $id . '/resume' )->get_status() );
		$this->assertFalse( $this->call( 'GET', '/' . $id )->get_data()['paused'] );
	}

	/**
	 * Undo with nothing saved says so.
	 */
	public function test_undo_nothing(): void {
		$this->assertSame( 404, $this->call( 'POST', '/abc/undo' )->get_status() );
	}
}
