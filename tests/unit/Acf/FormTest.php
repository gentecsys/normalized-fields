<?php
/**
 * `acf_form()` and `acf_form_head()`: rendering, validation and saving.
 *
 * @package NF
 */

/**
 * Front-end form for logged-in users.
 */
class FormTest extends WP_UnitTestCase {

	/**
	 * Local registry state before the test, by property name.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Skip when real ACF is loaded; register a collection with a few fields in memory.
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
				'key'      => 'group_nfields_form',
				'title'    => 'Form',
				'fields'   => array(
					array(
						'key'      => 'field_nfields_form_name',
						'name'     => 'nfields_form_name',
						'label'    => 'Name',
						'type'     => 'text',
						'required' => 1,
					),
					array(
						'key'     => 'field_nfields_form_size',
						'name'    => 'nfields_form_size',
						'label'   => 'Size',
						'type'    => 'select',
						'choices' => array(
							's' => 'Small',
							'l' => 'Large',
						),
					),
					array(
						'key'   => 'field_nfields_form_flag',
						'name'  => 'nfields_form_flag',
						'label' => 'Flag',
						'type'  => 'true_false',
					),
					array(
						'key'   => 'field_nfields_form_pw',
						'name'  => 'nfields_form_pw',
						'label' => 'Password',
						'type'  => 'password',
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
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
		unset( $_SERVER['REQUEST_METHOD'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Output of `acf_form()` for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function render( int $post_id ): string {
		ob_start();
		acf_form( array( 'post_id' => $post_id ) );
		return (string) ob_get_clean();
	}

	/**
	 * Read a hidden input value from the form HTML.
	 *
	 * @param string $html Form HTML.
	 * @param string $name Input name.
	 * @return string
	 */
	private function hidden( string $html, string $name ): string {
		preg_match( '/name="' . preg_quote( $name, '/' ) . '" value="([^"]*)"/', $html, $m );
		return html_entity_decode( $m[1] ?? '' );
	}

	/**
	 * Post the form as the current user; returns the form object's errors.
	 *
	 * @param string                        $html    Rendered form.
	 * @param array<string,mixed>           $values  Field values by key.
	 * @param NFields\Acf\GuestLimiter|null $limiter Guest limiter.
	 * @return array<string,string>
	 */
	private function submit( string $html, array $values, ?NFields\Acf\GuestLimiter $limiter = null ): array {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'_acf_nonce'   => $this->hidden( $html, '_acf_nonce' ),
			'_acf_post_id' => $this->hidden( $html, '_acf_post_id' ),
			'_acf_fields'  => $this->hidden( $html, '_acf_fields' ),
			'_acf_sig'     => $this->hidden( $html, '_acf_sig' ),
			'_acf_new'     => $this->hidden( $html, '_acf_new' ),
			'_acf_new_sig' => $this->hidden( $html, '_acf_new_sig' ),
			'_acf_meta'    => wp_slash(
				array(
					'return' => $this->hidden( $html, '_acf_meta[return]' ),
					'kses'   => $this->hidden( $html, '_acf_meta[kses]' ),
				)
			),
			'acf'          => $values,
		);

