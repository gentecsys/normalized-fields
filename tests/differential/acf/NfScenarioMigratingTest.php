<?php
/**
 * Scenario matrix, migrating fixture: real ACF active while the bench collection moves through the stages (shadow,
 * verify, read-NF, standalone). The corpus must read the same at every stage; from read-NF on, no corpus key may be
 * read from wp_postmeta.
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

final class NfScenarioMigratingTest extends TestCase {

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

	/**
	 * Every stage gives the corpus result; owned stages read nothing from wp_postmeta.
	 *
	 * @return void
	 */
	public function test_corpus_reads_the_same_at_every_stage(): void {
		$interceptor = new MetaInterceptor( Plugin::store(), Plugin::db(), null, null, Plugin::ownership() );
		$interceptor->register();
		try {
			foreach ( array( Stage::Shadow, Stage::Verify, Stage::ReadNf, Stage::Standalone ) as $stage ) {
				Plugin::ownership()->setStage( 'group_nfbench_events', $stage );
				if ( $stage->ownsValues() ) {
					$this->delete_owned_rows();
					$this->assertSame( 0, ScenarioCorpus::postmeta_rows( self::$ids ), $stage->value );
				}
				$log = new QueryLog();
				$log->start();
				try {
					foreach ( self::$ids as $n => $id ) {
						$this->assertEquals( ScenarioCorpus::expected( $n ), ScenarioCorpus::read( $id ), "{$stage->value}, post {$n}" );
						$this->assertSame( "Note {$n}", get_field( 'matrix_note', $id ), "{$stage->value}, ACF-only field, post {$n}" );
					}
				} finally {
					$log->stop();
				}
				$this->assertEquals( ScenarioCorpus::expected_query_results( self::$ids ), ScenarioCorpus::query_results( self::$ids ), "{$stage->value}: nfields_query()" );
				if ( $stage->ownsValues() ) {
					$this->assertSame( array(), ScenarioCorpus::bulk_loaded_keys( self::$ids ), "{$stage->value}: bulk meta load has no NF-owned key." );
					$this->assertSame( array(), $log->postmeta_reads_of( ScenarioCorpus::names() ), "{$stage->value}: no NF-owned key from wp_postmeta." );
					$this->assertSame( 0, ScenarioCorpus::postmeta_rows( self::$ids ), "{$stage->value}: no rows brought back." );
				}
			}
		} finally {
			foreach ( array( 'get', 'add', 'update', 'delete' ) as $op ) {
				remove_filter( "{$op}_post_metadata", array( $interceptor, $op ), 10 );
			}
		}
	}
}
