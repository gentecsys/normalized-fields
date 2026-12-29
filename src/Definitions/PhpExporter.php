<?php
/**
 * Writes stored definitions as PHP a theme can load.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Admin\OptionsPageRegistry;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;
use NFields\Taxonomies\TaxonomyRegistry;
use NFields\Taxonomies\TaxonomyValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a bundle (see Bundle::export()) into one guarded function, hooked on `init`, that calls
 * register_post_type(), register_taxonomy() and acf_add_options_page() with the same arguments NF uses.
 * Labels, descriptions and options page titles are wrapped in `__()` with the text domain given.
 */
final class PhpExporter {

	/**
	 * Default target file, relative to the theme.
	 */
	public const TARGET = 'inc/nfields-registrations.php';

	/**
	 * Text arguments that are translated.
	 */
	private const TRANSLATED = array( 'label', 'description', 'page_title', 'menu_title', 'update_button', 'updated_message' );

	/**
	 * Text domain used for every translated string.
	 *
	 * @var string
	 */
	private string $domain = 'default';

	/**
	 * Clean a text domain or function name: lower case letters, digits, dashes and underscores.
	 *
	 * @param string $value Input.
	 * @param string $fallback Used when nothing is left.
	 * @return string
	 */
	public static function clean( string $value, string $fallback ): string {
		$value = strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $value ) );
		return '' === $value ? $fallback : $value;
	}

	/**
	 * Build the file.
	 *
	 * @param array<string,mixed> $bundle      Bundle with `post_types`, `taxonomies`, `options_pages`.
	 * @param string              $text_domain Text domain for every translated string.
	 * @param string              $name        Name of the function hooked on `init`.
	 * @return string PHP source.
	 */
	public function emit( array $bundle, string $text_domain, string $name = 'nfields_registrations' ): string {
		$this->domain = self::clean( $text_domain, 'default' );
		$name         = str_replace( '-', '_', self::clean( $name, 'nfields_registrations' ) );
		if ( ! str_starts_with( $name, 'nfields_' ) ) {
			// A prefix keeps the name clear of PHP keywords and built-in functions.
			$name = 'nfields_' . $name;
		}

		$calls = array();
		foreach ( (array) ( $bundle['post_types'] ?? array() ) as $def ) {
			if ( is_array( $def ) && '' !== (string) ( $def['key'] ?? '' ) && ( ! isset( $def['active'] ) || $def['active'] ) ) {
				$def     = $def + PostTypeValidator::defaults();
				$calls[] = $this->call( 'register_post_type', array( $def['key'] ), PostTypeRegistry::args( $def ), (string) $def['key'] );
			}
		}
		foreach ( (array) ( $bundle['taxonomies'] ?? array() ) as $def ) {
			if ( is_array( $def ) && '' !== (string) ( $def['key'] ?? '' ) && ( ! isset( $def['active'] ) || $def['active'] ) ) {
				$def     = $def + TaxonomyValidator::defaults();
				$calls[] = $this->call(
					'register_taxonomy',
					array( $def['key'], array_values( (array) $def['object_types'] ) ),
					TaxonomyRegistry::args( $def ),
					(string) $def['key']
				);
			}
		}
		$pages = array_values( (array) ( $bundle['options_pages'] ?? array() ) );
		usort( $pages, static fn( $a, $b ) => (int) ( '' !== (string) ( $a['parent'] ?? '' ) ) <=> (int) ( '' !== (string) ( $b['parent'] ?? '' ) ) );
		foreach ( $pages as $def ) {
			if ( is_array( $def ) && '' !== (string) ( $def['slug'] ?? '' ) && ( ! isset( $def['active'] ) || $def['active'] ) ) {
				$page = OptionsPageRegistry::toAcf( OptionsPageRegistry::normalise( $def ) );
				// An empty button text or message means "the default": left out, ACF fills in its own.
				foreach ( array( 'update_button', 'updated_message' ) as $text ) {
					if ( '' === $page[ $text ] ) {
						unset( $page[ $text ] );
					}
				}
				$sub     = '' !== (string) $page['parent_slug'];
				$calls[] = $this->call( $sub ? 'acf_add_options_sub_page' : 'acf_add_options_page', array(), $sub ? $page : array_diff_key( $page, array( 'parent_slug' => 1 ) ), (string) $page['menu_slug'] );
			}
		}

		$out  = "<?php\n";
		$out .= "/**\n * Post types, taxonomies and options pages exported from Normalized Fields.\n *\n * @package " . $this->domain . "\n */\n\n";
		$out .= "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\n";
		$out .= "if ( ! function_exists( '" . $name . "' ) ) {\n";
		$out .= "\t/**\n\t * Register the exported definitions.\n\t *\n\t * @return void\n\t */\n";
		$out .= "\tfunction " . $name . "() {\n";
		$out .= implode( "\n", $calls );
		$out .= "\t}\n";
		$out .= "\tadd_action( 'init', '" . $name . "' );\n";
		$out .= "}\n";
		return $out;
	}

	/**
	 * One registration call, with a guard so a key registered earlier is left alone.
	 *
	 * @param string       $callee  Function.
	 * @param array<mixed> $lead    Arguments before the array.
	 * @param array<mixed> $args    The array argument.
	 * @param string       $subject Key, for the guard.
	 * @return string
	 */
	private function call( string $callee, array $lead, array $args, string $subject ): string {
		$guard = array(
			'register_post_type'       => 'post_type_exists',
			'register_taxonomy'        => 'taxonomy_exists',
			'acf_add_options_page'     => '',
			'acf_add_options_sub_page' => '',
		)[ $callee ];
		$pad   = "\t\t";
		$open  = $pad . "\t";
		$out   = $pad . ( '' !== $guard ? 'if ( ! ' . $guard . '( ' . $this->scalar( $subject ) . ' ) ) {' : "if ( function_exists( '" . $callee . "' ) ) {" ) . "\n";
		$parts = array();
		foreach ( $lead as $value ) {
			$parts[] = $open . "\t" . $this->value( $value, strlen( $open ) + 1 );
		}
		$parts[] = $open . "\t" . $this->value( $args, strlen( $open ) + 1 );
		$out    .= $open . $callee . "(\n" . implode( ",\n", $parts ) . ",\n" . $open . ");\n";
		$out    .= $pad . "}\n";
		return $out;
	}

	/**
	 * Export a value as WordPress-style PHP.
	 *
	 * @param mixed  $value  Value.
	 * @param int    $indent Tabs of the line the value starts on.
	 * @param string $name   Key the value sits under; every string in `labels` is translated.
	 * @return string
	 */
	private function value( mixed $value, int $indent, string $name = '' ): string {
		if ( ! is_array( $value ) ) {
			return $this->scalar( $value );
		}
		if ( array() === $value ) {
			return 'array()';
		}
		$is_list = array_is_list( $value );
		if ( $is_list && ! array_filter( $value, 'is_array' ) ) {
			return 'array( ' . implode( ', ', array_map( fn( $v ) => $this->scalar( $v ), $value ) ) . ' )';
		}
		$pad   = str_repeat( "\t", $indent + 1 );
		$width = 0;
		if ( ! $is_list ) {
			foreach ( array_keys( $value ) as $k ) {
				$width = max( $width, strlen( $this->scalar( $k ) ) );
			}
		}
		$out = "array(\n";
		foreach ( $value as $k => $v ) {
			$line = $pad;
			if ( ! $is_list ) {
				$key   = $this->scalar( $k );
				$line .= $key . str_repeat( ' ', $width - strlen( $key ) ) . ' => ';
			}
			if ( is_string( $v ) && '' !== $v && ( 'labels' === $name || in_array( $k, self::TRANSLATED, true ) ) ) {
				$line .= $this->translated( $v );
			} elseif ( is_array( $v ) ) {
				$line .= $this->value( $v, $indent + 1, (string) $k );
			} else {
				$line .= $this->scalar( $v );
			}
			$out .= $line . ",\n";
		}
		return $out . str_repeat( "\t", $indent ) . ')';
	}

	/**
	 * A translated string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function translated( string $text ): string {
		return '__( ' . $this->scalar( $text ) . ', ' . $this->scalar( $this->domain ) . ' )';
	}

	/**
	 * A scalar as a PHP literal, strings in single quotes.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function scalar( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return (string) $value; // A number literal.
		}
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
	}
}
