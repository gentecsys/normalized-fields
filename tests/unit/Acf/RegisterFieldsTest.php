<?php
/**
 * Fields on the public registration form.
 *
 * @package NF
 */

/**
 * Rendering only for explicit register rules, every field checked, saving only for real registrations.
 */
class RegisterFieldsTest extends WP_UnitTestCase {

	/**
	 * Local registry state before the test, by property name.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Skip when real ACF is loaded; register collections.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'Standalone test.' );
		}
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		self::registration( true );
		$local = NFields\Plugin::localRegistry();
		foreach ( array( 'groups', 'fields', 'aliases', 'children' ) as $name ) {
			$this->registry[ $name ] = ( new ReflectionProperty( $local, $name ) )->getValue( $local );
		}
		$this->group( 'group_nfields_reg', 'field_nfields_reg_company', 'nfields_reg_company', '==', 'register', 1 );
		$this->group( 'group_nfields_all', 'field_nfields_reg_all', 'nfields_reg_all', '==', 'all', 0 );
		$this->group( 'group_nfields_ne', 'field_nfields_reg_ne', 'nfields_reg_ne', '!=', 'edit', 0 );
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
	 * Open or close registration: the site option on a single site, the network option on multisite.
	 *
	 * @param bool $open Open.
	 */
	private static function registration( bool $open ): void {
		if ( is_multisite() ) {
			update_site_option( 'registration', $open ? 'user' : 'none' );
		} else {
			update_option( 'users_can_register', $open ? 1 : 0 );
		}
	}

