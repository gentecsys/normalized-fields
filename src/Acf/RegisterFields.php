<?php
/**
 * Fields on the public registration form.
 *
 * @package NF
 */

declare( strict_types=1 );

namespace NFields\Acf;

use NFields\Install\Upgrader;

/**
 * Shows the fields of collections with an explicit `user_form == register` rule on the registration form
 * (`wp-login.php?action=register`, and `wp-signup.php` on multisite), checks every one of them and saves the values
 * once WordPress has created the user. Rendering the form writes nothing.
 */
final class RegisterFields {

	private const SCREEN = array( 'user_form' => 'register' );

	/**
	 * Styles for the fields on the register and signup forms (core styles the inputs themselves).
	 */
	private const CSS = '.acf-register-fields .acf-field{margin:0 0 16px}'
		. '.acf-register-fields .acf-label,.acf-register-fields .acf-field>label{display:block;margin-bottom:3px}'
		. '.acf-register-fields .acf-field .description{margin:0 0 6px}'
		. '.acf-register-fields [role=group] label{display:inline-block;margin:4px 16px 4px 0}'
		. '.acf-register-fields .acf-error input,.acf-register-fields .acf-error textarea,.acf-register-fields .acf-error select{border-color:#d63638}'
		. '.acf-register-fields .acf-error-text{color:#d63638;margin:4px 0 0}';

	/**
	 * Cleaned values checked in this request, by field key.
	 *
	 * @var array<string,mixed>
	 */
	private array $checked = array();

	/**
	 * Error messages of this request, by field key.
	 *
	 * @var array<string,string>
	 */
	private array $errors = array();

