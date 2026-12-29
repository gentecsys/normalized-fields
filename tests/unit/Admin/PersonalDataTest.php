<?php
/**
 * Field values in the personal data export and erase tools.
 *
 * @package NF
 */

/**
 * User and comment fields of one email address; passwords are never exported, and a site can keep fields from being erased.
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
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$local = NFields\Plugin::localRegistry();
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
		$local = NFields\Plugin::localRegistry();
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
	 * The eraser deletes every value, passwords and backed-up copies included, and leaves other people's alone. It runs
	 * before core clears the email address from comments.
	 */
	public function test_erase(): void {
		global $wpdb;
		list( $user, $mine ) = $this->person();
		$other               = (int) get_comments(
			array(
				'author_email' => 'else@example.org',
				'fields'       => 'ids',
				'number'       => 1,
			)
		)[0];
		// NF's own transactions commit, so rows of an earlier run may still be there.
		$wpdb->delete( $wpdb->prefix . 'nfields_meta_backup', array( 'collection' => 'group_pd_user' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array( array( $user, 'pd_phone' ), array( $user, '_pd_phone' ), array( $user, 'pd_phone_other' ), array( $user + 1000, 'pd_phone' ) ) as $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'nfields_meta_backup',
				array(
					'collection'  => 'group_pd_user',
					'object_type' => 3,
					'object_id'   => $row[0],
					'meta_id'     => 1,
					'meta_key'    => $row[1], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'  => 'old', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'taken'       => '2026-01-01 00:00:00',
				)
			);
		}
		$out = $this->tool( 'erasers' )( $this->email, 1 );
		$this->assertTrue( $out['items_removed'] );
		$this->assertFalse( $out['items_retained'] );
		$this->assertSame( array(), $out['messages'] );
		foreach ( array( 'field_pd_phone', 'field_pd_pin', 'field_pd_source' ) as $key ) {
			$this->assertEmpty( get_field( $key, 'user_' . $user, false ), $key );
		}
		$this->assertEmpty( get_field( 'field_pd_city', 'comment_' . $mine, false ) );
		$this->assertSame( 'Plovdiv', get_field( 'field_pd_city', 'comment_' . $other, false ) );
		$this->assertSame( array( 'pd_phone_other', 'pd_phone' ), $wpdb->get_col( "SELECT meta_key FROM {$wpdb->prefix}nfields_meta_backup WHERE collection = 'group_pd_user' ORDER BY backup_id" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'normalized-fields', array_key_first( apply_filters( 'wp_privacy_personal_data_erasers', array() ) ) );
		$this->assertFalse( $this->tool( 'erasers' )( $this->email, 1 )['items_removed'] );
	}

	/**
	 * A field the site keeps is left as it is and named.
	 */
	public function test_erase_keeps_chosen_fields(): void {
		list( $user, $mine ) = $this->person();
		add_filter( 'nfields/privacy/erase_field', static fn( $erase, $field ) => 'pd_city' === $field['name'] ? false : $erase, 10, 2 );
		$out = $this->tool( 'erasers' )( $this->email, 1 );
		remove_all_filters( 'nfields/privacy/erase_field' );
		$this->assertTrue( $out['items_removed'] );
		$this->assertTrue( $out['items_retained'] );
		$this->assertStringContainsString( 'City', $out['messages'][0] );
		$this->assertSame( 'Sofia', get_field( 'field_pd_city', 'comment_' . $mine, false ) );
		$this->assertEmpty( get_field( 'field_pd_phone', 'user_' . $user, false ) );
	}

	/**
	 * A default shown for a missing value is not the person's: it is neither exported nor reported as kept. Yes/no
	 * fields, groups and Series are erased like the rest.
	 */
	public function test_defaults_and_containers(): void {
		$sub    = static fn( string $key ): array => array(
			array(
				'key'   => $key,
				'name'  => 'part',
				'label' => 'Part',
				'type'  => 'text',
			),
		);
		$fields = array(
			'pd_def' => array(
				'type'          => 'text',
				'default_value' => 'Shown default',
			),
			'pd_yes' => array( 'type' => 'true_false' ),
			'pd_grp' => array(
				'type'       => 'group',
				'sub_fields' => $sub( 'field_pd_grp_part' ),
			),
			'pd_ser' => array(
				'type'       => 'repeater',
				'sub_fields' => $sub( 'field_pd_ser_part' ),
			),
		);
		foreach ( $fields as $name => $field ) {
			$fields[ $name ] = $field + array(
				'key'   => 'field_' . $name,
				'name'  => $name,
				'label' => $name,
			);
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_pd_more',
				'title'    => 'More',
				'fields'   => array_values( $fields ),
				'location' => array(
					array(
						array(
							'param'    => 'user_form',
							'operator' => '==',
							'value'    => 'edit',
						),
					),
				),
			)
		);
		$user = 'user_' . $this->person()[0];
		$this->assertStringNotContainsString( 'Shown default', (string) wp_json_encode( $this->tool( 'exporters' )( $this->email, 1 ) ) );
		update_field( 'field_pd_def', 'Own', $user );
		update_field( 'field_pd_yes', 0, $user );
		update_field( 'field_pd_grp', array( 'part' => 'In group' ), $user );
		update_field( 'field_pd_ser', array( array( 'part' => 'In row' ) ), $user );
		$json = (string) wp_json_encode( $this->tool( 'exporters' )( $this->email, 1 ) );
		foreach ( array( 'Own', 'In group', 'In row' ) as $text ) {
			$this->assertStringContainsString( $text, $json );
		}
		$out = $this->tool( 'erasers' )( $this->email, 1 );
		$this->assertTrue( $out['items_removed'] );
		$this->assertSame( array(), $out['messages'] );
		$this->assertStringNotContainsString( 'pd_', (string) wp_json_encode( NFields\Plugin::reader()->meta( $user ) ) );
		$this->assertEmpty( get_field( 'field_pd_ser', $user, false ) );
	}
}
