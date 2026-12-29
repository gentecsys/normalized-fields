<?php
/**
 * Primer (WP 3.5c).
 *
 * @package NF
 */

use NFields\Loading\Primer;

/**
 * Target priming for relations, media, users, terms and thumbnails.
 */
class PrimerTest extends WP_UnitTestCase {

	/**
	 * IDs are flattened, deduplicated and filtered.
	 *
	 * @return void
	 */
	public function test_ids_flatten_and_dedupe(): void {
		$values = array(
			array( 3, '4', 0, 'x', null ),
			array( array( 9, 3 ) ),
		);
		$this->assertSame( array( 3, 4, 9 ), Primer::ids( $values ) );
	}

	/**
	 * Post targets cost no queries to read after priming.
	 *
	 * @return void
	 */
	public function test_post_targets_are_primed_in_one_batch(): void {
		$ids = self::factory()->post->create_many( 5 );
		wp_cache_flush();
		( new Primer() )->prime( 'relationship', array( 1 => $ids ) );
		$before = get_num_queries();
		foreach ( $ids as $id ) {
			get_post( $id );
		}
		$this->assertSame( $before, get_num_queries() );
	}

	/**
	 * The meta of post targets is loaded when the first one is asked for, for all of them in one query.
	 *
	 * @return void
	 */
	public function test_meta_of_post_targets_waits_for_the_first_read(): void {
		$ids = self::factory()->post->create_many( 3 );
		foreach ( $ids as $id ) {
			add_post_meta( $id, 't710_note', 'note ' . $id );
		}
		wp_cache_flush();
		( new Primer() )->prime( 'relationship', array( 1 => $ids ) );
		$this->assertFalse( wp_cache_get( $ids[0], 'post_meta' ) );
		$before = get_num_queries();
		foreach ( $ids as $id ) {
			$this->assertSame( 'note ' . $id, get_post_meta( $id, 't710_note', true ) );
		}
		$this->assertSame( $before + 1, get_num_queries() );
	}

	/**
	 * A meta read that another filter answers loads nothing.
	 *
	 * @return void
	 */
	public function test_answered_meta_read_loads_nothing(): void {
		$ids = self::factory()->post->create_many( 2 );
		wp_cache_flush();
		( new Primer() )->prime( 'relationship', array( 1 => $ids ) );
		$answer = static fn() => array( 'mine' );
		add_filter( 'get_post_metadata', $answer );
		$before = get_num_queries();
		$this->assertSame( 'mine', get_post_meta( $ids[0], 'anything', true ) );
		$this->assertSame( $before, get_num_queries() );
		remove_filter( 'get_post_metadata', $answer );
	}

	/**
	 * Users and terms are primed too.
	 *
	 * @return void
	 */
	public function test_user_and_term_targets_are_primed(): void {
		$users = self::factory()->user->create_many( 3 );
		$terms = self::factory()->term->create_many( 3 );
		wp_cache_flush();
		$p = new Primer();
		$p->prime( 'user', array( 1 => $users ) );
		$p->prime( 'taxonomy', array( 1 => $terms ) );
		$before = get_num_queries();
		foreach ( $users as $id ) {
			get_userdata( $id );
		}
		foreach ( $terms as $id ) {
			get_term( $id );
		}
		$this->assertSame( $before, get_num_queries() );
	}

	/**
	 * Featured images are primed for a set of posts.
	 *
	 * @return void
	 */
	public function test_thumbnails_are_primed_for_a_set(): void {
		$posts = self::factory()->post->create_many( 4 );
		$atts  = array();
		foreach ( $posts as $post ) {
			$att = self::factory()->attachment->create(
				array(
					'post_parent'    => $post,
					'post_mime_type' => 'image/jpeg',
				)
			);
			// set_post_thumbnail() refuses an attachment with no image file, so store the meta directly.
			update_post_meta( $post, '_thumbnail_id', $att );
			update_post_meta( $att, '_wp_attached_file', 'nfields-primer-' . $att . '.jpg' );
			$atts[] = $att;
		}
		wp_cache_flush();
		( new Primer() )->primeThumbnails( $posts );
		$before = get_num_queries();
		foreach ( $posts as $i => $post ) {
			$this->assertSame( (string) $atts[ $i ], get_post_meta( $post, '_thumbnail_id', true ) );
		}
		foreach ( $atts as $att ) {
			$this->assertSame( 'attachment', get_post( $att )->post_type );
			$this->assertSame( 'nfields-primer-' . $att . '.jpg', get_post_meta( $att, '_wp_attached_file', true ) );
		}
		$this->assertSame( $before, get_num_queries() );
	}

	/**
	 * A target is primed once per request.
	 *
	 * @return void
	 */
	public function test_target_is_primed_once(): void {
		$ids = self::factory()->post->create_many( 2 );
		$p   = new Primer();
		$p->prime( 'post_object', array( 1 => $ids ) );
		wp_cache_flush();
		$before = get_num_queries();
		$p->prime( 'post_object', array( 1 => $ids ) );
		$this->assertSame( $before, get_num_queries() );
	}
}
