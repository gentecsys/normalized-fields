<?php
/**
 * ACF's field filters without ACF.
 *
 * @package NF
 */

use NFields\Acf\FieldHooks;
use NFields\Acf\LocalRegistry;
use NFields\Rest\AdminObjectFormController;
use NFields\Rest\Headers;

/**
 * `acf/load_field`, `acf/prepare_field`, `acf/update_field` and the metadata short circuits.
 */
class FieldHooksTest extends WP_UnitTestCase {

	/**
	 * Registry with one collection on posts.
	 *
	 * @var LocalRegistry
	 */
	private LocalRegistry $registry;

	/**
	 * Register the collection.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$this->registry = new LocalRegistry( static fn(): array => array() );
		$this->registry->addGroup(
			array(
				'key'      => 'group_fh',
				'title'    => 'Hooks',
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
				'fields'   => array(
					array(
						'key'     => 'field_fh_size',
						'name'    => 'fh_size',
						'label'   => 'Size',
						'type'    => 'select',
						'choices' => array( 's' => 'Small' ),
					),
					array(
						'key'   => 'field_fh_note',
						'name'  => 'fh_note',
						'label' => 'Note',
						'type'  => 'text',
					),
					array(
						'key'        => 'field_fh_rows',
						'name'       => 'fh_rows',
						'label'      => 'Rows',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'      => 'field_fh_cell',
								'name'     => 'cell',
								'label'    => 'Cell',
								'type'     => 'text',
								'required' => 1,
							),
						),
					),
				),
			)
		);
	}

	/**
	 * The filters run in ACF's order, once per field, and leave the registered definition alone.
	 */
	public function test_load_field(): void {
		$seen = array();
		foreach ( array( '', '/type=select', '/name=fh_size', '/key=field_fh_size' ) as $suffix ) {
			add_filter(
				'acf/load_field' . $suffix,
				static function ( $field ) use ( &$seen, $suffix ) {
					if ( 'field_fh_size' === $field['key'] ) {
						$seen[]                                   = $suffix;
						$field['choices'][ 'c' . count( $seen ) ] = 'Added';
					}
					return $field;
				}
			);
		}
		$this->assertSame( array( 's', 'c1', 'c2', 'c3', 'c4' ), array_keys( $this->registry->loaded( 'fh_size' )['choices'] ) );
		$this->registry->loaded( 'field_fh_size' );
		$this->registry->loadedFields( 'group_fh' );
		$this->assertSame( array( '', '/type=select', '/name=fh_size', '/key=field_fh_size' ), $seen );
		$this->assertSame( array( 's' ), array_keys( $this->registry->field( 'fh_size' )['choices'] ) );
		$this->assertSame( array( 's' ), array_keys( $this->registry->fields( 'group_fh' )[0]['choices'] ) );
	}

	/**
	 * Sub-fields are filtered too, a callback that returns false removes the field, and the key can't change.
	 */
	public function test_load_field_nested_removed_and_key(): void {
		add_filter( 'acf/load_field/name=cell', static fn( $field ) => array_merge( $field, array( 'label' => 'Changed' ) ) );
		add_filter( 'acf/load_field/name=fh_note', '__return_false' );
		add_filter( 'acf/load_field/name=fh_size', static fn( $field ) => array_merge( $field, array( 'key' => 'field_other' ) ) );
		$fields = $this->registry->loadedFields( 'group_fh' );
		$this->assertSame( array( 'field_fh_size', 'field_fh_rows' ), array_column( $fields, 'key' ) );
		$this->assertSame( 'Changed', $fields[1]['sub_fields'][0]['label'] );
		$this->assertFalse( $this->registry->loaded( 'fh_note' ) );
	}

	/**
	 * A callback may ask for its own field, and what others see meanwhile is not kept.
	 */
	public function test_load_field_recursion(): void {
		add_filter(
			'acf/load_field/name=fh_size',
			function ( $field ) {
				$this->registry->loadedFields( 'group_fh' );
				$field['choices'] = array( 'own' => $this->registry->loaded( 'fh_size' )['choices']['s'] );
				return $field;
			}
		);
		$this->assertSame( array( 'own' => 'Small' ), $this->registry->loaded( 'fh_size' )['choices'] );
		$this->assertSame( array( 'own' => 'Small' ), $this->registry->loadedFields( 'group_fh' )[0]['choices'] );
	}

