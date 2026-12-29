<?php
/**
 * One corpus for the scenario matrix: the same posts, values and reads in every fixture (native, bridge).
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfMeta;
use NFields\Plugin;
use NFields\Storage\ObjectType;
use NFields\Storage\Status;

final class ScenarioCorpus {

	/** Fields compared, by name. */
	public const FIELDS = array( 'venue', 'capacity', 'categories' );

	/** Series sub-fields compared. */
	public const SUBS = array( 'date', 'time', 'room' );

	/** Number of posts in the corpus. */
	public const POSTS = 3;

	/**
	 * Values written for post number $n.
	 *
	 * @param int $n Post number, 0-based.
	 * @return array<string,mixed>
	 */
	public static function values( int $n ): array {
		return array(
			'venue'      => "Venue {$n} Cafe",
			'capacity'   => 300 + $n,
			'categories' => array( 'music', 'film' ),
			'sessions'   => array(
				array(
					'date' => '20261224',
					'time' => '18:30:00',
					'room' => 'A',
				),
				array(
					'date' => '20261225',
					'time' => '20:00:00',
					'room' => 'B',
				),
			),
		);
	}

	/**
	 * Write the corpus values of post number $n through update_field().
	 *
	 * @param int $id Post ID.
	 * @param int $n  Post number.
	 * @return void
	 */
	public static function write( int $id, int $n ): void {
		foreach ( self::values( $n ) as $name => $value ) {
			update_field( AcfMeta::key( $name ), $value, $id );
		}
		wp_cache_flush();
	}

	/**
	 * What a theme reads for one post: raw get_field() values and the have_rows() loop.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	public static function read( int $id ): array {
		wp_cache_flush();
		$out = array();
		foreach ( self::FIELDS as $name ) {
			$out[ $name ] = get_field( $name, $id, false );
		}
		$rows = array();
		if ( have_rows( 'sessions', $id ) ) {
			while ( have_rows( 'sessions', $id ) ) {
				the_row();
				$row = array();
				foreach ( self::SUBS as $sub ) {
					$row[ $sub ] = get_sub_field( $sub, false );
				}
				$rows[] = $row;
			}
		}
		$out['sessions'] = $rows;
		return $out;
	}

	/**
	 * The result every fixture must give for post number $n.
	 *
	 * @param int $n Post number.
	 * @return array<string,mixed>
	 */
	public static function expected( int $n ): array {
		$values = self::values( $n );
		return array(
			'venue'      => $values['venue'],
			'capacity'   => $values['capacity'],
			'categories' => $values['categories'],
			'sessions'   => $values['sessions'],
		);
	}

	/**
	 * Run the corpus queries through nfields_query() and return IDs, order and totals, restricted to the corpus posts.
	 *
	 * @param int[] $ids Corpus post IDs, in post-number order.
	 * @return array<string,mixed>
	 */
	public static function query_results( array $ids ): array {
		self::prepare_pivot( $ids );
		$post_type = \NFields\Bench\Dataset::POST_TYPE;
		$keep      = static fn( array $found ): array => array_values( array_map( 'intval', array_intersect( $found, $ids ) ) );
		return array(
			'order_desc' => $keep( nfields_query( $post_type )->orderBy( 'capacity', 'DESC' )->limit( 100000 )->ids() ),
			'order_asc'  => $keep( nfields_query( $post_type )->orderBy( 'capacity', 'ASC' )->limit( 100000 )->ids() ),
			'between'    => $keep( nfields_query( $post_type )->whereBetween( 'capacity', array( 301, 302 ) )->orderBy( 'capacity', 'ASC' )->ids() ),
			'equals'     => $keep( nfields_query( $post_type )->where( 'capacity', '=', 300 )->ids() ),
			'venue'      => $keep( nfields_query( $post_type )->where( 'venue', '=', 'Venue 1 Cafe' )->ids() ),
			'total'      => nfields_query( $post_type )->whereBetween( 'capacity', array( 300, 302 ) )->count() >= count( $ids ),
		);
	}

	/**
	 * Slot capacity and venue in the post type's pivot set and sync the corpus posts into it (idempotent).
	 *
	 * @param int[] $ids Corpus post IDs.
	 * @return void
	 */
	private static function prepare_pivot( array $ids ): void {
		$pivot = new \NFields\Pivot\Pivot( Plugin::db(), Plugin::fields(), Plugin::store() );
		$set   = $pivot->setId( ObjectType::Post, \NFields\Bench\Dataset::POST_TYPE );
		$pivot->assignSlot( $set, AcfMeta::key( 'capacity' ), 'n1' );
		$pivot->assignSlot( $set, AcfMeta::key( 'venue' ), 's1' );
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$pivot->sync(
				$set,
				$id,
				array(
					'status'     => Status::fromName( $post->post_status )->value,
					'author_id'  => (int) $post->post_author,
					'parent_id'  => (int) $post->post_parent,
					'published'  => $post->post_date,
					'modified'   => $post->post_modified,
					'menu_order' => (int) $post->menu_order,
				)
			);
		}
		// Slots registered by the collection may still be pending a rebuild; the posts above are synced.
		$pivot->clearPending( $set );
		wp_cache_flush();
	}

	/**
	 * What nfields_query() must return for the corpus posts, given their IDs in post-number order.
	 *
	 * @param int[] $ids Corpus post IDs.
	 * @return array<string,mixed>
	 */
	public static function expected_query_results( array $ids ): array {
		return array(
			'order_desc' => array( $ids[2], $ids[1], $ids[0] ),
			'order_asc'  => array( $ids[0], $ids[1], $ids[2] ),
			'between'    => array( $ids[1], $ids[2] ),
			'equals'     => array( $ids[0] ),
			'venue'      => array( $ids[1] ),
			'total'      => true,
		);
	}

	/**
	 * Corpus meta keys that a bulk wp_postmeta cache load brings in for the posts.
	 *
	 * @param int[] $ids Post IDs.
	 * @return string[]
	 */
	public static function bulk_loaded_keys( array $ids ): array {
		wp_cache_flush();
		update_meta_cache( 'post', $ids );
		$found = array();
		foreach ( $ids as $id ) {
			$cached = wp_cache_get( $id, 'post_meta' );
			foreach ( is_array( $cached ) ? array_keys( $cached ) : array() as $key ) {
				$plain = ltrim( (string) $key, '_' );
				foreach ( self::names() as $name ) {
					if ( $plain === $name || str_starts_with( $plain, $name . '_' ) ) {
						$found[] = (string) $key;
					}
				}
			}
		}
		return $found;
	}

	/**
	 * Meta keys of the corpus fields in wp_postmeta: names, `_` references and Series row keys.
	 *
	 * @return string[] Plain names (for LIKE patterns, with row keys covered by the prefix).
	 */
	public static function names(): array {
		return array_merge( self::FIELDS, array( 'sessions' ) );
	}

	/**
	 * Count wp_postmeta rows of the corpus fields on the given posts.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int
	 */
	public static function postmeta_rows( array $ids ): int {
		global $wpdb;
		if ( array() === $ids ) {
			return 0;
		}
		$list  = implode( ',', array_map( 'intval', $ids ) );
		$count = 0;
		foreach ( self::names() as $name ) {
			$like   = $wpdb->esc_like( $name );
			$count += (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id IN ({$list}) AND ( meta_key = %s OR meta_key = %s OR meta_key LIKE %s OR meta_key LIKE %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$name,
					'_' . $name,
					$like . '\_%',
					'\_' . $like . '\_%'
				)
			);
		}
		return $count;
	}
}