	/**
	 * Constructor.
	 *
	 * @param Form $form Form renderer and checker.
	 */
	public function __construct( private readonly Form $form ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'register_form', array( $this, 'render' ) );
		add_filter( 'registration_errors', array( $this, 'validate' ) );
		add_action( 'user_register', array( $this, 'save' ) );
		add_action( 'signup_extra_fields', array( $this, 'render' ) );
		add_filter( 'wpmu_validate_user_signup', array( $this, 'validateSignup' ) );
		add_filter( 'add_signup_meta', array( $this, 'signupMeta' ) );
		add_action( 'signup_hidden_fields', array( $this, 'carry' ) );
		add_action( 'login_enqueue_scripts', array( $this, 'loginStyles' ) );
		add_action( 'signup_header', array( $this, 'signupStyles' ) );
		add_action( 'wpmu_activate_user', array( $this, 'activate' ), 10, 3 );
	}

	/**
	 * Echo the fields and the signed list of their keys.
	 *
	 * @param mixed $errors Signup errors (multisite), unused otherwise.
	 * @return void
	 */
	public function render( $errors = null ): void {
		$fields = $this->fields();
		if ( array() === $fields ) {
			return;
		}
		if ( $errors instanceof \WP_Error ) {
			foreach ( array_keys( $fields ) as $key ) {
				$message = $errors->get_error_message( 'nfields_field_' . $key );
				if ( '' !== $message ) {
					$this->errors[ $key ] = wp_specialchars_decode( $message, ENT_QUOTES );
				}
			}
		}
		$raw   = $this->rawValues();
		$names = implode( ',', array_keys( $fields ) );
		echo '<div class="acf-fields acf-register-fields">';
		foreach ( $fields as $key => $field ) {
			$value = array_key_exists( $key, $raw ) ? $this->form->cleanValue( $field, $raw[ $key ] ) : ( $field['default_value'] ?? '' );
			echo $this->form->fieldHtml( $field, $value, $this->errors[ $key ] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Form::renderField().
		}
		echo '</div>';
		echo '<input type="hidden" name="_nfields_register_fields" value="' . esc_attr( $names ) . '" />';
		echo '<input type="hidden" name="_nfields_register_sig" value="' . esc_attr( self::sign( $names ) ) . '" />';
	}

	/**
	 * Refuse a registration whose fields fail the checks (single site).
	 *
	 * @param \WP_Error $errors Registration errors.
	 * @return \WP_Error
	 */
	public function validate( $errors ) {
		if ( ! $errors instanceof \WP_Error ) {
			return $errors;
		}
		foreach ( $this->check() as $key => $message ) {
			$errors->add( 'nfields_field_' . $key, esc_html( $message ) );
		}
		return $errors;
	}

	/**
	 * Same checks for the multisite signup form. Core runs this filter for users added by an administrator (site and
	 * network Add New User, the REST users route) too; those never show these fields, so they are left alone.
	 *
	 * @param mixed $result Validation result with an `errors` WP_Error.
	 * @return mixed
	 */
	public function validateSignup( $result ) {
		if ( ! is_array( $result ) || ! ( $result['errors'] ?? null ) instanceof \WP_Error || ! self::publicSignup() ) {
			return $result;
		}
		foreach ( $this->check() as $key => $message ) {
			$result['errors']->add( 'nfields_field_' . $key, esc_html( $message ) );
		}
		return $result;
	}

	/**
	 * Carry the checked values through the site step of a "user and site" signup: that form posts only the user name
	 * and email, and core checks the user again before it stores the signup.
	 *
	 * @param mixed $context Which hidden fields core is printing.
	 * @return void
	 */
	public function carry( $context = '' ): void {
		if ( 'validate-site' !== $context || array() === $this->checked || array() !== $this->errors ) {
			return;
		}
		$names = implode( ',', array_keys( $this->fields() ) );
		foreach ( $this->checked as $key => $value ) {
			$name  = 'acf[' . $key . ']' . ( is_array( $value ) ? '[]' : '' );
			$items = is_array( $value ) ? $value : array( $value );
			foreach ( $items as $item ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $item ) ? (string) $item : '' ) . '" />';
			}
		}
		echo '<input type="hidden" name="_nfields_register_fields" value="' . esc_attr( $names ) . '" />';
		echo '<input type="hidden" name="_nfields_register_sig" value="' . esc_attr( self::sign( $names ) ) . '" />';
	}

	/**
	 * Keep the checked values in the signup meta until the account is activated.
	 *
	 * @param mixed $meta Signup meta.
	 * @return mixed
	 */
	public function signupMeta( $meta ) {
		if ( is_array( $meta ) && array() !== $this->checked && array() === $this->errors ) {
			$meta['nfields_register_values'] = $this->checked;
		}
		return $meta;
	}

	/**
	 * Save the values for a user created by the registration form (single site).
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function save( $user_id ): void {
		if ( did_action( 'register_post' ) < 1 || array() === $this->checked || array() !== $this->errors ) {
			return;
		}
		$values        = $this->checked;
		$this->checked = array();
		$this->store( (int) $user_id, $values );
	}

	/**
	 * Save the signup values when a multisite account is activated, re-checking each against today's definition.
	 *
	 * @param int          $user_id  User ID.
	 * @param string       $password Password.
	 * @param array<mixed> $meta     Signup meta.
	 * @return void
	 */
	public function activate( $user_id, $password = '', $meta = array() ): void {
		$stored = is_array( $meta ) && is_array( $meta['nfields_register_values'] ?? null ) ? $meta['nfields_register_values'] : array();
		$values = array();
		foreach ( $this->fields() as $key => $field ) {
			if ( ! array_key_exists( $key, $stored ) ) {
				continue;
			}
			$value = $this->form->cleanValue( $field, $stored[ $key ] );
			if ( null === $this->form->checkValue( $field, $value ) ) {
				$values[ $key ] = $value;
			}
		}
		$this->store( (int) $user_id, $values );
	}

	/**
	 * Write values to a user, or flag a resync while the schema is behind.
	 *
	 * @param int                 $user_id User ID.
	 * @param array<string,mixed> $values  Values by field key.
	 * @return void
	 */
	private function store( int $user_id, array $values ): void {
		if ( array() === $values ) {
			return;
		}
		if ( ! Upgrader::isCurrent() ) {
			Form::flagResync();
			do_action( 'nfields/acf_form/schema_behind', 'user_' . $user_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return;
		}
		$id = 'user_' . $user_id;
		\NFields\Plugin::writer()->together(
			$id,
			static function () use ( $values, $id ): void {
				foreach ( $values as $key => $value ) {
					update_field( $key, wp_slash( $value ), $id );
				}
			}
		);
	}

	/**
	 * Check every qualifying field of the screen, whatever was posted.
	 *
	 * @return array<string,string> Messages by field key.
	 */
	private function check(): array {
		$this->checked = array();
		$this->errors  = array();
		$fields        = $this->fields();
		if ( array() === $fields ) {
			return array();
		}
		$raw = $this->rawValues();
		foreach ( $fields as $key => $field ) {
			$value   = $this->form->cleanValue( $field, $raw[ $key ] ?? null );
			$message = $this->form->checkValue( $field, $value );
			if ( null !== $message ) {
				$this->errors[ $key ] = ( (string) ( $field['label'] ?? '' ) ) . ': ' . $message;
			} else {
				$this->checked[ $key ] = $value;
			}
		}
		return $this->errors;
	}

	/**
	 * Fields of the collections with an explicit register rule, when registration is open.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function fields(): array {
		$open = is_multisite() ? in_array( get_site_option( 'registration' ), array( 'user', 'all' ), true ) : (bool) get_option( 'users_can_register' );
		if ( ! $open ) {
			return array();
		}
		return $this->form->fieldsForScreen( self::SCREEN, array( self::class, 'explicit' ) );
	}

	/**
	 * Whether a group has an OR rule set made only of `user_form == register` rules (a set with any other rule, such as a role, does not qualify).
	 *
	 * @param array<string,mixed> $group Group.
	 * @return bool
	 */
	public static function explicit( array $group ): bool {
		foreach ( (array) ( $group['location'] ?? array() ) as $rules ) {
			$rules = is_array( $rules ) ? $rules : array();
			$pure  = array() !== $rules;
			foreach ( $rules as $rule ) {
				if ( ! is_array( $rule ) || 'user_form' !== ( $rule['param'] ?? '' ) || '==' !== ( $rule['operator'] ?? '==' ) || 'register' !== ( $rule['value'] ?? '' ) ) {
					$pure = false;
					break;
				}
			}
			if ( $pure ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Posted values of the signed field list, by field key (uncleaned). Empty when the list or signature is
	 * missing or forged.
	 *
	 * @return array<string,mixed>
	 */
	private function rawValues(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Core's registration form has no nonce; the field list is signed.
		$names = isset( $_POST['_nfields_register_fields'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nfields_register_fields'] ) ) : '';
		$sig   = isset( $_POST['_nfields_register_sig'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nfields_register_sig'] ) ) : '';
		$raw   = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned per field type in Form::cleanValue().
		// phpcs:enable
		if ( '' === $names || ! hash_equals( self::sign( $names ), $sig ) ) {
			return array();
		}
		return array_intersect_key( $raw, array_flip( array_filter( explode( ',', $names ) ) ) );
	}

	/**
	 * Spacing and error colours for the fields on the login screen's register form.
	 *
	 * @return void
	 */
	public function loginStyles(): void {
		if ( array() !== $this->fields() ) {
			wp_add_inline_style( 'login', self::CSS );
		}
	}

	/**
	 * The same styles on the multisite signup page, which prints its own head styles.
	 *
	 * @return void
	 */
	public function signupStyles(): void {
		if ( array() !== $this->fields() ) {
			wp_register_style( 'nfields-register-fields', false, array(), NFIELDS_VERSION );
			wp_add_inline_style( 'nfields-register-fields', self::CSS );
			wp_print_styles( array( 'nfields-register-fields' ) );
		}
	}

	/**
	 * Whether this request is a step of the public signup form (wp-signup.php), not an administrator adding a user.
	 *
	 * @return bool
	 */
	private static function publicSignup(): bool {
		if ( is_admin() || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only reads which signup step this is.
		$stage = isset( $_POST['stage'] ) ? sanitize_key( wp_unslash( (string) $_POST['stage'] ) ) : '';
		return in_array( $stage, array( 'validate-user-signup', 'validate-blog-signup' ), true );
	}

	/**
	 * Signature of a field list.
	 *
	 * @param string $names Comma separated field keys.
	 * @return string
	 */
	private static function sign( string $names ): string {
		return wp_hash( 'nfields_register_fields|' . $names );
	}
}
