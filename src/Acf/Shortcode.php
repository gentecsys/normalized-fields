<?php
/**
 * The `[acf]` shortcode, standalone mode only.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

/**
 * `[acf field="name" post_id="123" format_value="true"]`: prints one field, HTML-escaped.
 */
final class Shortcode {

	/**
	 * Build the shortcode.
	 *
	 * @param Reader   $reader   Reader.
	 * @param Settings $settings Settings, for `enable_shortcode`.
	 */
	public function __construct( private Reader $reader, private Settings $settings ) {}

	/**
	 * Add the shortcode; the `enable_shortcode` setting is read when it renders.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'acf', array( $this, 'render' ) );
	}

	/**
	 * Shortcode output.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public function render( mixed $atts ): string {
		if ( ! $this->settings->get( 'enable_shortcode' ) ) {
			return '';
		}
		$atts = shortcode_atts(
			array(
				'field'        => '',
				'post_id'      => false,
				'format_value' => true,
			),
			is_array( $atts ) ? $atts : array(),
			'acf'
		);
		if ( '' === $atts['field'] ) {
			return '';
		}
		$post_id = $atts['post_id'] ? $atts['post_id'] : false;
		$info    = PostId::info( PostId::valid( $post_id ) );
		if ( 'post' === $info['type'] ) {
			$status = get_post_status( (int) $info['id'] );
			if ( 'publish' !== $status && ! current_user_can( 'read_post', (int) $info['id'] ) ) {
				return '';
			}
		}
		$format = filter_var( $atts['format_value'], FILTER_VALIDATE_BOOLEAN );
		$value  = $this->reader->getField( sanitize_text_field( (string) $atts['field'] ), $post_id, $format, true );
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( $value, 'is_scalar' ) );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}
}
