<?php
/**
 * Bulk fill source backed by WordPress posts and the edit form's validation.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

use NFields\Rest\AdminObjectFormController;

defined( 'ABSPATH' ) || exit;

/**
 * Reads post IDs from core's posts table, fields and validation from the object form, and writes with the same
 * path as the edit form.
 */
final class WpBulkFillSource implements BulkFillSource {

	/**
	 * Constructor.
	 *
	 * @param AdminObjectFormController $form Object form.
	 */
	public function __construct( private readonly AdminObjectFormController $form ) {}

	/**
	 * Post IDs of a type after a given ID.
	 *
	 * @param string $post_type Post type.
	 * @param int    $after     Return only IDs above this.
	 * @param int    $limit     Most IDs to return.
	 * @return int[]
	 */
	public function ids( string $post_type, int $after, int $limit ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('auto-draft','trash') AND ID > %d ORDER BY ID LIMIT %d", $post_type, $after, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Fields that apply to a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,array<string,mixed>>
	 */
	public function fields( int $post_id ): array {
		$target = $this->form->target( 'post', (string) $post_id );
		return null === $target ? array() : $this->form->fieldsOf( $target );
	}

	/**
	 * Stored value of a field.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $field_key Field key.
	 * @return mixed
	 */
	public function read( int $post_id, string $field_key ): mixed {
		return get_field( $field_key, $post_id, false );
	}

	/**
	 * Validate values as the edit form does.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $values  Values by field key.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function check( int $post_id, array $values ): array|\WP_Error {
		$target = $this->form->target( 'post', (string) $post_id );
		return null === $target ? new \WP_Error( 'nfields_ai_no_post', __( 'Post not found.', 'normalized-fields' ) ) : $this->form->check( $target, $values );
	}

	/**
	 * Write values.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $values  Values by field key.
	 * @return void
	 */
	public function write( int $post_id, array $values ): void {
		$this->form->write( $values, $post_id );
	}

	/**
	 * Remove a field's value.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $field_key Field key.
	 * @return void
	 */
	public function clear( int $post_id, string $field_key ): void {
		delete_field( $field_key, $post_id );
	}
}
