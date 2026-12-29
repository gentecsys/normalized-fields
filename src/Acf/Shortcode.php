<?php
/**
 * The `[acf]` shortcode, standalone mode only.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- ACF's hook names.

/**
 * `[acf field="name" post_id="123" format_value="true"]`: prints one field, HTML-escaped.
 *
 * Applies ACF 6.8's limits with its filter names and messages: the setting, block themes, previews and AJAX by
 * capability, password-protected and non-public posts, field types that can't be output, `allow_in_bindings`,
 * non-public terms, comments and sites, unknown field names, key lookups that read another field's value, reads
 * of another object by content whose author can't edit it, recursion, and user fields reduced to IDs.
 */
final class Shortcode {

	/**
	 * ACF field types that don't support output in bindings or the shortcode.
	 */
	private const NO_BINDINGS = array( 'tab', 'accordion', 'group', 'message', 'password', 'gallery', 'repeater', 'flexible_content', 'clone' );

	/**
	 * Shortcodes being rendered (blog, object type, object id, field name), to break recursion.
	 *
	 * @var array<string,true>
	 */
	private array $rendering = array();

	/**
	 * Build the shortcode.
	 *
	 * @param Reader          $reader   Reader.
	 * @param Settings        $settings Settings, for `enable_shortcode`.
	 * @param FieldTypes|null $types    Registered field types, for their `supports['bindings']`.
	 */
	public function __construct( private Reader $reader, private Settings $settings, private ?FieldTypes $types = null ) {}

	/**
	 * Add the shortcode; the `enable_shortcode` setting is read when it renders.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'acf', array( $this, 'render' ) );
		// An excerpt or a Latest Posts item counts as its post's author's content, as in ACF 6.8.13.
		add_filter( 'get_the_excerpt', array( $this, 'pushExcerptAuthor' ), 0, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'popAuthor' ), PHP_INT_MAX );
		add_filter( 'pre_render_block', array( $this, 'pushBlockAuthor' ), PHP_INT_MAX, 2 );
		add_filter( 'render_block', array( $this, 'popBlockAuthor' ), PHP_INT_MAX, 2 );
		// Tags left after the content ran are made inert, so a later pass can't run them.
		add_filter( 'the_content', array( self::class, 'encodeLeftover' ), PHP_INT_MAX );
		add_filter( 'comment_text', array( self::class, 'encodeLeftover' ), 0 );
		add_filter( 'embed_oembed_html', array( self::class, 'encodeLeftover' ), PHP_INT_MAX );
		add_filter( 'render_block', array( $this, 'encodeBlockLeftover' ), PHP_INT_MAX - 1, 2 );
	}

	/**
	 * Authors of the excerpts and blocks being rendered, innermost last (0 = no capabilities).
	 *
	 * @var int[]
	 */
	private array $authors = array();

	/**
	 * Start an excerpt: its post's author becomes the content author.
	 *
	 * @param mixed $excerpt Excerpt.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public function pushExcerptAuthor( mixed $excerpt, mixed $post = null ): mixed {
		$post            = $post instanceof \WP_Post ? $post : get_post();
		$this->authors[] = $post instanceof \WP_Post ? $this->postAuthor( $post->ID ) : 0;
		return $excerpt;
	}

	/**
	 * End an excerpt or block.
	 *
	 * @param mixed $value Filtered value, passed through.
	 * @return mixed
	 */
	public function popAuthor( mixed $value ): mixed {
		array_pop( $this->authors );
		return $value;
	}

	/**
	 * Start a Latest Posts block: its items run with no cross-object rights, except that an excerpt names its own
	 * author. Runs last on `pre_render_block` so no later short-circuit can skip the matching pop.
	 *
	 * @param mixed $pre   Pre-rendered output, passed through.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public function pushBlockAuthor( mixed $pre, mixed $block ): mixed {
		if ( null === $pre && is_array( $block ) && 'core/latest-posts' === ( $block['blockName'] ?? '' ) ) {
			$this->authors[] = 0;
		}
		return $pre;
	}

	/**
	 * End a Latest Posts block.
	 *
	 * @param mixed $html  Block HTML, passed through.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public function popBlockAuthor( mixed $html, mixed $block = null ): mixed {
		if ( is_array( $block ) && 'core/latest-posts' === ( $block['blockName'] ?? '' ) ) {
			array_pop( $this->authors );
		}
		return $html;
	}

	/**
	 * Make leftover `[acf` tags inert in the output of core blocks that show other content (the block's own
	 * paragraphs are left for the content's shortcode pass).
	 *
	 * @param mixed $html  Block HTML.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public function encodeBlockLeftover( mixed $html, mixed $block = null ): mixed {
		if ( is_array( $block ) && in_array( $block['blockName'] ?? '', array( 'core/post-excerpt', 'core/latest-posts', 'core/comment-content' ), true ) ) {
			return self::encodeLeftover( $html );
		}
		return $html;
	}

	/**
	 * Replace the opening bracket of any `[acf` tag with its character reference.
	 *
	 * @param mixed $text Text or HTML.
	 * @return mixed
	 */
	public static function encodeLeftover( mixed $text ): mixed {
		if ( is_string( $text ) && str_contains( $text, '[acf' ) ) {
			return str_replace( '[acf', '&#91;acf', $text );
		}
		return $text;
	}

