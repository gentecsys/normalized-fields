<?php
/**
 * Field data of the ACF block being rendered, served to `get_field()` and its family.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * `acf_setup_meta()` / `acf_reset_meta()`: while a block renders, its saved data (name => value and `_name` => field key)
 * is what `get_field()` reads for the block's own id, and for an empty `$post_id`. Reads with an explicit post id are untouched.
 */
final class BlockData {

	/**
	 * Data by block id.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $meta = array();

	/**
	 * Block ids being rendered, innermost last.
	 *
	 * @var string[]
	 */
	private array $active = array();

	/**
	 * Reader whose value cache is dropped when the data changes.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Constructor.
	 *
	 * @param Reader $reader Template read API.
	 */
	public function __construct( Reader $reader ) {
		$this->reader = $reader;
	}

	/**
	 * Nothing to hook until a block hands over its data: every field read would pay for the filters.
	 *
	 * @return void
	 */
	public function register(): void {}

	/**
	 * Add the read filters.
	 *
	 * @return void
	 */
	private function hook(): void {
		add_filter( 'acf/pre_load_post_id', array( $this, 'currentId' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'acf/pre_load_metadata', array( $this, 'metadata' ), 10, 4 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'acf/pre_load_meta', array( $this, 'all' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Make `$data` the values read for `$id` and, when `$current`, for an empty `$post_id`.
	 *
	 * @param array<string,mixed> $data    Block data.
	 * @param string              $id      Block id.
	 * @param bool                $current Make it the current block.
	 * @return void
	 */
	public function setup( array $data, string $id, bool $current = true ): void {
		$this->hook();
		$this->meta[ $id ] = $data;
		if ( $current ) {
			$this->active[] = $id;
		}
		$this->reader->flush();
	}

	/**
	 * Stop serving `$id`.
	 *
	 * @param string $id Block id.
	 * @return void
	 */
	public function reset( string $id ): void {
		unset( $this->meta[ $id ] );
		$this->active = array_values( array_diff( $this->active, array( $id ) ) );
		$this->reader->flush();
	}

	/**
	 * `acf/pre_load_post_id`: the block being rendered answers an empty `$post_id`.
	 *
	 * @param mixed $pre     Value so far.
	 * @param mixed $post_id Requested id.
	 * @return mixed
	 */
	public function currentId( mixed $pre, mixed $post_id ): mixed {
		if ( null === $pre && ! $post_id && array() !== $this->active ) {
			return end( $this->active );
		}
		return $pre;
	}

	/**
	 * `acf/pre_load_metadata`: one stored value or field key of a block.
	 *
	 * @param mixed $pre     Value so far.
	 * @param mixed $post_id Id.
	 * @param mixed $name    Field name.
	 * @param mixed $hidden  Whether the field key is asked for.
	 * @return mixed
	 */
	public function metadata( mixed $pre, mixed $post_id, mixed $name, mixed $hidden ): mixed {
		if ( null !== $pre || ! is_string( $post_id ) || ! isset( $this->meta[ $post_id ] ) ) {
			return $pre;
		}
		$key = ( $hidden ? '_' : '' ) . (string) $name;
		return $this->meta[ $post_id ][ $key ] ?? '__return_null';
	}

	/**
	 * `acf/pre_load_meta`: every stored value of a block.
	 *
	 * @param mixed $pre     Value so far.
	 * @param mixed $post_id Id.
	 * @return mixed
	 */
	public function all( mixed $pre, mixed $post_id ): mixed {
		if ( null !== $pre || ! is_string( $post_id ) || ! isset( $this->meta[ $post_id ] ) ) {
			return $pre;
		}
		return array() === $this->meta[ $post_id ] ? '__return_null' : $this->meta[ $post_id ];
	}
}