	/**
	 * Register a one-field user collection.
	 *
	 * @param string $group    Group key.
	 * @param string $key      Field key.
	 * @param string $name     Field name.
	 * @param string $operator Rule operator.
	 * @param string $value    Rule value.
	 * @param int    $required Required flag.
	 */
	private function group( string $group, string $key, string $name, string $operator, string $value, int $required ): void {
		acf_add_local_field_group(
			array(
				'key'      => $group,
				'title'    => $group,
				'fields'   => array(
					array(
						'key'      => $key,
						'name'     => $name,
						'label'    => 'Company',
						'type'     => 'text',
						'required' => $required,
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'user_form',
							'operator' => $operator,
							'value'    => $value,
						),
					),
				),
			)
		);
	}

	/**
	 * Rendered form output.
	 *
	 * @param NFields\Acf\RegisterFields $fields Service.
	 * @return string
	 */
	private function html( NFields\Acf\RegisterFields $fields ): string {
		ob_start();
		$fields->render();
		return (string) ob_get_clean();
	}

	/**
	 * Post the form as a visitor would.
	 *
	 * @param string $html  Rendered form.
	 * @param string $value Submitted value.
	 */
	private function post( string $html, string $value ): void {
		preg_match( '/name="_nfields_register_sig" value="([^"]*)"/', $html, $m );
		$_POST = array(
			'_nfields_register_fields' => 'field_nfields_reg_company',
			'_nfields_register_sig'    => $m[1] ?? '',
			'acf'                      => array( 'field_nfields_reg_company' => $value ),
		);
	}

	/**
	 * Only the explicit register collection renders; all-only and not-equal ones never do.
	 */
	public function test_renders_only_explicit_register_rule(): void {
		$html = $this->html( new NFields\Acf\RegisterFields( NFields\Plugin::form() ) );
		$this->assertStringContainsString( 'name="acf[field_nfields_reg_company]"', $html );
		$this->assertStringNotContainsString( 'field_nfields_reg_all', $html );
		$this->assertStringNotContainsString( 'field_nfields_reg_ne', $html );
	}

	/**
	 * Nothing renders when registration is closed.
	 */
	public function test_closed_registration_renders_nothing(): void {
		self::registration( false );
		$this->assertSame( '', $this->html( new NFields\Acf\RegisterFields( NFields\Plugin::form() ) ) );
	}

	/**
	 * A missing required value, a stripped list and a forged signature are all refused.
	 */
	public function test_required_value_refused_however_posted(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$html    = $this->html( $service );
		$this->post( $html, '' );
		$this->assertTrue( $service->validate( new WP_Error() )->has_errors() );
		$_POST = array();
		$this->assertTrue( $service->validate( new WP_Error() )->has_errors() );
		$this->post( $html, 'Acme' );
		$_POST['_nfields_register_sig'] = 'forged';
		$this->assertTrue( $service->validate( new WP_Error() )->has_errors() );
	}

	/**
	 * A valid value is saved for a registration, not for a user created from code.
	 */
	public function test_saves_valid_value_only_for_registration(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$html    = $this->html( $service );
		$this->post( $html, 'Acme' );
		$this->assertFalse( $service->validate( new WP_Error() )->has_errors() );
		$code = self::factory()->user->create();
		$service->save( $code );
		$this->assertEmpty( get_field( 'nfields_reg_company', 'user_' . $code ) );
		do_action( 'register_post', 'x', 'x@example.org', new WP_Error() );
		$user = self::factory()->user->create();
		$service->save( $user );
		$this->assertSame( 'Acme', get_field( 'nfields_reg_company', 'user_' . $user ) );
	}

	/**
	 * Nothing is saved when the check failed.
	 */
	public function test_nothing_saved_when_check_failed(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$html    = $this->html( $service );
		$this->post( $html, '' );
		$service->validate( new WP_Error() );
		do_action( 'register_post', 'x', 'x@example.org', new WP_Error() );
		$user = self::factory()->user->create();
		$service->save( $user );
		$this->assertEmpty( get_field( 'nfields_reg_company', 'user_' . $user ) );
	}

	/**
	 * Signup values stay in the meta and are saved on activation; an invalid one is dropped.
	 */
	public function test_activation_saves_and_rechecks(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$user    = self::factory()->user->create();
		$service->activate( $user, '', array( 'nfields_register_values' => array( 'field_nfields_reg_company' => 'Acme' ) ) );
		$this->assertSame( 'Acme', get_field( 'nfields_reg_company', 'user_' . $user ) );
		$other = self::factory()->user->create();
		$service->activate( $other, '', array( 'nfields_register_values' => array( 'field_nfields_reg_company' => '' ) ) );
		$this->assertEmpty( get_field( 'nfields_reg_company', 'user_' . $other ) );
	}

	/**
	 * The signup check runs only on the public signup steps: core also runs it when an administrator adds a user
	 * (site or network Add New User, the REST users route), and those must not be refused for a visitor-only field.
	 */
	public function test_signup_check_only_on_public_signup_steps(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$errors  = static fn( $result ): array => $result['errors']->get_error_codes();

		$_POST = array();
		$this->assertSame( array(), $errors( $service->validateSignup( array( 'errors' => new WP_Error() ) ) ), 'Admin Add New User: no stage.' );

		$_POST = array( 'stage' => 'validate-user-signup' );
		set_current_screen( 'user-new' );
		$this->assertSame( array(), $errors( $service->validateSignup( array( 'errors' => new WP_Error() ) ) ), 'Never in the admin.' );
		set_current_screen( 'front' );

		$this->assertSame( array( 'nfields_field_field_nfields_reg_company' ), $errors( $service->validateSignup( array( 'errors' => new WP_Error() ) ) ), 'The public signup refuses a missing required value.' );
	}

	/**
	 * A "user and site" signup: the values checked on the user step travel through the site step (which posts only
	 * the hidden fields) and land in the signup meta.
	 */
	public function test_site_step_carries_the_values(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$this->post( $this->html( $service ), 'Acme' );
		$_POST['stage'] = 'validate-user-signup';
		$this->assertSame( array(), $service->validateSignup( array( 'errors' => new WP_Error() ) )['errors']->get_error_codes() );

		ob_start();
		$service->carry( 'validate-user' );
		$this->assertSame( '', (string) ob_get_clean(), 'Only the site step carries values.' );
		ob_start();
		$service->carry( 'validate-site' );
		$hidden = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="acf[field_nfields_reg_company]" value="Acme"', $hidden );

		// The site step, a new request: only what the site form posts.
		preg_match_all( '/name="([^"]+)" value="([^"]*)"/', $hidden, $m, PREG_SET_ORDER );
		$query = 'stage=validate-blog-signup';
		foreach ( $m as $input ) {
			$query .= '&' . rawurlencode( html_entity_decode( $input[1] ) ) . '=' . rawurlencode( html_entity_decode( $input[2] ) );
		}
		$_POST = array();
		parse_str( $query, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test builds the request.
		$next = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$this->assertSame( array(), $next->validateSignup( array( 'errors' => new WP_Error() ) )['errors']->get_error_codes() );
		$meta = $next->signupMeta( array( 'public' => 1 ) );
		$this->assertSame( array( 'field_nfields_reg_company' => 'Acme' ), $meta['nfields_register_values'] );
		$this->assertSame( 1, $meta['public'] );
	}

	/**
	 * The field styles go on the login screen only while there are fields to show.
	 */
	public function test_login_styles_only_with_fields(): void {
		wp_register_style( 'login', false, array(), '1' );
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$service->loginStyles();
		$this->assertStringContainsString( '.acf-register-fields .acf-error-text', implode( '', (array) wp_styles()->get_data( 'login', 'after' ) ) );
		wp_deregister_style( 'login' );
		wp_register_style( 'login', false, array(), '1' );
		self::registration( false );
		$service->loginStyles();
		$this->assertFalse( wp_styles()->get_data( 'login', 'after' ) );
		wp_deregister_style( 'login' );
	}

	/**
	 * A collection whose register rule shares its set with another rule never shows to visitors.
	 */
	public function test_mixed_rule_sets_do_not_qualify(): void {
		$all      = array(
			'param'    => 'user_form',
			'operator' => '==',
			'value'    => 'all',
		);
		$register = array(
			'param'    => 'user_form',
			'operator' => '==',
			'value'    => 'register',
		);
		$role     = array(
			'param'    => 'user_role',
			'operator' => '==',
			'value'    => 'administrator',
		);
		$mixed    = array( 'location' => array( array( $all ), array( $register, $role ) ) );
		$pure     = array( 'location' => array( array( $register ) ) );
		$this->assertFalse( NFields\Acf\RegisterFields::explicit( $mixed ) );
		$this->assertTrue( NFields\Acf\RegisterFields::explicit( $pure ) );
	}

	/**
	 * Values are saved to the first registered user only.
	 */
	public function test_values_saved_once(): void {
		$service = new NFields\Acf\RegisterFields( NFields\Plugin::form() );
		$this->post( $this->html( $service ), 'Acme' );
		$service->validate( new WP_Error() );
		do_action( 'register_post', 'x', 'x@example.org', new WP_Error() );
		$first  = self::factory()->user->create();
		$second = self::factory()->user->create();
		$service->save( $first );
		$service->save( $second );
		$this->assertSame( 'Acme', get_field( 'nfields_reg_company', 'user_' . $first ) );
		$this->assertEmpty( get_field( 'nfields_reg_company', 'user_' . $second ) );
	}
}
