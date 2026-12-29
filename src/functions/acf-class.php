<?php
/**
 * The `ACF` shim class: themes and plugins check `class_exists( 'ACF' )` and call `acf()`.
 * Loaded only in standalone mode (real ACF absent).
 *
 * @package NF
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName, Generic.Files.OneObjectStructurePerFile

if ( ! class_exists( 'ACF', false ) ) {
	/**
	 * Minimal ACF singleton: version, settings and the field type registry.
	 */
	class ACF {

		/**
		 * Marks this class as NF's shim, so NF stays standalone when the shim is loaded before plugins.
		 */
		public const NFIELDS_SHIM = true;

		/**
		 * Version of the ACF API NF implements.
		 *
		 * @var string
		 */
		public $version = '';

		/**
		 * Settings array (read through get_setting()).
		 *
		 * @var array<string,mixed>
		 */
		public $settings = array();

		/**
		 * Field type registry.
		 *
		 * @var \NFields\Acf\FieldTypes
		 */
		public $fields;

		/**
		 * Wire the shim to NF's services.
		 */
		public function __construct() {
			$this->version = (string) \NFields\Plugin::settings()->get( 'version' );
			$this->fields  = \NFields\Plugin::fieldTypes();
		}

		/**
		 * A setting.
		 *
		 * @param string $name  Setting name.
		 * @param mixed  $value Fallback.
		 * @return mixed
		 */
		public function get_setting( $name, $value = null ) {
			return \NFields\Plugin::settings()->get( (string) $name, $value );
		}

		/**
		 * Whether a setting exists.
		 *
		 * @param string $name Setting name.
		 * @return bool
		 */
		public function has_setting( $name ) {
			return \NFields\Plugin::settings()->has( (string) $name );
		}

		/**
		 * Set a setting.
		 *
		 * @param string $name  Setting name.
		 * @param mixed  $value Value.
		 * @return bool
		 */
		public function update_setting( $name, $value ) {
			return \NFields\Plugin::settings()->update( (string) $name, $value );
		}
	}
}
