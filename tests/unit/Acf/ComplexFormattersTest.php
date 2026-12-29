<?php
/**
 * Return formats of relational and media field types (WP 3.6e).
 *
 * @package NF
 */

use NFields\Acf\ComplexFormatters;
use NFields\Acf\FieldDescriber;
use NFields\Acf\LocalRegistry;
use NFields\Loading\Primer;
use NFields\Loading\ResultSetRegistry;

/**
 * Formatters and the describe_field provider.
 */
class ComplexFormattersTest extends WP_UnitTestCase {

	/**
	 * Formatters under test.
	 *
	 * @var ComplexFormatters
	 */
	private ComplexFormatters $fmt;

	/**
	 * Create the formatters.
	 */
	public function set_up() {
		parent::set_up();
		$this->fmt = new ComplexFormatters();
	}

	/**
	 * Post object and relationship formats.
	 */
	public function test_posts(): void {
		$a = self::factory()->post->create();
		$b = self::factory()->post->create();

		$single = $this->fmt->postObject( (string) $a, 0, array( 'return_format' => 'object' ) );
		$this->assertInstanceOf( WP_Post::class, $single );
		$this->assertSame( $a, $single->ID );
		$this->assertSame( $a, $this->fmt->postObject( (string) $a, 0, array( 'return_format' => 'id' ) ) );
		$this->assertFalse( $this->fmt->postObject( '', 0, array( 'return_format' => 'object' ) ) );
		$this->assertFalse( $this->fmt->postObject( 0, 0, array( 'return_format' => 'object' ) ) );
		$this->assertFalse( $this->fmt->postObject( '0', 0, array( 'return_format' => 'id' ) ) );

		$list = $this->fmt->relationship( array( (string) $b, (string) $a ), 0, array( 'return_format' => 'object' ) );
		$this->assertSame( array( $b, $a ), wp_list_pluck( $list, 'ID' ) );
		$this->assertSame( array( $b, $a ), $this->fmt->relationship( array( (string) $b, (string) $a ), 0, array( 'return_format' => 'id' ) ) );
		$this->assertSame( '', $this->fmt->relationship( '', 0, array() ) );
		$this->assertSame( array(), $this->fmt->relationship( array(), 0, array() ) );

		$this->assertSame( get_permalink( $a ), $this->fmt->pageLink( (string) $a, 0, array() ) );
		$this->assertSame( array( get_permalink( $a ) ), $this->fmt->pageLink( array( $a ), 0, array( 'multiple' => 1 ) ) );
		$this->assertSame( array( get_permalink( $a ), 'https://example.com/' ), $this->fmt->pageLink( array( $a, 999999, 'https://example.com/' ), 0, array( 'multiple' => 1 ) ) );
		$this->assertFalse( $this->fmt->pageLink( 'null', 0, array() ) );
		// An off-type link array in a single page link: its first value, as ACF returns.
		$this->assertSame(
			'More',
			$this->fmt->pageLink(
				array(
					'title' => 'More',
					'url'   => 'https://example.com/',
				),
				0,
				array()
			)
		);
	}

	/**
	 * Image, file and gallery formats.
	 */
	public function test_media(): void {
		$att = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertFalse( $this->fmt->media( '', 0, array() ) );
		$this->assertSame( $att, $this->fmt->media( (string) $att, 0, array( 'return_format' => 'id' ) ) );
		$this->assertSame( wp_get_attachment_url( $att ), $this->fmt->media( $att, 0, array( 'return_format' => 'url' ) ) );
		$array = $this->fmt->media( $att, 0, array( 'return_format' => 'array' ) );
		$this->assertSame( $att, $array['ID'] );
		$this->assertSame( 'image', $array['type'] );
		$this->assertSame( 'jpeg', $array['subtype'] );

		$gallery = $this->fmt->gallery( array( $att, 999999 ), 0, array( 'return_format' => 'id' ) );
		$this->assertSame( array( $att ), $gallery );
		$this->assertFalse( $this->fmt->gallery( array(), 0, array() ) );
	}

	/**
	 * The attachment array follows ACF: recorded file size first, video dimensions, then `acf/load_attachment`.
	 */
	public function test_attachment_matches_acf(): void {
		$img = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata(
			$img,
			array(
				'width'    => 10,
				'height'   => 5,
				'filesize' => 1234,
			)
		);
		$this->assertSame( 1234, NFields\Acf\ComplexFormatters::attachment( $img )['filesize'], 'no file on disk: the recorded size' );

		$video = self::factory()->attachment->create( array( 'post_mime_type' => 'video/mp4' ) );
		wp_update_attachment_metadata(
			$video,
			array(
				'width'  => 1920,
				'height' => 786,
			)
		);
		$array = NFields\Acf\ComplexFormatters::attachment( $video );
		$this->assertSame( array( 1920, 786 ), array( $array['width'], $array['height'] ) );

		$filter = static function ( array $response ): array {
			$response['extra'] = 'x';
			return $response;
		};
		add_filter( 'acf/load_attachment', $filter );
		$this->assertSame( 'x', NFields\Acf\ComplexFormatters::attachment( $video )['extra'] );
		remove_filter( 'acf/load_attachment', $filter );
	}

