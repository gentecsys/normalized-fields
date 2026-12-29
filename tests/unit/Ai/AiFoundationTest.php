<?php
/**
 * AI foundation: guard, schema, validation, call log and context checks.
 *
 * @package NF
 */

use NFields\Ai\AiService;
use NFields\Ai\AiSettings;
use NFields\Ai\CallLog;
use NFields\Ai\FieldGuard;
use NFields\Ai\ModelInterface;
use NFields\Ai\ResponseValidator;
use NFields\Ai\SchemaBuilder;

/**
 * The AI helpers.
 */
class AiFoundationTest extends WP_UnitTestCase {

	/**
	 * Fields used by the tests.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fields(): array {
		return array(
			array(
				'name'      => 'headline',
				'type'      => 'text',
				'maxlength' => 10,
			),
			array(
				'name' => 'secret',
				'type' => 'password',
			),
			array(
				'name' => 'contact',
				'type' => 'email',
			),
			array(
				'name' => 'owner',
				'type' => 'user',
			),
			array(
				'name'               => 'notes',
				'type'               => 'textarea',
				'nfields_ai_exclude' => 1,
			),
			array(
				'name'    => 'kind',
				'type'    => 'select',
				'choices' => array(
					'a' => 'A',
					'b' => 'B',
				),
			),
			array(
				'name' => 'score',
				'type' => 'number',
				'min'  => 1,
				'max'  => 5,
			),
			array(
				'name'    => 'tags',
				'type'    => 'checkbox',
				'choices' => array( 'x' => 'X' ),
			),
			array(
				'name' => 'photo',
				'type' => 'image',
			),
		);
	}

	/**
	 * Build the service with a mock model.
	 *
	 * @param string $text Model output.
	 * @return array{0:AiService,1:object,2:AiSettings}
	 */
	private function service( string $text ): array {
		$settings = new AiSettings();
		$model    = new class( $text ) implements ModelInterface {
			/**
			 * Calls made.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Last schema received.
			 *
			 * @var array<string,mixed>
			 */
			public array $schema = array();

			/**
			 * Constructor.
			 *
			 * @param string $text Text to return.
			 */
			public function __construct( private string $text ) {}

			/**
			 * Return the fixed text.
			 *
			 * @param string              $prompt Prompt.
			 * @param array<string,mixed> $schema Schema.
			 * @return array{text:string,tokens:?int}
			 */
			public function generate( string $prompt, array $schema ): array {
				++$this->calls;
				$this->schema = $schema;
				return array(
					'text'   => $this->text,
					'tokens' => 42,
				);
			}
		};
		return array( new AiService( $settings, new FieldGuard( $settings ), new SchemaBuilder(), new ResponseValidator(), new CallLog(), $model ), $model, $settings );
	}

