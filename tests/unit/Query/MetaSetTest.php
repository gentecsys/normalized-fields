<?php
/**
 * Any meta_query on NF fields gives core's answer (WP 3.24).
 *
 * @package NF
 */

declare(strict_types=1);

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing,WordPress.DB.SlowDBQuery,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.FunctionComment.MissingParamTag,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Generic.Commenting.DocComment.MissingShort,WordPress.WP.AlternativeFunctions.rand_mt_rand,WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand

use NFields\Acf\MetaInterceptor;
use NFields\Pivot\Pivot;
use NFields\Query\Hybrid;
use NFields\Query\PreQuery;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * The same values live in `wp_postmeta` under `<name>core` (core's answer) and in NF under `<name>`. One post type has
 * a pivot set, the other has none.
 *
 * @covers \NFields\Query\MetaSet
 * @covers \NFields\Query\Hybrid
 */
final class MetaSetTest extends WP_UnitTestCase {

	private const TYPES = array( 'nfields_ms_a', 'nfields_ms_b' );

	private const FIELDS = array(
		'mstext' => array( DataTable::Str, 'text' ),
		'msint'  => array( DataTable::Int, 'number' ),
		'msflag' => array( DataTable::Int, 'true_false' ),
		'msdt'   => array( DataTable::Date, 'date_time_picker' ),
		'msd'    => array( DataTable::Date, 'date_picker' ),
		'msdec'  => array( DataTable::Dec, 'number' ),
		'msarea' => array( DataTable::Text, 'textarea' ),
		'mslist' => array( DataTable::Str, 'checkbox' ),
	);

	/** @var Store */
	private Store $store;
	/** @var Hybrid */
	private Hybrid $hybrid;
	/** @var PreQuery */
	private PreQuery $pre;
	/** @var MetaInterceptor */
	private MetaInterceptor $meta;
	/** @var int[] */
	private array $ids = array();

	/**
	 * Meta strings by field; null is no row, '' is saved empty.
	 *
	 * @return array<string,array<int,string|array<mixed>|null>>
	 */
	private static function values(): array {
		$long = str_repeat( 'long text ', 25 );
		return array(
			'mstext' => array( 'Apple', 'banana', 'Éclair', 'eclair', '', null, '100% "real" \\ o\'k', 'a_b', $long . 'one', $long . 'two', array( 'x', 'y' ), '10', '9', '0' ),
			'msint'  => array( '0', '1', '2', '10', '-3', null, '', '11', '100', '12', '7', null, '', '5' ),
			'msflag' => array( '1', '0', '', null, '1', '1', '0', '', '', '1', null, '0', '1', '1' ),
			'msdt'   => array( '2026-12-08 23:59:59', '2026-12-09 00:00:00', '', null, '2026-12-09 10:30:00', '2026-12-31 12:00:00', '2024-02-29 08:00:00', '2027-01-01 00:00:01', '', null, '2026-12-10 00:00:00', '2025-01-01 00:00:00', '2025-01-02 00:00:00', '2025-01-03 00:00:00' ),
			'msd'    => array( '20261208', '20261209', null, '', '20261231', '20240229', '20270101', '20260109', '20251209', '20250101', '', null, '20250102', '20250103' ),
			'msdec'  => array( '1.5', '2', '2.25', '', null, '-0.5', '10', '10.75', '0.1', '100', '99.99', '3', '4', '5' ),
			'msarea' => array( 'one', "two\nlines", '', null, 'Three', 'ONE', 'zebra', 'Zoë', 'zoe', 'mid', 'a%b', 'a_b', 'axb', '' ),
			'mslist' => array( array( 'red', 'blue' ), array( 'Red' ), '', null, array( 'redder' ), array(), array( 'blue', '10' ), array( 'a_b' ), array( 'axb' ), array( 'grün' ), array( '1', '2', '3' ), '', null, array( 'blue' ) ),
		);
	}

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		array_map( 'register_post_type', self::TYPES );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t324%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$types = array();
		foreach ( self::FIELDS as $name => list( $table, $acf ) ) {
			$fields->register( 'field_t324_' . $name, $name, $table, 'mslist' === $name );
			$types[ 'field_t324_' . $name ] = $acf;
		}
		$type_of     = static fn( string $k ): string => $types[ $k ] ?? '';
		$this->store = new Store( $db, $fields );
		$pivot       = new Pivot( $db, $fields, $this->store );
		$pid         = $pivot->setId( ObjectType::Post, self::TYPES[0] );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $pid ) );
		$pivot->assignSlot( $pid, 'field_t324_msdt', 't1' );
		$pivot->assignSlot( $pid, 'field_t324_msflag', 'i1' );
		$pivot->assignSlot( $pid, 'field_t324_msint', 'i2' );
		$pivot->assignSlot( $pid, 'field_t324_msd', 't2' );
		$pivot->assignSlot( $pid, 'field_t324_msdec', 'n1' );
		$values = self::values();
		for ( $i = 0; $i < 28; $i++ ) {
			$type        = self::TYPES[ intdiv( $i, 14 ) ];
			$id          = self::factory()->post->create( array( 'post_type' => $type, 'post_title' => 'T' . ( $i % 5 ), 'post_date' => sprintf( '2026-01-%02d 00:00:00', 1 + $i ) ) );
			$this->ids[] = $id;
			foreach ( $values as $name => $list ) {
				$v = $list[ $i % 14 ];
				if ( null === $v ) {
					continue;
				}
				add_post_meta( $id, $name . 'core', wp_slash( $v ) );
				$key = 'field_t324_' . $name;
				if ( '' === $v || array() === $v ) {
					$this->store->setEmpty( ObjectType::Post, $id, $key, array() === $v );
				} else {
					$this->store->set( ObjectType::Post, $id, $key, 'msd' === $name ? substr( $v, 0, 4 ) . '-' . substr( $v, 4, 2 ) . '-' . substr( $v, 6 ) . ' 00:00:00' : $v );
				}
			}
			add_post_meta( $id, 'colour', 0 === $i % 3 ? 'red' : 'blue' );
			if ( self::TYPES[0] === $type ) {
				$pivot->sync( $pid, $id, array( 'status' => 1 ) );
			}
		}
		$context      = new QueryContext( $db, $pivot, $pivot->dictionary(), $type_of );
		$this->pre    = new PreQuery( $context );
		$this->hybrid = new Hybrid( $context, $this->pre );
		$this->pre->register();
		$this->hybrid->register();
		$this->meta = new MetaInterceptor( $this->store, $db, static fn(): bool => true, $type_of );
		$this->meta->register();
	}

	public function tear_down() {
		remove_filter( 'posts_pre_query', array( $this->pre, 'answer' ), 10 );
		remove_filter( 'found_posts_query', array( $this->pre, 'foundPostsQuery' ), 10 );
		remove_filter( 'found_posts', array( $this->pre, 'foundPosts' ), 1 );
		remove_action( 'pre_get_posts', array( $this->hybrid, 'apply' ), 9999 );
		remove_filter( 'posts_pre_query', array( $this->hybrid, 'guardHandBack' ), 20 );
		remove_filter( 'found_posts', array( $this->hybrid, 'foundPosts' ), 1 );
		remove_filter( 'the_posts', array( $this->hybrid, 'restorePaging' ), 1 );
		foreach ( array( 'get', 'add', 'update', 'delete' ) as $op ) {
			foreach ( array( 'post', 'term', 'user', 'comment' ) as $t ) {
				remove_filter( "{$op}_{$t}_metadata", array( $this->meta, $op ), 10 );
			}
		}
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		delete_option( Store::OFF_TYPE_OPTION );
		delete_option( Store::ARRAYS_OPTION );
		delete_option( Pivot::BORROWED_OPTION );
		remove_all_filters( 'nfields/hybrid/id_cap' );
		parent::tear_down();
	}

	/**
	 * Run a query with every `@name` read as `name` . $suffix.
	 *
	 * @return array{0:int[],1:int,2:string}
	 */
	private function answer( array $args, string $suffix ): array {
		$args = json_decode( preg_replace( '/@(\w+)/', '$1' . $suffix, wp_json_encode( $args ) ), true );
		$q    = new WP_Query( $args + array( 'post_type' => self::TYPES[0], 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
		return array( array_map( 'intval', $q->posts ), (int) $q->found_posts, (string) $q->get( 'nfields_mode' ) );
	}

	private function assert_same_answer( array $args ): void {
		foreach ( array( self::TYPES[0], self::TYPES[1], self::TYPES ) as $type ) {
			$a     = $args + array( 'post_type' => $type );
			$label = wp_json_encode( $a );
			$core  = $this->answer( $a, 'core' );
			$nf    = $this->answer( $a, '' );
			$this->assertSame( '', $core[2], "core answers the core keys: $label" );
			$this->assertNotSame( '', $nf[2], "NF answers the NF keys: $label" );
			$this->assertSame( $core[0], $nf[0], $label );
			$this->assertSame( $core[1], $nf[1], "found_posts: $label" );
		}
	}

	public function test_every_comparison_matches_core(): void {
		$values = array(
			'@mstext' => array( 'apple', 'ECLAIR', '', 'a', '%', 'a_b', '"real" \\', '10', '0', 'long', 'x' ),
			'@msint'  => array( '1', '0', '', '10', '-3', '2abc', '1.5' ),
			'@msflag' => array( '1', '0', '' ),
			'@msdt'   => array( '2026-12-09', '2026-12-09 10:30:00', '20261209', '' ),
			'@msd'    => array( '20261209', '2026-12-09', '' ),
			'@msdec'  => array( '2', '2.25', '0.1', '-1', '' ),
			'@msarea' => array( 'one', 'ZOE', '', 'a_b' ),
			'@mslist' => array( '"red"', '"RED"', '"blue"', 'red', '"a_b"', '"10"', '"1"', '"grun"', '"none"', '"', 'a:0:{}', '' ),
		);
		foreach ( $values as $key => $list ) {
			foreach ( $list as $v ) {
				foreach ( array( '=', '!=', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE' ) as $op ) {
					$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => $v, 'compare' => $op ) ) ) );
				}
			}
			$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => $list, 'compare' => 'IN' ) ) ) );
			$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => array_slice( $list, 0, 2 ), 'compare' => 'NOT IN' ) ) ) );
			$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => array_slice( $list, 0, 2 ), 'compare' => 'BETWEEN' ) ) ) );
			$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'compare' => 'EXISTS' ) ) ) );
			$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'compare' => 'NOT EXISTS' ) ) ) );
			$this->assert_same_answer( array( 'meta_key' => $key ) );
			$this->assert_same_answer( array( 'meta_key' => $key, 'meta_value' => $list[0] ) );
		}
	}

	public function test_typed_comparisons_match_core(): void {
		foreach ( array( '=', '!=', '<', '<=', '>', '>=' ) as $op ) {
			foreach ( array( 'NUMERIC', 'SIGNED', 'DECIMAL(10,2)' ) as $type ) {
				foreach ( array( '@msint', '@msdec', '@mstext', '@msflag' ) as $key ) {
					foreach ( array( '0', '2', '10' ) as $v ) {
						$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => $v, 'compare' => $op, 'type' => $type ) ) ) );
					}
				}
			}
			foreach ( array( '@msdt', '@msd' ) as $key ) {
				$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => '2026-12-09', 'compare' => $op, 'type' => 'DATE' ) ) ) );
				$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => $key, 'value' => '2026-12-09 10:30:00', 'compare' => $op, 'type' => 'DATETIME' ) ) ) );
			}
		}
		$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => '@msint', 'value' => array( 0, 10 ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ) ) ) );
		$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => '@mstext', 'value' => '^[ae]', 'compare' => 'REGEXP' ) ) ) );
	}

	public function test_groups_match_core(): void {
		mt_srand( 324 );
		$leaf = static function (): array {
			$leaves = array(
				array( 'key' => '@mstext', 'value' => 'a', 'compare' => 'LIKE' ),
				array( 'key' => '@mstext', 'value' => 'eclair' ),
				array( 'key' => '@msint', 'value' => 5, 'compare' => '>', 'type' => 'NUMERIC' ),
				array( 'key' => '@msint', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '@msflag', 'value' => '1' ),
				array( 'key' => '@msflag', 'value' => '1', 'compare' => '!=' ),
				array( 'key' => '@msdt', 'value' => '2026-12-09', 'compare' => '>=', 'type' => 'DATE' ),
				array( 'key' => '@msdt', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '@msdec', 'value' => array( 1, 10 ), 'compare' => 'BETWEEN', 'type' => 'DECIMAL(10,2)' ),
				array( 'key' => '@msdec', 'value' => 2, 'compare' => '<', 'type' => 'NUMERIC' ),
				array( 'key' => '@msd', 'value' => '20260101', 'compare' => '<=' ),
				array( 'key' => '@mslist', 'value' => '"blue"', 'compare' => 'LIKE' ),
				array( 'key' => 'colour', 'value' => 'red' ),
				array( 'key' => 'colour', 'value' => 'blue' ),
			);
			return $leaves[ mt_rand( 0, count( $leaves ) - 1 ) ];
		};
		for ( $i = 0; $i < 120; $i++ ) {
			$tree = array( 'relation' => mt_rand( 0, 1 ) ? 'OR' : 'AND', array( 'key' => '@msflag', 'value' => array( '0', '1' ), 'compare' => 'IN' ), $leaf() );
			if ( mt_rand( 0, 1 ) ) {
				$tree['named'] = $leaf();
			}
			if ( mt_rand( 0, 1 ) ) {
				$tree[] = array( 'relation' => mt_rand( 0, 1 ) ? 'OR' : 'AND', $leaf(), $leaf(), array( $leaf() ) );
			}
			$this->assert_same_answer( array( 'meta_query' => $tree ) );
			$this->assert_same_answer( array( 'meta_query' => $tree, 'posts_per_page' => 3, 'paged' => 2, 'orderby' => array( 'title' => 'DESC', 'ID' => 'ASC' ) ) );
			$this->assert_same_answer( array( 'meta_query' => $tree, 'post__in' => array_slice( $this->ids, 3, 18 ) ) );
		}
	}

	public function test_common_shapes_are_one_statement(): void {
		$list   = array( 'key' => 'mslist', 'value' => '"blue"', 'compare' => 'LIKE' );
		$range  = array( 'key' => 'msdec', 'value' => array( 1, 50 ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' );
		$shapes = array(
			array( 'meta_query' => array( $list ) ),
			array( 'meta_query' => array( 'relation' => 'OR', $list, $range, array( 'key' => 'msint', 'compare' => 'NOT EXISTS' ) ) ),
			array( 'meta_query' => array( $range, array( 'key' => 'msd', 'value' => '2026-01-01', 'compare' => '>=', 'type' => 'DATE' ) ) ),
			array( 'meta_key' => 'msd', 'orderby' => array( 'meta_value' => 'ASC', 'ID' => 'ASC' ), 'posts_per_page' => 3 ),
		);
		foreach ( $shapes as $args ) {
			$q = new WP_Query( $args + array( 'post_type' => self::TYPES[0], 'fields' => 'ids', 'no_found_rows' => true ) );
			$this->assertSame( 'short-circuit', $q->get( 'nfields_mode' ), wp_json_encode( $args ) );
			$this->assertNotEmpty( $q->posts );
		}
	}

	public function test_the_fallback_does_not_read_post_by_post(): void {
		$count = static function ( array $args ): int {
			global $wpdb;
			$before = $wpdb->num_queries;
			new WP_Query( $args + array( 'post_type' => self::TYPES[0], 'fields' => 'ids', 'no_found_rows' => true ) );
			return $wpdb->num_queries - $before;
		};
		$count( array( 'meta_query' => array( array( 'key' => 'mslist', 'value' => 'blue', 'compare' => 'LIKE' ) ) ) );
		$this->assertLessThan( 12, $count( array( 'meta_query' => array( array( 'key' => 'mslist', 'value' => 'lue', 'compare' => 'LIKE' ) ) ) ) );
		$this->assertLessThan( 12, $count( array( 'meta_query' => array( array( 'key' => 'msdec', 'value' => '1.5', 'compare' => 'REGEXP' ) ) ) ) );
	}

	public function test_meta_order_matches_core(): void {
		foreach ( array_keys( self::FIELDS ) as $name ) {
			foreach ( array( 'ASC', 'DESC' ) as $dir ) {
				foreach ( array( 'meta_value', 'meta_value_num' ) as $by ) {
					$this->assert_same_answer( array( 'meta_key' => "@$name", 'orderby' => array( $by => $dir, 'ID' => 'ASC' ) ) );
					$this->assert_same_answer( array( 'meta_key' => "@$name", 'orderby' => array( $by => $dir, 'ID' => 'DESC' ), 'posts_per_page' => 4, 'paged' => 2 ) );
				}
			}
		}
		$named = array( 'when' => array( 'key' => '@msdt', 'compare' => 'EXISTS', 'type' => 'DATETIME' ), 'what' => array( 'key' => '@msflag', 'value' => array( '0', '1' ), 'compare' => 'IN' ) );
		$this->assert_same_answer( array( 'meta_query' => $named, 'orderby' => array( 'what' => 'DESC', 'when' => 'ASC', 'ID' => 'ASC' ) ) );
		$this->assert_same_answer( array( 'meta_query' => $named, 'orderby' => array( 'title' => 'ASC', 'when' => 'DESC', 'ID' => 'ASC' ) ) );
	}

	public function test_sets_over_the_id_cap_match_core(): void {
		add_filter( 'nfields/hybrid/id_cap', static fn() => 2 );
		$or = array( 'relation' => 'OR', array( 'key' => '@msflag', 'value' => '1' ), array( 'key' => '@mstext', 'value' => 'a', 'compare' => 'LIKE' ) );
		$this->assert_same_answer( array( 'meta_query' => $or ) );
		$this->assert_same_answer( array( 'meta_query' => $or, 'posts_per_page' => 3, 'paged' => 2 ) );
		$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => '@msint', 'compare' => 'NOT EXISTS' ) ), 'posts_per_page' => 1, 'paged' => 2 ) );
		$this->assert_same_answer( array( 'meta_key' => '@mstext', 'orderby' => array( 'meta_value' => 'DESC', 'ID' => 'ASC' ), 'posts_per_page' => 5 ) );
	}

	public function test_core_answers_an_unsupported_clause_when_its_rows_are_current(): void {
		$args = array( 'post_type' => self::TYPES[0], 'fields' => 'ids', 'meta_query' => array( array( 'key' => array( 'msint', 'msdec' ), 'value' => '2' ), array( 'key' => 'msflag', 'value' => '1', 'compare_key' => 'LIKE' ) ) );
		$seen = array();
		add_action(
			'nfields/hybrid/failed',
			static function () use ( &$seen ) {
				$seen[] = true;
			}
		);
		$this->setExpectedIncorrectUsage( Hybrid::class );
		( new WP_Query( $args ) );
		$this->assertCount( 1, $seen, 'Without write-both it fails closed.' );
		$flag = ( new ReflectionClass( Hybrid::class ) )->getProperty( 'coreCurrent' );
		$flag->setAccessible( true );
		$flag->setValue( $this->hybrid, static fn(): bool => true );
		$q = new WP_Query( $args );
		$this->assertCount( 1, $seen );
		$this->assertSame( '', (string) $q->get( 'nfields_mode' ) );
		$this->assertSame( $args['meta_query'], $q->get( 'meta_query' ) );
		remove_all_actions( 'nfields/hybrid/failed' );
	}

	public function test_values_held_by_another_field_of_the_name_match_core(): void {
		$db  = nfields_db();
		$map = new FieldMap( $db );
		$map->register( 'field_t324_other', 'msflag', DataTable::Int );
		$pivot = new Pivot( $db, $map, $this->store );
		$pid   = $pivot->findSetId( ObjectType::Post, self::TYPES[0] );
		foreach ( array( 1 => 1, 5 => 0 ) as $i => $v ) {
			$this->store->delete( ObjectType::Post, $this->ids[ $i ], 'field_t324_msflag' );
			$this->store->set( ObjectType::Post, $this->ids[ $i ], 'field_t324_other', $v );
			update_post_meta( $this->ids[ $i ], 'msflagcore', (string) $v );
			$pivot->sync( $pid, $this->ids[ $i ], array( 'status' => 1 ) );
		}
		$this->assertTrue( Pivot::isBorrowed( self::TYPES[0], 'msflag' ) );
		$this->assertFalse( Pivot::isBorrowed( self::TYPES[0], 'msdt' ) );
		foreach ( array( array( '1', '=' ), array( '0', '=' ), array( '1', '!=' ), array( '', '!=' ) ) as list( $v, $op ) ) {
			$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => '@msflag', 'value' => $v, 'compare' => $op ) ) ) );
		}
		$this->assert_same_answer( array( 'meta_query' => array( array( 'key' => '@msflag', 'compare' => 'NOT EXISTS' ) ) ) );
		$this->assert_same_answer( array( 'meta_key' => '@msflag', 'orderby' => array( 'meta_value_num' => 'DESC', 'ID' => 'ASC' ) ) );
	}
}
