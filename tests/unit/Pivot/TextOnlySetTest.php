<?php
/**
 * Collections of text fields alone, from sync to results.
 *
 * @package NF
 */

use NFields\Pivot\Pivot;
use NFields\Pivot\SlotAssigner;
use NFields\Pivot\SlotSync;
use NFields\Plugin;
use NFields\Storage\ObjectType;

/**
 * Text fields have no slot, but queries on them need the rows of a set.
 */
class TextOnlySetTest extends WP_UnitTestCase {

	/**
	 * Local registry state before the test, by property name.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Current schema and a post type.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		foreach ( array( 'groups', 'fields', 'aliases', 'children' ) as $name ) {
			$this->registry[ $name ] = ( new ReflectionProperty( Plugin::localRegistry(), $name ) )->getValue( Plugin::localRegistry() );
		}
		register_post_type( 'nfields_tos', array( 'public' => true ) );
		$this->clean();
		$context = new NFields\Query\QueryContext( Plugin::db(), $this->pivot() );
		$pre     = new NFields\Query\PreQuery( $context );
		$pre->register();
		( new NFields\Query\Hybrid( $context, $pre ) )->register();
	}

	/**
	 * Pivot service.
	 *
	 * @return Pivot
	 */
	private function pivot(): Pivot {
		return new Pivot( Plugin::db(), Plugin::fields(), Plugin::store() );
	}

	/**
	 * Remove the sets a test made.
	 */
	private function clean(): void {
		foreach ( array( array( ObjectType::Post, 'nfields_tos' ), array( ObjectType::User, '' ) ) as [ $type, $subtype ] ) {
			$id = $this->pivot()->findSetId( $type, $subtype );
			if ( null !== $id ) {
				$this->pivot()->clearPending( $id );
				foreach ( array( 'nfields_pivot', 'nfields_pivot_slots', 'nfields_pivot_sets' ) as $table ) {
					Plugin::db()->execute( 'DELETE FROM ' . Plugin::db()->table( $table ) . ' WHERE pivot_id = ?', array( $id ) );
				}
			}
		}
		NFields\Pivot\FieldScope::flush();
		Pivot::definitionsChanged();
	}

	/**
	 * Restore the registry.
	 */
	public function tear_down() {
		foreach ( $this->registry as $name => $value ) {
			( new ReflectionProperty( Plugin::localRegistry(), $name ) )->setValue( Plugin::localRegistry(), $value );
		}
		$this->clean();
		unregister_post_type( 'nfields_tos' );
		parent::tear_down();
	}

	/**
	 * Register a collection and return it with its fields.
	 *
	 * @param string $param Location parameter.
	 * @param string $value Location value.
	 * @param string $type  Field type.
	 * @return array<string,mixed>
	 */
	private function group( string $param, string $value, string $type = 'text' ): array {
		$group = array(
			'key'      => 'group_tos_' . $param,
			'title'    => 'Text only',
			'location' => array( array( array( 'param' => $param, 'operator' => '==', 'value' => $value ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'fields'   => array(
				array(
					'key'   => 'field_tos_' . $param,
					'name'  => 'tos_city',
					'label' => 'City',
					'type'  => $type,
				),
			),
		);
		acf_add_local_field_group( $group );
		return $group;
	}

	/**
	 * Run the rebuild of a set to its end.
	 *
	 * @param int $set Set id.
	 */
	private function rebuild( int $set ): void {
		$job   = new NFields\Core\Jobs\PivotRebuildJob( $this->pivot() );
		$state = $job->init( array( 'pivot_id' => $set ) );
		while ( ! $state['done'] ) {
			$state = $job->step( $state );
		}
	}

	/**
	 * Posts saved before the set existed are found by WP_Query while the set fills, and by nfields_query() afterwards.
	 */
	public function test_posts(): void {
		$group = $this->group( 'post_type', 'nfields_tos' );
		$old   = self::factory()->post->create( array( 'post_type' => 'nfields_tos' ) );
		update_field( 'tos_city', 'Varna', $old );
		$this->assertSame( array( 'nfields_tos' => array() ), ( new SlotSync() )->syncGroups( array( $group ) ) );
		$this->assertSame( array(), ( new SlotSync() )->syncGroups( array( $group ) ) );
		$new = self::factory()->post->create( array( 'post_type' => 'nfields_tos' ) );
		update_field( 'tos_city', 'Varna', $new );
		$pivot = $this->pivot();
		$set   = (int) $pivot->findSetId( ObjectType::Post, 'nfields_tos' );
		$this->assertSame( array( SlotAssigner::FILLING ), $pivot->pendingSlots( $set ) );
		$find = static function ( array $more = array() ): array {
			$ids = get_posts(
				$more + array(
					'post_type'   => 'nfields_tos',
					'fields'      => 'ids',
					'numberposts' => 10,
					'meta_query'  => array( array( 'key' => 'tos_city', 'value' => 'Varna' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				)
			);
			sort( $ids );
			return $ids;
		};
		$this->assertSame( array( $old, $new ), $find() );
		$this->assertSame( array( $old, $new ), $find( array( 'author' => (int) get_post( $old )->post_author ) ) );
		$this->rebuild( $set );
		$this->assertSame( array(), $pivot->pendingSlots( $set ) );
		$this->assertSame( array( $old, $new ), $find() );
		$this->assertSame( array( $old, $new ), nfields_query( 'nfields_tos' )->where( 'tos_city', 'Varna' )->orderBy( 'ID', 'ASC' )->ids() );
	}

	/**
	 * Users too; fields that hold no value make no set.
	 */
	public function test_users_and_layout_fields(): void {
		$user = self::factory()->user->create();
		( new SlotSync() )->syncGroups( array( $this->group( 'user_form', 'all' ) ) );
		update_field( 'tos_city', 'Varna', 'user_' . $user );
		$this->rebuild( (int) $this->pivot()->findSetId( ObjectType::User, '' ) );
		$this->assertSame( array( $user ), nfields_query( 'user' )->where( 'tos_city', 'Varna' )->ids() );
		$this->assertSame( array(), ( new SlotSync() )->syncGroups( array( $this->group( 'post_type', 'nfields_tos', 'message' ) ) ) );
		$this->assertNull( $this->pivot()->findSetId( ObjectType::Post, 'nfields_tos' ) );
	}
}
