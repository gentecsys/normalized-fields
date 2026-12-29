<?php
/**
 * Result-set registry (WP 3.5a).
 *
 * @package NF
 */

use NFields\Loading\QueryWatcher;
use NFields\Loading\ResultSetRegistry;

/**
 * Sets, batches, loaded marks and the query watcher.
 */
class ResultSetRegistryTest extends WP_UnitTestCase {

	/**
	 * Post outside any set loads alone.
	 *
	 * @return void
	 */
	public function test_post_outside_any_set_loads_alone(): void {
		$r = new ResultSetRegistry();
		$this->assertSame( array( 7 ), $r->batchFor( 7, 'f' ) );
		$r->register( array( 7 ) );
		$this->assertFalse( $r->inSet( 7 ), 'A one-post set is not kept.' );
	}

	/**
	 * Batch is the whole set in order.
	 *
	 * @return void
	 */
	public function test_batch_is_the_whole_set_in_order(): void {
		$r = new ResultSetRegistry();
		$r->register( array( 3, 1, 2, 3 ) );
		$this->assertSame( array( 3, 1, 2 ), $r->batchFor( 1, 'f' ) );
	}

	/**
	 * Loaded posts are left out per field.
	 *
	 * @return void
	 */
	public function test_loaded_posts_are_left_out_per_field(): void {
		$r = new ResultSetRegistry();
		$r->register( array( 1, 2, 3 ) );
		$r->markLoaded( 'a', array( 1, 2 ) );
		$this->assertSame( array( 3 ), $r->batchFor( 3, 'a' ) );
		$this->assertSame( array( 1, 2, 3 ), $r->batchFor( 3, 'b' ) );
		$this->assertTrue( $r->isLoaded( 'a', 1 ) );
		$this->assertFalse( $r->isLoaded( 'b', 1 ) );
	}

	/**
	 * Most recent set wins.
	 *
	 * @return void
	 */
	public function test_most_recent_set_wins(): void {
		$r = new ResultSetRegistry();
		$r->register( array( 1, 2, 3 ) );
		$r->register( array( 3, 4 ) );
		$this->assertSame( array( 3, 4 ), $r->batchFor( 3, 'f' ) );
		$this->assertSame( array( 1, 2, 3 ), $r->batchFor( 1, 'f' ) );
	}

	/**
	 * Large sets load in chunks.
	 *
	 * @return void
	 */
	public function test_large_sets_load_in_chunks(): void {
		$r   = new ResultSetRegistry();
		$ids = range( 1, 1200 );
		$r->register( $ids );
		$this->assertCount( 500, $r->batchFor( 1, 'f' ) );
		$this->assertSame( 501, $r->batchFor( 700, 'f' )[0] );
		$this->assertCount( 200, $r->batchFor( 1100, 'f' ) );
	}

	/**
	 * Oldest sets are dropped.
	 *
	 * @return void
	 */
	public function test_oldest_sets_are_dropped(): void {
		$r = new ResultSetRegistry();
		for ( $i = 0; $i < ResultSetRegistry::MAX_SETS + 1; $i++ ) {
			$r->register( array( $i * 10 + 1, $i * 10 + 2 ) );
		}
		$this->assertFalse( $r->inSet( 1 ) );
		$this->assertTrue( $r->inSet( ResultSetRegistry::MAX_SETS * 10 + 1 ) );
	}

	/**
	 * Registering a held list again makes it the newest set instead of adding a copy, so it survives later sets.
	 *
	 * @return void
	 */
	public function test_registering_a_held_list_again_moves_it_to_newest(): void {
		$r = new ResultSetRegistry();
		$r->register( array( 1, 2 ) );
		for ( $i = 1; $i < ResultSetRegistry::MAX_SETS; $i++ ) {
			$r->register( array( $i * 10 + 1, $i * 10 + 2 ) );
		}
		$r->register( array( 1, 2 ) );
		$r->register( array( 9001, 9002 ) );
		$this->assertTrue( $r->inSet( 1 ), 'the re-registered list is not the oldest any more' );
		$this->assertFalse( $r->inSet( 11 ), 'the oldest other set was dropped' );
		$this->assertSame( array( 1, 2 ), $r->batchFor( 1, 'f' ) );
	}

	/**
	 * Flush forgets everything.
	 *
	 * @return void
	 */
	public function test_flush_forgets_everything(): void {
		$r = new ResultSetRegistry();
		$r->register( array( 1, 2 ) );
		$r->markLoaded( 'f', array( 1 ) );
		$r->flush();
		$this->assertFalse( $r->inSet( 1 ) );
		$this->assertFalse( $r->isLoaded( 'f', 1 ) );
	}

	/**
	 * Watcher registers get posts results with suppress filters.
	 *
	 * @return void
	 */
	public function test_watcher_registers_get_posts_results_with_suppress_filters(): void {
		$ids = self::factory()->post->create_many( 3 );
		$reg = new ResultSetRegistry();
		( new QueryWatcher( $reg ) )->register();
		$posts = get_posts(
			array(
				'include'          => $ids,
				'orderby'          => 'post__in',
				'suppress_filters' => true,
			)
		);
		$this->assertCount( 3, $posts );
		$this->assertSame( $ids, $reg->batchFor( $ids[1], 'f' ) );
	}

	/**
	 * Older set is used when newest is fully loaded.
	 *
	 * @return void
	 */
	public function test_older_set_is_used_when_newest_is_fully_loaded(): void {
		$r = new ResultSetRegistry();
		$r->register( array( 1, 2, 3 ) );
		$r->register( array( 3, 4 ) );
		$r->markLoaded( 'f', array( 4 ) );
		$this->assertSame( array( 1, 2, 3 ), $r->batchFor( 3, 'f' ) );
	}

	/**
	 * Watcher ignores singular queries and keeps posts unchanged.
	 *
	 * @return void
	 */
	public function test_watcher_ignores_singular_queries_and_keeps_posts_unchanged(): void {
		$id  = self::factory()->post->create();
		$reg = new ResultSetRegistry();
		$w   = new QueryWatcher( $reg );
		$q   = new WP_Query( array( 'p' => $id ) );
		$this->assertSame( array( 'x' ), $w->watch( array( 'x' ), $q ) );
		$this->assertFalse( $reg->inSet( $id ) );
	}
}
