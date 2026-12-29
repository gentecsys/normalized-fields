<?php
/**
 * AI fill from text: field mapping, excluded fields and refusals.
 *
 * @package NF
 */

use NFields\Ai\AiService;
use NFields\Ai\AiSettings;
use NFields\Ai\CallLog;
use NFields\Ai\FieldGuard;
use NFields\Ai\FillService;
use NFields\Ai\ModelInterface;
use NFields\Ai\ResponseValidator;
use NFields\Ai\SchemaBuilder;

/**
 * The fill service with a mock model.
 */
class FillServiceTest extends WP_UnitTestCase {

	/**
	 * Mock model that records the prompt and schema.
	 *
	 * @var object
	 */
	private object $model;

	/**
	 * Fields by key.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function fields(): array {
		return array(
			'field_h' => array(
				'key'   => 'field_h',
				'name'  => 'headline',
				'label' => 'Headline',
				'type'  => 'text',
			),
			'field_s' => array(
				'key'  => 'field_s',
				'name' => 'secret',
				'type' => 'password',
			),
			'field_n' => array(
				'key'                => 'field_n',
				'name'               => 'notes',
				'type'               => 'textarea',
				'nfields_ai_exclude' => 1,
			),
		);
	}

	/**
	 * Build the service.
	 *
	 * @param string $answer Model output.
	 * @param bool   $on     Whether AI is enabled.
	 * @return FillService
	 */
	private function service( string $answer, bool $on = true ): FillService {
		$settings = new AiSettings();
		$settings->update(
			array(
				'enabled'    => $on ? '1' : '',
				'post_types' => array( 'post' ),
			)
		);
		$this->model = new class( $answer ) implements ModelInterface {
			/**
			 * Calls made.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Last prompt.
			 *
			 * @var string
			 */
			public string $prompt = '';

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
				$this->prompt = $prompt;
				return array(
					'text'   => $this->text,
					'tokens' => 1,
				);
			}
		};
		$guard       = new FieldGuard( $settings );
		return new FillService( new AiService( $settings, $guard, new SchemaBuilder(), new ResponseValidator(), new CallLog(), $this->model ), $guard );
	}

	/**
	 * Values come back by field key; excluded and sensitive fields are skipped and never named to the model.
	 */
	public function test_values_by_key_and_excluded_fields_not_sent(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		$service = $this->service( '{"headline":"Hello"}' );
		$result  = $service->fill( 'post', 5, 'Hello world, a story.', $this->fields() );
		$this->assertSame( array( 'field_h' => 'Hello' ), $result['values'] );
		$this->assertEqualsCanonicalizing( array( 'secret', 'notes' ), $result['skipped'] );
		$this->assertStringContainsString( 'headline', $this->model->prompt );
		$this->assertStringNotContainsString( 'secret', $this->model->prompt );
		$this->assertStringNotContainsString( 'notes', $this->model->prompt );
	}

	/**
	 * A field the model was not asked for is rejected.
	 */
	public function test_unknown_field_in_answer_is_rejected(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		$this->assertWPError( $this->service( '{"notes":"x"}' )->fill( 'post', 5, 'text', $this->fields() ) );
	}

	/**
	 * Empty text, AI off and a user without the capability never reach the model.
	 */
	public function test_refusals_do_not_call_the_model(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		$this->assertWPError( $this->service( '{}' )->fill( 'post', 5, '   ', $this->fields() ) );
		$this->assertSame( 0, $this->model->calls );
		$this->assertWPError( $this->service( '{}', false )->fill( 'post', 5, 'text', $this->fields() ) );
		$this->assertSame( 0, $this->model->calls );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertWPError( $this->service( '{}' )->fill( 'post', 5, 'text', $this->fields() ) );
		$this->assertSame( 0, $this->model->calls );
	}

	/**
	 * Over-long text is cut before it is sent.
	 */
	public function test_long_text_is_cut(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		$this->service( '{}' )->fill( 'post', 5, str_repeat( 'a', FillService::MAX_TEXT + 500 ), $this->fields() );
		$this->assertLessThan( FillService::MAX_TEXT + 2000, strlen( $this->model->prompt ) );
	}
}
