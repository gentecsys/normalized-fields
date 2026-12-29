<?php
/**
 * Integer and date fields: NF answers untyped and DATE / DATETIME meta_query clauses like core does on wp_postmeta (WP 3.17).
 *
 * @package NF
 */

declare(strict_types=1);

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing,WordPress.DB.SlowDBQuery,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.FunctionComment.MissingParamTag,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Generic.Commenting.DocComment.MissingShort

use NFields\Pivot\Pivot;
use NFields\Query\PreQuery;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Same values in `wp_postmeta` under `<name>core` (core's answer, in ACF's meta format) and in NF under `<name>`.
 *
 * @covers \NFields\Query\ArgsTranslator
 * @covers \NFields\Query\QueryContext
 */
final class MetaParityTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_mp_item';

	/**
	 * Values per field: NF value => ACF meta value. The last post of each field has no value at all.
	 */
	private const VALUES = array(
		'mpint' => array( '0' => '0', '1' => '1', '2' => '2', '10' => '10', '-3' => '-3', '11' => '11', '100' => '100', '12' => '12' ),
		'mpdt'  => array(
			'2026-12-08 23:59:59' => '2026-12-08 23:59:59',
			'2026-12-09 00:00:00' => '2026-12-09 00:00:00',
			'2026-12-09 10:30:00' => '2026-12-09 10:30:00',
			'2026-12-09 23:59:59' => '2026-12-09 23:59:59',
			'2026-12-10 00:00:00' => '2026-12-10 00:00:00',
			'2026-12-31 12:00:00' => '2026-12-31 12:00:00',
			'2024-02-29 08:00:00' => '2024-02-29 08:00:00',
			'2027-01-01 00:00:01' => '2027-01-01 00:00:01',
		),
		'mpd'   => array(
			'2026-12-08 00:00:00' => '20261208',
			'2026-12-09 00:00:00' => '20261209',
			'2026-12-10 00:00:00' => '20261210',
			'2026-12-31 00:00:00' => '20261231',
			'2024-02-29 00:00:00' => '20240229',
			'2027-01-01 00:00:00' => '20270101',
			'2026-01-09 00:00:00' => '20260109',
			'2025-12-09 00:00:00' => '20251209',
		),
	);

	private const ACF = array(
		'mpint' => array( 'field_t317_int', DataTable::Int, 'number' ),
		'mpdt'  => array( 'field_t317_dt', DataTable::Date, 'date_time_picker' ),
		'mpd'   => array( 'field_t317_d', DataTable::Date, 'date_picker' ),
	);

	/** @var Store */
	private Store $store;
	/** @var PreQuery */
	private PreQuery $hook;
	/** @var int[] */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t317%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		foreach ( self::ACF as $name => $def ) {
			$fields->register( $def[0], $name, $def[1] );
		}
		$this->store = new Store( $db, $fields );
		$pivot       = new Pivot( $db, $fields, $this->store );
		$pid         = $pivot->setId( ObjectType::Post, self::TYPE );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $pid ) );
		// Date fields compare on pivot slots (and sort there); the integer field on its value table.
		$pivot->assignSlot( $pid, 'field_t317_dt', 't1' );
		$pivot->assignSlot( $pid, 'field_t317_d', 't2' );
		$n = max( array_map( 'count', self::VALUES ) ) + 1;
		for ( $i = 0; $i < $n; $i++ ) {
			$id          = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
			$this->ids[] = $id;
			foreach ( self::VALUES as $name => $values ) {
				$nf = array_keys( $values )[ $i ] ?? null;
				if ( null === $nf ) {
					continue;
				}
				update_post_meta( $id, $name . 'core', $values[ $nf ] );
				$this->store->set( ObjectType::Post, $id, self::ACF[ $name ][0], 'mpint' === $name ? (int) $nf : (string) $nf );
			}
			$pivot->sync( $pid, $id, array( 'status' => 1 ) );
		}
		$types      = array_combine( array_column( self::ACF, 0 ), array_column( self::ACF, 2 ) );
		$this->hook = new PreQuery( new QueryContext( $db, $pivot, $pivot->dictionary(), static fn( string $k ): string => $types[ $k ] ?? '' ) );
		$this->hook->register();
	}

	public function tear_down() {
		remove_filter( 'posts_pre_query', array( $this->hook, 'answer' ), 10 );
		remove_filter( 'found_posts_query', array( $this->hook, 'foundPostsQuery' ), 10 );
		remove_filter( 'found_posts', array( $this->hook, 'foundPosts' ), 1 );
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Sorted post IDs and whether NF answered.
	 *
	 * @return array{0:int[],1:string}
	 */
	private function run_query( string $key, array $clause ): array {
		$q   = new WP_Query(
			array(
				'post_type'      => self::TYPE,
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( array_merge( array( 'key' => $key ), $clause ) ),
			)
		);
		$ids = array_map( 'intval', $q->posts );
		sort( $ids );
		return array( $ids, (string) $q->get( 'nfields_mode' ) );
	}

	private function assert_parity( string $name, array $clause ): void {
		$label         = $name . ' ' . wp_json_encode( $clause );
		[ $core, $by ] = $this->run_query( $name . 'core', $clause );
		$this->assertSame( '', $by, "core key answered by core: $label" );
		[ $nf, $mode ] = $this->run_query( $name, $clause );
		$this->assertSame( 'short-circuit', $mode, "NF answered: $label" );
		$this->assertSame( $core, $nf, $label );
	}

	public function test_untyped_integer_equality_matches_core(): void {
		foreach ( array( '0', '1', '10', '-3', '12', '7', 1, 10, -3 ) as $v ) {
			foreach ( array( '=', '!=' ) as $op ) {
				$this->assert_parity( 'mpint', array( 'value' => $v, 'compare' => $op ) );
			}
			$this->assert_parity( 'mpint', array( 'value' => $v ) );
			$this->assert_parity( 'mpint', array( 'value' => $v, 'type' => 'CHAR' ) );
		}
		foreach ( array( 'IN', 'NOT IN' ) as $op ) {
			$this->assert_parity( 'mpint', array( 'value' => array( '1', '10', '-3' ), 'compare' => $op ) );
			$this->assert_parity( 'mpint', array( 'value' => '0,100', 'compare' => $op ) );
		}
		$this->assert_parity( 'mpint', array( 'compare' => 'EXISTS' ) );
		$this->assert_parity( 'mpint', array( 'compare' => 'NOT EXISTS' ) );
	}

	public function test_untyped_integer_text_comparisons_stay_with_core(): void {
		foreach ( array( array( 'value' => '01' ), array( 'value' => '2', 'compare' => '<' ), array( 'value' => ' 1' ), array( 'value' => '1.0' ), array( 'value' => '1', 'compare' => 'EXISTS' ) ) as $clause ) {
			$this->assertNotSame( 'short-circuit', $this->run_query( 'mpint', $clause )[1], wp_json_encode( $clause ) );
		}
	}

	public function test_typed_date_clauses_match_core(): void {
		$ops = array( '=', '<', '<=', '>', '>=' );
		foreach ( array( 'mpdt', 'mpd' ) as $name ) {
			foreach ( array( '2026-12-09', '20261209', '2026-12-10', '2024-02-29', '2027-01-01', '2026-12-31' ) as $day ) {
				foreach ( $ops as $op ) {
					$this->assert_parity( $name, array( 'value' => $day, 'compare' => $op, 'type' => 'DATE' ) );
				}
			}
			$this->assert_parity( $name, array( 'value' => array( '2026-12-09', '2026-12-10' ), 'compare' => 'BETWEEN', 'type' => 'DATE' ) );
			$this->assert_parity( $name, array( 'value' => array( '20240101', '20261231' ), 'compare' => 'BETWEEN', 'type' => 'DATE' ) );
			$this->assert_parity( $name, array( 'value' => array( '2026-12-10', '2026-12-09' ), 'compare' => 'BETWEEN', 'type' => 'DATE' ) );
			foreach ( array( '2026-12-09 00:00:00', '2026-12-09 10:30:00', '2026-12-09', '20261210' ) as $at ) {
				foreach ( $ops as $op ) {
					$this->assert_parity( $name, array( 'value' => $at, 'compare' => $op, 'type' => 'DATETIME' ) );
				}
			}
			$this->assert_parity( $name, array( 'value' => array( '2026-12-09 00:00:00', '2026-12-10 00:00:00' ), 'compare' => 'BETWEEN', 'type' => 'DATETIME' ) );
		}
		foreach ( array( '!=', 'IN', 'NOT IN' ) as $op ) {
			$this->assert_parity( 'mpd', array( 'value' => 'IN' === $op || 'NOT IN' === $op ? array( '2026-12-09', '20261231' ) : '2026-12-09', 'compare' => $op, 'type' => 'DATE' ) );
		}
	}

	public function test_untyped_date_clauses_in_the_meta_format_match_core(): void {
		foreach ( array( '=', '!=', '<', '<=', '>', '>=' ) as $op ) {
			foreach ( array( '20261209', '20261231', '20240229' ) as $v ) {
				$this->assert_parity( 'mpd', array( 'value' => $v, 'compare' => $op ) );
			}
			foreach ( array( '2026-12-09 00:00:00', '2026-12-09 23:59:59', '2026-12-10 00:00:00' ) as $v ) {
				$this->assert_parity( 'mpdt', array( 'value' => $v, 'compare' => $op ) );
			}
		}
		$this->assert_parity( 'mpdt', array( 'value' => array( '2026-12-09 00:00:00', '2026-12-31 12:00:00' ), 'compare' => 'IN' ) );
		$this->assert_parity( 'mpd', array( 'value' => array( '20261209', '20261231' ), 'compare' => 'BETWEEN' ) );
	}

	public function test_date_comparisons_core_reads_differently_stay_with_core(): void {
		$clauses = array(
			array( 'mpdt', array( 'value' => '20261209', 'compare' => '>=' ) ), // Text: '2026-12-09 ...' sorts before '20261209'.
			array( 'mpdt', array( 'value' => '2026-12-09', 'compare' => '=' ) ),
			array( 'mpd', array( 'value' => '2026-12-09', 'compare' => '>=' ) ),
			array( 'mpdt', array( 'value' => '2026-12-09', 'compare' => '!=', 'type' => 'DATE' ) ),
			array( 'mpdt', array( 'value' => '2026-12-09 10:00:00', 'compare' => '>=', 'type' => 'DATE' ) ),
			array( 'mpdt', array( 'value' => '2026-12-09', 'compare' => '>=', 'type' => 'TIME' ) ),
		);
		foreach ( $clauses as [ $name, $clause ] ) {
			$this->assertNotSame( 'short-circuit', $this->run_query( $name, $clause )[1], $name . ' ' . wp_json_encode( $clause ) );
		}
	}

	public function test_order_by_date_time_meta_value_matches_core(): void {
		foreach ( array( 'mpdt', 'mpd' ) as $name ) {
			$order = array();
			foreach ( array( $name . 'core', $name ) as $key ) {
				$q             = new WP_Query(
					array(
						'post_type'      => self::TYPE,
						'fields'         => 'ids',
						'posts_per_page' => -1,
						'meta_key'       => $key,
						'orderby'        => 'meta_value',
						'order'          => 'ASC',
					)
				);
				$order[ $key ] = array( array_map( 'intval', $q->posts ), (string) $q->get( 'nfields_mode' ) );
			}
			$this->assertSame( 'short-circuit', $order[ $name ][1] );
			$this->assertSame( $order[ $name . 'core' ][0], $order[ $name ][0], $name );
		}
	}
}