	/**
	 * Taxonomy, user and link formats.
	 */
	public function test_terms_users_links(): void {
		$term       = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$as_objects = array(
			'return_format' => 'object',
			'taxonomy'      => 'category',
			'field_type'    => 'checkbox',
		);
		$as_id      = array(
			'return_format' => 'id',
			'field_type'    => 'select',
		);
		$obj        = $this->fmt->taxonomy( array( $term ), 0, $as_objects );
		$this->assertSame( $term, $obj[0]->term_id );
		$this->assertSame( $term, $this->fmt->taxonomy( array( (string) $term ), 0, $as_id ) );
		$this->assertFalse( $this->fmt->taxonomy( array(), 0, array() ) );

		$user  = self::factory()->user->create();
		$array = $this->fmt->user( (string) $user, 0, array( 'return_format' => 'array' ) );
		$this->assertSame( $user, $array['ID'] );
		$this->assertArrayHasKey( 'user_avatar', $array );
		$this->assertSame( $user, $this->fmt->user( $user, 0, array( 'return_format' => 'id' ) ) );
		$multi = array(
			'return_format' => 'id',
			'multiple'      => 1,
		);
		$this->assertSame( array( $user ), $this->fmt->user( array( $user ), 0, $multi ) );
		$this->assertFalse( $this->fmt->user( 999999, 0, array( 'return_format' => 'id' ) ) );

		$link = array(
			'title'  => 'T',
			'url'    => 'https://example.org',
			'target' => '_blank',
		);
		$this->assertSame( $link, $this->fmt->link( $link, 0, array( 'return_format' => 'array' ) ) );
		$this->assertSame( 'https://example.org', $this->fmt->link( $link, 0, array( 'return_format' => 'url' ) ) );
		$this->assertSame( '', $this->fmt->link( '', 0, array() ) );
	}

	/**
	 * The hooks are registered and describe_field resolves top-level and sub-fields.
	 */
	public function test_describe_field(): void {
		$local = new LocalRegistry();
		$local->addGroup(
			array(
				'key'    => 'group_t36e',
				'title'  => 'T36e',
				'fields' => array(
					array(
						'key'        => 'field_t36e_s',
						'name'       => 't36e_series',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'  => 'field_t36e_img',
								'name' => 'photo',
								'type' => 'image',
							),
						),
					),
				),
			)
		);
		$describer = new FieldDescriber( $local, new Primer(), new ResultSetRegistry() );
		$this->assertSame(
			array(
				'key'  => 'field_t36e_s',
				'type' => 'repeater',
			),
			$describer->describe(
				null,
				array(
					'name'   => 't36e_series',
					'parent' => '',
				)
			)
		);
		$this->assertSame(
			array(
				'key'  => 'field_t36e_img',
				'type' => 'image',
			),
			$describer->describe(
				null,
				array(
					'name'   => 'photo',
					'parent' => 'field_t36e_s',
				)
			)
		);
		$this->assertNull(
			$describer->describe(
				null,
				array(
					'name'   => 'nope',
					'parent' => '',
				)
			)
		);
	}

	/**
	 * Hooks are registered and the thumbnail filter primes a result set once.
	 */
	public function test_hooks_and_thumbnail_priming(): void {
		$this->fmt->register();
		foreach ( array( 'image', 'file', 'gallery', 'post_object', 'page_link', 'relationship', 'taxonomy', 'user', 'link' ) as $type ) {
			$this->assertNotFalse( has_filter( 'acf/format_value/type=' . $type ) );
		}
		$sets      = new ResultSetRegistry();
		$describer = new FieldDescriber( new LocalRegistry(), new Primer(), $sets );

		$posts = self::factory()->post->create_many( 3 );
		$sets->register( $posts );
		$att = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		foreach ( $posts as $post ) {
			update_post_meta( $post, '_thumbnail_id', $att );
		}
		// Hooked after the setup writes: update_post_meta() reads the old value through get_post_metadata.
		$describer->register();
		$this->assertNotFalse( has_filter( 'nfields/loading/describe_field' ) );
		$this->assertNotFalse( has_filter( 'get_post_metadata' ) );
		wp_cache_flush();
		$this->assertNull( $describer->thumbnail( null, $posts[0], '_thumbnail_id' ) );
		$this->assertNotFalse( wp_cache_get( $posts[1], 'post_meta' ), 'the set was primed by the first read' );
		$this->assertNotFalse( wp_cache_get( $posts[2], 'post_meta' ) );
		$this->assertNotFalse( wp_cache_get( $att, 'posts' ), 'the attachment was primed' );
	}
}
