<?php
/**
 * Background move or trash of the posts of one post type.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\PostTypes;

use NF\Core\Jobs\JobInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Moves every post of a type (all statuses) to another type, or trashes them, in chunks that survive a killed request.
 * Each step only touches rows that still match, so a restart continues where the last step stopped.
 */
final class PostTypePostsJob implements JobInterface {

	public const MOVE  = 'move';
	public const TRASH = 'trash';

	/**
	 * Posts per step when moving.
	 */
	private const MOVE_CHUNK = 200;

	/**
	 * Posts per step when trashing (each goes through core's trash hooks).
	 */
	private const TRASH_CHUNK = 50;

	/**
	 * Job key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'post_type_posts';
	}

	/**
	 * Initial state.
	 *
	 * @param array<string,mixed> $args `action` (move or trash), `from`, and `to` for a move.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		return array(
			'action' => self::TRASH === ( $args['action'] ?? '' ) ? self::TRASH : self::MOVE,
			'from'   => sanitize_key( (string) ( $args['from'] ?? '' ) ),
			'to'     => sanitize_key( (string) ( $args['to'] ?? '' ) ),
			'count'  => 0,
			'done'   => false,
		);
	}

	/**
	 * One chunk.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		global $wpdb;
		$from  = (string) ( $state['from'] ?? '' );
		$to    = (string) ( $state['to'] ?? '' );
		$trash = self::TRASH === ( $state['action'] ?? '' );
		if ( '' === $from || ( ! $trash && ( '' === $to || $to === $from ) ) ) {
			$state['done'] = true;
			return $state;
		}
		if ( $trash ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash' ORDER BY ID LIMIT %d", $from, self::TRASH_CHUNK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID LIMIT %d", $from, self::MOVE_CHUNK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		if ( array() === $ids ) {
			$state['done'] = true;
			return $state;
		}
		if ( $trash ) {
			foreach ( $ids as $id ) {
				wp_trash_post( $id );
			}
		} else {
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_type = %s WHERE ID IN ({$marks})", array_merge( array( $to ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( $ids as $id ) {
				clean_post_cache( $id );
			}
			/**
			 * Fires after a chunk of posts changed post type.
			 *
			 * @param int[]  $ids  Post IDs.
			 * @param string $from Previous post type.
			 * @param string $to   New post type.
			 */
			do_action( 'nf/post_types/posts_moved', $ids, $from, $to ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		$state['count'] = (int) ( $state['count'] ?? 0 ) + count( $ids );
		return $state;
	}
}
