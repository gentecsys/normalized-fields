<?php
/**
 * Fields named as a post column is: a query on the field reads the field.
 *
 * @package NF
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.SlowDBQuery,Squiz.Commenting.FunctionComment.Missing,Generic.Commenting.DocComment.MissingShort

use NFields\Pivot\Pivot;
use NFields\Query\Hybrid;
use NFields\Query\PreQuery;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * @covers \NFields\Query\ArgsTranslator
 * @covers \NFields\Query\Compiler
 */
final class FieldNameTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_fn_item';

	/** @var array<int,array{0:string,1:array{0:object,1:string},2:int}> */
	private array $hooks = array();

	/** @var Store */
	private Store $store;

	/** @var int[] Post IDs by field value. */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
	}

	public function tear_down() {
		foreach ( $this->hooks as list( $tag, $callback, $priority ) ) {
			remove_filter( $tag, $callback, $priority );
		}
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Fields by name, and the pivot slot to give them.
	 *
	 * @return array<string,array{0:string,1:DataTable,2:string}>
	 */
	public function names(): array {
		$out = array();
		foreach ( array( 'date', 'modified', 'author', 'parent', 'menu_order', 'ID', 'title', 'post_title' ) as $name ) {
			$out[ $name . ', date' ]           = array( $name, DataTable::Date, '' );
			$out[ $name . ', date in slot' ]   = array( $name, DataTable::Date, 't1' );
			$out[ $name . ', number' ]         = array( $name, DataTable::Int, '' );
			$out[ $name . ', number in slot' ] = array( $name, DataTable::Int, 'i1' );
			$out[ $name . ', text' ]           = array( $name, DataTable::Str, '' );
		}
		return $out;
	}

	/**
	 * @dataProvider names
	 *
	 * @param string    $name  Field name.
	 * @param DataTable $table Its table.
	 * @param string    $slot  Its slot.
	 */
	public function test_query_on_the_field( string $name, DataTable $table, string $slot ): void {
		$db  = nfields_db();
		$key = 'field_t323k_' . strtolower( $name . '_' . $table->value );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ? OR ( parent_id = 0 AND field_name = ? )', array( 'field_t323k%', $name ) ); // Other tests leave fields behind.
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( $key, $name, $table );
		$this->store = new Store( $db, $fields );
		$pivot       = new Pivot( $db, $fields, $this->store );
		$pid         = $pivot->setId( ObjectType::Post, self::TYPE );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $pid ) );
		if ( '' !== $slot ) {
			$pivot->assignSlot( $pid, $key, $slot );
		}
		$value = static fn( int $v ): string => DataTable::Date === $table ? "200{$v}-01-01 00:00:00" : (string) $v;
		foreach ( array( 3, 1, 2 ) as $v ) {
			$id              = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
			$this->ids[ $v ] = $id;
			$this->store->set( ObjectType::Post, $id, $key, $value( $v ) );
			$pivot->sync(
				$pid,
				$id,
				array(
					'status' => 1,
					'title'  => 'x' . ( 9 - $v ),
				)
			);
		}
		$context = new QueryContext( $db, $pivot, $pivot->dictionary(), static fn(): string => 'date_time_picker' );
		$pre     = new PreQuery( $context );
		$hybrid  = new Hybrid( $context, $pre );
		$pre->register();
		$hybrid->register();
		$this->hooks = array(
			array( 'posts_pre_query', array( $pre, 'answer' ), 10 ),
			array( 'found_posts_query', array( $pre, 'foundPostsQuery' ), 10 ),
			array( 'found_posts', array( $pre, 'foundPosts' ), 1 ),
			array( 'pre_get_posts', array( $hybrid, 'apply' ), 9999 ),
			array( 'posts_pre_query', array( $hybrid, 'guardHandBack' ), 20 ),
			array( 'found_posts', array( $hybrid, 'foundPosts' ), 1 ),
			array( 'the_posts', array( $hybrid, 'restorePaging' ), 1 ),
		);
		$type        = DataTable::Int === $table ? array( 'type' => 'NUMERIC' ) : array();
		$base        = array(
			'post_type' => self::TYPE,
			'fields'    => 'ids',
		);
		$query       = static fn( array $args ): array => ( new WP_Query( $base + $args ) )->posts;
		$one         = array(
			'key'   => $name,
			'value' => $value( 2 ),
		);
		$this->assertSame( array( $this->ids[2] ), $query( array( 'meta_query' => array( $one + $type ) ) ) );
		$or = array(
			'relation' => 'OR',
			$one + $type,
			array( 'value' => $value( 3 ) ) + $one + $type,
		);
		$this->assertEqualsCanonicalizing( array( $this->ids[2], $this->ids[3] ), $query( array( 'meta_query' => $or ) ) );
		$sort = array(
			'meta_key' => $name,
			'orderby'  => DataTable::Int === $table ? 'meta_value_num' : 'meta_value',
			'order'    => 'ASC',
		);
		$this->assertSame( array( $this->ids[1], $this->ids[2], $this->ids[3] ), $query( $sort ) );
		$this->assertSame( array( $this->ids[2] ), $query( array( 'author__not_in' => array( 987654 ) ) + $sort + array( 'meta_query' => array( $one + $type ) ) ) );
		if ( '' !== $slot ) {
			$this->assertSame(
				'short-circuit',
				( new WP_Query( $base + $sort ) )->get( 'nfields_mode' )
			);
		}
	}
}
