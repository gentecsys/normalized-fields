<?php
/**
 * Comment fields on the front-end comment form.
 *
 * @package NF
 */

/**
 * Rendering, signed field list and saving only for accepted comments sent through `wp-comments-post.php`.
 */
class CommentFieldsTest extends WP_UnitTestCase {

	/**
	 * Local registry state before the test, by property name.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Skip when real ACF is loaded; register a comment collection.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$local = NFields\Plugin::localRegistry();
		foreach ( array( 'groups', 'fields', 'aliases', 'children' ) as $name ) {
			$this->registry[ $name ] = ( new ReflectionProperty( $local, $name ) )->getValue( $local );
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_nfields_comment',
				'title'    => 'Comment',
				'fields'   => array(
					array(
						'key'      => 'field_nfields_comment_rating',
						'name'     => 'nfields_comment_rating',
						'label'    => 'Rating',
						'type'     => 'number',
						'required' => 1,
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'comment',
							'operator' => '==',
							'value'    => 'comment',
						),
					),
				),
			)
		);
	}

	/**
	 * Restore the registry and the request.
	 */
	public function tear_down() {
		$local = NFields\Plugin::localRegistry();
		foreach ( $this->registry as $name => $value ) {
			( new ReflectionProperty( $local, $name ) )->setValue( $local, $value );
		}
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Form output, posted into the request as a comment form would.
	 *
	 * @param string $rating Submitted value.
	 * @return NFields\Acf\CommentFields
	 */
	private function post( string $rating ): NFields\Acf\CommentFields {
		$fields = new NFields\Acf\CommentFields( NFields\Plugin::form() );
		ob_start();
		$fields->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="acf[field_nfields_comment_rating]"', $html );
		preg_match( '/name="_nfields_comment_sig" value="([^"]*)"/', $html, $m );
		$_POST = array(
			'_nfields_comment_fields' => 'field_nfields_comment_rating',
			'_nfields_comment_sig'    => $m[1] ?? '',
			'acf'                     => array( 'field_nfields_comment_rating' => $rating ),
		);
		return $fields;
	}

	/**
	 * Without `pre_comment_on_post` (REST, wp_insert_comment) nothing is saved.
	 */
	public function test_no_save_outside_comments_post(): void {
		$comment = self::factory()->comment->create();
		$this->post( '4' )->save( $comment, 1 );
		$this->assertEmpty( get_field( 'nfields_comment_rating', 'comment_' . $comment ) );
	}

	/**
	 * An accepted comment from `wp-comments-post.php` gets its values; spam gets none.
	 */
	public function test_saves_accepted_not_spam(): void {
		do_action( 'pre_comment_on_post', 1 );
		$ok   = self::factory()->comment->create();
		$spam = self::factory()->comment->create();
		$form = $this->post( '4' );
		$form->save( $spam, 'spam' );
		$this->assertEmpty( get_field( 'nfields_comment_rating', 'comment_' . $spam ) );
		$form->save( $ok, 1 );
		$this->assertEquals( 4, get_field( 'nfields_comment_rating', 'comment_' . $ok ) );
	}

	/**
	 * A tampered field list saves nothing.
	 */
	public function test_tampered_list_saves_nothing(): void {
		do_action( 'pre_comment_on_post', 1 );
		$comment                          = self::factory()->comment->create();
		$form                             = $this->post( '4' );
		$_POST['_nfields_comment_fields'] = 'field_nfields_comment_rating,field_other';
		$form->save( $comment, 1 );
		$this->assertEmpty( get_field( 'nfields_comment_rating', 'comment_' . $comment ) );
	}
}