	/**
	 * Shortcode output.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public function render( mixed $atts ): string {
		if ( ! $this->settings->get( 'enable_shortcode' ) ) {
			return $this->refuse( 'acf/shortcode/disabled_message', __( '[The ACF shortcode is disabled on this site]', 'normalized-fields' ) );
		}
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() && ! doing_filter( 'the_content' ) && ! apply_filters( 'acf/shortcode/allow_in_block_themes_outside_content', false ) ) {
			return '';
		}
		$preview_capability = apply_filters( 'acf/shortcode/preview_capability', 'publish_posts' );
		if ( is_preview() && ! current_user_can( $preview_capability ) ) {
			return (string) apply_filters( 'acf/shortcode/preview_capability_message', esc_html__( '[ACF shortcode value disabled for preview]', 'normalized-fields' ) );
		}
		$ajax_capability = apply_filters( 'acf/ajax/shortcode_capability', 'edit_posts' );
		if ( wp_doing_ajax() && false !== $ajax_capability && ! current_user_can( $ajax_capability ) ) {
			return '';
		}
		$atts     = shortcode_atts(
			array(
				'field'        => '',
				'post_id'      => false,
				'format_value' => true,
			),
			is_array( $atts ) ? $atts : array(),
			'acf'
		);
		$selector = is_scalar( $atts['field'] ) ? (string) $atts['field'] : '';
		$post_id  = PostId::valid( $atts['post_id'] );
		$decoded  = PostId::decode( $post_id );

		if ( 'post' === $decoded['type'] && (int) $decoded['id'] > 0 && post_password_required( (int) $decoded['id'] ) ) {
			return '';
		}
		if ( false !== $atts['post_id'] && in_array( $decoded['type'], array( 'post', 'woo_order' ), true ) && ! $this->postReadable( $decoded ) ) {
			return $this->refuse( 'acf/shortcode/post_not_public_message', __( '[The ACF shortcode cannot display fields from non-public posts]', 'normalized-fields' ) );
		}

		$field = '' === $selector ? false : $this->reader->maybeField( $selector, $post_id );
		$type  = is_array( $field ) && isset( $field['type'] ) ? (string) $field['type'] : 'text';
		$cross = $this->crossObject( $atts['post_id'], $decoded );

		if ( ! $this->supportsBindings( $type ) ) {
			return $this->refuse( 'acf/shortcode/field_not_supported_message', '[' . __( 'The requested ACF field type does not support output in bindings or the ACF Shortcode.', 'normalized-fields' ) . ']' );
		}
		$not_allowed = is_array( $field ) && isset( $field['allow_in_bindings'] ) && ! $field['allow_in_bindings'];
		if ( ! $not_allowed && ! $this->objectReadable( $decoded, $field ) ) {
			$not_allowed = (bool) apply_filters( 'acf/shortcode/prevent_access_to_non_public_fields', true, $decoded, $field );
		}
		if ( ! $not_allowed && is_array( $field ) && Reader::isFieldKey( $selector ) ) {
			$not_allowed = ! $this->valueBelongsToField( $post_id, $field, $cross );
		}
		if ( $not_allowed ) {
			return $this->refuse( 'acf/shortcode/field_not_allowed_message', '[' . __( 'The requested ACF field is not allowed to be output in bindings or the ACF Shortcode.', 'normalized-fields' ) . ']' );
		}

		if ( $cross ) {
			$author = $this->contentAuthor();
			if ( null !== $author && ! $this->authorCanRead( $author, $decoded, $field ) ) {
				return $this->refuse( 'acf/shortcode/content_author_not_allowed_message', '[' . __( 'The author of this content is not allowed to display this field with the ACF shortcode.', 'normalized-fields' ) . ']' );
			}
			if ( doing_filter( 'acf_the_content' ) && apply_filters( 'acf/shortcode/prevent_access_in_field_values', true, $decoded, $field ) ) {
				return $this->refuse( 'acf/shortcode/field_value_not_allowed_message', '[' . __( "The ACF shortcode cannot display this field inside another field's value.", 'normalized-fields' ) . ']' );
			}
		}

		$key = implode( ':', array( get_current_blog_id(), $decoded['type'], $decoded['id'], is_array( $field ) ? (string) ( $field['name'] ?? $selector ) : $selector ) );
		if ( isset( $this->rendering[ $key ] ) ) {
			return $this->refuse( 'acf/shortcode/recursion_message', '[' . __( 'The ACF shortcode cannot display a field inside its own value.', 'normalized-fields' ) . ']' );
		}
		$this->rendering[ $key ] = true;
		$applied                 = false;
		try {
			if ( ! apply_filters( 'acf/prevent_access_to_unknown_fields', false ) ) {
				$applied = true;
				add_filter( 'acf/prevent_access_to_unknown_fields', '__return_true' );
			}
			$object = $this->reader->getFieldObject( $selector, $post_id, $atts['format_value'], true, true );
			$value  = $object ? $object['value'] : $this->reader->getField( $selector, $post_id, $atts['format_value'], true );
			if ( apply_filters( 'acf/shortcode/prevent_access', false, $atts, $decoded['id'], $decoded['type'], $type, $object ) ) {
				return '';
			}
			$unescaped = $this->reader->getField( $selector, $post_id, $atts['format_value'], false );
		} finally {
			if ( $applied ) {
				remove_filter( 'acf/prevent_access_to_unknown_fields', '__return_true' );
			}
			unset( $this->rendering[ $key ] );
		}

		if ( is_array( $object ) && 'user' === ( $object['type'] ?? '' ) && ! apply_filters( 'acf/bindings/allow_user_data', false, $object, $post_id, 'shortcode' ) ) {
			$unescaped = self::userIds( $unescaped, $object );
			if ( $atts['format_value'] ) {
				$value = map_deep( $unescaped, array( Formatters::class, 'escHtml' ) );
			}
		}
		$value     = self::flatten( $value );
		$unescaped = self::flatten( $unescaped );
		if ( null === $unescaped ) {
			$unescaped = false;
		}
		if ( apply_filters( 'acf/shortcode/allow_unsafe_html', false, $atts, $type, $object ) ) {
			$value = $unescaped;
		} elseif ( false !== $unescaped && (string) $value !== (string) $unescaped ) {
			do_action( 'acf/removed_unsafe_html', 'acf_shortcode', $selector, $object, $post_id );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A refusal: the filtered message in a preview, nothing otherwise.
	 *
	 * @param string $filter  Message filter.
	 * @param string $message Default message, escaped here.
	 * @return string
	 */
	private function refuse( string $filter, string $message ): string {
		if ( ! is_preview() ) {
			return '';
		}
		return (string) apply_filters( $filter, esc_html( $message ) );
	}

