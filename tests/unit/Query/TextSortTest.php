<?php
/**
 * Lists sorted by a text field or by title come in core's order.
 *
 * @package NF
 */

declare(strict_types=1);

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing,WordPress.DB.SlowDBQuery,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.FunctionComment.MissingParamTag,Generic.Commenting.DocComment.MissingShort

use NFields\Pivot\Pivot;
use NFields\Query\Hybrid;
use NFields\Query\PreQuery;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Same texts in `wp_postmeta` (key `txcore`, core's answer) and in NF (field `txvenue`); null: saved empty; false: never saved.
 *
 * @covers \NFields\Query\Compiler
 * @covers \NFields\Query\QueryContext
 */
final class TextSortTest extends WP_UnitTestCase {

	private const TYPE   = 'nfields_tx_item';
	private const VALUES = array( 'Zürich', 'apple', null, 'Banana', 'éclair', false, '10', '9', 'zebra', null, 'Ångström', 'mango 2', 'Mango 1', false, 'under_score', '-dash', 'ñandu', 'Über' );

	/** @var Store */
	private Store $store;
	/** @var QueryContext */
	private QueryContext $context;
	/** @var int[] Post IDs by value index. */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t323j%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t323j_venue', 'txvenue', DataTable::Str );
		$fields->register( 'field_t323j_size', 'txsize', DataTable::Int );
		$this->store = new Store( $db, $fields );
		$pivot       = new Pivot( $db, $fields, $this->store );
		$pid         = $pivot->setId( ObjectType::Post, self::TYPE );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $pid ) );
		foreach ( self::VALUES as $i => $v ) {
			$id              = self::factory()->post->create( array( 'post_type' => self::TYPE, 'post_title' => (string) $v . ' ' . ( 99 - $i ) ) );
			$this->ids[ $i ] = $id;
			if ( false !== $v ) {
				update_post_meta( $id, 'txcore', (string) $v );
				if ( null === $v ) {
					$this->store->setEmpty( ObjectType::Post, $id, 'field_t323j_venue' );
				} else {
					$this->store->set( ObjectType::Post, $id, 'field_t323j_venue', $v );
				}
			}
			$this->store->set( ObjectType::Post, $id, 'field_t323j_size', $i % 3 );
			update_post_meta( $id, 'txcoresize', $i % 3 );
			$pivot->sync( $pid, $id, array( 'status' => 1, 'title' => get_post( $id )->post_title ) );
		}
		$this->context = new QueryContext( $db, $pivot, $pivot->dictionary() );
	}

	public function tear_down() {
		QueryContext::$few = 1000;
		foreach ( array( 'posts_pre_query', 'found_posts_query', 'found_posts', 'pre_get_posts', 'the_posts' ) as $tag ) {
			foreach ( $GLOBALS['wp_filter'][ $tag ]->callbacks ?? array() as $priority => $all ) {
				foreach ( $all as $one ) {
					if ( is_array( $one['function'] ) && ( $one['function'][0] instanceof PreQuery || $one['function'][0] instanceof Hybrid ) ) {
						remove_filter( $tag, $one['function'], $priority );
					}
				}
			}
		}
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * @return array{0:string[],1:int,2:string} Values in order, the total, and how NF answered.
	 */
	private function values( array $args, string $mode = '' ): array {
		$q = new WP_Query( $args + array( 'post_type' => self::TYPE, 'fields' => 'ids', 'ignore_sticky_posts' => true ) );
		if ( '' !== $mode ) {
			$this->assertSame( $mode, $q->get( 'nfields_mode' ), (string) wp_json_encode( $args ) );
		}
		return array( array_map( fn( $id ): string => (string) self::VALUES[ (int) array_search( (int) $id, $this->ids, true ) ], $q->posts ), $q->found_posts );
	}

	/**
	 * @return array<string,array{0:int}>
	 */
	public function reads(): array {
		return array( 'a short list' => array( 1000 ), 'a long list' => array( 3 ) );
	}

	/**
	 * @dataProvider reads
	 */
	public function test_text_field_sorts_as_core( int $few ): void {
		$core = array();
		$runs = array();
		foreach ( array( 'ASC', 'DESC' ) as $dir ) {
			foreach ( array( -1, 4, 5 ) as $per ) {
				foreach ( $per > 0 ? array( 1, 2, 3, 4, 5 ) : array( 1 ) as $paged ) {
					foreach ( array( '', 'size', 'in' ) as $filter ) {
						$runs[] = array( $dir, $per, $paged, $filter );
					}
				}
			}
		}
		$args = static fn( string $key, string $size, array $r ): array => array( 'meta_key' => $key, 'orderby' => 'meta_value', 'order' => $r[0], 'posts_per_page' => $r[1], 'paged' => $r[2] )
			+ ( 'size' === $r[3] ? array( 'meta_query' => array( array( 'key' => $size, 'value' => 1, 'compare' => '>=', 'type' => 'NUMERIC' ) ) ) : array() )
			+ ( 'in' === $r[3] ? array( 'meta_query' => array( array( 'key' => $key, 'value' => array( 'mango 1', 'ZEBRA', '9', 'uber', 'apple' ), 'compare' => 'IN' ) ) ) : array() );
		foreach ( $runs as $i => $r ) {
			$core[ $i ] = $this->values( $args( 'txcore', 'txcoresize', $r ) );
		}
		$this->assertSame( '-dash', $core[0][0][2] );
		QueryContext::$few = $few;
		$pre               = new PreQuery( $this->context );
		$pre->register();
		foreach ( $runs as $i => $r ) {
			$this->assertSame( $core[ $i ], $this->values( $args( 'txvenue', 'txsize', $r ), 'short-circuit' ), $few . ' ' . wp_json_encode( $r ) );
		}
	}

	/**
	 * @dataProvider reads
	 */
	public function test_text_field_sorts_among_other_conditions( int $few ): void {
		$args              = array( 'orderby' => 'meta_value', 'order' => 'ASC', 'posts_per_page' => 3, 'post__not_in' => array( $this->ids[1] ), 's' => '9' );
		$core              = array( $this->values( $args + array( 'meta_key' => 'txcore' ) ), $this->values( $args + array( 'meta_key' => 'txcore', 'paged' => 3 ) ) );
		QueryContext::$few = $few;
		foreach ( array( 5000, 4 ) as $cap ) {
			$caps = static fn(): int => $cap;
			add_filter( 'nfields/hybrid/id_cap', $caps );
			add_filter( 'nfields/hybrid/chunk', $caps );
			$hook = new Hybrid( $this->context, new PreQuery( $this->context ) );
			$hook->register();
			$this->assertSame( $core[0], $this->values( $args + array( 'meta_key' => 'txvenue' ), 'hybrid' ) );
			$this->assertSame( $core[1], $this->values( $args + array( 'meta_key' => 'txvenue', 'paged' => 3 ), 'hybrid' ) );
			remove_action( 'pre_get_posts', array( $hook, 'apply' ), 9999 );
			remove_filter( 'nfields/hybrid/id_cap', $caps );
			remove_filter( 'nfields/hybrid/chunk', $caps );
		}
	}

	public function test_texts_that_start_alike_are_left_to_the_exact_sort(): void {
		$start = str_repeat( 'a', 195 );
		$this->store->set( ObjectType::Post, $this->ids[0], 'field_t323j_venue', $start . 'b' );
		$args = array( 'meta_key' => 'txvenue', 'orderby' => 'meta_value', 'order' => 'ASC', 'posts_per_page' => 9 );
		( new PreQuery( $this->context ) )->register();
		$this->values( $args, 'short-circuit' );
		$this->store->set( ObjectType::Post, $this->ids[1], 'field_t323j_venue', $start . 'a' );
		$hook = new Hybrid( $this->context, new PreQuery( $this->context ) );
		$hook->register();
		$this->assertContains( 'apple', $this->values( $args, 'exact' )[0] );
	}

	public function test_title_sorts_as_core(): void {
		$runs = array();
		foreach ( array( 'ASC', 'DESC' ) as $dir ) {
			foreach ( array( -1, 5 ) as $per ) {
				foreach ( array( 1, 2, 4 ) as $paged ) {
					$runs[] = array( 'orderby' => 'title', 'order' => $dir, 'posts_per_page' => $per, 'paged' => $paged );
				}
			}
		}
		$core = array_map( fn( array $a ): array => $this->values( $a ), $runs );
		( new PreQuery( $this->context ) )->register();
		foreach ( $runs as $i => $a ) {
			$this->assertSame( $core[ $i ], $this->values( $a, 'short-circuit' ) );
		}
		// A title longer than the pivot's copy.
		$db = nfields_db();
		$db->execute( 'UPDATE ' . $db->table( 'nfields_pivot' ) . ' SET title = ? WHERE object_id = ?', array( '!' . str_repeat( 'x', 190 ), $this->ids[3] ) );
		$this->assertSame( $core[1], $this->values( $runs[1] ) );
		$this->assertSame( '', ( new WP_Query( array( 'post_type' => self::TYPE ) + $runs[1] ) )->get( 'nfields_mode' ) );
		// A post with a password.
		$db->execute( 'UPDATE ' . $db->table( 'nfields_pivot' ) . ' SET title = NULL WHERE object_id = ?', array( $this->ids[3] ) );
		$this->assertSame( $core[1], $this->values( $runs[1] ) );
	}

	public function test_a_list_that_may_miss_the_field_is_not_sorted_by_it(): void {
		$this->expectException( NFields\Query\UnsupportedQueryException::class );
		$this->context->idsStrict( new NFields\Query\QuerySpec( ObjectType::Post, self::TYPE, array(), array(), array( array( 'txvenue', 'ASC' ) ), 5 ) );
	}
}
