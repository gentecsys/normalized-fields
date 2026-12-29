<?php
/**
 * AI fill from a media-library PDF: attachment checks, limits and the file reaching the model.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Ai\AiService;
use NFields\Ai\AiSettings;
use NFields\Ai\CallLog;
use NFields\Ai\FieldGuard;
use NFields\Ai\FileModelInterface;
use NFields\Ai\FillService;
use NFields\Ai\ModelInterface;
use NFields\Ai\PdfSource;
use NFields\Ai\ResponseValidator;
use NFields\Ai\SchemaBuilder;
use NFields\Rest\AdminAiFillController;
use NFields\Rest\AdminObjectFormController;
use NFields\Rest\Headers;

/**
 * PDF source for the fill route, with a mock model.
 */
class AdminAiFillPdfTest extends WP_UnitTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a media-library attachment with the given body and MIME type.
	 *
	 * @param string $body Bytes.
	 * @param string $mime MIME type.
	 * @return int
	 */
	private function attachment( string $body, string $mime = 'application/pdf' ): int {
		$dir  = wp_upload_dir();
		$file = $dir['path'] . '/nfields-fill-' . wp_generate_password( 8, false ) . '.pdf';
		file_put_contents( $file, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$id = wp_insert_attachment( array( 'post_mime_type' => $mime, 'post_title' => 'doc', 'post_status' => 'inherit' ), $file );
		update_attached_file( $id, $file );
		return (int) $id;
	}

	/**
	 * Controller with a model that records the file it was given.
	 *
	 * @param bool $files Whether the model can read files.
	 * @return array{0:AdminAiFillController,1:object}
	 */
	private function controller( bool $files ): array {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_post',
				'title'    => 'Post',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array( array( 'key' => 'field_a', 'name' => 'a', 'label' => 'A', 'type' => 'text' ) ),
			)
		);
		$settings = new AiSettings();
		$settings->update( array( 'enabled' => '1', 'post_types' => array( 'post' ) ) );
		$seen = new stdClass();
		if ( $files ) {
			$model = new class( $seen ) implements FileModelInterface {
				/**
				 * Constructor.
				 *
				 * @param stdClass $seen Records calls.
				 */
				public function __construct( private stdClass $seen ) {}

				/**
				 * Text call.
				 *
				 * @param string              $prompt Prompt.
				 * @param array<string,mixed> $schema Schema.
				 * @return array{text:string,tokens:?int}
				 */
				public function generate( string $prompt, array $schema ): array {
					$this->seen->text = true;
					return array( 'text' => '{}', 'tokens' => 1 );
				}

				/**
				 * File call.
				 *
				 * @param string              $prompt Prompt.
				 * @param array<string,mixed> $schema Schema.
				 * @param string              $path   Path.
				 * @param string              $mime   MIME.
				 * @return array{text:string,tokens:?int}
				 */
				public function generateFromFile( string $prompt, array $schema, string $path, string $mime ): array {
					$this->seen->path   = $path;
					$this->seen->mime   = $mime;
					$this->seen->prompt = $prompt;
					return array( 'text' => '{"a":"From PDF"}', 'tokens' => 1 );
				}
			};
		} else {
			$model = new class( $seen ) implements ModelInterface {
				/**
				 * Constructor.
				 *
				 * @param stdClass $seen Records calls.
				 */
				public function __construct( private stdClass $seen ) {}

				/**
				 * Text call.
				 *
				 * @param string              $prompt Prompt.
				 * @param array<string,mixed> $schema Schema.
				 * @return array{text:string,tokens:?int}
				 */
				public function generate( string $prompt, array $schema ): array {
					$this->seen->text = true;
					return array( 'text' => '{}', 'tokens' => 1 );
				}
			};
		}
		$guard = new FieldGuard( $settings );
		$ai    = new AiService( $settings, $guard, new SchemaBuilder(), new ResponseValidator(), new CallLog(), $model );
		$c     = new AdminAiFillController( new AdminObjectFormController( $r, new Headers() ), new FillService( $ai, $guard ) );
		return array( $c, $seen );
	}

	/**
	 * Build a request.
	 *
	 * @param int   $id   Post ID.
	 * @param array $body JSON body.
	 * @return WP_REST_Request
	 */
	private function request( int $id, array $body ): WP_REST_Request {
		$req = new WP_REST_Request( 'POST', '/nfields/v1/admin/objects/post/' . $id . '/ai-fill' );
		$req->set_url_params( array( 'type' => 'post', 'id' => (string) $id ) );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
		return $req;
	}

	/**
	 * Log in an administrator and make a post.
	 *
	 * @return int Post ID.
	 */
	private function setup_admin_post(): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'edit-post' );
		return self::factory()->post->create();
	}

	/**
	 * A PDF reaches the model as a file and its answer comes back as values; nothing is saved.
	 */
	public function test_pdf_is_sent_as_file(): void {
		$id  = $this->setup_admin_post();
		$att = $this->attachment( "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n%%EOF" );

		list( $c, $s ) = $this->controller( true );

		$res = $c->fill( $this->request( $id, array( 'attachment_id' => $att ) ) );
		$this->assertNotWPError( $res );
		$this->assertSame( array( 'field_a' => 'From PDF' ), (array) $res->get_data()['values'] );
		$this->assertSame( 'application/pdf', $s->mime );
		$this->assertSame( get_attached_file( $att ), $s->path );
		$this->assertFalse( $res->get_data()['saved'] );
		$this->assertSame( '', get_post_meta( $id, 'a', true ) );
	}

	/**
	 * A provider without file input is refused without a text call.
	 */
	public function test_model_without_file_input_refused(): void {
		$id  = $this->setup_admin_post();
		$att = $this->attachment( '%PDF-1.4 /Type /Page' );

		list( $c, $s ) = $this->controller( false );

		$res = $c->fill( $this->request( $id, array( 'attachment_id' => $att ) ) );
		$this->assertWPError( $res );
		$this->assertSame( 'nfields_ai_file_unsupported', $res->get_error_code() );
		$this->assertObjectNotHasProperty( 'text', $s );
	}

	/**
	 * Not a PDF, not an attachment, or one the user cannot read is refused before the model.
	 */
	public function test_invalid_sources_refused(): void {
		$id  = $this->setup_admin_post();
		$png = $this->attachment( 'x', 'image/png' );

		list( $c, $s ) = $this->controller( true );

		foreach ( array( $png, $id, 999999, 0 ) as $bad ) {
			$res = $c->fill( $this->request( $id, array( 'attachment_id' => $bad ) ) );
			$this->assertWPError( $res );
			$this->assertSame( 'nfields_ai_pdf_invalid', $res->get_error_code() );
		}
		$this->assertObjectNotHasProperty( 'path', $s );
	}

	/**
	 * Size and page limits.
	 */
	public function test_limits(): void {
		$this->setup_admin_post();
		$src = new PdfSource();
		$big = $this->attachment( str_repeat( 'a', PdfSource::MAX_BYTES + 1 ) );
		$this->assertSame( 'nfields_ai_pdf_too_large', $src->resolve( $big )->get_error_code() );
		$many = $this->attachment( str_repeat( "<< /Type /Page >>\n", PdfSource::MAX_PAGES + 1 ) );
		$this->assertSame( 'nfields_ai_pdf_too_many_pages', $src->resolve( $many )->get_error_code() );
		$pages = $this->attachment( str_repeat( "<< /Type /Pages >> << /Type /Page >>\n", PdfSource::MAX_PAGES ) );
		$this->assertIsArray( $src->resolve( $pages ) );
	}
}
