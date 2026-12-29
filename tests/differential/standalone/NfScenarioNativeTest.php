<?php
/**
 * Scenario matrix, native fixture: no ACF plugin, wp_postmeta empty. The corpus must read back from NF alone, and no
 * read may query wp_postmeta for an NF-owned key.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Acf\MetaInterceptor;
use NFields\Core\Ownership;
use NFields\Plugin;
use NFields\Storage\ObjectType;
use PHPUnit\Framework\TestCase;

final class NfScenarioNativeTest extends TestCase {

	/**
	 * Posts under test.
	 *
	 * @var int[]
	 */
	private static array $ids = array();

	public static function setUpBeforeClass(): void {
		wp_set_current_user( 1 );
		update_option( Ownership::MODE_OPTION, 'native' );
		Plugin::fields()->flush();
		for ( $n = 0; $n < ScenarioCorpus::POSTS; $n++ ) {
			$id          = (int) wp_insert_post(
				array(
					'post_title'  => "Native {$n}",
					'post_type'   => \NFields\Bench\Dataset::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			self::$ids[] = $id;
			ScenarioCorpus::write( $id, $n );
		}
	}

	public static function tearDownAfterClass(): void {
		foreach ( self::$ids as $id ) {
			Plugin::store()->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		delete_option( Ownership::MODE_OPTION );
		wp_cache_flush();
	}

	public function test_nfields_query_corpus_and_bulk_meta_loads(): void {
		$this->assertEquals( ScenarioCorpus::expected_query_results( self::$ids ), ScenarioCorpus::query_results( self::$ids ) );
		$this->assertSame( array(), ScenarioCorpus::bulk_loaded_keys( self::$ids ), 'A bulk meta cache load brings in no NF-owned key.' );
	}

	public function test_corpus_reads_from_nfields_without_postmeta(): void {
		$this->assertSame( 0, ScenarioCorpus::postmeta_rows( self::$ids ), 'A native site stores no corpus rows in wp_postmeta.' );

		$interceptor = new MetaInterceptor( Plugin::store(), Plugin::db(), static fn(): bool => true );
		$interceptor->register();
		$log = new QueryLog();
		$log->start();
		try {
			foreach ( self::$ids as $n => $id ) {
				$this->assertEquals( ScenarioCorpus::expected( $n ), ScenarioCorpus::read( $id ), "Post {$n}" );
				$this->assertEquals( ScenarioCorpus::values( $n )['venue'], get_post_meta( $id, 'venue', true ), "Meta API, post {$n}" );
			}
		} finally {
			$log->stop();
			foreach ( array( 'get', 'add', 'update', 'delete' ) as $op ) {
				remove_filter( "{$op}_post_metadata", array( $interceptor, $op ), 10 );
			}
		}
		$this->assertSame( array(), $log->postmeta_reads_of( ScenarioCorpus::names() ), 'No NF-owned key may be read from wp_postmeta.' );
		$this->assertSame( 0, ScenarioCorpus::postmeta_rows( self::$ids ), 'Reading must not write corpus rows to wp_postmeta.' );
	}
}
