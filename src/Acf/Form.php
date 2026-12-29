<?php
/**
 * `acf_form_head()` and `acf_form()`: a server-rendered front-end form for logged-in users.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Core\PluginSettings;
use NFields\Install\Upgrader;
use NFields\Rest\ClientIp;
use NFields\Rest\NumberLimits;

/**
 * Renders the fields of one or more collections for a post, term, user or options object, and saves the
 * submission through `update_field()` (so it lands in the NF store) after NF's own validation and a nonce check.
 * Guest submissions are not handled here: a logged-out request is refused.
 */
final class Form {

	/**
	 * Field types the form renders.
	 *
	 * @var string[]
	 */
	public const TYPES = array( 'text', 'textarea', 'number', 'range', 'email', 'url', 'password', 'select', 'radio', 'checkbox', 'button_group', 'true_false' );

	/**
	 * Validation errors of the current request, keyed by field key (`''` for form-level errors).
	 *
	 * @var array<string,string>
	 */
	private array $errors = array();

	/**
	 * Submitted values of a failed submission, by field key.
	 *
	 * @var array<string,mixed>
	 */
	private array $submitted = array();

	/**
	 * Whether the head has already processed this request.
	 *
	 * @var bool
	 */
	private bool $processed = false;

	/**
	 * Whether this request saved the form without redirecting.
	 *
	 * @var bool
	 */
	private bool $saved = false;

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry     $registry Collection registry.
	 * @param GuestLimiter|null $limiter  Guest submission limiter; null builds the default one.
	 */
	public function __construct( private readonly LocalRegistry $registry, private ?GuestLimiter $limiter = null ) {}

	/**
	 * Signed `new_post` arguments of a guest submission.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $signedNew = null;

	/**
	 * Whether guests may submit forms: the "Guest forms" checkbox in NF's settings screen (off by default), or the
	 * `nfields_allow_guest_forms` filter.
	 *
	 * @return bool
	 */
	public static function guestsAllowed(): bool {
		$on = '1' === ( ( new PluginSettings() )->all()['allow_guest_forms'] ?? '0' );
		return (bool) apply_filters( 'nfields_allow_guest_forms', $on );
	}

