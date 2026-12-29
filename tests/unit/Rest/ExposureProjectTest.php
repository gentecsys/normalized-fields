<?php
/**
 * Series and Group projection over values read from the real store (raw rows are keyed by sub-field key).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Rest\Exposure;

/**
 * Exposure::project() with the unformatted reader.
 */
class ExposureProjectTest extends WP_UnitTestCase {

	/**
	 * Local registry state saved before the test.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Restore the local registry.
	 */
	public function tear_down() {
		if ( array() !== $this->registry ) {
			$local = NFields\Plugin::localRegistry();
			foreach ( $this->registry as $name => $value ) {
				( new ReflectionProperty( $local, $name ) )->setValue( $local, $value );
			}
			$this->registry = array();
		}
		parent::tear_down();
	}

	/**
	 * Raw Series rows (keyed by sub-field key) project to name-keyed rows, hidden sub-fields dropped.
	 */
	public function test_project_accepts_rows_keyed_by_key_or_name(): void {
		$field    = array(
			'key'          => 'field_p_rows',
			'name'         => 'p_rows',
			'type'         => 'repeater',
			'show_in_rest' => 1,
			'sub_fields'   => array(
				array( 'key' => 'field_p_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1 ),
				array( 'key' => 'field_p_b', 'name' => 'b', 'type' => 'text' ),
			),
		);
		$exposure = new Exposure();
		$expected = array( array( 'a' => 'x' ) );
		$this->assertSame( $expected, $exposure->project( $field, array( array( 'field_p_a' => 'x', 'field_p_b' => 'y' ) ), array() ) );
		$this->assertSame( $expected, $exposure->project( $field, array( array( 'a' => 'x', 'b' => 'y' ) ), array() ) );
		$this->assertSame( $expected, $exposure->project( $field, array( array( 'field_p_a' => 'x' ) ), array( 'a' ) ) );

		$group         = $field;
		$group['type'] = 'group';
		$this->assertEquals( (object) array( 'a' => 'x' ), $exposure->project( $group, array( 'field_p_a' => 'x', 'field_p_b' => 'y' ), array() ) );
	}

	/**
	 * The real reader (`get_field( name, id, false )`) returns key-keyed rows; they come out projected.
	 */
	public function test_real_reader_series_projects(): void {
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$local = NFields\Plugin::localRegistry();
		foreach ( array( 'groups', 'fields', 'aliases', 'children' ) as $name ) {
			$this->registry[ $name ] = ( new ReflectionProperty( $local, $name ) )->getValue( $local );
		}
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		acf_add_local_field_group(
			array(
				'key'      => 'group_nfields_proj',
				'title'    => 'Proj',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array(
						'key'          => 'field_nfields_proj_rows',
						'name'         => 'nfields_proj_rows',
						'type'         => 'repeater',
						'show_in_rest' => 1,
						'sub_fields'   => array(
							array( 'key' => 'field_nfields_proj_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1 ),
						),
					),
				),
			)
		);
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		update_field( 'field_nfields_proj_rows', array( array( 'field_nfields_proj_a' => 'one' ), array( 'field_nfields_proj_a' => 'two' ) ), $id );
		$field = acf_get_field( 'field_nfields_proj_rows' );
		$raw   = get_field( 'nfields_proj_rows', $id, false );
		$this->assertSame(
			array( array( 'a' => 'one' ), array( 'a' => 'two' ) ),
			( new Exposure() )->project( $field, $raw, array() )
		);
	}
}
