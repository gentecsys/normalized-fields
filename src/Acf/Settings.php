<?php
/**
 * ACF settings (`acf_get_setting()`, `acf_update_setting()`), standalone mode only.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

/**
 * Settings store with ACF's defaults. Reads pass through `acf/settings/{name}` as in ACF.
 */
final class Settings {

	/**
	 * Current settings.
	 *
	 * @var array<string,mixed>
	 */
	private array $settings;

	/**
	 * Build the store with ACF's defaults.
	 */
	public function __construct() {
		$this->settings = array(
			'name'                    => 'Advanced Custom Fields',
			'slug'                    => 'advanced-custom-fields',
			'version'                 => '6.8.11',
			'basename'                => plugin_basename( defined( 'NFIELDS_FILE' ) ? NFIELDS_FILE : __FILE__ ),
			'path'                    => defined( 'NFIELDS_PATH' ) ? NFIELDS_PATH : plugin_dir_path( __DIR__ ),
			'url'                     => defined( 'NFIELDS_URL' ) ? NFIELDS_URL : '',
			'show_admin'              => true,
			'show_updates'            => false,
			'stripslashes'            => false,
			'local'                   => true,
			'json'                    => true,
			'save_json'               => '',
			'load_json'               => array(),
			'default_language'        => '',
			'current_language'        => '',
			'capability'              => 'manage_options',
			'uploader'                => 'wp',
			'autoload'                => false,
			'l10n'                    => true,
			'l10n_textdomain'         => '',
			'google_api_key'          => '',
			'google_api_client'       => '',
			'enqueue_google_maps'     => true,
			'enqueue_select2'         => true,
			'enqueue_datepicker'      => true,
			'enqueue_datetimepicker'  => true,
			'select2_version'         => 4,
			'row_index_offset'        => 1,
			'remove_wp_meta_box'      => true,
			'rest_api_enabled'        => true,
			'rest_api_format'         => 'light',
			'rest_api_embed_links'    => true,
			'preload_blocks'          => true,
			'enable_shortcode'        => true,
			'enable_options_pages_ui' => true,
		);
	}

	/**
	 * Whether a setting is defined.
	 *
	 * @param string $name Setting name.
	 * @return bool
	 */
	public function has( string $name ): bool {
		return array_key_exists( $name, $this->settings );
	}

	/**
	 * A setting, filtered through `acf/settings/{name}`.
	 *
	 * @param string $name  Setting name.
	 * @param mixed  $value Fallback when the setting is not defined.
	 * @return mixed
	 */
	public function get( string $name, mixed $value = null ): mixed {
		if ( $this->has( $name ) ) {
			$value = $this->settings[ $name ];
		}
		if ( 'save_json' === $name && '' === $value ) {
			$value = get_stylesheet_directory() . '/acf-json';
		}
		return apply_filters( 'acf/settings/' . $name, $value ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
	}

	/**
	 * Set a setting.
	 *
	 * @param string $name  Setting name.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function update( string $name, mixed $value ): bool {
		$this->settings[ $name ] = $value;
		return true;
	}
}
