<?php
/**
 * Raw ACF meta helpers (`acf_get_metadata()`, `acf_update_metadata()`, `acf_delete_metadata()`).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

/**
 * Reads and writes the core meta or option behind a `$post_id`; this is the core meta API, not NF storage.
 */
final class Metadata {

	/**
	 * Build the helper.
	 *
	 * @param Settings $settings Settings, for `autoload`.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Raw value, or null when it does not exist.
	 *
	 * @param mixed  $post_id ACF post ID.
	 * @param string $name    Meta name.
	 * @param bool   $hidden  Read the hidden reference (`_name`).
	 * @return mixed
	 */
	public function get( mixed $post_id, string $name, bool $hidden = false ): mixed {
		$info = PostId::info( $post_id );
		$name = ( $hidden ? '_' : '' ) . $name;
		if ( 'option' === $info['type'] ) {
			$option = $info['id'] . '_' . $name;
			return $this->optionExists( $option ) ? get_option( $option ) : null;
		}
		if ( ! metadata_exists( $info['type'], (int) $info['id'], $name ) ) {
			return null;
		}
		return get_metadata( $info['type'], (int) $info['id'], $name, true );
	}

	/**
	 * Write a raw value.
	 *
	 * @param mixed  $post_id ACF post ID.
	 * @param string $name    Meta name.
	 * @param mixed  $value   Value.
	 * @param bool   $hidden  Write the hidden reference (`_name`).
	 * @return int|bool
	 */
	public function update( mixed $post_id, string $name, mixed $value, bool $hidden = false ): int|bool {
		$info = PostId::info( $post_id );
		$name = ( $hidden ? '_' : '' ) . $name;
		if ( 'option' === $info['type'] ) {
			return update_option( $info['id'] . '_' . $name, $value, (bool) $this->settings->get( 'autoload' ) );
		}
		return update_metadata( $info['type'], (int) $info['id'], $name, $value );
	}

	/**
	 * Delete a raw value.
	 *
	 * @param mixed  $post_id ACF post ID.
	 * @param string $name    Meta name.
	 * @param bool   $hidden  Delete the hidden reference (`_name`).
	 * @return bool
	 */
	public function delete( mixed $post_id, string $name, bool $hidden = false ): bool {
		$info = PostId::info( $post_id );
		$name = ( $hidden ? '_' : '' ) . $name;
		if ( 'option' === $info['type'] ) {
			return delete_option( $info['id'] . '_' . $name );
		}
		return delete_metadata( $info['type'], (int) $info['id'], $name );
	}

	/**
	 * Whether an option row exists (get_option() cannot tell false from missing).
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	private function optionExists( string $option ): bool {
		$sentinel = new \stdClass();
		return get_option( $option, $sentinel ) !== $sentinel;
	}
}