	/**
	 * Whether the shortcode may read a post or order named by `post_id`: the current post (or the post a preview
	 * revision belongs to), or a publicly viewable post, unless a filter allows the rest.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded target.
	 * @return bool
	 */
	private function postReadable( array $decoded ): bool {
		$order = 'woo_order' === $decoded['type'];
		if ( ! $order ) {
			$current = PostId::decode( PostId::valid() );
			if ( 'post' === $current['type'] && $current['id'] ) {
				$id = (int) $current['id'];
				if ( in_array( (int) $decoded['id'], array( $id, (int) wp_is_post_revision( $id ) ), true ) ) {
					return true;
				}
			}
			if ( is_post_publicly_viewable( (int) $decoded['id'] ) ) {
				return true;
			}
		}
		return ! apply_filters( 'acf/shortcode/prevent_access_to_fields_on_non_public_posts', true, $decoded );
	}

	/**
	 * Whether a read leaves the post or term being shown: users, options, comments, sites, and blocks named by id.
	 *
	 * @param mixed                            $post_id The `post_id` attribute as given (false when absent).
	 * @param array{type:string,id:int|string} $decoded Decoded target.
	 * @return bool
	 */
	private function crossObject( mixed $post_id, array $decoded ): bool {
		if ( false === $post_id && 'block' === $decoded['type'] ) {
			return false;
		}
		return ! in_array( $decoded['type'], array( 'post', 'term', 'woo_order' ), true );
	}

	/**
	 * Whether a field type can be output: ACF's own list, or the registered type's `supports['bindings']`.
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	private function supportsBindings( string $type ): bool {
		$object = $this->types?->get( $type );
		if ( null !== $object && isset( $object->supports ) && is_array( $object->supports ) && array_key_exists( 'bindings', $object->supports ) ) {
			return (bool) $object->supports['bindings'];
		}
		return ! in_array( $type, self::NO_BINDINGS, true );
	}

	/**
	 * Object-level visibility for non-post targets: a term needs a viewable taxonomy; comment and site fields need
	 * `allow_in_bindings`.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded target.
	 * @param array<string,mixed>|false        $field   Field, or false.
	 * @return bool
	 */
	private function objectReadable( array $decoded, array|false $field ): bool {
		switch ( $decoded['type'] ) {
			case 'term':
				$term = get_term( (int) $decoded['id'] );
				return $term instanceof \WP_Term && is_taxonomy_viewable( $term->taxonomy );
			case 'comment':
			case 'blog':
				return is_array( $field ) && ! empty( $field['allow_in_bindings'] );
			default:
				return true;
		}
	}

