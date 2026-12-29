<?php
/**
 * Where a bulk fill reads posts and values from and writes them to.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * The seam between the bulk fill job and the WordPress objects, so the job logic runs without a database.
 */
interface BulkFillSource {

	/**
	 * Post IDs of a type after a given ID, in ID order.
	 *
	 * @param string $post_type Post type.
	 * @param int    $after     Return only IDs above this.
	 * @param int    $limit     Most IDs to return.
	 * @return int[]
	 */
	public function ids( string $post_type, int $after, int $limit ): array;

	/**
	 * Fields that apply to a post, by field key.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,array<string,mixed>>
	 */
	public function fields( int $post_id ): array;

	/**
	 * Stored value of a field, unformatted.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $field_key Field key.
	 * @return mixed
	 */
	public function read( int $post_id, string $field_key ): mixed;

	/**
	 * Validate values as the edit form does.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $values  Values by field key.
	 * @return array<string,mixed>|\WP_Error Values to write.
	 */
	public function check( int $post_id, array $values ): array|\WP_Error;

	/**
	 * Write values through the normal write path.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $values  Values by field key.
	 * @return void
	 */
	public function write( int $post_id, array $values ): void;

	/**
	 * Remove a field's value, as it was before a run wrote one.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $field_key Field key.
	 * @return void
	 */
	public function clear( int $post_id, string $field_key ): void;
}
