<?php
/**
 * Answers Timber 2 meta lookups from NF's ACF-compatible functions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Timber;

/**
 * Serves the Timber 2 filters that Timber's own ACF integration serves when ACF is active, the same way, so
 * templates render alike with ACF and with NF: `timber/{post,term,user}/pre_meta`, `timber/post/meta_object_field`
 * and `timber/term/meta/set`.
 */
final class MetaProvider {

	/**
	 * Field types Timber converts to its own objects with `transform_value`, and the Transformer method for each.
	 */
	private const TRANSFORMED = array(
		'file'             => 'file',
		'image'            => 'image',
		'gallery'          => 'gallery',
		'date_picker'      => 'date',
		'date_time_picker' => 'date',
		'post_object'      => 'postObject',
		'relationship'     => 'relationship',
		'taxonomy'         => 'taxonomy',
		'user'             => 'user',
	);

	/**
	 * Hook the Timber 2 filters.
	 *
	 * @return void
	 */
	public function register(): void {
		// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'timber/post/pre_meta', array( $this, 'postMeta' ), 10, 5 );
		add_filter( 'timber/post/meta_object_field', array( $this, 'metaObject' ), 10, 3 );
		add_filter( 'timber/term/pre_meta', array( $this, 'termMeta' ), 10, 5 );
		add_filter( 'timber/user/pre_meta', array( $this, 'userMeta' ), 10, 5 );
		add_filter( 'timber/term/meta/set', array( $this, 'termSet' ), 10, 4 );
		// phpcs:enable
	}

	/**
	 * `timber/post/pre_meta`.
	 *
	 * @param mixed                $value      Value so far (null lets Timber read raw meta).
	 * @param int                  $post_id    Post ID.
	 * @param string               $field_name Field name.
	 * @param object|null          $post       Timber post.
	 * @param array<string, mixed> $args       `format_value` and `transform_value`.
	 * @return mixed
	 */
	public function postMeta( $value, $post_id, $field_name, $post = null, $args = array() ) {
		return $this->meta( $post_id, $field_name, $args );
	}

	/**
	 * `timber/term/pre_meta`: ACF's `{taxonomy}_{id}`.
	 *
	 * @param mixed                $value      Value so far.
	 * @param int                  $term_id    Term ID.
	 * @param string               $field_name Field name.
	 * @param object|null          $term       Timber term.
	 * @param array<string, mixed> $args       `format_value` and `transform_value`.
	 * @return mixed
	 */
	public function termMeta( $value, $term_id, $field_name, $term = null, $args = array() ) {
		$taxonomy = is_object( $term ) && isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
		return $this->meta( $taxonomy . '_' . $term_id, $field_name, $args );
	}

	/**
	 * `timber/user/pre_meta`: ACF's `user_{id}`.
	 *
	 * @param mixed                $value      Value so far.
	 * @param int                  $user_id    User ID.
	 * @param string               $field_name Field name.
	 * @param object|null          $user       Timber user.
	 * @param array<string, mixed> $args       `format_value` and `transform_value`.
	 * @return mixed
	 */
	public function userMeta( $value, $user_id, $field_name, $user = null, $args = array() ) {
		return $this->meta( 'user_' . $user_id, $field_name, $args );
	}

	/**
	 * `timber/post/meta_object_field`: the field object.
	 *
	 * @param mixed  $value      Value so far.
	 * @param int    $post_id    Post ID.
	 * @param string $field_name Field name.
	 * @return mixed
	 */
	public function metaObject( $value, $post_id, $field_name ) {
		return get_field_object( $field_name, $post_id );
	}

	/**
	 * `timber/term/meta/set`: `Term::update()` writes the field.
	 *
	 * @param mixed  $value   Value.
	 * @param string $field   Field name.
	 * @param int    $term_id Term ID.
	 * @param object $term    Timber term.
	 * @return mixed
	 */
	public function termSet( $value, $field, $term_id, $term ) {
		$taxonomy = is_object( $term ) && isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
		update_field( $field, $value, $taxonomy . '_' . $term_id );
		return $value;
	}

	/**
	 * The value Timber's ACF integration would return: `get_field()`, or with `transform_value` the formatted value
	 * where Timber's conversions replace the return formats of the transformed types (sub-fields included).
	 *
	 * @param int|string           $acf_id     ACF post ID.
	 * @param mixed                $field_name Field name.
	 * @param array<string, mixed> $args       `format_value` and `transform_value`.
	 * @return mixed
	 */
	private function meta( $acf_id, $field_name, $args ) {
		$args = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'format_value'    => true,
				'transform_value' => false,
			)
		);
		if ( ! $args['transform_value'] ) {
			return get_field( $field_name, $acf_id, $args['format_value'] );
		}
		$swapped = $this->swap();
		try {
			return \NFields\Plugin::reader()->uncached( static fn() => get_field( $field_name, $acf_id, true ) );
		} finally {
			$this->restore( $swapped );
		}
	}

	/**
	 * Replace NF's own formatters of the transformed types with Timber's conversions. Other callbacks stay, as
	 * Timber only removes ACF's own formatter.
	 *
	 * @return array<string, array<int, array<int, array<string, mixed>>>> Removed callbacks by hook and priority.
	 */
	private function swap(): array {
		global $wp_filter;
		$removed = array();
		foreach ( self::TRANSFORMED as $type => $method ) {
			$hook = 'acf/format_value/type=' . $type;
			if ( isset( $wp_filter[ $hook ] ) ) {
				foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$fn = $callback['function'];
						if ( is_array( $fn ) && ( $fn[0] instanceof \NFields\Acf\Formatters || $fn[0] instanceof \NFields\Acf\ComplexFormatters ) ) {
							$removed[ $hook ][ $priority ][] = $callback;
							remove_filter( $hook, $fn, $priority );
						}
					}
				}
			}
			add_filter( $hook, array( Transformer::class, $method ), 10, 3 );
		}
		return $removed;
	}

	/**
	 * Put NF's formatters back and drop Timber's conversions.
	 *
	 * @param array<string, array<int, array<int, array<string, mixed>>>> $removed Callbacks from swap().
	 * @return void
	 */
	private function restore( array $removed ): void {
		foreach ( self::TRANSFORMED as $type => $method ) {
			remove_filter( 'acf/format_value/type=' . $type, array( Transformer::class, $method ), 10 );
		}
		foreach ( $removed as $hook => $priorities ) {
			foreach ( $priorities as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					add_filter( $hook, $callback['function'], $priority, $callback['accepted_args'] );
				}
			}
		}
	}
}