	/**
	 * Prepared fields carry ACF's form names and the value; key, name and type stay.
	 */
	public function test_prepare_field(): void {
		$seen = null;
		add_filter(
			'acf/prepare_field/name=fh_note',
			static function ( $field ) use ( &$seen ) {
				$seen              = $field;
				$field['value']    = 'filled';
				$field['readonly'] = 1;
				$field['name']     = 'x';
				$field['type']     = 'hidden';
				return $field;
			}
		);
		add_filter( 'acf/prepare_field/key=field_fh_cell', '__return_false' );
		$out = FieldHooks::prepare( $this->registry->loaded( 'fh_note' ), 'old' );
		$this->assertSame( array( 'acf[field_fh_note]', 'fh_note', 'old' ), array( $seen['name'], $seen['_name'], $seen['value'] ) );
		$this->assertSame( array( 'fh_note', 'text', 'filled', 1 ), array( $out['name'], $out['type'], $out['value'], $out['readonly'] ) );
		$this->assertArrayNotHasKey( '_prepare', $out );
		$rows = $this->registry->loaded( 'fh_rows' );
		$this->assertSame( array(), FieldHooks::prepare( $rows )['sub_fields'] );
		$this->assertSame( 0, FieldHooks::withoutHiddenRules( $rows )['sub_fields'][0]['required'] );
	}

	/**
	 * The admin form leaves hidden fields out, shows filled-in values with the saved one beside them, and saves rows
	 * whose hidden sub-field is required.
	 */
	public function test_admin_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = self::factory()->post->create();
		add_filter( 'acf/load_field/name=fh_size', static fn( $field ) => array_merge( $field, array( 'choices' => array( 'xl' => 'Huge' ) ) ) );
		add_filter( 'acf/prepare_field/name=fh_size', static fn( $field ) => array_merge( $field, array( 'value' => 'xl' ) ) );
		add_filter( 'acf/prepare_field/name=fh_note', '__return_false' );
		add_filter( 'acf/prepare_field/name=cell', '__return_false' );
		$form    = new AdminObjectFormController( $this->registry, new Headers(), static fn(): string => 's', static fn(): bool => true );
		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'type', 'post' );
		$request->set_param( 'id', (string) $post );
		$data = $form->form( $request )->get_data();
		$this->assertSame( array( 'field_fh_size', 'field_fh_rows' ), array_column( $data['collections'][0]['fields'], 'key' ) );
		$this->assertSame( array( 'xl' => 'Huge' ), $data['collections'][0]['fields'][0]['choices'] );
		$this->assertArrayNotHasKey( 'value', $data['collections'][0]['fields'][0] );
		$this->assertSame( 'xl', $data['values']->field_fh_size );
		$this->assertSame( array( 'field_fh_size' => 's' ), (array) $data['stored'] );
		$this->assertIsArray( $form->check( $form->target( 'post', (string) $post ), array( 'field_fh_rows' => array( array( 'x' => 1 ) ) ) ) );
	}

	/**
	 * `acf/update_field` changes what is stored, at every level.
	 */
	public function test_update_field(): void {
		add_filter( 'acf/update_field/type=text', static fn( $field ) => array_merge( $field, array( 'instructions' => 'Set' ) ) );
		$out = FieldHooks::update( $this->registry->fields( 'group_fh' ) );
		$this->assertArrayNotHasKey( 'choices', $out[1] );
		$this->assertSame( array( '', 'Set', 'Set' ), array( $out[0]['instructions'], $out[1]['instructions'], $out[2]['sub_fields'][0]['instructions'] ) );
	}

	/**
	 * The metadata filters stop a write or a delete and answer for it.
	 */
	public function test_metadata_short_circuit(): void {
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$post = self::factory()->post->create();
		update_field( 'fh_plain', 'kept', $post );
		$args = array();
		$stop = static function ( $pre, ...$rest ) use ( &$args ) {
			$args[] = $rest;
			return true;
		};
		add_filter( 'acf/pre_update_metadata', $stop, 10, 5 );
		add_filter( 'acf/pre_delete_metadata', $stop, 10, 4 );
		$this->assertTrue( update_field( 'fh_plain', 'new', $post ) );
		delete_field( 'fh_plain', $post );
		$this->assertSame( array( $post, 'fh_plain', 'new', false ), $args[0] );
		$this->assertSame( 'kept', get_post_meta( $post, 'fh_plain', true ) );
	}
}
