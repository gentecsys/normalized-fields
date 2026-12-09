<?php
/**
 * One corpus for the scenario matrix: the same posts, values and reads in every fixture (native, bridge).
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NF\Tests\Differential;

use NF\Bench\AcfMeta;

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
