<?php
/**
 * Descriptor of a built-in ACF field type, as `acf_get_field_type()` returns it.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

/**
 * Name, label and category of a built-in type. Rendering is not part of NF's standalone mode.
 */
final class BuiltinFieldType {

	/**
	 * Built-in type names and their categories.
	 */
	public const NAMES = array(
		'text'             => 'basic',
		'textarea'         => 'basic',
		'number'           => 'basic',
		'range'            => 'basic',
		'email'            => 'basic',
		'url'              => 'basic',
		'password'         => 'basic',
		'image'            => 'content',
		'file'             => 'content',
		'wysiwyg'          => 'content',
		'oembed'           => 'content',
		'gallery'          => 'content',
		'select'           => 'choice',
		'checkbox'         => 'choice',
		'radio'            => 'choice',
		'button_group'     => 'choice',
		'true_false'       => 'choice',
		'link'             => 'relational',
		'post_object'      => 'relational',
		'page_link'        => 'relational',
		'relationship'     => 'relational',
		'taxonomy'         => 'relational',
		'user'             => 'relational',
		'google_map'       => 'jquery',
		'date_picker'      => 'jquery',
		'date_time_picker' => 'jquery',
		'time_picker'      => 'jquery',
		'color_picker'     => 'jquery',
		'message'          => 'layout',
		'accordion'        => 'layout',
		'tab'              => 'layout',
		'group'            => 'layout',
		'repeater'         => 'layout',
		'clone'            => 'layout',
	);

	/**
	 * Type label.
	 *
	 * @var string
	 */
	public string $label;

	/**
	 * Build a descriptor.
	 *
	 * @param string $name     Type name.
	 * @param string $category Category.
	 */
	public function __construct( public string $name, public string $category ) {
		$this->label = ucwords( str_replace( '_', ' ', $name ) );
	}
}