	/**
	 * For a lookup by field key: whether the value stored under the field's name belongs to that field.
	 *
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @param bool                $strict  Whether the stored reference must be this field (reads of other objects).
	 * @return bool
	 */
	private function valueBelongsToField( mixed $post_id, array $field, bool $strict ): bool {
		$ref = $this->reader->reference( (string) ( $field['name'] ?? '' ), $post_id );
		if ( is_string( $ref ) && '' !== $ref ) {
			if ( ( $field['key'] ?? null ) === $ref || ( isset( $field['__key'] ) && $field['__key'] === $ref ) ) {
				return true;
			}
			if ( $strict ) {
				return false;
			}
			$owner  = $this->reader->definition( $ref );
			$offset = strpos( $ref, '_field_' );
			while ( false === $owner && false !== $offset ) {
				$owner  = $this->reader->definition( substr( $ref, $offset + 1 ) );
				$offset = strpos( $ref, '_field_', $offset + 1 );
			}
			return false === $owner || ( $this->supportsBindings( (string) ( $owner['type'] ?? 'text' ) ) && ! ( isset( $owner['allow_in_bindings'] ) && ! $owner['allow_in_bindings'] ) );
		}
		if ( ! $strict ) {
			return true;
		}
		$value = $this->reader->metadata( $post_id, $field );
		return null === $value || false === $value;
	}

	/**
	 * The author of the content running the shortcode, or null when the context is trusted (theme templates,
	 * widgets, no current post). Inside `the_content` it is the current post's author; in AJAX, the current user.
	 *
	 * @return int|null
	 */
	private function contentAuthor(): ?int {
		if ( array() !== $this->authors ) {
			return (int) end( $this->authors );
		}
		if ( ! doing_filter( 'the_content' ) ) {
			return wp_doing_ajax() ? get_current_user_id() : null;
		}
		$post = get_post();
		return $post ? $this->postAuthor( $post->ID ) : null;
	}

	/**
	 * A post's author for the cross-object check: the parent's for a revision; a front-end form submitter who
	 * can't read other objects counts as anonymous unless they are the post's author.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	private function postAuthor( int $post_id ): int {
		$parent = $post_id ? wp_is_post_revision( $post_id ) : false;
		$post   = $post_id ? get_post( $parent ? $parent : $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return 0;
		}
		$author = (int) $post->post_author;
		$form   = get_post_meta( $post->ID, '_acf_form_content_author', true );
		if ( '' !== $form && is_numeric( $form ) ) {
			$form = (int) $form;
			if ( ! $this->authorCanRead( $form, PostId::decode( $post->ID ), false ) ) {
				return $form === $author ? $form : 0;
			}
		}
		return $author;
	}

	/**
	 * Whether an author may show another object's field: `edit_others_posts`, or `edit_user` on their own profile.
	 *
	 * @param int                              $author  User ID (0 for none).
	 * @param array{type:string,id:int|string} $decoded Decoded target.
	 * @param array<string,mixed>|false        $field   Field, or false.
	 * @return bool
	 */
	private function authorCanRead( int $author, array $decoded, array|false $field ): bool {
		$own        = 'user' === $decoded['type'] && $author > 0 && (int) $decoded['id'] === $author;
		$capability = apply_filters( 'acf/shortcode/cross_object_capability', $own ? 'edit_user' : 'edit_others_posts', $decoded, $field, $author );
		return ! $capability || user_can( $author, $capability, $decoded['id'] );
	}

	/**
	 * A user field's value reduced to user IDs.
	 *
	 * @param mixed               $value Unescaped value.
	 * @param array<string,mixed> $field Field.
	 * @return mixed
	 */
	private static function userIds( mixed $value, array $field ): mixed {
		$to_id = static function ( mixed $user ): mixed {
			if ( $user instanceof \WP_User ) {
				return $user->ID;
			}
			if ( is_array( $user ) && isset( $user['ID'] ) ) {
				return (int) $user['ID'];
			}
			if ( is_object( $user ) && isset( $user->ID ) ) {
				return (int) $user->ID;
			}
			return $user;
		};
		if ( ! empty( $field['multiple'] ) && is_array( $value ) ) {
			return array_map( $to_id, $value );
		}
		return $value ? $to_id( $value ) : $value;
	}

	/**
	 * A list of scalars joined with ', '; null for anything else that isn't a scalar.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function flatten( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( null !== $item && ! is_scalar( $item ) ) {
					return null;
				}
			}
			$value = implode( ', ', $value );
		}
		return is_scalar( $value ) ? $value : null;
	}
}
