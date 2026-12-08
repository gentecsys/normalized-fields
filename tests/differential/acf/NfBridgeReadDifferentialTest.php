<?php
/**
 * Bridge read path through real ACF: with ACF active and the NF-owned wp_postmeta rows deleted, get_field(),
 * have_rows() and get_post_meta() must return what ACF returned from its own rows. Zero diffs required.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NF\Tests\Differential;

use NF\Acf\MetaInterceptor;
use NF\Bench\AcfMeta;
use NF\Install\Schema;
use NF\Plugin;
use NF\Storage\ObjectType;
use PHPUnit\Framework\TestCase;

final class NfBridgeReadDifferentialTest extends TestCase {

	private const POSTS = 3;

	/** Bench field names read through get_field() and get_post_meta(). */
	private const FIELDS = array( 'venue', 'price', 'capacity', 'event_date', 'featured', 'categories', 'artists', 'sessions' );

	/** Series sub-fields. */
	private const SUBS = array( 'date', 'time', 'room' );

	/**
	 * Posts under test.
	 *
	 * @var int[]
	 */
	private static array $post_ids = array();

	/**
	 * Real posts used as relationship targets.
	 *
	 * @var int[]
	 */
	private static array $artist_ids = array();

	public static function setUpBeforeClass(): void {
		Schema::install();
		wp_set_current_user( 1 );
		// An earlier class deleted the bench rows of nf_fields; drop the field map's memo so the bridge registers them again.
		Plugin::fields()->flush();
		foreach ( array( 'Artist A', 'Artist B', 'Artist C' ) as $title ) {
			self::$artist_ids[] = (int) wp_insert_post(
				array(
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			);
		}
		$a = self::$artist_ids;
		for ( $n = 0; $n < self::POSTS; $n++ ) {
			$id = (int) wp_insert_post(
				array(
					'post_title'  => "Bridge read {$n}",
					'post_status' => 'publish',
				)
			);
			self::$post_ids[] = $id;
			// Written through ACF: the bridge mirrors each value into the NF tables.
			$values = array(
				'venue'      => "Venue {$n} Café <b>x</b>",
				'price'      => 12.5 + $n,
				'capacity'   => 300 + $n,
				'event_date' => '2026122' . $n,
				'featured'   => $n % 2,
				'categories' => array( 'music', 'film' ),
				'artists'    => array( $a[0], $a[1], $a[2] ),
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
			foreach ( $values as $name => $value ) {
				update_field( AcfMeta::key( $name ), $value, $id );
			}
		}
		wp_cache_flush();
	}

	public static function tearDownAfterClass(): void {
		foreach ( self::$post_ids as $id ) {
			Plugin::store()->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		foreach ( self::$artist_ids as $id ) {
			wp_delete_post( $id, true );
		}
		$db = nf_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nf_fields' ) . ' WHERE field_key LIKE ?', array( 'field\\_nfbench\\_%' ) );
		Plugin::fields()->flush();
		wp_cache_flush();
	}

	/**
	 * Everything a theme reads for one post: get_field(), have_rows() loops, raw meta by key and the full meta array.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	private function snapshot( int $id ): array {
		wp_cache_flush();
		$out = array();
		foreach ( self::FIELDS as $name ) {
			$out[ "get_field:{$name}" ]     = get_field( $name, $id );
			$out[ "get_field_raw:{$name}" ] = get_field( $name, $id, false );
			$out[ "meta:{$name}" ]          = get_post_meta( $id, $name, true );
			$out[ "meta_ref:{$name}" ]      = get_post_meta( $id, '_' . $name, true );
			$out[ "meta_list:{$name}" ]     = get_post_meta( $id, $name, false );
		}
		$rows = array();
		if ( have_rows( 'sessions', $id ) ) {
			while ( have_rows( 'sessions', $id ) ) {
				the_row();
				$row = array( 'index' => get_row_index() );
				foreach ( self::SUBS as $sub ) {
					$row[ $sub ] = get_sub_field( $sub );
				}
				$rows[] = $row;
			}
		}
		$out['have_rows:sessions'] = $rows;
		$count                     = (int) get_post_meta( $id, 'sessions', true );
		for ( $i = 0; $i < $count; $i++ ) {
			foreach ( self::SUBS as $sub ) {
				$out[ "meta:sessions_{$i}_{$sub}" ]     = get_post_meta( $id, "sessions_{$i}_{$sub}", true );
				$out[ "meta_ref:sessions_{$i}_{$sub}" ] = get_post_meta( $id, "_sessions_{$i}_{$sub}", true );
			}
		}
		$all             = get_post_meta( $id );
		$out['meta_all'] = array_filter(
			$all,
			static fn( string $k ): bool => (bool) preg_match( '/^_?(' . implode( '|', self::FIELDS ) . ')(_\d+_\w+)?$/', $k ),
			ARRAY_FILTER_USE_KEY
		);
		ksort( $out['meta_all'] );
		return $out;
	}

	/**
	 * Delete the wp_postmeta rows of the bench fields (names, references and Series row keys).
	 *
	 * @param int $id Post ID.
	 * @return int Rows deleted.
	 */
	private function delete_owned_rows( int $id ): int {
		global $wpdb;
		$deleted = 0;
		foreach ( self::FIELDS as $name ) {
			$like     = $wpdb->esc_like( $name ) . '\_%';
			$deleted += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( %s, %s, %s ) OR ( post_id = %d AND ( meta_key LIKE %s OR meta_key LIKE %s ) )",
					$id,
					$name,
					'_' . $name,
					'_' . $name . '_',
					$id,
					$like,
					'\_' . $like
				)
			);
		}
		wp_cache_flush();
		return $deleted;
	}

	public function test_owned_reads_match_acf_without_postmeta_rows(): void {
		$interceptor = new MetaInterceptor( Plugin::store(), Plugin::db(), static fn(): bool => true );
		$baseline    = array();
		foreach ( self::$post_ids as $id ) {
			$baseline[ $id ] = $this->snapshot( $id );
			$this->assertNotEmpty( $baseline[ $id ]['meta:venue'], 'ACF must have written the value.' );
		}

		$deleted = 0;
		foreach ( array_keys( $baseline ) as $id ) {
			$deleted += $this->delete_owned_rows( $id );
		}
		$this->assertGreaterThan( 0, $deleted );
		foreach ( array_keys( $baseline ) as $id ) {
			$this->assertSame( '', get_post_meta( $id, 'venue', true ), 'Without NF the rows are gone.' );
		}

		$interceptor->register();
		try {
			$diffs = array();
			foreach ( $baseline as $id => $expected ) {
				$actual = $this->snapshot( $id );
				foreach ( $expected as $label => $value ) {
					if ( 'meta_all' === $label ) {
						$other = $actual['meta_all'] ?? array();
						foreach ( array_unique( array_merge( array_keys( $value ), array_keys( $other ) ) ) as $k ) {
							if ( ( $value[ $k ] ?? null ) != ( $other[ $k ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons
								$diffs[] = "post {$id} meta_all[{$k}]: ACF " . wp_json_encode( $value[ $k ] ?? null ) . ' vs NF ' . wp_json_encode( $other[ $k ] ?? null );
							}
						}
						continue;
					}
					if ( $value !== ( $actual[ $label ] ?? null ) && $value != ( $actual[ $label ] ?? null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons
						$diffs[] = "post {$id} {$label}: ACF " . wp_json_encode( $value ) . ' vs NF ' . wp_json_encode( $actual[ $label ] ?? null );
					}
				}
			}
		} finally {
			foreach ( array( 'get', 'add', 'update', 'delete' ) as $op ) {
				remove_filter( "{$op}_post_metadata", array( $interceptor, $op ), 10 );
			}
		}
		$note = '';
		if ( array() !== $diffs ) {
			$db   = nf_db();
			$id   = self::$post_ids[0];
			$note = "\nDIAG by name: " . wp_json_encode( $db->select( 'SELECT field_id, field_key, field_name, parent_id, data_table, multi FROM ' . $db->table( 'nf_fields' ) . ' WHERE field_name = ?', array( 'venue' ) ) )
				. "\nDIAG by key: " . wp_json_encode( $db->select( 'SELECT field_id, field_name, parent_id FROM ' . $db->table( 'nf_fields' ) . ' WHERE field_key = ?', array( 'field_nfbench_venue' ) ) )
				. "\nDIAG filter: " . wp_json_encode( has_filter( 'get_post_metadata' ) )
				. "\nDIAG postmeta rows: " . wp_json_encode( get_post_meta( $id ) )
				. "\nDIAG store: " . wp_json_encode( Plugin::store()->get( ObjectType::Post, $id, 'field_nfbench_venue' ) )
				. "\nDIAG current: " . ( \NF\Install\Upgrader::isCurrent() ? 'yes' : 'no' ) . ' ver ' . get_option( \NF\Install\Upgrader::OPTION );
		}
		$this->assertSame( array(), $diffs, implode( "\n", array_slice( $diffs, 0, 8 ) ) . $note );
	}
}
