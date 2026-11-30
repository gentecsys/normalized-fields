<?php
/**
 * The `ACF` shim class: themes and plugins check `class_exists( 'ACF' )` and call `acf()`.
 * Loaded only in standalone mode (real ACF absent).
 *
 * @package NF
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.ValidFunctionName, Generic.Files.OneObjectStructurePerFile

if ( ! class_exists( 'ACF', false ) ) {
	/**
	 * Minimal ACF singleton: version, settings and the field type registry.
	 */
	class ACF {

		/**
		 * Version of the ACF API NF implements.
		 *
		 * @var string
		 */
		public $version = '6.8.11';

		/**
		 * Settings array (read through get_setting()).
		 *
		 * @var array<string,mixed>
		 */
		public $settings = array();

		/**
		 * Field type registry.
		 *
		 * @var \NF\Acf\FieldTypes
		 */
		public $fields;

		/**
		 * Wire the shim to NF's services.
		 */
		public function __construct() {
			$this->version = (string) \NF\Plugin::settings()->get( 'version' );
			$this->fields  = \NF\Plugin::fieldTypes();
		}

		/**
		 * A setting.
		 *
		 * @param string $name  Setting name.
		 * @param mixed  $value Fallback.
		 * @return mixed
		 */
		public function get_setting( $name, $value = null ) {
			return \NF\Plugin::settings()->get( (string) $name, $value );
		}

		/**
		 * Whether a setting exists.
		 *
		 * @param string $name Setting name.
		 * @return bool
		 */
		public function has_setting( $name ) {
			return \NF\Plugin::settings()->has( (string) $name );
		}

		/**
		 * Set a setting.
		 *
		 * @param string $name  Setting name.
		 * @param mixed  $value Value.
		 * @return bool
		 */
		public function update_setting( $name, $value ) {
			return \NF\Plugin::settings()->update( (string) $name, $value );
		}
	}
}

if ( ! function_exists( 'acf' ) ) {
	/**
	 * The ACF singleton.
	 *
	 * @return ACF
	 */
	function acf() {
		static $instance = null;
		return $instance ??= new ACF();
	}
}
