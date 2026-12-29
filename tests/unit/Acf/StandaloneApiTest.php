<?php
/**
 * Settings, field type registry, raw meta helpers, shortcode and image sizes of the standalone ACF API (WP 3.6f).
 *
 * @package NF
 */

use NFields\Acf\FieldTypes;
use NFields\Acf\ImageSizes;
use NFields\Acf\Metadata;
use NFields\Acf\Settings;

/**
 * Standalone ACF helpers that do not touch NF tables.
 */
class StandaloneApiTest extends WP_UnitTestCase {

	/**
	 * Settings default, update and filter.
	 */
	public function test_settings_defaults_update_and_filter(): void {
		$settings = new Settings();
		$this->assertTrue( $settings->get( 'show_admin' ) );
		$this->assertSame( 'light', $settings->get( 'rest_api_format' ) );
		$this->assertSame( 'fallback', $settings->get( 'unknown_setting', 'fallback' ) );
		$this->assertTrue( $settings->update( 'google_api_key', 'abc' ) );
		$this->assertSame( 'abc', $settings->get( 'google_api_key' ) );
		add_filter(
			'acf/settings/google_api_key',
			static function () {
				return 'filtered';
			}
		);
		$this->assertSame( 'filtered', $settings->get( 'google_api_key' ) );
		remove_all_filters( 'acf/settings/google_api_key' );
		$this->assertStringEndsWith( '/acf-json', $settings->get( 'save_json' ) );
	}

	/**
	 * Field types register by class name or instance and are found by name.
	 */
	public function test_field_type_registry(): void {
		$types = new FieldTypes();
		$one   = new class() {
			/**
			 * Type name.
			 *
			 * @var string
			 */
			public $name = 'nfields_test_type';
		};
		$this->assertSame( $one, $types->add( $one ) );
		$this->assertSame( $one, $types->get( 'nfields_test_type' ) );
		$this->assertTrue( $types->is_field_type( 'nfields_test_type' ) );
		$this->assertNull( $types->get( 'missing' ) );
		$this->assertNull( $types->add( new stdClass() ) );
		$this->assertNull( $types->add( 'No_Such_Class' ) );
	}

	/**
	 * Raw meta helpers on a post, a user and an option.
	 */
	public function test_metadata_round_trip(): void {
		$meta    = new Metadata( new Settings() );
		$post_id = self::factory()->post->create();
		$this->assertNull( $meta->get( $post_id, 'nfields_raw' ) );
		$meta->update( $post_id, 'nfields_raw', 'v' );
		$meta->update( $post_id, 'nfields_raw', 'field_x', true );
		$this->assertSame( 'v', $meta->get( $post_id, 'nfields_raw' ) );
		$this->assertSame( 'field_x', get_post_meta( $post_id, '_nfields_raw', true ) );
		$this->assertSame( 'field_x', $meta->get( $post_id, 'nfields_raw', true ) );
		$this->assertTrue( $meta->delete( $post_id, 'nfields_raw' ) );
		$this->assertNull( $meta->get( $post_id, 'nfields_raw' ) );

		$user_id = self::factory()->user->create();
		$meta->update( 'user_' . $user_id, 'nfields_raw', 'u' );
		$this->assertSame( 'u', get_user_meta( $user_id, 'nfields_raw', true ) );

		$meta->update( 'options', 'nfields_raw', 'o' );
		$this->assertSame( 'o', get_option( 'options_nfields_raw' ) );
		$this->assertSame( 'o', $meta->get( 'options', 'nfields_raw' ) );
		$meta->delete( 'options', 'nfields_raw' );
		$this->assertNull( $meta->get( 'options', 'nfields_raw' ) );
	}

	/**
	 * Image sizes: core sizes first, 'full' last.
	 */
	public function test_image_sizes(): void {
		$sizes = ImageSizes::labels();
		$this->assertSame( array( 'thumbnail', 'medium', 'large' ), array_slice( array_keys( $sizes ), 0, 3 ) );
		$this->assertSame( 'full', array_key_last( $sizes ) );
	}

	/**
	 * The shim class and the global helpers exist in standalone mode.
	 */
	public function test_shim_and_helpers(): void {
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$this->assertTrue( class_exists( 'ACF' ) );
		$this->assertInstanceOf( 'ACF', acf() );
		$this->assertSame( acf()->version, acf_get_setting( 'version' ) );
		$this->assertFalse( acf_is_pro() );
		$this->assertTrue( acf_update_setting( 'nfields_test_setting', 5 ) );
		$this->assertSame( 5, acf()->get_setting( 'nfields_test_setting' ) );
		$this->assertFalse( update_sub_row( 'a', 1, array(), 1 ) );
	}

	/**
	 * Built-in types are found by name; a plugin type extending acf_field registers and hooks its filters.
	 */
	public function test_builtin_and_plugin_field_types(): void {
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$this->assertSame( 'text', acf_get_field_type( 'text' )->name );
		$this->assertSame( 'repeater', acf_get_field_type( 'repeater' )->name );
		$type = new class() extends acf_field {
			/**
			 * Set the name.
			 *
			 * @return void
			 */
			public function initialize() {
				$this->name = 'nfields_plugin_type';
			}

			/**
			 * Format filter.
			 *
			 * @param mixed $value Value.
			 * @return string
			 */
			public function format_value( $value ) {
				return 'formatted:' . $value;
			}
		};
		acf_register_field_type( $type );
		$this->assertSame( $type, acf_get_field_type( 'nfields_plugin_type' ) );
		// phpcs:ignore WordPress.NamingConventions.ValidHookName
		$this->assertSame( 'formatted:x', apply_filters( 'acf/format_value/type=nfields_plugin_type', 'x', 1, array(), false ) );
	}

	/**
	 * The row index follows the `row_index_offset` setting.
	 */
	public function test_row_index_offset(): void {
		$loop = new NFields\Acf\Loop( NFields\Plugin::reader(), new Settings() );
		$this->assertSame( 0, $loop->rowIndex() );
	}
}
