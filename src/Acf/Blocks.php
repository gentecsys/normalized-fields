<?php
/**
 * ACF Blocks: `acf_register_block_type()` and the block.json `acf` key, rendered on the server.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Registers each ACF block type as a WordPress block (`acf/<name>`) whose server render calls the block's
 * `render_callback` or includes its `render_template`, with ACF's arguments. While it renders, `get_field()` reads the
 * block's saved data (see `BlockData`); an explicit `$post_id` still reads the post.
 */
final class Blocks {

	/**
	 * Block types by prefixed name.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $types = array();

	/**
	 * Names already registered with WordPress.
	 *
	 * @var array<string,true>
	 */
	private array $registered = array();

	/**
	 * Generated ids of blocks that saved none, by position, so one render keeps one id.
	 *
	 * @var int
	 */
	private int $counter = 0;

	/**
	 * Constructor.
	 *
	 * @param BlockData $data Block data store.
	 */
	public function __construct( private BlockData $data ) {}

	/**
	 * Hook the registration and the block.json `acf` key.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'registerPending' ), 20 );
		add_action( 'init', array( $this, 'registerPending' ), 99 );
		add_filter( 'block_type_metadata_settings', array( $this, 'metadataSettings' ), 10, 2 );
	}

	/**
	 * `acf_register_block_type()`: validate with ACF's defaults and queue (or register) the block.
	 *
	 * @param array<string,mixed> $block Block type.
	 * @return array<string,mixed>|false
	 */
	public function add( array $block ): array|false {
		$block = $this->defaults( $block );
		if ( '' === $block['name'] ) {
			return false;
		}
		/**
		 * Filter a block type's arguments before it is stored.
		 *
		 * @param array<string,mixed> $block Block type.
		 */
		$block = (array) apply_filters( 'acf/register_block_type_args', $block ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		unset( $this->registered[ $block['name'] ] );
		$this->types[ $block['name'] ] = $block;
		if ( did_action( 'init' ) && ! doing_action( 'init' ) ) {
			$this->registerPending();
		}
		return $block;
	}

	/**
	 * `acf_get_block_types()`.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function all(): array {
		return $this->types;
	}

	/**
	 * `acf_get_block_type()`.
	 *
	 * @param string $name Block name, with or without the `acf/` prefix.
	 * @return array<string,mixed>|null
	 */
	public function get( string $name ): ?array {
		return $this->types[ self::prefixed( $name ) ] ?? null;
	}

	/**
	 * Names of the registered blocks this class renders (those from `acf_register_block_type()` and from a block.json
	 * `acf` key).
	 *
	 * @return string[]
	 */
	public function names(): array {
		$out = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			$callback = $type->render_callback;
			if ( is_array( $callback ) && ( $callback[0] ?? null ) === $this ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * `acf_has_block_type()`.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	public function has( string $name ): bool {
		return isset( $this->types[ self::prefixed( $name ) ] );
	}

	/**
	 * `acf_unregister_block_type()`.
	 *
	 * @param string $name Block name.
	 * @return void
	 */
	public function remove( string $name ): void {
		$name = self::prefixed( $name );
		unset( $this->types[ $name ] );
		if ( isset( $this->registered[ $name ] ) ) {
			unset( $this->registered[ $name ] );
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
	}

	/**
	 * Register the queued block types with WordPress.
	 *
	 * @return void
	 */
	public function registerPending(): void {
		foreach ( $this->types as $name => $block ) {
			if ( isset( $this->registered[ $name ] ) ) {
				continue;
			}
			$this->registered[ $name ] = true;
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				continue;
			}
			register_block_type(
				$name,
				array(
					'api_version'     => (int) $block['acf_block_version'],
					'title'           => $block['title'],
					'description'     => $block['description'],
					'category'        => $block['category'],
					'icon'            => $block['icon'],
					'keywords'        => $block['keywords'],
					'supports'        => $block['supports'],
					'uses_context'    => $block['uses_context'],
					'attributes'      => self::attributes(),
					'render_callback' => array( $this, 'render' ),
				)
			);
		}
	}

	/**
	 * Block.json `acf` key: render with this class, and add ACF's attributes.
	 *
	 * @param array<string,mixed> $settings Block type settings.
	 * @param array<string,mixed> $metadata Parsed block.json.
	 * @return array<string,mixed>
	 */
	public function metadataSettings( array $settings, array $metadata ): array {
		$acf = $metadata['acf'] ?? null;
		if ( ! is_array( $acf ) || empty( $metadata['name'] ) ) {
			return $settings;
		}
		$block = $this->defaults(
			array(
				'name'            => (string) $metadata['name'],
				'title'           => (string) ( $metadata['title'] ?? '' ),
				'description'     => (string) ( $metadata['description'] ?? '' ),
				'category'        => (string) ( $metadata['category'] ?? 'common' ),
				'icon'            => $metadata['icon'] ?? '',
				'keywords'        => (array) ( $metadata['keywords'] ?? array() ),
				'supports'        => (array) ( $metadata['supports'] ?? array() ),
				'uses_context'    => (array) ( $metadata['usesContext'] ?? array() ),
				'mode'            => (string) ( $acf['mode'] ?? 'preview' ),
				'render_template' => $this->metadataPath( $metadata, (string) ( $acf['renderTemplate'] ?? '' ) ),
				'render_callback' => $acf['renderCallback'] ?? null,
			)
		);

		$this->types[ $block['name'] ]      = $block;
		$this->registered[ $block['name'] ] = true;
		$settings['render_callback']        = array( $this, 'render' );
		$settings['attributes']             = array_merge( self::attributes(), (array) ( $settings['attributes'] ?? array() ) );
		return $settings;
	}

	/**
	 * Server render of an ACF block.
	 *
	 * @param array<string,mixed> $attributes Saved block attributes.
	 * @param string              $content    Inner blocks markup.
	 * @param \WP_Block|null      $wp_block   Block instance.
	 * @return string
	 */
	public function render( array $attributes, string $content = '', ?\WP_Block $wp_block = null ): string {
		$name = (string) ( $wp_block->name ?? $attributes['name'] ?? '' );
		$type = $this->types[ $name ] ?? null;
		if ( null === $type ) {
			return '';
		}
		$context    = $wp_block ? (array) $wp_block->context : array();
		$is_preview = $this->isPreview();
		$post_id    = (int) ( $context['postId'] ?? 0 );
		if ( 0 === $post_id ) {
			$post_id = (int) get_the_ID();
		}
		$block = array_merge(
			$type,
			array(
				'id'    => '' !== (string) ( $attributes['id'] ?? '' ) ? (string) $attributes['id'] : self::generatedId( $attributes, $post_id, ++$this->counter ),
				'name'  => $name,
				'data'  => (array) ( $attributes['data'] ?? array() ),
				'align' => (string) ( $attributes['align'] ?? $type['align'] ),
				'mode'  => (string) ( $attributes['mode'] ?? $type['mode'] ),
			)
		);
		foreach ( array( 'className', 'anchor', 'alignText', 'alignContent', 'fullHeight' ) as $extra ) {
			if ( isset( $attributes[ $extra ] ) ) {
				$block[ $extra ] = $attributes[ $extra ];
			}
		}
		if ( ! empty( $block['data']['_is_preview'] ) && ! $is_preview ) {
			$is_preview = true;
		}
		$block['block_id'] = $block['id'];
		$this->enqueue( $block );
		$this->data->setup( $block['data'], $block['id'] );
		ob_start();
		try {
			if ( is_callable( $block['render_callback'] ) ) {
				call_user_func( $block['render_callback'], $block, $content, $is_preview, $post_id, $wp_block, $context );
			} elseif ( '' !== (string) $block['render_template'] ) {
				$this->template( (string) $block['render_template'], $block, $content, $is_preview, $post_id, $wp_block, $context );
			}
		} finally {
			$this->data->reset( $block['id'] );
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Id of a block that saved none, shaped like ACF's (`block_` and a hash, no other underscore), so the id decodes as
	 * a block and `get_field()` reads its data.
	 *
	 * @param array<string,mixed> $attributes Saved block attributes.
	 * @param int                 $post_id    Post being rendered.
	 * @param int                 $position   Position of the block in this request.
	 * @return string
	 */
	private static function generatedId( array $attributes, int $post_id, int $position ): string {
		return 'block_' . md5( (string) wp_json_encode( array( $attributes, $post_id, $position ) ) );
	}

	/**
	 * ACF's defaults for a block type.
	 *
	 * @param array<string,mixed> $block Block type.
	 * @return array<string,mixed>
	 */
	private function defaults( array $block ): array {
		$block = wp_parse_args(
			$block,
			array(
				'name'              => '',
				'title'             => '',
				'description'       => '',
				'category'          => 'common',
				'icon'              => '',
				'mode'              => 'preview',
				'align'             => '',
				'align_text'        => '',
				'align_content'     => '',
				'render_template'   => '',
				'render_callback'   => '',
				'enqueue_style'     => '',
				'enqueue_script'    => '',
				'enqueue_assets'    => '',
				'post_types'        => array( 'all' ),
				'keywords'          => array(),
				'supports'          => array(),
				'uses_context'      => array(),
				'example'           => array(),
				'acf_block_version' => 2,
			)
		);

		$block['name']       = self::prefixed( sanitize_key( str_replace( 'acf/', '', (string) $block['name'] ) ) );
		$block['name']       = 'acf/' === $block['name'] ? '' : $block['name'];
		$block['keywords']   = is_string( $block['keywords'] ) ? array_filter( explode( ' ', $block['keywords'] ) ) : (array) $block['keywords'];
		$block['post_types'] = (array) $block['post_types'];
		$block['supports']   = wp_parse_args(
			(array) $block['supports'],
			array(
				'align' => true,
				'mode'  => true,
				'jsx'   => false,
			)
		);
		return $block;
	}

	/**
	 * Attributes every ACF block carries.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function attributes(): array {
		$out = array();
		foreach ( array(
			'name'         => array( 'string', '' ),
			'data'         => array( 'object', array() ),
			'id'           => array( 'string', '' ),
			'align'        => array( 'string', '' ),
			'mode'         => array( 'string', '' ),
			'alignText'    => array( 'string', '' ),
			'alignContent' => array( 'string', '' ),
			'fullHeight'   => array( 'boolean', false ),
		) as $key => $spec ) {
			$out[ $key ] = array(
				'type'    => $spec[0],
				'default' => $spec[1],
			);
		}
		return $out;
	}

	/**
	 * Name with the `acf/` prefix.
	 *
	 * @param string $name Block name.
	 * @return string
	 */
	private static function prefixed( string $name ): string {
		return str_starts_with( $name, 'acf/' ) ? $name : 'acf/' . $name;
	}

	/**
	 * Whether this is the editor's server-side preview request.
	 *
	 * @return bool
	 */
	private function isPreview(): bool {
		return defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === sanitize_key( wp_unslash( (string) $_GET['context'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * A block.json `file:` path as an absolute path next to the block.json.
	 *
	 * @param array<string,mixed> $metadata Parsed block.json (with `file` added by core).
	 * @param string              $path     Path in the `acf` key.
	 * @return string
	 */
	private function metadataPath( array $metadata, string $path ): string {
		$path = str_starts_with( $path, 'file:' ) ? substr( $path, 5 ) : $path;
		if ( '' === $path ) {
			return '';
		}
		$dir = isset( $metadata['file'] ) ? dirname( (string) $metadata['file'] ) : '';
		return '' !== $dir && ! path_is_absolute( $path ) ? wp_normalize_path( $dir . '/' . $path ) : $path;
	}

	/**
	 * Include the block's template with ACF's variables in scope.
	 *
	 * @param string              $path       Template path, absolute or relative to the theme.
	 * @param array<string,mixed> $block      Block.
	 * @param string              $content    Inner blocks markup.
	 * @param bool                $is_preview Editor preview.
	 * @param int                 $post_id    Post being edited or viewed.
	 * @param \WP_Block|null      $wp_block   Block instance.
	 * @param array<string,mixed> $context    Block context.
	 * @return void
	 */
	private function template( string $path, array $block, string $content, bool $is_preview, int $post_id, ?\WP_Block $wp_block, array $context ): void {
		$found = '';
		foreach ( path_is_absolute( $path ) ? array( $path ) : array( get_stylesheet_directory() . '/' . ltrim( $path, '/' ), get_template_directory() . '/' . ltrim( $path, '/' ) ) as $candidate ) {
			if ( 'php' === strtolower( pathinfo( $candidate, PATHINFO_EXTENSION ) ) && is_file( $candidate ) ) {
				$found = $candidate;
				break;
			}
		}
		if ( '' === $found ) {
			if ( $is_preview ) {
				echo esc_html(
					sprintf(
						/* translators: %s: template path. */
						__( 'The block template "%s" was not found.', 'normalized-fields' ),
						$path
					)
				);
			}
			return;
		}
		( static function () use ( $found, $block, $content, $is_preview, $post_id, $wp_block, $context ): void {
			include $found;
		} )();
	}

	/**
	 * Enqueue the block's styles and scripts the way ACF does.
	 *
	 * @param array<string,mixed> $block Block.
	 * @return void
	 */
	private function enqueue( array $block ): void {
		foreach ( array(
			'enqueue_style'  => 'wp_enqueue_style',
			'enqueue_script' => 'wp_enqueue_script',
		) as $key => $fn ) {
			$url = (string) $block[ $key ];
			if ( '' !== $url ) {
				$fn( 'block-' . sanitize_key( $block['name'] ) . ( 'wp_enqueue_style' === $fn ? '-style' : '-script' ), esc_url_raw( $url ), array(), null );
			}
		}
		if ( is_callable( $block['enqueue_assets'] ) ) {
			call_user_func( $block['enqueue_assets'], $block );
		}
	}
}
