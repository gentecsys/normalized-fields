<?php
/**
 * Term and user queries from registered collections to results.
 *
 * @package NF
 */

use NFields\Pivot\FieldScope;
use NFields\Pivot\Pivot;
use NFields\Pivot\SlotAssigner;
use NFields\Pivot\SlotSync;
use NFields\Plugin;
use NFields\Storage\ObjectType;

/**
 * Collections on a taxonomy or on users get their sets, and nfields_query() finds and sorts terms and users.
 */
class TermUserQueryTest extends WP_UnitTestCase {

	private const TAX = 'nfields_tuq_tax';

	private const TYPE = 'nfields_tuq_type';

	/**
	 * Collections: `rank` exists on posts, terms and users under three keys.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $groups = array();

	/**
	 * Register the collections and their sets.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->clean();
		register_post_type( self::TYPE );
		register_taxonomy( self::TAX, self::TYPE );
		foreach ( array(
			'post' => array( 'post_type', self::TYPE ),
			'term' => array( 'taxonomy', self::TAX ),
			'user' => array( 'user_form', 'all' ),
		) as $on => $rule ) {
			$this->groups[] = array(
				'key'      => 'group_tuq_' . $on,
				'title'    => $on,
				'location' => array(
					array(
						array(
							'param'    => $rule[0],
							'operator' => '==',
							'value'    => $rule[1],
						),
					),
				),
				'fields'   => array(
					array(
						'key'  => 'field_tuq_rank_' . $on,
						'name' => 'tuq_rank',
						'type' => 'number',
					),
				),
			);
		}
		$groups = $this->groups;
		FieldScope::useSource(
			new class( $groups ) extends NFields\Migration\AcfSource {
				/**
				 * Constructor.
				 *
				 * @param array<int,array<string,mixed>> $all Groups.
				 */
				public function __construct( private array $all ) {}