	/**
	 * Off by default; settings are sanitised.
	 */
	public function test_settings_default_off_and_sanitised(): void {
		$settings = new AiSettings();
		$this->assertFalse( $settings->enabled() );
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'Post', '', array( 'x' ) ),
				'exclude'    => array( 'notes', 'notes' ),
			)
		);
		$this->assertTrue( $settings->enabled() );
		$this->assertSame( array( 'post' ), $settings->allowedPostTypes() );
		$this->assertSame( array( 'notes' ), $settings->excludedFields() );
	}

	/**
	 * Password, user, email and excluded fields never pass.
	 */
	public function test_guard_blocks_sensitive_and_excluded_fields(): void {
		$settings = new AiSettings();
		$settings->update( array( 'exclude' => array( 'score' ) ) );
		$names = array_column( ( new FieldGuard( $settings ) )->filter( $this->fields() ), 'name' );
		$this->assertSame( array( 'headline', 'kind', 'tags', 'photo' ), $names );
	}

	/**
	 * The schema has one property per supported field and nothing else.
	 */
	public function test_schema_per_field_type(): void {
		$schema = ( new SchemaBuilder() )->forFields( $this->fields() );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'headline', 'notes', 'kind', 'score', 'tags' ), array_keys( $schema['properties'] ) );
		$this->assertSame( 10, $schema['properties']['headline']['maxLength'] );
		$this->assertSame( array( 'a', 'b' ), $schema['properties']['kind']['enum'] );
		$this->assertSame( 5, $schema['properties']['score']['maximum'] );
	}

	/**
	 * Valid output passes; unknown fields, wrong types and out-of-range values are rejected.
	 */
	public function test_validator_accepts_and_rejects(): void {
		$schema    = ( new SchemaBuilder() )->forFields( ( new FieldGuard( new AiSettings() ) )->filter( $this->fields() ) );
		$validator = new ResponseValidator();
		$ok        = $validator->parse( '{"headline":"Hi","kind":"a","score":3,"tags":["x"]}', $schema );
		$this->assertSame( 'Hi', $ok['headline'] );
		foreach ( array(
			'not json',
			'["a"]',
			'{"secret":"x"}',
			'{"headline":"far too long for ten"}',
			'{"kind":"c"}',
			'{"score":9}',
			'{"score":"3"}',
			'{"tags":"x"}',
			'{"tags":["y"]}',
		) as $bad ) {
			$this->assertWPError( $validator->parse( $bad, $schema ), $bad );
		}
	}

	/**
	 * Date and time patterns.
	 */
	public function test_validator_patterns(): void {
		$v      = new ResponseValidator();
		$schema = ( new SchemaBuilder() )->forField( array( 'type' => 'date_picker' ) );
		$this->assertTrue( $v->valid( '2026-12-24', $schema ) );
		$this->assertFalse( $v->valid( '24/12/2026', $schema ) );
	}

	/**
	 * With AI off nothing reaches the model and the refusal is logged.
	 */
	public function test_off_never_calls_the_model(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		list( $service, $model ) = $this->service( '{}' );
		$result                  = $service->fill( 'test', 'post', 'post:1', 'p', $this->fields() );
		$this->assertWPError( $result );
		$this->assertSame( 'nfields_ai_off', $result->get_error_code() );
		$this->assertSame( 0, $model->calls );
		$this->assertSame( array(), ( new CallLog() )->entries() );
	}

	/**
	 * Post types not allowed and users without the capability are refused.
	 */
	public function test_post_type_and_capability_refusals(): void {
		list( $service, $model, $settings ) = $this->service( '{}' );
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'nfields_ai_post_type', $service->fill( 't', 'page', 'page:1', 'p', $this->fields() )->get_error_code() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'nfields_ai_forbidden', $service->fill( 't', 'post', 'post:1', 'p', $this->fields() )->get_error_code() );
		wp_set_current_user( 0 );
		$this->assertSame( 'nfields_ai_forbidden', $service->fill( 't', 'post', 'post:1', 'p', $this->fields() )->get_error_code() );
		$this->assertSame( 0, $model->calls );
	}

	/**
	 * A capable user outside the admin is refused; a queued job passes the context check.
	 */
	public function test_front_end_refused_queued_allowed(): void {
		list( $service, $model, $settings ) = $this->service( '{"headline":"Hi"}' );
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		set_current_screen( 'front' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'nfields_ai_context', $service->fill( 't', 'post', 'post:1', 'p', $this->fields() )->get_error_code() );
		$this->assertSame( 0, $model->calls );
		$this->assertIsArray( $service->fill( 't', 'post', 'post:1', 'p', $this->fields(), true ) );
	}

	/**
	 * URLs need http(s); dates must be real and have no trailing newline.
	 */
	public function test_url_and_date_strictness(): void {
		$v = new ResponseValidator();
		$b = new SchemaBuilder();
		$this->assertTrue( $v->valid( 'https://example.com/a', $b->forField( array( 'type' => 'url' ) ) ) );
		$this->assertFalse( $v->valid( 'javascript:alert(1)', $b->forField( array( 'type' => 'url' ) ) ) );
		$date = $b->forField( array( 'type' => 'date_picker' ) );
		$this->assertFalse( $v->valid( "2026-12-24\n", $date ) );
		$this->assertFalse( $v->valid( '2026-99-99', $date ) );
	}

	/**
	 * An admin screen call sends only allowed fields, validates, and logs user, feature, object and tokens.
	 */
	public function test_fill_in_admin_validates_and_logs(): void {
		list( $service, $model, $settings ) = $this->service( '{"headline":"Hello","kind":"b"}' );
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		set_current_screen( 'dashboard' );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$result = $service->fill( 'fill', 'post', 'post:7', 'p', $this->fields() );
		$this->assertSame(
			array(
				'headline' => 'Hello',
				'kind'     => 'b',
			),
			$result
		);
		$this->assertArrayNotHasKey( 'secret', $model->schema['properties'] );
		$entry = ( new CallLog() )->entries()[0];
		$this->assertSame( $user, $entry['user'] );
		$this->assertSame( 'fill', $entry['feature'] );
		$this->assertSame( 'post:7', $entry['object'] );
		$this->assertSame( 42, $entry['tokens'] );
		$this->assertSame( 'ok', $entry['status'] );
	}

	/**
	 * Invalid model output is rejected and logged.
	 */
	public function test_invalid_output_rejected(): void {
		list( $service, , $settings ) = $this->service( '{"secret":"x"}' );
		$settings->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertWPError( $service->fill( 'fill', 'post', 'post:1', 'p', $this->fields() ) );
		$this->assertSame( 'nfields_ai_invalid_output', ( new CallLog() )->entries()[0]['status'] );
	}

	/**
	 * Patterns use only syntax JSON Schema shares with ECMA-262, so a provider reads them as PHP does: no PCRE-only
	 * anchors such as \z, and `$` still refuses a trailing newline.
	 */
	public function test_patterns_are_portable(): void {
		$b = new SchemaBuilder();
		$v = new ResponseValidator();
		foreach ( array( 'url', 'date_picker', 'date_time_picker', 'time_picker' ) as $type ) {
			$schema = $b->forField( array( 'type' => $type ) );
			$this->assertIsArray( $schema );
			$this->assertDoesNotMatchRegularExpression( '/\\\\[zZA]/', (string) $schema['pattern'], $type );
			$this->assertStringEndsWith( '$', (string) $schema['pattern'], $type );
		}
		$this->assertTrue( $v->valid( '12:30:00', $b->forField( array( 'type' => 'time_picker' ) ) ) );
		$this->assertFalse( $v->valid( "12:30:00\n", $b->forField( array( 'type' => 'time_picker' ) ) ) );
		$this->assertFalse( $v->valid( "https://example.com/\n", $b->forField( array( 'type' => 'url' ) ) ) );
	}

	/**
	 * Model output is data: a rich-text answer keeps only post-content HTML, and HTML in a plain field rejects the
	 * answer.
	 */
	public function test_markup_in_model_output(): void {
		$fields      = array(
			array(
				'name' => 'intro',
				'type' => 'wysiwyg',
			),
			array(
				'name' => 'headline',
				'type' => 'text',
			),
		);
		$settings_on = array(
			'enabled'    => '1',
			'post_types' => array( 'post' ),
		);
		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		list( $service, , $settings ) = $this->service(
			wp_json_encode(
				array(
					'intro'    => '<p>Hi</p><script>alert(1)</script><img src=x onerror=alert(2)>',
					'headline' => 'Fish & chips < 5',
				)
			)
		);
		$settings->update( $settings_on );
		$result = $service->fill( 'fill', 'post', 'post:1', 'p', $fields );
		$this->assertIsArray( $result );
		$this->assertStringNotContainsString( '<script', $result['intro'] );
		$this->assertStringNotContainsString( 'onerror', $result['intro'] );
		$this->assertStringContainsString( '<p>Hi</p>', $result['intro'] );
		$this->assertSame( 'Fish & chips < 5', $result['headline'] );

		list( $service ) = $this->service( wp_json_encode( array( 'headline' => 'Hi <script>alert(1)</script>' ) ) );
		$error           = $service->fill( 'fill', 'post', 'post:1', 'p', $fields );
		$this->assertWPError( $error );
		$this->assertSame( 'nfields_ai_invalid_output', $error->get_error_code() );
	}

	/**
	 * The log keeps only the latest entries.
	 */
	public function test_log_is_capped(): void {
		$log = new CallLog();
		for ( $i = 0; $i < CallLog::KEEP + 5; $i++ ) {
			$log->record( 'f', 1, 'post:' . $i, null, 'ok' );
		}
		$this->assertCount( CallLog::KEEP, $log->entries() );
		$this->assertSame( 'post:5', $log->entries()[0]['object'] );
	}
}