		$form = new NFields\Acf\Form( NFields\Plugin::localRegistry(), $limiter );
		$form->head();
		return $form->errors();
	}

	/**
	 * Guests get no form.
	 */
	public function test_guest_sees_nothing(): void {
		$id = self::factory()->post->create();
		$this->assertSame( '', $this->render( $id ) );
	}

	/**
	 * The form shows the collection's fields with labels and a nonce.
	 */
	public function test_renders_fields_for_editor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		update_field( 'field_nfields_form_name', 'Hello', $id );
		$html = $this->render( $id );
		$this->assertStringContainsString( 'name="acf[field_nfields_form_name]"', $html );
		$this->assertStringContainsString( 'value="Hello"', $html );
		$this->assertStringContainsString( '<option value="l">Large</option>', $html );
		$this->assertStringContainsString( 'name="_acf_nonce"', $html );
	}

	/**
	 * A user who cannot edit the post gets no form.
	 */
	public function test_subscriber_cannot_edit_others_post(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$id = self::factory()->post->create();
		$this->assertSame( '', $this->render( $id ) );
	}

	/**
	 * A valid submission lands in the store; a select value outside the choices is dropped.
	 */
	public function test_valid_submission_saves(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id   = self::factory()->post->create();
		$html = $this->render( $id );
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$this->submit(
			$html,
			array(
				'field_nfields_form_name' => 'Saved',
				'field_nfields_form_size' => 'xl',
				'field_nfields_form_flag' => '1',
			)
		);
		$this->assertSame( 'Saved', get_field( 'nfields_form_name', $id ) );
		$this->assertEmpty( get_field( 'nfields_form_size', $id ) );
	}

	/**
	 * `acf/save_post` at priority 5 runs before the values are stored.
	 */
	public function test_early_save_post_hook_sees_old_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		update_field( 'field_nfields_form_name', 'Old', $id );
		$html = $this->render( $id );
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$seen = array();
		add_action(
			'acf/save_post',
			static function ( $post_id ) use ( &$seen ): void {
				$seen[] = get_field( 'nfields_form_name', $post_id );
			},
			5
		);
		$this->submit( $html, array( 'field_nfields_form_name' => 'New' ) );
		$this->assertSame( array( 'Old' ), $seen );
		$this->assertSame( 'New', get_field( 'nfields_form_name', $id ) );
	}

	/**
	 * A `new_post` form creates the post; a handler on `acf/pre_save_post` may create it instead.
	 */
	public function test_new_post_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		acf_form( array( 'post_id' => 'new_post' ) );
		$html = (string) ob_get_clean();
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$this->submit( $html, array( 'field_nfields_form_name' => 'Fresh' ) );
		$query = array(
			'post_status' => 'draft',
			'numberposts' => 1,
		);
		$posts = get_posts( $query );
		$this->assertCount( 1, $posts );
		$this->assertSame( 'Fresh', get_field( 'nfields_form_name', $posts[0]->ID ) );
	}

	/**
	 * A missing required value fails, writes nothing and fires `acf/validate_save_post`.
	 */
	public function test_required_field_blocks_save(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id    = self::factory()->post->create();
		$html  = $this->render( $id );
		$fired = 0;
		add_action(
			'acf/validate_save_post',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => '' ) );
		$this->assertArrayHasKey( 'field_nfields_form_name', $errors );
		$this->assertSame( 1, $fired );
		$this->assertEmpty( get_field( 'nfields_form_name', $id ) );
	}

	/**
	 * An empty password submission keeps the stored password; a typed one replaces it.
	 */
	public function test_empty_password_keeps_stored_value(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		update_field( 'field_nfields_form_pw', 'secret', $id );
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$this->submit(
			$this->render( $id ),
			array(
				'field_nfields_form_name' => 'A',
				'field_nfields_form_pw'   => '',
			)
		);
		$this->assertSame( 'secret', get_field( 'nfields_form_pw', $id, false ) );
		$this->submit(
			$this->render( $id ),
			array(
				'field_nfields_form_name' => 'A',
				'field_nfields_form_pw'   => 'changed',
			)
		);
		$this->assertSame( 'changed', get_field( 'nfields_form_pw', $id, false ) );
	}

	/**
	 * `acf_add_validation_error()` blocks the save.
	 */
	public function test_custom_validation_error(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id   = self::factory()->post->create();
		$html = $this->render( $id );
		add_action(
			'acf/validate_save_post',
			static function (): void {
				acf_add_validation_error( 'acf[field_nfields_form_name]', 'Nope' );
			}
		);
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => 'x' ) );
		$this->assertSame( 'Nope', $errors['field_nfields_form_name'] ?? '' );
		$this->assertEmpty( get_field( 'nfields_form_name', $id ) );
	}

	/**
	 * An invalid email is reported and not saved as an empty value.
	 */
	public function test_invalid_email_is_reported(): void {
		acf_add_local_field(
			array(
				'key'    => 'field_nfields_form_mail',
				'name'   => 'nfields_form_mail',
				'label'  => 'Mail',
				'type'   => 'email',
				'parent' => 'group_nfields_form',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		update_field( 'field_nfields_form_mail', 'old@example.com', $id );
		$errors = $this->submit(
			$this->render( $id ),
			array(
				'field_nfields_form_name' => 'x',
				'field_nfields_form_mail' => 'nope',
			)
		);
		$this->assertArrayHasKey( 'field_nfields_form_mail', $errors );
		$this->assertSame( 'old@example.com', get_field( 'nfields_form_mail', $id ) );
	}

	/**
	 * `post_id => 'option'` saves to and shows the options object, as `'options'` does.
	 */
	public function test_option_id_shows_saved_value(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$args = array(
			'post_id' => 'option',
			'fields'  => array( 'field_nfields_form_name' ),
		);
		ob_start();
		acf_form( $args );
		$html = (string) ob_get_clean();
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$this->submit( $html, array( 'field_nfields_form_name' => 'Site wide' ) );
		$this->assertSame( 'Site wide', get_field( 'nfields_form_name', 'options' ) );
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		ob_start();
		( new NFields\Acf\Form( NFields\Plugin::localRegistry() ) )->render( $args );
		$this->assertStringContainsString( 'value="Site wide"', (string) ob_get_clean() );
	}

	/**
	 * A save that does not redirect shows the updated message on the same request.
	 */
	public function test_save_without_redirect_shows_message(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id   = self::factory()->post->create();
		$html = $this->render( $id );
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'_acf_nonce'   => $this->hidden( $html, '_acf_nonce' ),
			'_acf_post_id' => $this->hidden( $html, '_acf_post_id' ),
			'_acf_fields'  => $this->hidden( $html, '_acf_fields' ),
			'_acf_sig'     => $this->hidden( $html, '_acf_sig' ),
			'_acf_meta'    => array(
				'return' => '',
				'kses'   => '1',
			),
			'acf'          => array( 'field_nfields_form_name' => 'Kept' ),
		);
		$form                      = new NFields\Acf\Form( NFields\Plugin::localRegistry() );
		ob_start();
		$form->render( array( 'post_id' => $id ) );
		$out = (string) ob_get_clean();
		$this->assertSame( 'Kept', get_field( 'nfields_form_name', $id ) );
		$this->assertStringContainsString( 'Post updated', $out );
	}

	/**
	 * A bad nonce or a tampered field list is refused.
	 */
	public function test_tampered_submission_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id     = self::factory()->post->create();
		$html   = $this->render( $id );
		$html   = str_replace( 'field_nfields_form_name', 'field_nfields_form_size', $html );
		$errors = $this->submit( $html, array( 'field_nfields_form_size' => 's' ) );
		$this->assertArrayHasKey( '', $errors );
		$this->assertEmpty( get_field( 'nfields_form_size', $id ) );
	}

	/**
	 * The form's own settings come back as they were rendered, or nothing is saved.
	 */
	public function test_changed_form_settings_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create();
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		$html = $this->render( $id );
		foreach ( array(
			array( '[kses]" value="1"', '[kses]" value=""' ),
			array( '[return]" value=""', '[return]" value="/elsewhere/"' ),
		) as list( $from, $to ) ) {
			$changed = str_replace( $from, $to, $html );
			$this->assertNotSame( $html, $changed );
			$this->assertArrayHasKey( '', $this->submit( $changed, array( 'field_nfields_form_name' => 'Changed' ) ) );
			$this->assertEmpty( get_field( 'nfields_form_name', $id ) );
		}
	}

	/**
	 * A return address with a query, quotes or encoded characters survives the round trip.
	 */
	public function test_return_address_round_trip(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$seen = '';
		add_filter(
			'nfields/acf_form_redirect',
			static function ( $url ) use ( &$seen ) {
				$seen = $url;
				return '';
			}
		);
		foreach ( array(
			'%post_url%'                  => null,
			'/thanks/?a=1&b=2'            => '/thanks/?a=1&b=2&updated=true',
			'/thanks/?a=1&amp;b=2'        => '/thanks/?a=1&b=2&updated=true',
			'/thanks/?name=O%27Neil%20Jr' => '/thanks/?name=O%27Neil+Jr&updated=true', // Core writes the space as a plus.
		) as $return => $expected ) {
			$id = self::factory()->post->create();
			ob_start();
			acf_form(
				array(
					'post_id' => $id,
					'return'  => $return,
				)
			);
			$html = (string) ob_get_clean();
			$this->assertSame( array(), $this->submit( $html, array( 'field_nfields_form_name' => 'Saved' ) ), $return );
			$this->assertSame( 'Saved', get_field( 'nfields_form_name', $id ) );
			$this->assertSame( $expected ?? add_query_arg( 'updated', 'true', get_permalink( $id ) ), $seen );
		}
	}

	/**
	 * Output of a guest `new_post` form.
	 *
	 * @return string
	 */
	private function guestForm(): string {
		ob_start();
		acf_form(
			array(
				'post_id'  => 'new_post',
				'new_post' => array(
					'post_type'   => 'post',
					'post_status' => 'publish',
				),
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * A counter that always has room, or none at all.
	 *
	 * @param int|null $total Value returned, or null for no counter store.
	 * @return NFields\Acf\GuestLimiter
	 */
	private function limiter( ?int $total ): NFields\Acf\GuestLimiter {
		return new NFields\Acf\GuestLimiter(
			static function ( string $key, int $ttl ) use ( $total ): ?int {
				unset( $key, $ttl );
				return $total;
			}
		);
	}

	/**
	 * Guest forms are off by default: no form, and a posted one is refused.
	 */
	public function test_guest_form_off_by_default(): void {
		$this->assertSame( '', $this->guestForm() );
		add_filter( 'nfields_allow_guest_forms', '__return_true' );
		$html = $this->guestForm();
		remove_filter( 'nfields_allow_guest_forms', '__return_true' );
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => 'Guest' ), $this->limiter( 1 ) );
		$this->assertArrayHasKey( '', $errors );
		$this->assertCount( 0, get_posts( array( 'post_status' => 'any' ) ) );
	}

	/**
	 * With guest forms on, a guest creates a pending post and the page view writes nothing.
	 */
	public function test_guest_form_creates_pending_post(): void {
		add_filter( 'nfields_allow_guest_forms', '__return_true' );
		add_filter( 'nfields/acf_form_redirect', '__return_empty_string' );
		global $wpdb;
		$before = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$html   = $this->guestForm();
		$this->assertSame( $before, $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$this->assertStringContainsString( 'name="_acf_new_sig"', $html );
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => 'Guest' ), $this->limiter( 1 ) );
		$this->assertSame( array(), $errors );
		$posts = get_posts(
			array(
				'post_status' => 'any',
				'numberposts' => 1,
			)
		);
		$this->assertCount( 1, $posts );
		$this->assertSame( 'pending', $posts[0]->post_status );
		$this->assertSame( 'Guest', get_field( 'nfields_form_name', $posts[0]->ID ) );
	}

	/**
	 * A guest cannot change the signed arguments, edit an existing post, or go over the per-address limit.
	 */
	public function test_guest_form_limits(): void {
		add_filter( 'nfields_allow_guest_forms', '__return_true' );
		$html   = $this->guestForm();
		$errors = $this->submit( str_replace( 'post_status', 'post_statu_', $html ), array( 'field_nfields_form_name' => 'x' ), $this->limiter( 1 ) );
		$this->assertArrayHasKey( '', $errors, 'tampered arguments' );
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => 'x' ), $this->limiter( 6 ) );
		$this->assertArrayHasKey( '', $errors, 'over the limit' );
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => 'x' ), $this->limiter( null ) );
		$this->assertArrayHasKey( '', $errors, 'no counter store' );
		$id = self::factory()->post->create();
		ob_start();
		acf_form( array( 'post_id' => $id ) );
		$this->assertSame( '', (string) ob_get_clean(), 'existing post' );
		$this->assertCount( 1, get_posts( array( 'post_status' => 'any' ) ) );
	}

	/**
	 * The settings screen checkbox turns guest forms on.
	 */
	public function test_guest_forms_setting(): void {
		$this->assertFalse( NFields\Acf\Form::guestsAllowed() );
		( new NFields\Core\PluginSettings() )->update( array( 'allow_guest_forms' => '1' ) );
		$this->assertTrue( NFields\Acf\Form::guestsAllowed() );
		$this->assertStringContainsString( 'name="_acf_new_sig"', $this->guestForm() );
		delete_option( NFields\Core\PluginSettings::OPTION );
		$this->assertFalse( NFields\Acf\Form::guestsAllowed() );
	}

	/**
	 * Without an object cache or APCu a guest submission is refused with its own message, not as over the limit.
	 */
	public function test_guest_form_without_counter_store(): void {
		if ( NFields\Acf\GuestLimiter::available() ) {
			$this->markTestSkipped( 'This environment has a counter store.' );
		}
		add_filter( 'nfields_allow_guest_forms', '__return_true' );
		$errors = $this->submit( $this->guestForm(), array( 'field_nfields_form_name' => 'x' ), new NFields\Acf\GuestLimiter() );
		$this->assertStringContainsString( 'not available', $errors[''] ?? '' );
		$this->assertCount( 0, get_posts( array( 'post_status' => 'any' ) ) );
	}

	/**
	 * While the schema is behind nothing is written, a re-copy is asked for and an action fires.
	 */
	public function test_schema_behind_skips_write(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id   = self::factory()->post->create();
		$html = $this->render( $id );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		delete_option( NFields\Install\Upgrader::NEEDS_RESYNC );
		$fired = 0;
		add_action(
			'nfields/acf_form/schema_behind',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$errors = $this->submit( $html, array( 'field_nfields_form_name' => 'Late' ) );
		$this->assertArrayHasKey( '', $errors );
		$this->assertSame( 1, $fired );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->assertEmpty( get_field( 'nfields_form_name', $id ) );
	}

	/**
	 * `acf/prepare_field` hides, fills in and disables fields; a disabled one is not in the signed list, so its value stays.
	 */
	public function test_prepare_field_in_the_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = self::factory()->post->create();
		add_filter( 'acf/load_field/name=nfields_form_size', static fn( $field ) => array_merge( $field, array( 'choices' => array( 'xl' => 'Huge' ) ) ) );
		add_filter( 'acf/prepare_field/name=nfields_form_size', static fn( $field ) => array_merge( $field, array( 'disabled' => 1 ) ) );
		add_filter( 'acf/prepare_field/name=nfields_form_flag', '__return_false' );
		add_filter(
			'acf/prepare_field/name=nfields_form_name',
			static fn( $field ) => array_merge(
				$field,
				array(
					'value'    => 'Filled in',
					'readonly' => 1,
				)
			)
		);
		ob_start();
		acf_form(
			array(
				'post_id' => $post,
				'fields'  => array( 'nfields_form_name', 'nfields_form_size', 'nfields_form_flag' ),
			)
		);
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="_acf_fields" value="field_nfields_form_name"', $html );
		$this->assertStringContainsString( 'value="Filled in"', $html );
		$this->assertStringContainsString( ' readonly', $html );
		$this->assertStringContainsString( ' disabled', $html );
		$this->assertStringContainsString( 'Huge', $html );
		$this->assertStringNotContainsString( 'field_nfields_form_flag', $html );
	}
}
