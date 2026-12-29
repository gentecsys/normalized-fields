<?php
/**
 * `acf_field`: the base class third-party field types extend. Loaded only in standalone mode.
 *
 * @package NF
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName, PEAR.NamingConventions.ValidClassName, Squiz.Classes.ValidClassName

if ( ! class_exists( 'acf_field', false ) ) {
	/**
	 * Base class: sets defaults, calls initialize() and wires the value and field filters the subclass defines.
	 */
	class acf_field {

		/**
		 * Type name.
		 *
		 * @var string
		 */
		public $name = '';

		/**
		 * Type label.
		 *
		 * @var string
		 */
		public $label = '';

		/**
		 * Category.
		 *
		 * @var string
		 */
		public $category = 'basic';

		/**
		 * Default field settings.
		 *
		 * @var array<string,mixed>
		 */
		public $defaults = array();

		/**
		 * Translatable strings.
		 *
		 * @var array<string,string>
		 */
		public $l10n = array();

		/**
		 * Whether the type is public.
		 *
		 * @var bool
		 */
		public $public = true;

		/**
		 * Call initialize() and hook the filters the subclass implements.
		 */
		public function __construct() {
			$this->initialize();
			if ( '' === $this->name ) {
				return;
			}
			$filters = array(
				'load_value'     => 'acf/load_value',
				'update_value'   => 'acf/update_value',
				'format_value'   => 'acf/format_value',
				'validate_value' => 'acf/validate_value',
				'load_field'     => 'acf/load_field',
				'update_field'   => 'acf/update_field',
			);
			foreach ( $filters as $method => $hook ) {
				if ( method_exists( $this, $method ) ) {
					add_filter( $hook . '/type=' . $this->name, array( $this, $method ), 10, 4 );
				}
			}
		}

		/**
		 * Override to set name, label, category and defaults.
		 *
		 * @return void
		 */
		public function initialize() {}
	}
}