				/**
				 * The groups.
				 *
				 * @return array<int,array<string,mixed>>
				 */
				public function groups(): array {
					return $this->all;
				}
			}
		);
		( new SlotSync() )->syncGroups( $groups );
	}

	/**
	 * Remove the sets and fields.
	 */
	public function tear_down() {
		FieldScope::flush();
		$this->clean();
		parent::tear_down();
	}

	/**
	 * Remove what a test left.
	 */
	private function clean(): void {
		$db = nfields_db();
		foreach ( array( array( ObjectType::Post, self::TYPE ), array( ObjectType::Term, self::TAX ), array( ObjectType::User, '' ) ) as [ $type, $subtype ] ) {
			$id = $this->pivot()->findSetId( $type, $subtype );
			if ( null !== $id ) {
				$this->pivot()->clearPending( $id );
				foreach ( array( 'nfields_pivot', 'nfields_pivot_slots', 'nfields_pivot_sets' ) as $table ) {
					$db->execute( 'DELETE FROM ' . $db->table( $table ) . ' WHERE pivot_id = ?', array( $id ) );
				}
			}
		}
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_tuq%' ) );
		Plugin::fields()->flush();
		Pivot::definitionsChanged();
	}

	/**
	 * Pivot service.
	 *
	 * @return Pivot
	 */
	private function pivot(): Pivot {
		return new Pivot( nfields_db(), Plugin::fields(), Plugin::store() );
	}

	/**
	 * Fill a set as its rebuild job does.
	 *
	 * @param ObjectType $type    Object type.
	 * @param string     $subtype Subtype.
	 */
	private function fill( ObjectType $type, string $subtype ): void {
		$id = $this->pivot()->findSetId( $type, $subtype );
		$this->assertNotNull( $id );
		$this->pivot()->rebuildFromCore( $id );
		$this->pivot()->clearPending( $id );
		Pivot::definitionsChanged();
	}

	/**
	 * Location rules name their target; a rule that excludes, or matches every taxonomy, names none.
	 */
	public function test_targets(): void {
		$rule = static fn( string $param, string $value, string $operator = '==' ): array => array(
			array(
				array(
					'param'    => $param,
					'operator' => $operator,
					'value'    => $value,
				),
			),
		);
		$this->assertSame( array( 'term:genre' ), SlotAssigner::targets( array( 'location' => $rule( 'taxonomy', 'genre' ) ) ) );
		$this->assertSame( array(), SlotAssigner::targets( array( 'location' => $rule( 'taxonomy', 'genre', '!=' ) ) ) );
		$this->assertSame( array(), SlotAssigner::targets( array( 'location' => $rule( 'taxonomy', 'all' ) ) ) );
		$this->assertSame( array( SlotAssigner::USERS ), SlotAssigner::targets( array( 'location' => array_merge( $rule( 'user_role', 'editor' ), $rule( 'user_form', 'all' ) ) ) ) );
		$this->assertSame( array(), SlotAssigner::targets( array( 'location' => $rule( 'current_user_role', 'editor' ) ) ) );
		$this->assertSame( array( ObjectType::Post, 'user' ), SlotAssigner::parse( 'user' ) );
		$this->assertSame( array( ObjectType::User, '' ), SlotAssigner::parse( SlotAssigner::USERS ) );
	}

	/**
	 * Terms are found by their own field, sorted by it and by name, and follow later changes and deletes.
	 */
	public function test_term_query(): void {
		$ids = array();
		foreach ( array(
			'Cello' => 3,
			'Alto'  => 9,
			'Bass'  => 5,
		) as $name => $rank ) {
			$ids[ $name ] = self::factory()->term->create(
				array(
					'taxonomy' => self::TAX,
					'name'     => $name,
				)
			);
			Plugin::store()->set( ObjectType::Term, $ids[ $name ], 'field_tuq_rank_term', $rank );
		}
		$this->fill( ObjectType::Term, self::TAX );
		$names = static fn( $query ): array => wp_list_pluck( $query->terms(), 'name' );
		$this->assertSame( array( 'Bass', 'Alto' ), $names( nfields_query( 'term:' . self::TAX )->where( 'tuq_rank', '>', 4 )->orderBy( 'tuq_rank' ) ) );
		$this->assertSame( array( 'Alto', 'Bass', 'Cello' ), $names( nfields_query( 'term:' . self::TAX )->orderBy( 'title' ) ) );

		Plugin::store()->set( ObjectType::Term, $ids['Cello'], 'field_tuq_rank_term', 20 );
		wp_delete_term( $ids['Alto'], self::TAX );
		$this->pivot()->syncObject( (int) $this->pivot()->findSetId( ObjectType::Term, self::TAX ), $ids['Cello'] );
		$this->assertSame( array( 'Cello', 'Bass' ), $names( nfields_query( 'term:' . self::TAX )->where( 'tuq_rank', '>', 4 )->orderBy( 'tuq_rank', 'DESC' ) ) );
	}

	/**
	 * Users are found by the field attached to users, not by the same name on posts.
	 */
	public function test_user_query(): void {
		$low  = self::factory()->user->create( array( 'display_name' => 'Zoe' ) );
		$high = self::factory()->user->create( array( 'display_name' => 'Ada' ) );
		Plugin::store()->set( ObjectType::User, $low, 'field_tuq_rank_user', 1 );
		Plugin::store()->set( ObjectType::User, $high, 'field_tuq_rank_user', 8 );
		$this->fill( ObjectType::User, '' );
		$this->assertSame( array( $high ), wp_list_pluck( nfields_query( 'user' )->where( 'tuq_rank', '>=', 5 )->users(), 'ID' ) );
		$this->assertSame( array( $high, $low ), wp_list_pluck( nfields_query( 'user' )->where( 'tuq_rank', '>', 0 )->orderBy( 'title' )->users(), 'ID' ) );
	}

	/**
	 * A name shared by posts, terms and users resolves to the field of the object it is saved on.
	 */
	public function test_shared_name_resolves_per_object(): void {
		$names = new NFields\Acf\FieldNames( nfields_db(), Plugin::fields() );
		$term  = self::factory()->term->create( array( 'taxonomy' => self::TAX ) );
		$post  = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$this->assertSame( 'field_tuq_rank_term', $names->byName( 'tuq_rank', ObjectType::Term, $term )['key'] );
		$this->assertSame( 'field_tuq_rank_user', $names->byName( 'tuq_rank', ObjectType::User, 1 )['key'] );
		$this->assertSame( 'field_tuq_rank_post', $names->byName( 'tuq_rank', ObjectType::Post, $post )['key'] );
	}

	/**
	 * A first save by name goes to the field attached to the object, whichever field was registered last.
	 */
	public function test_save_by_name_uses_attached_field(): void {
		$registry = new NFields\Acf\LocalRegistry( static fn(): array => array() );
		foreach ( $this->groups as $group ) {
			$registry->addGroup( $group );
		}
		$db     = nfields_db();
		$holds  = static fn( ObjectType $type, int $id, array $row ): bool => null !== Plugin::store()->get( $type, $id, (string) $row['field_key'] );
		$names  = new NFields\Acf\FieldNames( $db, Plugin::fields(), null, $holds );
		$reader = new NFields\Acf\Reader( Plugin::store(), Plugin::loader(), $names, static fn( string $key ): array|false => $registry->field( $key ) );
		$term   = self::factory()->term->create( array( 'taxonomy' => self::TAX ) );
		$post   = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$user   = self::factory()->user->create();
		$key    = static fn( mixed $id ): string => (string) ( $reader->maybeField( 'tuq_rank', $id, false )['key'] ?? '' );
		$this->assertSame( 'field_tuq_rank_user', $registry->field( 'tuq_rank' )['key'] );
		$this->assertSame( 'field_tuq_rank_term', $key( 'term_' . $term ) );
		$this->assertSame( 'field_tuq_rank_post', $key( $post ) );
		$this->assertSame( 'field_tuq_rank_user', $key( 'user_' . $user ) );

		// A post keeps the field its value was saved with.
		Plugin::store()->set( ObjectType::Post, $post, 'field_tuq_rank_user', 4 );
		$reader->flush();
		$this->assertSame( 'field_tuq_rank_user', $key( $post ) );
	}
}
