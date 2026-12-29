<?php
/**
 * Fields on the front-end comment form.
 *
 * @package NF
 */

declare( strict_types=1 );

namespace NFields\Acf;

use NFields\Install\Upgrader;

/**
 * Shows the fields of collections located on comments in the comment form and saves them once WordPress has
 * accepted the comment through `wp-comments-post.php`. Nothing is saved for spam or rejected comments, and
 * rendering the form writes nothing.
 */
final class CommentFields {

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
		add_action( 'comment_form_after_fields', array( $this, 'render' ) );
		add_action( 'comment_form_logged_in_after', array( $this, 'render' ) );
		add_filter( 'preprocess_comment', array( $this, 'validate' ) );
		add_action( 'comment_post', array( $this, 'save' ), 10, 2 );
	}

	/**
	 * Echo the fields and the signed list of their keys.
	 *
	 * @return void
	 */
	public function render(): void {
		$fields = $this->form->fieldsForScreen( array( 'comment' => 'comment' ) );
		if ( array() === $fields ) {
			return;
		}
		$names = implode( ',', array_keys( $fields ) );
		echo '<div class="acf-fields acf-comment-fields">';
		foreach ( $fields as $field ) {
			echo $this->form->fieldHtml( $field, $field['default_value'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Form::renderField().
		}
		echo '</div>';
		echo '<input type="hidden" name="_nfields_comment_fields" value="' . esc_attr( $names ) . '" />';
		echo '<input type="hidden" name="_nfields_comment_sig" value="' . esc_attr( self::sign( $names ) ) . '" />';
	}

	/**
	 * Refuse a comment whose fields fail the checks (required, limits), as core does for a missing name or text.
	 *
	 * @param array<string,mixed> $commentdata Comment data.
	 * @return array<string,mixed>
	 */
	public function validate( array $commentdata ): array {
		if ( ! $this->viaCommentsPost() ) {
			return $commentdata;
		}
		foreach ( $this->submitted() as $key => $value ) {
			$field   = $this->form->formField( $key );
			$message = null === $field ? null : $this->form->checkValue( $field, $value );
			if ( null !== $message ) {
				wp_die(
					esc_html( ( (string) ( $field['label'] ?? '' ) ) . ': ' . $message ),
					esc_html__( 'Comment submission failure', 'normalized-fields' ),
					array(
						'response'  => 200,
						'back_link' => true,
					)
				);
			}
		}
		return $commentdata;
	}

	/**
	 * Save the values for an accepted comment.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param int|string $approved   1, 0 or `spam`.
	 * @return void
	 */
	public function save( $comment_id, $approved ): void {
		if ( 'spam' === $approved || ! $this->viaCommentsPost() ) {
			return;
		}
		$values = $this->submitted();
		if ( array() === $values ) {
			return;
		}
		if ( ! Upgrader::isCurrent() ) {
			Form::flagResync();
			do_action( 'nfields/acf_form/schema_behind', 'comment_' . (int) $comment_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return;
		}
		$id = 'comment_' . (int) $comment_id;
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
	 * Whether this request is a comment submitted through `wp-comments-post.php` (core fires
	 * `pre_comment_on_post` there, before the comment is checked).
	 *
	 * @return bool
	 */
	private function viaCommentsPost(): bool {
		return did_action( 'pre_comment_on_post' ) > 0;
	}

	/**
	 * Cleaned values of the signed field list, by field key.
	 *
	 * @return array<string,mixed>
	 */
	private function submitted(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Core's comment form has no nonce; the field list is signed.
		$names = isset( $_POST['_nfields_comment_fields'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nfields_comment_fields'] ) ) : '';
		$sig   = isset( $_POST['_nfields_comment_sig'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nfields_comment_sig'] ) ) : '';
		$raw   = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned per field type in Form::cleanValue().
		// phpcs:enable
		if ( '' === $names || ! hash_equals( self::sign( $names ), $sig ) ) {
			return array();
		}
		$out = array();
		foreach ( array_filter( explode( ',', $names ) ) as $key ) {
			$field = $this->form->formField( $key );
			if ( null !== $field ) {
				$out[ $key ] = $this->form->cleanValue( $field, $raw[ $key ] ?? null );
			}
		}
		return $out;
	}

	/**
	 * Signature of a field list.
	 *
	 * @param string $names Comma separated field keys.
	 * @return string
	 */
	private static function sign( string $names ): string {
		return wp_hash( 'nfields_comment_fields|' . $names );
	}
}