	/**
	 * Client address, using the same trusted header and proxies as the REST guard.
	 *
	 * @return string
	 */
	private static function clientIp(): string {
		$header  = defined( 'NFIELDS_TRUSTED_IP_HEADER' ) ? (string) constant( 'NFIELDS_TRUSTED_IP_HEADER' ) : '';
		$proxies = defined( 'NFIELDS_TRUSTED_PROXIES' ) ? constant( 'NFIELDS_TRUSTED_PROXIES' ) : array();
		$proxies = is_array( $proxies ) ? $proxies : explode( ',', (string) $proxies );
		return ClientIp::resolve( $_SERVER, $header, array_values( array_filter( array_map( 'trim', array_map( 'strval', $proxies ) ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * Ask for a full re-copy after the upgrade, as the bridge does.
	 *
	 * @return void
	 */
	public static function flagResync(): void {
		$flag = get_option( Upgrader::NEEDS_RESYNC );
		if ( false === $flag ) {
			update_option(
				Upgrader::NEEDS_RESYNC,
				array(
					'since'    => time(),
					'objects'  => array(),
					'overflow' => true,
				),
				false
			);
		} elseif ( is_array( $flag ) && empty( $flag['overflow'] ) ) {
			$flag['overflow'] = true;
			update_option( Upgrader::NEEDS_RESYNC, $flag, false );
		}
	}

	/**
	 * Default `acf_form()` arguments.
	 *
	 * @param array<string,mixed> $args Caller arguments.
	 * @return array<string,mixed>
	 */
	public static function args( array $args ): array {
		$args = wp_parse_args(
			$args,
			array(
				'id'                    => 'acf-form',
				'post_id'               => false,
				'new_post'              => false,
				'field_groups'          => false,
				'fields'                => false,
				'form'                  => true,
				'form_attributes'       => array(),
				'return'                => '',
				'html_before_fields'    => '',
				'html_after_fields'     => '',
				'submit_value'          => __( 'Update', 'normalized-fields' ),
				'updated_message'       => __( 'Post updated', 'normalized-fields' ),
				'label_placement'       => 'top',
				'instruction_placement' => 'label',
				'html_updated_message'  => '<div id="message" class="updated"><p>%s</p></div>',
				'html_submit_button'    => '<input type="submit" class="acf-button button button-primary button-large" value="%s" />',
				'html_submit_spinner'   => '',
				'kses'                  => true,
			)
		);
		if ( false === $args['post_id'] ) {
			$args['post_id'] = (int) get_the_ID();
		}
		return $args;
	}

	/**
	 * Process a submission. Call before any output (ACF templates call `acf_form_head()` ahead of `get_header()`).
	 *
	 * @return void
	 */
	public function head(): void {
		if ( $this->processed ) {
			return;
		}
		$this->processed = true;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in submit().
		if ( 'POST' !== sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) || empty( $_POST['_acf_nonce'] ) ) {
			return;
		}
		$this->submit();
	}

	/**
	 * Validate and save the posted form.
	 *
	 * @return void
	 */
	private function submit(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified below.
		$post_id = isset( $_POST['_acf_post_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_acf_post_id'] ) ) : '';
		$nonce   = sanitize_text_field( wp_unslash( (string) ( $_POST['_acf_nonce'] ?? '' ) ) );
		$list    = isset( $_POST['_acf_fields'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_acf_fields'] ) ) : '';
		$sig     = isset( $_POST['_acf_sig'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_acf_sig'] ) ) : '';
		$raw     = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned per field type in clean().
		$meta    = isset( $_POST['_acf_meta'] ) && is_array( $_POST['_acf_meta'] ) ? wp_unslash( $_POST['_acf_meta'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with the signature as sent.
		$return  = is_string( $meta['return'] ?? null ) ? $meta['return'] : '';
		$kses    = ! empty( $meta['kses'] );
		// phpcs:enable
		$guest = ! is_user_logged_in();
		if ( $guest && ( ! self::guestsAllowed() || ! str_starts_with( $post_id, 'new_post' ) ) ) {
			$this->errors[''] = __( 'You must be logged in to submit this form.', 'normalized-fields' );
			return;
		}
		if ( '' === $post_id || ! wp_verify_nonce( $nonce, self::nonceAction( $post_id ) ) || ! hash_equals( self::signForm( $post_id, $list, $return, $kses ), $sig ) ) {
			$this->errors[''] = __( 'The form has expired. Reload the page and try again.', 'normalized-fields' );
			return;
		}
		$target = self::target( $post_id );
		if ( null === $target || ( ! $guest && ! self::canEdit( $target ) ) ) {
			$this->errors[''] = __( 'You are not allowed to edit this.', 'normalized-fields' );
			return;
		}
		if ( $guest ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Nonce checked above; the arguments carry their own signature.
			$json = isset( $_POST['_acf_new'] ) ? wp_unslash( (string) $_POST['_acf_new'] ) : '';
			$nsig = isset( $_POST['_acf_new_sig'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_acf_new_sig'] ) ) : '';
			// phpcs:enable
			$decoded = json_decode( $json, true );
			if ( ! is_array( $decoded ) || ! hash_equals( self::sign( 'new_post', 'new:' . $json ), $nsig ) ) {
				$this->errors[''] = __( 'The form has expired. Reload the page and try again.', 'normalized-fields' );
				return;
			}
			$this->signedNew = self::newPostFields( $decoded );
			$this->limiter ??= new GuestLimiter();
			if ( ! $this->limiter->hasStore() ) {
				$this->errors[''] = __( 'Guest submissions are not available on this site right now.', 'normalized-fields' );
				return;
			}
			if ( ! $this->limiter->allow( self::clientIp() ) ) {
				$this->errors[''] = __( 'Too many submissions. Try again later.', 'normalized-fields' );
				return;
			}
		}
		if ( ! Upgrader::isCurrent() ) {
			// NF tables may lag behind the plugin: write nothing, ask for a re-copy after the upgrade.
			self::flagResync();
			do_action( 'nfields/acf_form/schema_behind', $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$this->errors[''] = __( 'Saving is paused while the database is being updated. Try again later.', 'normalized-fields' );
			return;
		}
		$fields = array();
		foreach ( array_filter( explode( ',', $list ) ) as $key ) {
			$field = $this->registry->loaded( $key );
			if ( is_array( $field ) ) {
				$fields[ $key ] = $field;
			}
		}
		$values = array();
		$kept   = array();
		foreach ( $fields as $key => $field ) {
			$value          = $raw[ $key ] ?? null;
			$values[ $key ] = $this->clean( $field, $value, $kses );
			if ( 'password' === $field['type'] && '' === (string) $values[ $key ] && 'new_post' !== $target['type'] && '' !== (string) get_field( $key, $post_id, false ) ) {
				// The input renders empty: an untouched password keeps the stored value.
				$kept[ $key ] = true;
			}
		}
		$this->submitted = $values;
		$values          = array_diff_key( $values, $kept );
		foreach ( $fields as $key => $field ) {
			if ( isset( $kept[ $key ] ) ) {
				continue;
			}
			$message = $this->validate( $field, $values[ $key ] );
			if ( null !== $message ) {
				$this->errors[ $key ] = $message;
			}
		}
		/**
		 * Fires after NF's field checks; add errors with `acf_add_validation_error()`.
		 *
		 * @param int|string $post_id Object ID as submitted.
		 */
		do_action( 'acf/validate_save_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
		foreach ( self::$extra as $input => $message ) {
			$this->errors[ (string) $input ] = $message;
		}
		self::$extra = array();
		if ( array() !== $this->errors ) {
			return;
		}
		$post_id = $this->persist( $target, $post_id, $values );
		if ( null === $post_id ) {
			$this->errors[''] = __( 'Saving failed.', 'normalized-fields' );
			return;
		}
		$return = '' === $return ? self::currentUrl() : str_replace( '%post_url%', (string) get_permalink( (int) $post_id ), $return );
		$return = add_query_arg( 'updated', 'true', remove_query_arg( 'updated', $return ) );
		/**
		 * Filters the URL the form redirects to after a save; return an empty string to skip the redirect.
		 *
		 * @param string $return URL.
		 */
		$return = (string) apply_filters( 'nfields/acf_form_redirect', $return ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
		if ( '' === $return || headers_sent() ) {
			// No redirect (filtered out, or `acf_form()` ran without `acf_form_head()` after output began).
			$this->saved = true;
			return;
		}
		wp_safe_redirect( $return );
		exit;
	}

	/**
	 * Errors added by `acf_add_validation_error()` during a submission.
	 *
	 * @var array<string,string>
	 */
	private static array $extra = array();

	/**
	 * Record a validation error (`acf_add_validation_error()`).
	 *
	 * @param string $input   Input name or key (`''` for the whole form).
	 * @param string $message Message.
	 * @return void
	 */
	public static function addError( string $input = '', string $message = '' ): void {
		if ( preg_match( '/^acf\[([^\]]+)\]/', $input, $m ) ) {
			$input = $m[1];
		}
		self::$extra[ $input ] = '' === $message ? __( 'Validation failed', 'normalized-fields' ) : $message;
	}

	/**
	 * Errors of the current request.
	 *
	 * @return array<string,string>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Save the checked values and the post title / content; returns the (possibly new) object ID.
	 *
	 * @param array{type:string,id:int|string} $target  Target.
	 * @param string                           $post_id Submitted object ID.
	 * @param array<string,mixed>              $values  Cleaned values by field key.
	 * @return int|string|null
	 */
	private function persist( array $target, string $post_id, array $values ): int|string|null {
		$filtered = apply_filters( 'acf/pre_save_post', 'new_post' === $target['type'] ? 'new_post' : $post_id, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
		$id       = $filtered;
		if ( 'new_post' === $target['type'] && ( ! is_scalar( $filtered ) || 'new_post' === $filtered ) ) {
			$args = self::newPostArgs( $post_id, $this->signedNew );
			if ( null === $args ) {
				return null;
			}
			$new = wp_insert_post( wp_slash( $args ), true );
			if ( is_wp_error( $new ) || ! $new ) {
				return null;
			}
			$id = (int) $new;
		} elseif ( is_scalar( $filtered ) && ctype_digit( (string) $filtered ) ) {
			$id = (int) $filtered;
		}
		if ( ! is_scalar( $id ) ) {
			return null;
		}
		// The save runs as a priority 10 callback, as in ACF: earlier callbacks see the old values.
		$save = static function ( $save_id ) use ( $values ): void {
			\NFields\Plugin::writer()->together(
				$save_id,
				static function () use ( $values, $save_id ): void {
					foreach ( $values as $key => $value ) {
						update_field( $key, wp_slash( $value ), $save_id );
					}
				}
			);
		};
		add_action( 'acf/save_post', $save, 10 );
		do_action( 'acf/save_post', $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
		remove_action( 'acf/save_post', $save, 10 );
		return $id;
	}

	/**
	 * Post arguments for a `new_post` form (`post_id => 'new_post'`, `new_post => array(...)`), signed into the form.
	 *
	 * @param string                   $post_id Submitted ID (`new_post` or `new_post:<hash>`).
	 * @param array<string,mixed>|null $signed  Arguments carried (and signed) in a guest form; null reads the stored ones.
	 * @return array<string,mixed>|null Null when the form expired or the user may not create the post.
	 */
	private static function newPostArgs( string $post_id, ?array $signed = null ): ?array {
		if ( null !== $signed ) {
			$stored = $signed;
		} else {
			$name   = 'nfields_form_' . get_current_user_id() . '_' . substr( $post_id, 9 );
			$stored = get_transient( $name );
			if ( ! is_array( $stored ) ) {
				return null;
			}
			delete_transient( $name );
		}
		$args = $stored;
		$args = wp_parse_args(
			$args,
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
				'post_title'  => __( 'Untitled', 'normalized-fields' ),
			)
		);
		if ( ! post_type_exists( (string) $args['post_type'] ) ) {
			$args['post_type'] = 'post';
		}
		$type = get_post_type_object( (string) $args['post_type'] );
		if ( null !== $signed ) {
			// A guest: public post types only, never published, no author.
			if ( ! $type instanceof \WP_Post_Type || ! $type->public ) {
				return null;
			}
			$args['post_status'] = 'draft' === $args['post_status'] ? 'draft' : 'pending';
			$args['post_author'] = 0;
			return $args;
		}
		if ( ! $type instanceof \WP_Post_Type || ! current_user_can( $type->cap->create_posts ) ) {
			return null;
		}
		if ( 'publish' === ( $args['post_status'] ?? '' ) && ! current_user_can( $type->cap->publish_posts ) ) {
			$args['post_status'] = 'draft';
		}
		return $args;
	}

	/**
	 * Fields of the collections that match a screen, limited to the types the form renders.
	 *
	 * @param array<string,mixed> $screen Screen params.
	 * @param callable|null       $accept Optional filter taking a group array; false skips the group.
	 * @return array<string,array<string,mixed>>
	 */
	public function fieldsForScreen( array $screen, ?callable $accept = null ): array {
		$out = array();
		foreach ( $this->registry->groups( $screen ) as $group ) {
			if ( ( isset( $group['active'] ) && ! $group['active'] ) || ( null !== $accept && ! $accept( $group ) ) ) {
				continue;
			}
			foreach ( $this->registry->loadedFields( (string) $group['key'] ) as $field ) {
				$field = in_array( $field['type'] ?? '', self::TYPES, true ) ? self::prepared( $field ) : null;
				if ( null !== $field ) {
					$out[ (string) $field['key'] ] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * A field by key, when the form renders its type.
	 *
	 * @param string $key Field key.
	 * @return array<string,mixed>|null
	 */
	public function formField( string $key ): ?array {
		$field = $this->registry->loaded( $key );
		return is_array( $field ) && in_array( $field['type'] ?? '', self::TYPES, true ) ? self::prepared( $field ) : null;
	}

	/**
	 * A field of a new object after `acf/prepare_field`; a value the callbacks set becomes its default.
	 *
	 * @param array<string,mixed> $field Field.
	 * @return array<string,mixed>|null Null when hidden or disabled.
	 */
	private static function prepared( array $field ): ?array {
		$field = FieldHooks::prepare( $field, $field['default_value'] ?? '' );
		if ( false === $field || FieldHooks::isDisabled( $field ) ) {
			return null;
		}
		$field['default_value'] = $field['value'];
		unset( $field['value'] );
		return $field;
	}

	/**
	 * Markup of one field.
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Value shown.
	 * @param string              $error Error message.
	 * @return string
	 */
	public function fieldHtml( array $field, mixed $value, string $error = '' ): string {
		return $this->renderField( $field, $value, $error );
	}

	/**
	 * Clean a submitted value by field type.
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Raw value.
	 * @return mixed
	 */
	public function cleanValue( array $field, mixed $value ): mixed {
		return $this->clean( $field, $value, true );
	}

	/**
	 * Check a cleaned value (required, type limits).
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Cleaned value.
	 * @return string|null Message, or null when valid.
	 */
	public function checkValue( array $field, mixed $value ): ?string {
		return $this->validate( $field, $value );
	}

	/**
	 * Echo the form (`acf_form()`).
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return void
	 */
	public function render( array $args ): void {
		$this->head();
		$args  = self::args( $args );
		$guest = ! is_user_logged_in();
		if ( $guest && ( ! self::guestsAllowed() || 'new_post' !== $args['post_id'] ) ) {
			return;
		}
		$post_id = $args['post_id'];
		$new_raw = '';
		if ( 'new_post' === $post_id && $guest ) {
			// No write on a visitor's page view: the arguments travel in the form, signed.
			$new_raw = (string) wp_json_encode( self::newPostFields( is_array( $args['new_post'] ) ? $args['new_post'] : array() ) );
		} elseif ( 'new_post' === $post_id ) {
			$hash    = wp_generate_password( 12, false );
			$new     = is_array( $args['new_post'] ) ? $args['new_post'] : array();
			$post_id = 'new_post:' . $hash;
			set_transient( 'nfields_form_' . get_current_user_id() . '_' . $hash, self::newPostFields( $new ), HOUR_IN_SECONDS );
		}
		$post_id = (string) $post_id;
		$target  = self::target( $post_id );
		if ( null === $target || ( ! $guest && ! self::canEdit( $target ) ) ) {
			return;
		}
		$fields = $this->fieldsFor( $args, $target );
		$values = array();
		foreach ( $fields as $key => $field ) {
			$field = FieldHooks::prepare( $field, array_key_exists( $key, $this->submitted ) ? $this->submitted[ $key ] : $this->current( $field, $target ) );
			if ( false === $field ) {
				unset( $fields[ $key ] );
				continue;
			}
			$fields[ $key ] = $field;
			$values[ $key ] = $field['value'];
		}
		// Browsers don't send disabled inputs: the signed list leaves them out, so their values stay as they are.
		$keys  = array_keys( array_filter( $fields, static fn( array $field ): bool => ! FieldHooks::isDisabled( $field ) ) );
		$list  = implode( ',', $keys );
		$id    = sanitize_html_class( (string) $args['id'] );
		$attrs = '';
		foreach ( (array) $args['form_attributes'] as $name => $value ) {
			$attrs .= ' ' . esc_attr( sanitize_key( (string) $name ) ) . '="' . esc_attr( (string) $value ) . '"';
		}
		$updated = $this->saved || ( isset( $_GET['updated'] ) && 'true' === $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $updated && '' !== (string) $args['updated_message'] ) {
			echo wp_kses_post( sprintf( (string) $args['html_updated_message'], (string) $args['updated_message'] ) );
		}
		if ( array() !== $this->errors ) {
			echo '<div class="acf-error-message" role="alert"><ul>';
			foreach ( $this->errors as $key => $message ) {
				$label = isset( $fields[ $key ] ) ? (string) ( $fields[ $key ]['label'] ?? '' ) : '';
				echo '<li>' . esc_html( '' !== $label ? $label . ': ' . $message : $message ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( $args['form'] ) {
			echo '<form id="' . esc_attr( $id ) . '" class="acf-form" method="post"' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			wp_nonce_field( self::nonceAction( $post_id ), '_acf_nonce' );
			echo '<input type="hidden" name="_acf_post_id" value="' . esc_attr( $post_id ) . '" />';
			echo '<input type="hidden" name="_acf_fields" value="' . esc_attr( $list ) . '" />';
			$return = wp_specialchars_decode( (string) $args['return'], ENT_QUOTES ); // As the browser sends it back: esc_attr() leaves entities alone.
			echo '<input type="hidden" name="_acf_sig" value="' . esc_attr( self::signForm( $post_id, $list, $return, (bool) $args['kses'] ) ) . '" />';
			if ( $guest ) {
				echo '<input type="hidden" name="_acf_new" value="' . esc_attr( $new_raw ) . '" />';
				echo '<input type="hidden" name="_acf_new_sig" value="' . esc_attr( self::sign( 'new_post', 'new:' . $new_raw ) ) . '" />';
			}
			echo '<input type="hidden" name="_acf_meta[return]" value="' . esc_attr( $return ) . '" />';
			echo '<input type="hidden" name="_acf_meta[kses]" value="' . esc_attr( $args['kses'] ? '1' : '' ) . '" />';
		}
		echo wp_kses_post( (string) $args['html_before_fields'] );
		echo '<div class="acf-fields acf-form-fields -' . esc_attr( sanitize_html_class( (string) $args['label_placement'] ) ) . '">';
		foreach ( $fields as $key => $field ) {
			echo $this->renderField( $field, $values[ $key ], $this->errors[ $key ] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in renderField().
		}
		echo '</div>';
		echo wp_kses_post( (string) $args['html_after_fields'] );
		if ( $args['form'] ) {
			echo '<div class="acf-form-submit">';
			$allowed = array(
				'input'  => array(
					'type'  => true,
					'class' => true,
					'value' => true,
				),
				'button' => array(
					'type'  => true,
					'class' => true,
				),
			);
			echo wp_kses( sprintf( (string) $args['html_submit_button'], esc_attr( (string) $args['submit_value'] ) ), $allowed );
			echo wp_kses_post( (string) $args['html_submit_spinner'] );
			echo '</div></form>';
		}
	}

	/**
	 * The `new_post` arguments kept for the submission: only post type, status and author-safe values.
	 *
	 * @param array<string,mixed> $fields Caller's `new_post` array.
	 * @return array<string,mixed>
	 */
	private static function newPostFields( array $fields ): array {
		$out = array();
		foreach ( array( 'post_type', 'post_status', 'post_title', 'post_content', 'post_parent' ) as $key ) {
			if ( isset( $fields[ $key ] ) ) {
				$out[ $key ] = is_int( $fields[ $key ] ) ? $fields[ $key ] : (string) $fields[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Fields the form shows: the `fields` argument (keys or names), or the fields of the `field_groups` argument, or
	 * of the collections that match the object. Only types the form can render are kept.
	 *
	 * @param array<string,mixed> $args   Form arguments.
	 * @param array<string,mixed> $target Resolved target.
	 * @return array<string,array<string,mixed>>
	 */
	private function fieldsFor( array $args, array $target ): array {
		$out = array();
		if ( is_array( $args['fields'] ) && array() !== $args['fields'] ) {
			foreach ( $args['fields'] as $selector ) {
				$field = $this->registry->loaded( (string) $selector );
				if ( is_array( $field ) ) {
					$out[ (string) $field['key'] ] = $field;
				}
			}
		} else {
			$groups = array();
			if ( is_array( $args['field_groups'] ) && array() !== $args['field_groups'] ) {
				foreach ( $args['field_groups'] as $key ) {
					$group = $this->registry->group( (string) $key );
					if ( is_array( $group ) ) {
						$groups[] = $group;
					}
				}
			} else {
				$groups = $this->registry->groups( self::screen( $target ) );
			}
			foreach ( $groups as $group ) {
				if ( isset( $group['active'] ) && ! $group['active'] ) {
					continue;
				}
				foreach ( $this->registry->loadedFields( (string) $group['key'] ) as $field ) {
					$out[ (string) $field['key'] ] = $field;
				}
			}
		}
		return array_filter( $out, static fn( array $field ): bool => in_array( $field['type'] ?? '', self::TYPES, true ) );
	}

	/**
	 * Screen params used to find the collections for an object.
	 *
	 * @param array<string,mixed> $target Resolved target.
	 * @return array<string,mixed>
	 */
	private static function screen( array $target ): array {
		switch ( $target['type'] ) {
			case 'post':
				$post = get_post( (int) $target['id'] );
				return $post instanceof \WP_Post ? array(
					'post_type'   => $post->post_type,
					'post'        => (string) $post->ID,
					'post_status' => $post->post_status,
				) : array( 'post_type' => 'post' );
			case 'new_post':
				return array( 'post_type' => 'post' );
			case 'term':
				$term = get_term( (int) $target['id'] );
				return array( 'taxonomy' => $term instanceof \WP_Term ? $term->taxonomy : 'category' );
			case 'user':
				$user = get_userdata( (int) $target['id'] );
				return array(
					'user_form' => 'edit',
					'user_role' => $user instanceof \WP_User ? (string) ( $user->roles[0] ?? '' ) : '',
				);
			default:
				return array( 'options_page' => (string) $target['id'] );
		}
	}

	/**
	 * Stored value of a field for the object (unformatted).
	 *
	 * @param array<string,mixed> $field  Field.
	 * @param array<string,mixed> $target Target.
	 * @return mixed
	 */
	private function current( array $field, array $target ): mixed {
		if ( 'new_post' === $target['type'] ) {
			return $field['default_value'] ?? '';
		}
		$value = get_field( (string) $field['key'], self::acfId( $target ), false );
		return ( null === $value || ( false === $value && 'true_false' !== $field['type'] ) ) ? ( $field['default_value'] ?? '' ) : $value;
	}

	/**
	 * Resolve a submitted object ID.
	 *
	 * @param string $post_id `123`, `post_123`, `term_5`, `user_2`, `options`, `option`, or `new_post:<hash>`.
	 * @return array{type:string,id:int|string}|null
	 */
	private static function target( string $post_id ): ?array {
		if ( str_starts_with( $post_id, 'new_post' ) ) {
			return array(
				'type' => 'new_post',
				'id'   => 0,
			);
		}
		if ( 'options' === $post_id || 'option' === $post_id ) {
			return array(
				'type' => 'options',
				'id'   => 'options',
			);
		}
		if ( preg_match( '/^(?:(post|term|user)_)?(\d+)$/', $post_id, $m ) ) {
			$type = '' === $m[1] ? 'post' : $m[1];
			$num  = (int) $m[2];
			$ok   = match ( $type ) {
				'post' => get_post( $num ) instanceof \WP_Post,
				'term' => get_term( $num ) instanceof \WP_Term,
				default => get_userdata( $num ) instanceof \WP_User,
			};
			return $ok && $num > 0 ? array(
				'type' => $type,
				'id'   => $num,
			) : null;
		}
		return null;
	}

	/**
	 * Capability check for the object.
	 *
	 * @param array<string,mixed> $target Target.
	 * @return bool
	 */
	private static function canEdit( array $target ): bool {
		switch ( $target['type'] ) {
			case 'post':
				return current_user_can( 'edit_post', (int) $target['id'] );
			case 'new_post':
				return current_user_can( 'edit_posts' );
			case 'term':
				return current_user_can( 'edit_term', (int) $target['id'] );
			case 'user':
				return current_user_can( 'edit_user', (int) $target['id'] );
			default:
				return current_user_can( 'manage_options' );
		}
	}

	/**
	 * ACF-style object ID for `get_field()`.
	 *
	 * @param array<string,mixed> $target Target.
	 * @return int|string
	 */
	private static function acfId( array $target ): int|string {
		return match ( $target['type'] ) {
			'post'    => (int) $target['id'],
			'term'    => 'term_' . $target['id'],
			'user'    => 'user_' . $target['id'],
			default   => (string) $target['id'],
		};
	}

	/**
	 * Nonce action for an object.
	 *
	 * @param string $post_id Submitted ID.
	 * @return string
	 */
	private static function nonceAction( string $post_id ): string {
		return 'nfields_acf_form_' . $post_id;
	}

	/**
	 * Signature binding the field list and the form's own settings to the object and the user.
	 *
	 * @param string $post_id  Submitted ID.
	 * @param string $fields   Comma separated field keys.
	 * @param string $redirect Where the form goes after a save.
	 * @param bool   $kses     Whether the form strips markup for everyone.
	 * @return string
	 */
	private static function signForm( string $post_id, string $fields, string $redirect, bool $kses ): string {
		return self::sign( $post_id, 'form:' . wp_json_encode( array( $fields, $redirect, $kses ) ) );
	}

	/**
	 * Signature of a value of the form, for the object and the user.
	 *
	 * @param string $post_id Submitted ID.
	 * @param string $value   Signed value, starting with its kind.
	 * @return string
	 */
	private static function sign( string $post_id, string $value ): string {
		return wp_hash( 'nfields_acf_form|' . get_current_user_id() . '|' . $post_id . '|' . $value );
	}

	/**
	 * URL of the current request.
	 *
	 * @return string
	 */
	private static function currentUrl(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		return home_url( $uri );
	}

	/**
	 * Sanitize a submitted value by field type.
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Raw value.
	 * @param bool                $kses  Whether to strip markup the user may not save.
	 * @return mixed
	 */
	private function clean( array $field, mixed $value, bool $kses ): mixed {
		$type    = (string) $field['type'];
		$choices = is_array( $field['choices'] ?? null ) ? array_map( 'strval', array_keys( $field['choices'] ) ) : array();
		switch ( $type ) {
			case 'true_false':
				return empty( $value ) ? 0 : 1;
			case 'checkbox':
				$list = is_array( $value ) ? $value : array();
				return array_values( array_filter( array_map( 'strval', $list ), static fn( string $v ): bool => in_array( $v, $choices, true ) ) );
			case 'select':
			case 'radio':
			case 'button_group':
				if ( is_array( $value ) ) {
					return array_values( array_filter( array_map( 'strval', $value ), static fn( string $v ): bool => in_array( $v, $choices, true ) ) );
				}
				return in_array( (string) $value, $choices, true ) ? (string) $value : '';
			case 'url':
				return esc_url_raw( (string) $value );
			case 'email':
				$email = is_scalar( $value ) ? trim( (string) $value ) : '';
				return is_email( $email ) ? sanitize_email( $email ) : sanitize_text_field( $email );
			case 'textarea':
				$text = is_scalar( $value ) ? (string) $value : '';
				return ( $kses || ! current_user_can( 'unfiltered_html' ) ) ? wp_kses_post( $text ) : $text;
			case 'number':
			case 'range':
				return is_scalar( $value ) ? trim( (string) $value ) : '';
			default:
				$text = is_scalar( $value ) ? (string) $value : '';
				return ( $kses || ! current_user_can( 'unfiltered_html' ) ) ? wp_kses_post( $text ) : $text;
		}
	}

	/**
	 * Required rule, number limits, `acf/validate_value`.
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Cleaned value.
	 * @return string|null Error message, or null when valid.
	 */
	private function validate( array $field, mixed $value ): ?string {
		if ( ! empty( $field['required'] ) && ( null === $value || '' === $value || array() === $value || ( 'true_false' === $field['type'] && 0 === $value ) ) ) {
			/* translators: %s: field label. */
			return sprintf( __( '%s value is required', 'normalized-fields' ), (string) ( $field['label'] ?? $field['name'] ) );
		}
		if ( 'email' === $field['type'] && '' !== $value && ! is_email( (string) $value ) ) {
			return __( 'Value must be a valid email address', 'normalized-fields' );
		}
		$number = NumberLimits::error( $field, $value );
		if ( null !== $number ) {
			return $number;
		}
		$input = 'acf[' . (string) $field['key'] . ']';
		$valid = true;
		foreach ( array( 'acf/validate_value', 'acf/validate_value/type=' . (string) $field['type'], 'acf/validate_value/key=' . (string) $field['key'], 'acf/validate_value/name=' . (string) $field['name'] ) as $hook ) {
			$valid = apply_filters( $hook, $valid, $value, $field, $input ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
		}
		if ( true === $valid ) {
			return null;
		}
		return is_string( $valid ) && '' !== $valid ? wp_strip_all_tags( $valid ) : __( 'Invalid value.', 'normalized-fields' );
	}

	/**
	 * HTML of one field wrapper, label and input.
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Value.
	 * @param string              $error Error message, if any.
	 * @return string Escaped HTML.
	 */
	private function renderField( array $field, mixed $value, string $error ): string {
		$key   = (string) $field['key'];
		$name  = 'acf[' . $key . ']';
		$dom   = 'acf-' . sanitize_html_class( $key );
		$label = esc_html( (string) ( $field['label'] ?? $field['name'] ) );
		$req   = ! empty( $field['required'] ) ? ' <span class="acf-required" aria-hidden="true">*</span>' : '';
		$instr = '' !== (string) ( $field['instructions'] ?? '' ) ? '<p class="description" id="' . esc_attr( $dom ) . '-desc">' . wp_kses_post( (string) $field['instructions'] ) . '</p>' : '';
		$wrap  = isset( $field['wrapper'] ) && is_array( $field['wrapper'] ) ? $field['wrapper'] : array();
		$class = 'acf-field acf-field-' . sanitize_html_class( (string) $field['type'] ) . ( '' !== $error ? ' acf-error' : '' ) . ( '' !== (string) ( $wrap['class'] ?? '' ) ? ' ' . esc_attr( implode( ' ', array_map( 'sanitize_html_class', explode( ' ', (string) $wrap['class'] ) ) ) ) : '' );
		$desc  = '' !== $instr ? $dom . '-desc' : '';
		$input = $this->renderInput( $field, $value, $name, $dom, $desc, '' !== $error );
		$group = in_array( $field['type'], array( 'radio', 'checkbox', 'button_group' ), true );
		$head  = $group ? '<span class="acf-label" id="' . esc_attr( $dom ) . '-label">' . $label . $req . '</span>' : '<label for="' . esc_attr( $dom ) . '">' . $label . $req . '</label>';
		return '<div class="' . $class . '" data-key="' . esc_attr( $key ) . '" data-name="' . esc_attr( (string) $field['name'] ) . '">' . $head . $instr . $input . ( '' !== $error ? '<p class="acf-error-text">' . esc_html( $error ) . '</p>' : '' ) . '</div>';
	}

	/**
	 * HTML of one input.
	 *
	 * @param array<string,mixed> $field   Field.
	 * @param mixed               $value   Value.
	 * @param string              $name    Input name.
	 * @param string              $dom     DOM id.
	 * @param string              $desc    Id of the instructions element.
	 * @param bool                $invalid Whether the field has an error.
	 * @return string Escaped HTML.
	 */
	private function renderInput( array $field, mixed $value, string $name, string $dom, string $desc, bool $invalid ): string {
		$type    = (string) $field['type'];
		$common  = ' id="' . esc_attr( $dom ) . '"' . ( ! empty( $field['required'] ) ? ' required aria-required="true"' : '' ) . ( '' !== $desc ? ' aria-describedby="' . esc_attr( $desc ) . '"' : '' ) . ( $invalid ? ' aria-invalid="true"' : '' ) . ( FieldHooks::isDisabled( $field ) ? ' disabled' : '' ) . ( ! empty( $field['readonly'] ) && in_array( $type, array( 'textarea', 'number', 'email', 'url', 'password', 'text' ), true ) ? ' readonly' : '' );
		$off     = array_map( 'strval', is_array( $field['disabled'] ?? null ) ? $field['disabled'] : array() );
		$choices = is_array( $field['choices'] ?? null ) ? $field['choices'] : array();
		$scalar  = is_scalar( $value ) ? (string) $value : '';
		switch ( $type ) {
			case 'textarea':
				$rows = (int) ( $field['rows'] ?? 0 );
				return '<textarea name="' . esc_attr( $name ) . '"' . $common . ( $rows > 0 ? ' rows="' . $rows . '"' : '' ) . '>' . esc_textarea( $scalar ) . '</textarea>';
			case 'number':
			case 'range':
				$attrs = '';
				foreach ( array( 'min', 'max', 'step' ) as $attr ) {
					if ( isset( $field[ $attr ] ) && is_numeric( $field[ $attr ] ) ) {
						$attrs .= ' ' . $attr . '="' . esc_attr( (string) $field[ $attr ] ) . '"';
					}
				}
				return '<input type="' . ( 'range' === $type ? 'range' : 'number' ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $scalar ) . '"' . $common . $attrs . ' />';
			case 'email':
			case 'url':
			case 'password':
			case 'text':
				$ph = '' !== (string) ( $field['placeholder'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : '';
				$ml = (int) ( $field['maxlength'] ?? 0 );
				return '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( 'password' === $type ? '' : $scalar ) . '"' . $common . $ph . ( $ml > 0 ? ' maxlength="' . $ml . '"' : '' ) . ' />';
			case 'true_false':
				$message = '' !== (string) ( $field['message'] ?? '' ) ? ' ' . wp_kses_post( (string) $field['message'] ) : '';
				return '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" /><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . $common . checked( ! empty( $value ), true, false ) . ' />' . $message . '</label>';
			case 'select':
				$multiple = ! empty( $field['multiple'] );
				$chosen   = array_map( 'strval', (array) $value );
				$html     = '<select name="' . esc_attr( $name . ( $multiple ? '[]' : '' ) ) . '"' . $common . ( $multiple ? ' multiple' : '' ) . '>';
				if ( ! $multiple && ! empty( $field['allow_null'] ) ) {
					$html .= '<option value="">' . esc_html__( '- Select -', 'normalized-fields' ) . '</option>';
				}
				foreach ( $choices as $val => $text ) {
					$html .= '<option value="' . esc_attr( (string) $val ) . '"' . selected( in_array( (string) $val, $chosen, true ), true, false ) . ( in_array( (string) $val, $off, true ) ? ' disabled' : '' ) . '>' . esc_html( (string) $text ) . '</option>';
				}
				return $html . '</select>';
			default: // Radio, checkbox, button group.
				$multi  = 'checkbox' === $type;
				$chosen = array_map( 'strval', (array) $value );
				$html   = '<div role="' . ( $multi ? 'group' : 'radiogroup' ) . '" aria-labelledby="' . esc_attr( $dom ) . '-label"' . ( '' !== $desc ? ' aria-describedby="' . esc_attr( $desc ) . '"' : '' ) . ' id="' . esc_attr( $dom ) . '">';
				if ( $multi ) {
					$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="" />';
				}
				$i = 0;
				foreach ( $choices as $val => $text ) {
					$html .= '<label><input type="' . ( $multi ? 'checkbox' : 'radio' ) . '" name="' . esc_attr( $name . ( $multi ? '[]' : '' ) ) . '" value="' . esc_attr( (string) $val ) . '"' . checked( in_array( (string) $val, $chosen, true ), true, false ) . ( ! $multi && 0 === $i && ! empty( $field['required'] ) ? ' required' : '' ) . ( FieldHooks::isDisabled( $field ) || in_array( (string) $val, $off, true ) ? ' disabled' : '' ) . ' /> ' . esc_html( (string) $text ) . '</label> ';
					++$i;
				}
				return $html . '</div>';
		}
	}
}
