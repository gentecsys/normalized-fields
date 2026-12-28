<?php
/**
 * Field values in the personal data export and erase tools.
 *
 * @package NF
 */

/**
 * User and comment fields of one email address; passwords never leave, and nothing is erased unless a site says so.
 */
class PersonalDataTest extends WP_UnitTestCase {

	/**
	 * Registry state to put back.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Email address of the person, new for each test.
	 *
	 * @var string
	 */
	private string $email = '';

	/**
	 * Register fields for users, for the registration form only, and for comments.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! NF\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		update_option( NF\Install\Upgrader::OPTION, NF\Install\Upgrader::SCHEMA_VERSION );
		$local = NF\Plugin::localRegistry();
		foreach ( array( 'groups', 'fields', 'aliases', 'children' ) as $name ) {
			$this->registry[ $name ] = ( new ReflectionProperty( $local, $name ) )->getValue( $local );
		}
		$this->group( 'user', 'user_form', 'edit', array( 'phone' => 'text', 'pin' => 'password' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->group( 'reg', 'user_form', 'register', array( 'source' => 'text' ) );
		$this->group( 'com', 'comment', 'comment', array( 'city' => 'text' ) );
	}

	/**
	 * Restore the registry.
	 */
	public function tear_down() {
		$local = NF\Plugin::localRegistry();
		foreach ( $this->registry as $name => $value ) {
			( new ReflectionProperty( $local, $name ) )->setValue( $local, $value );
		}
		parent::tear_down();
	}

	/**
	 * Add a collection.
	 *
	 * @param string               $key    Key suffix.
	 * @param string               $param  Location param.
	 * @param string               $value  Location value.
	 * @param array<string,string> $fields Field types by name.
	 * @return void
	 */
	private function group( string $key, string $param, string $value, array $fields ): void {
		$out = array();
		foreach ( $fields as $name => $type ) {
			$out[] = array(
				'key'   => 'field_pd_' . $name,
				'name'  => 'pd_' . $name,
				'label' => ucfirst( $name ),
				'type'  => $type,
			);
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_pd_' . $key,
				'title'    => $key,
				'fields'   => $out,
				'location' => array(
					array(
						array(
							'param'    => $param,
							'operator' => '==',
							'value'    => $value,
						),
					),
				),
			)
		);
	}

	/**
	 * The registered callback.
	 *
	 * @param string $kind `exporters` or `erasers`.
	 * @return callable
	 */
	private function tool( string $kind ): callable {
		return apply_filters( 'wp_privacy_personal_data_' . $kind, array() )['normalized-fields']['callback'];
	}

	/**
	 * A user with values and a comment, plus another person's comment.
	 *
	 * @return array{0:int,1:int}
	 */
	private function person(): array {
		$this->email = strtolower( wp_generate_password( 10, false ) ) . '@example.org';

		$user  = self::factory()->user->create( array( 'user_email' => $this->email ) );
		$mine  = self::factory()->comment->create( array( 'comment_author_email' => $this->email ) );
		$other = self::factory()->comment->create( array( 'comment_author_email' => 'else@example.org' ) );
		update_field( 'field_pd_phone', '555 <b>1</b>', 'user_' . $user );
		update_field( 'field_pd_pin', 'secret-pin', 'user_' . $user );
		update_field( 'field_pd_source', 'Radio', 'user_' . $user );
		update_field( 'field_pd_city', 'Sofia', 'comment_' . $mine );
		update_field( 'field_pd_city', 'Plovdiv', 'comment_' . $other );
		return array( $user, $mine );
	}

	/**
	 * The export holds the person's values only, without the password.
	 */
	public function test_export(): void {
		$this->person();
		$out = $this->tool( 'exporters' )( $this->email, 1 );
		$this->assertTrue( $out['done'] );
		$json = (string) wp_json_encode( $out['data'] );
		foreach ( array( '555 1', 'Radio', 'Sofia' ) as $value ) {
			$this->assertStringContainsString( $value, $json );
		}
		$this->assertStringNotContainsString( 'secret-pin', $json );
		$this->assertStringNotContainsString( 'Plovdiv', $json );
		$this->assertSame( array(), $this->tool( 'exporters' )( 'nobody@example.org', 1 )['data'] );
		$this->assertSame( array(), $this->tool( 'exporters' )( '', 1 )['data'] );
	}

	/**
	 * The eraser keeps and names values by default; a field the site chooses is erased, before core clears the email.
	 */
	public function test_erase(): void {
		list( $user, $mine ) = $this->person();
		$out                 = $this->tool( 'erasers' )( $this->email, 1 );
		$this->assertFalse( $out['items_removed'] );
		$this->assertTrue( $out['items_retained'] );
		$this->assertStringContainsString( 'City', $out['messages'][0] );
		$this->assertSame( 'Sofia', get_field( 'field_pd_city', 'comment_' . $mine, false ) );

		add_filter( 'nf/privacy/erase_field', static fn( $erase, $field ) => 'pd_city' === $field['name'] ? true : $erase, 10, 2 );
		$out = $this->tool( 'erasers' )( $this->email, 1 );
		remove_all_filters( 'nf/privacy/erase_field' );
		$this->assertTrue( $out['items_removed'] );
		$this->assertEmpty( get_field( 'field_pd_city', 'comment_' . $mine, false ) );
		$this->assertSame( 'Radio', get_field( 'field_pd_source', 'user_' . $user, false ) );
		$this->assertSame( 'normalized-fields', array_key_first( apply_filters( 'wp_privacy_personal_data_erasers', array() ) ) );
	}
}
