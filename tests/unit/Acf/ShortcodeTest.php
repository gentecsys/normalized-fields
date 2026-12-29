<?php
/**
 * The `[acf]` shortcode's limits, as ACF 6.8 applies them (WP 7.2).
 *
 * @package NF
 */

use NFields\Acf\FieldNames;
use NFields\Acf\LocalRegistry;
use NFields\Acf\Reader;
use NFields\Acf\Settings;
use NFields\Acf\Shortcode;
use NFields\Loading\FieldLoader;
use NFields\Loading\Primer;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Each refusal, and that ordinary use on published content is unchanged.
 */
class ShortcodeTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Field map.
	 *
	 * @var FieldMap
	 */
	private FieldMap $fields;

	/**
	 * Local field definitions.
	 *
	 * @var LocalRegistry
	 */
	private LocalRegistry $local;

	/**
	 * Objects to clean up: object type value => ids.
	 *
	 * @var array<int,int[]>
	 */
	private array $objects = array();

	/**
	 * Set up the fields.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db           = nfields_db();
		$this->fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t72%' ) );
		$this->fields->flush();
		$defs = array(
			array( 'field_t72_text', 't72_text', array( 'type' => 'text' ) ),
			array( 'field_t72_other', 't72_other', array( 'type' => 'text' ) ),
			array( 'field_t72_pass', 't72_pass', array( 'type' => 'password' ) ),
			array(
				'field_t72_hidden',
				't72_hidden',
				array(
					'type'              => 'text',
					'allow_in_bindings' => false,
				),
			),
			array(
				'field_t72_open',
				't72_open',
				array(
					'type'              => 'text',
					'allow_in_bindings' => true,
				),
			),
		);
		$acf  = array();
		foreach ( $defs as [ $key, $name, $def ] ) {
			$this->fields->register( $key, $name, DataTable::Str, false );
			$acf[] = array(
				'key'  => $key,
				'name' => $name,
			) + $def;
		}
		$this->store = new Store( $db, $this->fields );
		$this->local = new LocalRegistry();
		$this->local->addGroup(
			array(
				'key'    => 'group_t72',
				'title'  => 'T72',
				'fields' => $acf,
			)
		);
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		foreach ( $this->objects as $type => $ids ) {
			foreach ( $ids as $id ) {
				$this->store->deleteObject( ObjectType::from( $type ), $id );
			}
		}
		$GLOBALS['wp_query']->is_preview = false;
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'acf/shortcode/prevent_access_to_fields_on_non_public_posts' );
		remove_all_filters( 'acf/prevent_access_to_unknown_fields' );
		remove_all_filters( 'acf/shortcode/preview_capability_message' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The shortcode over this test's fields.
	 *
	 * @param bool $enabled The `enable_shortcode` setting.
	 * @return Shortcode
	 */
	private function shortcode( bool $enabled = true ): Shortcode {
		$settings = new Settings();
		$settings->update( 'enable_shortcode', $enabled );
		$reader = new Reader(
			$this->store,
			new FieldLoader( $this->store, new ResultSetRegistry(), new Primer() ),
			new FieldNames( nfields_db(), $this->fields ),
			fn( string $key ) => $this->local->field( $key )
		);
		return new Shortcode( $reader, $settings );
	}

	/**
	 * Store values (field key => value) on an object.
	 *
	 * @param ObjectType          $type   Object type.
	 * @param int                 $id     Object ID.
	 * @param array<string,mixed> $values Values.
	 * @return void
	 */
	private function put( ObjectType $type, int $id, array $values ): void {
		foreach ( $values as $key => $value ) {
			$this->store->set( $type, $id, $key, $value );
		}
		$this->objects[ $type->value ][] = $id;
	}

	/**
	 * A published post with a text value.
	 *
	 * @param array<string,mixed> $args Post arguments.
	 * @return int
	 */
	private function post( array $args = array() ): int {
		$id = self::factory()->post->create( $args + array( 'post_status' => 'publish' ) );
		$this->put(
			ObjectType::Post,
			$id,
			array(
				'field_t72_text'   => 'Hello <b>there</b>',
				'field_t72_pass'   => 'secret',
				'field_t72_hidden' => 'hidden value',
			)
		);
		return $id;
	}

	/**
	 * Ordinary use is unchanged: a published post's field by name, by key and on the current post, escaped.
	 */
	public function test_published_use_unchanged(): void {
		$id = $this->post();
		$sc = $this->shortcode();
		$this->put( ObjectType::Post, $id, array( 'field_t72_other' => 'a<script>alert(1)</script>b' ) );
		$this->assertStringNotContainsString(
			'<script',
			$sc->render(
				array(
					'field'   => 't72_other',
					'post_id' => $id,
				)
			)
		);
		$this->assertSame(
			'Hello <b>there</b>',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
		$this->assertSame(
			'Hello <b>there</b>',
			$sc->render(
				array(
					'field'   => 'field_t72_text',
					'post_id' => (string) $id,
				)
			)
		);
		$this->go_to( get_permalink( $id ) );
		$this->assertSame( 'Hello <b>there</b>', $sc->render( array( 'field' => 't72_text' ) ) );
	}

	/**
	 * Off unless enabled; a preview says so.
	 */
	public function test_disabled_setting(): void {
		$id = $this->post();
		$sc = $this->shortcode( false );
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
		$GLOBALS['wp_query']->is_preview = true;
		$this->assertSame(
			'[The ACF shortcode is disabled on this site]',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
	}

	/**
	 * Unknown names give nothing: user meta, options and post meta that are not fields (the review's secrets).
	 */
	public function test_unknown_names_refused(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_meta( $admin, '_two_factor_secret', 'TOPSECRET' );
		update_option( 't72_private_option', 'option secret' );
		$id = $this->post();
		update_post_meta( $id, '_private_key', 'post secret' );
		$sc = $this->shortcode();
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => '_two_factor_secret',
					'post_id' => 'user_' . $admin,
				)
			)
		);
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 't72_private_option',
					'post_id' => 'option',
				)
			)
		);
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => '_private_key',
					'post_id' => $id,
				)
			)
		);
		$this->assertFalse( has_filter( 'acf/prevent_access_to_unknown_fields' ), 'the temporary filter is removed' );
	}

	/**
	 * Previews need `publish_posts`.
	 */
	public function test_preview_needs_publish_posts(): void {
		$id                              = $this->post();
		$GLOBALS['wp_query']->is_preview = true;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame(
			'[ACF shortcode value disabled for preview]',
			$this->shortcode()->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame(
			'Hello <b>there</b>',
			$this->shortcode()->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
	}

	/**
	 * AJAX needs `edit_posts`.
	 */
	public function test_ajax_needs_edit_posts(): void {
		$id = $this->post();
		add_filter( 'wp_doing_ajax', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame(
			'',
			$this->shortcode()->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame(
			'Hello <b>there</b>',
			$this->shortcode()->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
	}

	/**
	 * Password-protected posts give nothing until the password is entered.
	 */
	public function test_password_protected_post(): void {
		$id = $this->post( array( 'post_password' => 'pw' ) );
		$this->assertSame(
			'',
			$this->shortcode()->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);
	}

	/**
	 * Drafts and private posts named by id give nothing unless a filter allows it.
	 */
	public function test_non_public_posts(): void {
		$draft   = $this->post( array( 'post_status' => 'draft' ) );
		$private = $this->post( array( 'post_status' => 'private' ) );
		$sc      = $this->shortcode();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $draft,
				)
			)
		);
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $private,
				)
			)
		);
		add_filter( 'acf/shortcode/prevent_access_to_fields_on_non_public_posts', '__return_false' );
		$this->assertSame(
			'Hello <b>there</b>',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $draft,
				)
			)
		);
	}

	/**
	 * Field types that can't be output, and fields with `allow_in_bindings` off, give nothing.
	 */
	public function test_unsupported_types_and_disallowed_fields(): void {
		$id = $this->post();
		$sc = $this->shortcode();
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 'field_t72_pass',
					'post_id' => $id,
				)
			)
		);
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 't72_hidden',
					'post_id' => $id,
				)
			)
		);
		$GLOBALS['wp_query']->is_preview = true;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString(
			'does not support output',
			$sc->render(
				array(
					'field'   => 'field_t72_pass',
					'post_id' => $id,
				)
			)
		);
		$this->assertStringContainsString(
			'is not allowed to be output',
			$sc->render(
				array(
					'field'   => 't72_hidden',
					'post_id' => $id,
				)
			)
		);
	}

	/**
	 * A key lookup can't read another field's value stored under the same name on another object.
	 */
	public function test_key_lookup_must_match_stored_reference(): void {
		$user = self::factory()->user->create();
		$this->put( ObjectType::User, $user, array( 'field_t72_other' => 'other value' ) );
		update_user_meta( $user, 't72_open', 'planted' );
		update_user_meta( $user, '_t72_open', 'field_t72_other' );
		$this->assertSame(
			'',
			$this->shortcode()->render(
				array(
					'field'   => 'field_t72_open',
					'post_id' => 'user_' . $user,
				)
			)
		);
	}

	/**
	 * Comments need `allow_in_bindings`.
	 */
	public function test_comment_fields_need_opt_in(): void {
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $this->post() ) );
		$this->put(
			ObjectType::Comment,
			$comment,
			array(
				'field_t72_text' => 'comment text',
				'field_t72_open' => 'comment open',
			)
		);
		$sc = $this->shortcode();
		$this->assertSame(
			'',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => 'comment_' . $comment,
				)
			)
		);
		$this->assertSame(
			'comment open',
			$sc->render(
				array(
					'field'   => 't72_open',
					'post_id' => 'comment_' . $comment,
				)
			)
		);
	}

	/**
	 * Content by an author who can't edit others' posts can't show another object's fields; theme code can.
	 */
	public function test_cross_object_reads_by_content_author(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->put( ObjectType::User, $admin, array( 'field_t72_text' => 'admin value' ) );
		$sc = $this->shortcode();
		$this->assertSame(
			'admin value',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => 'user_' . $admin,
				)
			),
			'theme code is trusted'
		);

		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$by_them     = $this->post( array( 'post_author' => $contributor ) );
		$by_editor   = $this->post( array( 'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );
		$render      = function ( int $post ) use ( $sc, $admin ): string {
			$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$out             = '';
			add_filter(
				'the_content',
				static function ( $content ) use ( $sc, $admin, &$out ) {
					$out = $sc->render(
						array(
							'field'   => 't72_text',
							'post_id' => 'user_' . $admin,
						)
					);
					return $content;
				}
			);
			apply_filters( 'the_content', '' );
			remove_all_filters( 'the_content' );
			return $out;
		};
		$this->assertSame( '', $render( $by_them ) );
		$this->assertSame( 'admin value', $render( $by_editor ) );
	}

	/**
	 * A field that renders itself stops at the first level.
	 */
	public function test_recursion_stops(): void {
		$id    = $this->post();
		$sc    = $this->shortcode();
		$depth = 0;
		add_filter(
			'acf/format_value/name=t72_text',
			static function ( $value ) use ( $sc, $id, &$depth ) {
				++$depth;
				return $value . '|' . $sc->render(
					array(
						'field'   => 't72_text',
						'post_id' => $id,
					)
				);
			}
		);
		$out = $sc->render(
			array(
				'field'   => 't72_text',
				'post_id' => $id,
			)
		);
		remove_all_filters( 'acf/format_value/name=t72_text' );
		$this->assertStringStartsWith( 'Hello', $out );
		$this->assertLessThanOrEqual( 3, $depth );
	}

	/**
	 * An excerpt counts as its post's author's content: a contributor's excerpt can't show another object's field.
	 */
	public function test_excerpt_runs_as_the_listed_posts_author(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->put( ObjectType::User, $admin, array( 'field_t72_text' => 'admin value' ) );
		$sc = $this->shortcode();
		$sc->register();
		$by_them   = $this->post( array( 'post_author' => self::factory()->user->create( array( 'role' => 'contributor' ) ) ) );
		$by_editor = $this->post( array( 'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );
		$out       = '';
		$capture   = static function ( $excerpt ) use ( $sc, $admin, &$out ) {
			$out = $sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => 'user_' . $admin,
				)
			);
			return $excerpt;
		};
		add_filter( 'get_the_excerpt', $capture, 10, 2 );
		get_the_excerpt( $by_them );
		$this->assertSame( '', $out );
		get_the_excerpt( $by_editor );
		$this->assertSame( 'admin value', $out );
		remove_filter( 'get_the_excerpt', $capture, 10 );
		$this->assertSame(
			'admin value',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => 'user_' . $admin,
				)
			),
			'theme code is trusted again after the excerpt'
		);
		remove_filter( 'get_the_excerpt', array( $sc, 'pushExcerptAuthor' ), 0 );
		remove_filter( 'get_the_excerpt', array( $sc, 'popAuthor' ), PHP_INT_MAX );
	}

	/**
	 * Tags left after the content ran are encoded; text without them is untouched.
	 */
	public function test_leftover_tags_are_encoded(): void {
		$this->assertSame( 'a &#91;acf field="x"] b', Shortcode::encodeLeftover( 'a [acf field="x"] b' ) );
		$this->assertSame( 'plain [other]', Shortcode::encodeLeftover( 'plain [other]' ) );
		$this->assertSame( '&#91;acf field="t72_text" post_id="1"]', do_shortcode( Shortcode::encodeLeftover( '[acf field="t72_text" post_id="1"]' ) ) );
	}

	/**
	 * Shortcodes inside ordinary blocks still run; the wired filters encode leftovers; the author stack balances.
	 */
	public function test_block_content_runs_and_hooks_are_wired(): void {
		$id = $this->post();
		$sc = $this->shortcode();
		$sc->register();
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$out             = apply_filters( 'the_content', '<!-- wp:paragraph --><p>[acf field="t72_text" post_id="' . $id . '"]</p><!-- /wp:paragraph -->' );
		$this->assertStringContainsString( 'Hello', $out );
		$this->assertStringNotContainsString( '&#91;acf', $out );
		$this->assertStringContainsString( '&#91;acf x]', apply_filters( 'comment_text', '[acf x]' ) );
		$block = array( 'blockName' => 'core/latest-posts' );
		$sc->pushBlockAuthor( null, $block );
		$sc->popBlockAuthor( '', $block );
		$this->assertStringStartsWith(
			'Hello',
			$sc->render(
				array(
					'field'   => 't72_text',
					'post_id' => $id,
				)
			)
		);

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->put( ObjectType::User, $admin, array( 'field_t72_text' => 'admin value' ) );
		$cross = array(
			'field'   => 't72_text',
			'post_id' => 'user_' . $admin,
		);
		$sc->pushBlockAuthor( null, $block );
		$this->assertSame( '', $sc->render( $cross ), 'no cross-object rights inside Latest Posts' );
		$sc->popBlockAuthor( '', $block );
		$this->assertSame( 'admin value', $sc->render( $cross ), 'theme code trusted after the block' );
		$sc->pushBlockAuthor( '<p>cached</p>', $block );
		$this->assertSame( 'admin value', $sc->render( $cross ), 'a short-circuited block pushes nothing' );

		$this->assertSame( '&#91;acf x]', $sc->encodeBlockLeftover( '[acf x]', array( 'blockName' => 'core/post-excerpt' ) ) );
		$this->assertSame( '[acf x]', $sc->encodeBlockLeftover( '[acf x]', array( 'blockName' => 'core/paragraph' ) ) );
	}
}
