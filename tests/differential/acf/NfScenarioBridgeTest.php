<?php
/**
 * Scenario matrix, bridge fixture: real ACF active long term, the bench collection owned by NF (read-NF stage) and one
 * ACF-only collection beside it. The corpus must read the same, NF-owned keys must never be read from wp_postmeta, and
 * the ACF-only collection must keep using wp_postmeta.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Acf\MetaInterceptor;
use NFields\Core\Ownership;
use NFields\Core\Stage;
use NFields\Plugin;
use NFields\Storage\ObjectType;
use PHPUnit\Framework\TestCase;

final class NfScenarioBridgeTest extends TestCase {

	/**
	 * Posts under test.
	 *
	 * @var int[]
	 */
	private static array $ids = array();

	public static function setUpBeforeClass(): void {
		Plugin::fields()->flush();
		wp_set_current_user( 1 );
		acf_add_local_field_group(
			array(
				'key'      => 'group_nfmatrix_acfonly',
				'title'    => 'ACF only',
				'fields'   => array(
					array(
						'key'   => 'field_nfmatrix_note',
						'label' => 'Note',
						'name'  => 'matrix_note',
						'type'  => 'text',
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => \NFields\Bench\Dataset::POST_TYPE,
						),
					),
				),
			)
		);
		for ( $n = 0; $n < ScenarioCorpus::POSTS; $n++ ) {
			$id          = (int) wp_insert_post(
				array(
					'post_title'  => "Bridge {$n}",
					'post_type'   => \NFields\Bench\Dataset::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			self::$ids[] = $id;
			ScenarioCorpus::write( $id, $n );
			update_field( 'field_nfmatrix_note', "Note {$n}", $id );
		}
		update_option( Ownership::MODE_OPTION, 'bridge' );
		Plugin::ownership()->setStage( 'group_nfbench_events', Stage::ReadNf );
	}

	public static function tearDownAfterClass(): void {
		Plugin::ownership()->setStage( 'group_nfbench_events', Stage::Shadow );
		delete_option( Ownership::MODE_OPTION );
		delete_option( Ownership::STAGES_OPTION );
		foreach ( self::$ids as $id ) {
			Plugin::store()->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field\\_nfbench\\_%' ) );
		Plugin::fields()->flush();
		wp_cache_flush();
	}

	/**
	 * Remove the NF-owned corpus rows from wp_postmeta, as the switch to read-NF does.
	 *
	 * @return void
	 */
	private function delete_owned_rows(): void {
		global $wpdb;
		foreach ( self::$ids as $id ) {
			foreach ( ScenarioCorpus::names() as $name ) {
				$like = $wpdb->esc_like( $name );
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND ( meta_key = %s OR meta_key = %s OR meta_key LIKE %s OR meta_key LIKE %s )",
						$id,
						$name,
						'_' . $name,
						$like . '\_%',
						'\_' . $like . '\_%'
					)
				);
			}
		}
		wp_cache_flush();
	}

	public function test_nfields_query_corpus_and_bulk_meta_loads(): void {
		$this->delete_owned_rows();
		$this->assertEquals( ScenarioCorpus::expected_query_results( self::$ids ), ScenarioCorpus::query_results( self::$ids ) );
		$this->assertSame( array(), ScenarioCorpus::bulk_loaded_keys( self::$ids ), 'A bulk meta cache load brings in no NF-owned key.' );
	}

	public function test_owned_collection_never_reads_postmeta_and_acf_only_still_does(): void {
		$this->assertTrue( Plugin::ownership()->owns( 'field_nfbench_venue' ), 'The bench collection is NF-owned.' );
		$this->assertFalse( Plugin::ownership()->owns( 'field_nfmatrix_note' ), 'The ACF-only collection is not.' );

		$this->delete_owned_rows();
		$this->assertSame( 0, ScenarioCorpus::postmeta_rows( self::$ids ) );

		$interceptor = new MetaInterceptor( Plugin::store(), Plugin::db(), null, null, Plugin::ownership() );
		$interceptor->register();
		$log = new QueryLog();
		$log->start();
		try {
			foreach ( self::$ids as $n => $id ) {
				$this->assertEquals( ScenarioCorpus::expected( $n ), ScenarioCorpus::read( $id ), "Post {$n}" );
				$this->assertSame( "Note {$n}", get_field( 'matrix_note', $id ), "ACF-only field, post {$n}" );
			}
		} finally {
			$log->stop();
			foreach ( array( 'get', 'add', 'update', 'delete' ) as $op ) {
				remove_filter( "{$op}_post_metadata", array( $interceptor, $op ), 10 );
			}
		}
		$this->assertSame( array(), $log->postmeta_reads_of( ScenarioCorpus::names() ), 'No NF-owned key may be read from wp_postmeta.' );
		$this->assertSame( 0, ScenarioCorpus::postmeta_rows( self::$ids ), 'Reading must not bring NF-owned rows back into wp_postmeta.' );
		$this->assertSame( 'Note 0', get_post_meta( self::$ids[0], 'matrix_note', true ), 'The ACF-only value stays in wp_postmeta.' );
	}
}
