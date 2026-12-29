<?php
/**
 * AI fill route: capability, dropped values, nothing saved.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Ai\AiService;
use NFields\Ai\AiSettings;
use NFields\Ai\CallLog;
use NFields\Ai\FieldGuard;
use NFields\Ai\FillService;
use NFields\Ai\ModelInterface;
use NFields\Ai\ResponseValidator;
use NFields\Ai\SchemaBuilder;
use NFields\Rest\AdminAiFillController;
use NFields\Rest\AdminObjectFormController;
use NFields\Rest\Headers;

/**
 * The controller called directly with a mock model.
 */
class AdminAiFillRestTest extends WP_UnitTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'acf/validate_value' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Controller with a registry for posts and a model that answers fixed JSON.
	 *
	 * @param string $answer Model output.
	 * @return AdminAiFillController
	 */
	private function controller( string $answer ): AdminAiFillController {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_post',
				'title'    => 'Post',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'label' => 'A', 'type' => 'text' ),
					array( 'key' => 'field_b', 'name' => 'b', 'label' => 'B', 'type' => 'text' ),
				),
			)
		);
		$settings = new AiSettings();
		$settings->update( array( 'enabled' => '1', 'post_types' => array( 'post' ) ) );
		$model = new class( $answer ) implements ModelInterface {
			/**
			 * Constructor.
			 *
			 * @param string $text Text to return.
			 */
			public function __construct( private string $text ) {}

			/**
			 * Fixed answer.
			 *
			 * @param string              $prompt Prompt.
			 * @param array<string,mixed> $schema Schema.
			 * @return array{text:string,tokens:?int}
			 */
			public function generate( string $prompt, array $schema ): array {
				return array( 'text' => $this->text, 'tokens' => 1 );
			}
		};
		$guard = new FieldGuard( $settings );
		$ai    = new AiService( $settings, $guard, new SchemaBuilder(), new ResponseValidator(), new CallLog(), $model );
		return new AdminAiFillController( new AdminObjectFormController( $r, new Headers() ), new FillService( $ai, $guard ) );
	}

	/**
	 * Build a request.
	 *
	 * @param int    $id   Post ID.
	 * @param string $text Source text.
	 * @return WP_REST_Request
	 */
	private function request( int $id, string $text = 'some text' ): WP_REST_Request {
		$req = new WP_REST_Request( 'POST', '/nfields/v1/admin/objects/post/' . $id . '/ai-fill' );
		$req->set_url_params( array( 'type' => 'post', 'id' => (string) $id ) );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( array( 'text' => $text ) ) );
		return $req;
	}

	/**
	 * A value that fails validation is dropped and named; valid ones come back; nothing is saved.
	 */
	public function test_invalid_value_dropped_and_nothing_saved(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		add_filter( 'acf/validate_value', fn( $valid, $value, $field ) => 'b' === $field['name'] ? 'Not allowed' : $valid, 10, 3 );
		$id   = self::factory()->post->create();
		$c    = $this->controller( '{"a":"Hello","b":"Bad"}' );
		$res  = $c->fill( $this->request( $id ) );
		$data = $res->get_data();
		$this->assertSame( array( 'field_a' => 'Hello' ), (array) $data['values'] );
		$this->assertSame( array( 'b' ), $data['dropped'] );
		$this->assertFalse( $data['saved'] );
		$this->assertSame( '', get_post_meta( $id, 'a', true ) );
		$this->assertSame( '', get_post_meta( $id, 'b', true ) );
	}

	/**
	 * Editors without manage_options and anonymous callers are refused; an unknown post is a 404.
	 */
	public function test_capability_and_missing_post(): void {
		$id = self::factory()->post->create();
		$c  = $this->controller( '{}' );
		$this->assertWPError( $c->canFill( $this->request( $id ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $c->canFill( $this->request( $id ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertWPError( $c->canFill( $this->request( $id ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $c->fill( $this->request( 999999 ) );
		$this->assertWPError( $res );
		$this->assertSame( 404, $res->get_error_data()['status'] );
	}
}
