<?php
/**
 * ACF read API in standalone mode (WP 3.6b).
 *
 * @package NF
 */

use NFields\Acf\FieldNames;
use NFields\Acf\LocalRegistry;
use NFields\Acf\PostId;
use NFields\Acf\Reader;
use NFields\Loading\FieldLoader;
use NFields\Loading\Primer;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * `$post_id` conventions, raw and formatted values of scalar types, get_field_object(s), get_fields, the_field.
 */
class ReaderTest extends WP_UnitTestCase {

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
	 * Reader under test.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Objects to clean up: object type value => ids.
	 *
	 * @var array<int,int[]>
	 */
	private array $objects = array();

	/**
	 * NF fields (key, name, table, multi) and their ACF definitions.
	 *
	 * @return array<int,array{0:string,1:string,2:DataTable,3:bool,4:array<string,mixed>}>
	 */
	private static function definitions(): array {
		return array(
			array( 'field_t36b_text', 't36b_headline', DataTable::Str, false, array( 'type' => 'text' ) ),
			array(
				'field_t36b_area',
				't36b_summary',
				DataTable::Text,
				false,
				array(
					'type'      => 'textarea',
					'new_lines' => 'br',
				),
			),
			array( 'field_t36b_num', 't36b_price', DataTable::Dec, false, array( 'type' => 'number' ) ),
			array( 'field_t36b_flag', 't36b_featured', DataTable::Int, false, array( 'type' => 'true_false' ) ),
			array(
				'field_t36b_select',
				't36b_level',
				DataTable::Str,
				false,
				array(
					'type'          => 'select',
					'choices'       => array(
						'pro' => 'Professional',
						'new' => 'Beginner',
					),
					'return_format' => 'label',
				),
			),
			array(
				'field_t36b_check',
				't36b_tags',
				DataTable::Str,
				true,
				array(
					'type'          => 'checkbox',
					'choices'       => array(
						'a' => 'Alpha',
						'b' => 'Beta',
					),
					'return_format' => 'array',
				),
			),
			array(
				'field_t36b_date',
				't36b_starts',
				DataTable::Date,
				false,
				array(
					'type'          => 'date_picker',
					'return_format' => 'F j, Y',
				),
			),
			array(
				'field_t36b_dt',
				't36b_opens',
				DataTable::Date,
				false,
				array(
					'type'          => 'date_time_picker',
					'return_format' => 'Y-m-d H:i',
				),
			),
			array(
				'field_t36b_time',
				't36b_doors',
				DataTable::Int,
				false,
				array(
					'type'          => 'time_picker',
					'return_format' => 'H:i',
				),
			),
			array(
				'field_t36b_color',
				't36b_tint',
				DataTable::Str,
				false,
				array(
					'type'          => 'color_picker',
					'return_format' => 'array',
				),
			),
			array( 'field_t36b_url', 't36b_site', DataTable::Str, false, array( 'type' => 'url' ) ),
			array( 'field_t36b_wys', 't36b_body', DataTable::Text, false, array( 'type' => 'wysiwyg' ) ),
			array(
				'field_t36b_dflt',
				't36b_label',
				DataTable::Str,
				false,
				array(
					'type'          => 'text',
					'default_value' => 'Fallback',
				),
			),
			array( 'field_t36b_img', 't36b_photo', DataTable::Int, false, array( 'type' => 'image' ) ),
		);
	}

	/**
	 * Install tables, register the fields in NF and as local ACF fields.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db           = nfields_db();
		$this->fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t36b%' ) );
		$this->fields->flush();
		$acf = array();
		foreach ( self::definitions() as [ $key, $name, $table, $multi, $def ] ) {
			$this->fields->register( $key, $name, $table, $multi );
			$acf[] = array(
				'key'  => $key,
				'name' => $name,
			) + $def;
		}
		$this->store = new Store( $db, $this->fields );
		$this->local = new LocalRegistry();
		$this->local->addGroup(
			array(
				'key'    => 'group_t36b',
				'title'  => 'T36b',
				'fields' => $acf,
			)
		);
		$this->reader = $this->reader();
	}

	/**
	 * Remove this test's values and filters.
	 */
	public function tear_down() {
		foreach ( $this->objects as $type => $ids ) {
			foreach ( $ids as $id ) {
				$this->store->deleteObject( ObjectType::from( $type ), $id );
			}
		}
		remove_all_filters( 'acf/settings/current_language' );
		remove_all_filters( 'acf/format_value/name=t36b_headline' );
		remove_all_filters( 'acf/pre_load_post_id' );
		remove_all_filters( 'acf/validate_post_id' );
		remove_all_actions( 'acf/removed_unsafe_html' );
		parent::tear_down();
	}

	/**
	 * A fresh reader over this test's fields.
	 *
	 * @return Reader
	 */
	private function reader(): Reader {
		return new Reader(
			$this->store,
			new FieldLoader( $this->store, new ResultSetRegistry(), new Primer() ),
			new FieldNames( nfields_db(), $this->fields ),
			fn( string $key ) => $this->local->field( $key )
		);
	}

	/**
	 * Store values on an object.
	 *
	 * @param ObjectType          $type   Object type.
	 * @param int                 $id     Object ID.
	 * @param array<string,mixed> $values Field key => stored value.
	 * @return void
	 */
	private function put( ObjectType $type, int $id, array $values ): void {
		foreach ( $values as $key => $value ) {
			$this->store->set( $type, $id, $key, $value );
		}
		$this->objects[ $type->value ][] = $id;
	}

	/**
	 * A post holding one value of every scalar field.
	 *
	 * @return int
	 */
	private function event(): int {
		$id = self::factory()->post->create();
		$this->put(
			ObjectType::Post,
			$id,
			array(
				'field_t36b_text'   => 'Hello <b>world</b><script>x</script>',
				'field_t36b_area'   => "Line one\nLine two",
				'field_t36b_num'    => 12.5,
				'field_t36b_flag'   => 1,
				'field_t36b_select' => 'pro',
				'field_t36b_check'  => array( 'a', 'b' ),
				'field_t36b_date'   => '2026-11-28',
				'field_t36b_dt'     => '2026-11-28 18:30:00',
				'field_t36b_time'   => 48600,
				'field_t36b_color'  => '#ff8000',
				'field_t36b_url'    => 'https://example.com/a b',
				'field_t36b_wys'    => "First\n\nSecond",
			)
		);
		return $id;
	}

	/**
	 * All fields read at once match what get_field() returns for each, for posts and terms.
	 *
	 * @return void
	 */
	public function test_all_fields_match_single_reads(): void {
		$post = $this->event();
		$term = self::factory()->term->create();
		$this->put( ObjectType::Term, $term, array( 'field_t36b_text' => 'On a term', 'field_t36b_check' => array( 'b' ), 'field_t36b_num' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->store->setEmpty( ObjectType::Post, $post, 'field_t36b_url' );
		foreach ( array(
			$post           => 12,
			'term_' . $term => 3,
		) as $id => $count ) {
			foreach ( array( true, false ) as $format ) {
				$all = $this->reader()->getFields( $id, $format );
				$this->assertCount( $count, $all );
				foreach ( $all as $name => $value ) {
					$this->assertSame( $this->reader()->getField( $name, $id, $format ), $value, "$id $name" );
				}
			}
		}
	}

	/**
	 * Filters on stored and loaded values apply to get_fields().
	 *
	 * @return void
	 */
	public function test_all_fields_run_the_value_filters(): void {
		$id    = $this->event();
		$calls = 0;
		$load  = static function ( $value, $post_id, $field ) use ( &$calls ) {
			if ( 't36b_headline' !== $field['name'] ) {
				return $value;
			}
			++$calls;
			return $value . '!';
		};
		add_filter( 'acf/load_value', $load, 10, 3 );
		$reader = $this->reader();
		$this->assertStringEndsWith( '</script>!', $reader->getFields( $id, false )['t36b_headline'] );
		$this->assertStringEndsWith( '</script>!', $reader->getFields( $id, false )['t36b_headline'] );
		$this->assertSame( 1, $calls, 'Held for the request, as ACF does.' );
		remove_filter( 'acf/load_value', $load, 10 );

		$stored = static fn( $pre, $post_id, $name, $hidden ) => 't36b_headline' === $name && ! $hidden ? 'From a filter' : $pre;
		add_filter( 'acf/pre_load_metadata', $stored, 10, 4 );
		$this->assertSame( 'From a filter', $this->reader()->getFields( $id, false )['t36b_headline'] );
		remove_filter( 'acf/pre_load_metadata', $stored, 10 );
	}

	/**
	 * `$post_id` validation: current post, objects, 'option', language suffix and the filters.
	 *
	 * @return void
	 */
	public function test_valid_post_id(): void {
		$post = self::factory()->post->create_and_get();
		$this->go_to( get_permalink( $post ) );
		$this->assertSame( $post->ID, PostId::valid( false ) );
		$this->assertSame( $post->ID, PostId::valid( $post ) );
		$user = self::factory()->user->create_and_get();
		$this->assertSame( 'user_' . $user->ID, PostId::valid( $user ) );
		$term = self::factory()->term->create_and_get();
		$this->assertSame( 'term_' . $term->term_id, PostId::valid( $term ) );
		$comment = self::factory()->comment->create_and_get( array( 'comment_post_ID' => $post->ID ) );
		$this->assertSame( 'comment_' . $comment->comment_ID, PostId::valid( $comment ) );
		$this->assertSame( 'options', PostId::valid( 'option' ) );
		add_filter( 'acf/settings/current_language', static fn() => 'fr' );
		$this->assertSame( 'options_fr', PostId::valid( 'options' ) );
		$this->assertSame( 'user_3', acf_get_valid_post_id( 'user_3' ) );

		$this->go_to( get_term_link( $term ) );
		$this->assertSame( 'term_' . $term->term_id, PostId::valid( false ), 'a term archive reads for its term' );
		add_filter( 'acf/validate_post_id', static fn( $id, $original ) => 'user_x' === $original ? 'user_9' : $id, 10, 2 );
		$this->assertSame( 'user_9', PostId::valid( 'user_x' ) );
		add_filter( 'acf/pre_load_post_id', static fn( $pre, $id ) => 77 === $id ? 'options' : $pre, 10, 2 );
		$this->assertSame( 'options', PostId::valid( 77 ) );
	}

	/**
	 * `acf_get_post_id_info()` and the decoder agree with ACF on every convention.
	 *
	 * @return void
	 */
	public function test_post_id_info_and_decode(): void {
		$this->assertSame(
			array(
				'type' => 'post',
				'id'   => 12,
			),
			PostId::info( 12 )
		);
		$this->assertSame(
			array(
				'type' => 'user',
				'id'   => 3,
			),
			acf_get_post_id_info( 'user_3' )
		);
		$this->assertSame(
			array(
				'type' => 'term',
				'id'   => 5,
			),
			PostId::info( 'category_5' )
		);
		$this->assertSame(
			array(
				'type' => 'option',
				'id'   => 'options',
			),
			PostId::info( 'options' )
		);
		$this->assertSame(
			array(
				'type' => 'option',
				'id'   => 'options_fr',
			),
			PostId::info( 'options_fr' )
		);
		$this->assertSame(
			array(
				'type' => 'post',
				'id'   => 0,
			),
			PostId::info( false )
		);
		$cases = array(
			array( 12, 'post', 12 ),
			array( '12', 'post', 12 ),
			array( 'post_7', 'post', 7 ),
			array( 'attachment_4', 'post', 4 ),
			array( 'menu_item_9', 'post', 9 ),
			array( 'term_5', 'term', 5 ),
			array( 'category_5', 'term', 5 ),
			array( 'menu_2', 'term', 2 ),
			array( 'user_3', 'user', 3 ),
			array( 'comment_8', 'comment', 8 ),
			array( 'options', 'option', 'options' ),
			array( 'options_fr', 'option', 'options_fr' ),
			array( 'option_x', 'option', 'option_x' ),
			array( 'widget_text-2', 'option', 'widget_text-2' ),
			array( 'block_abc', 'block', 'block_abc' ),
			array( 'blog_2', 'blog', 2 ),
			array( 'woo_order_6', 'woo_order', 6 ),
			array( 'user_x', 'option', 'user_x' ),
		);
		foreach ( $cases as [ $post_id, $type, $id ] ) {
			$this->assertSame(
				array(
					'type' => $type,
					'id'   => $id,
				),
				PostId::decode( $post_id ),
				(string) $post_id
			);
		}
	}

	/**
	 * Formatted values of every scalar type, read by name.
	 *
	 * @return void
	 */
	public function test_formatted_values(): void {
		$id = $this->event();
		$r  = $this->reader;
		$this->assertSame( 'Hello <b>world</b><script>x</script>', $r->getField( 't36b_headline', $id ) );
		$this->assertSame( "Line one<br />\nLine two", $r->getField( 't36b_summary', $id ) );
		$this->assertSame( '12.5', $r->getField( 't36b_price', $id ) );
		$this->assertTrue( $r->getField( 't36b_featured', $id ) );
		$this->assertSame( 'Professional', $r->getField( 't36b_level', $id ) );
		$this->assertSame(
			array(
				array(
					'value' => 'a',
					'label' => 'Alpha',
				),
				array(
					'value' => 'b',
					'label' => 'Beta',
				),
			),
			$r->getField( 't36b_tags', $id )
		);
		$this->assertSame( 'November 28, 2026', $r->getField( 't36b_starts', $id ) );
		$this->assertSame( '2026-11-28 18:30', $r->getField( 't36b_opens', $id ) );
		$this->assertSame( '13:30', $r->getField( 't36b_doors', $id ) );
		$this->assertSame(
			array(
				'red'   => 255,
				'green' => 128,
				'blue'  => 0,
				'alpha' => 1.0,
			),
			$r->getField( 't36b_tint', $id )
		);
		$this->assertSame( "<p>First</p>\n<p>Second</p>\n", $r->getField( 't36b_body', $id ) );
	}

	/**
	 * Raw values (format off) are ACF's meta format: strings, Ymd dates, H:i:s times, lists of strings.
	 *
	 * @return void
	 */
	public function test_raw_values(): void {
		$id = $this->event();
		$r  = $this->reader;
		$this->assertSame( '12.5', $r->getField( 't36b_price', $id, false ) );
		$this->assertSame( '1', $r->getField( 't36b_featured', $id, false ) );
		$this->assertSame( 'pro', $r->getField( 't36b_level', $id, false ) );
		$this->assertSame( array( 'a', 'b' ), $r->getField( 't36b_tags', $id, false ) );
		$this->assertSame( '20261128', $r->getField( 't36b_starts', $id, false ) );
		$this->assertSame( '2026-11-28 18:30:00', $r->getField( 't36b_opens', $id, false ) );
		$this->assertSame( '13:30:00', $r->getField( 't36b_doors', $id, false ) );
		$this->assertSame( '#ff8000', $r->getField( 't36b_tint', $id, false ) );
	}

	/**
	 * Selectors: a key loads the field even without a value (default applied); a name without a stored value, or an
	 * unknown name, gives null as in ACF (no reference, no default); a false flag formats to false.
	 *
	 * @return void
	 */
	public function test_selectors_defaults_and_missing_values(): void {
		$id = self::factory()->post->create();
		$this->put( ObjectType::Post, $id, array( 'field_t36b_flag' => 0 ) );
		$r = $this->reader;
		$this->assertSame( 'Fallback', $r->getField( 'field_t36b_dflt', $id ) );
		// In a fresh request (ACF's value store would answer the same request from the key read above).
		$this->assertNull( $this->reader()->getField( 't36b_label', $id ) );
		$this->assertNull( $r->getField( 't36b_nothing_here', $id ) );
		$this->assertFalse( $r->getField( 't36b_featured', $id ) );
		$this->assertSame( array(), $r->getField( 'field_t36b_check', $id ) );
	}

	/**
	 * Terms, users, comments and the options page read from NF.
	 *
	 * @return void
	 */
	public function test_other_objects(): void {
		$term    = self::factory()->category->create();
		$user    = self::factory()->user->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		$this->put( ObjectType::Term, $term, array( 'field_t36b_text' => 'Term value' ) );
		$this->put( ObjectType::User, $user, array( 'field_t36b_text' => 'User value' ) );
		$this->put( ObjectType::Comment, $comment, array( 'field_t36b_text' => 'Comment value' ) );
		$this->put( ObjectType::Option, 0, array( 'field_t36b_flag' => 1 ) );
		$r = $this->reader;
		$this->assertSame( 'Term value', $r->getField( 't36b_headline', 'term_' . $term ) );
		$this->assertSame( 'Term value', $r->getField( 't36b_headline', 'category_' . $term ) );
		$this->assertSame( 'Term value', $r->getField( 't36b_headline', get_term( $term ) ) );
		$this->assertSame( 'User value', $r->getField( 't36b_headline', 'user_' . $user ) );
		$this->assertSame( 'Comment value', $r->getField( 't36b_headline', 'comment_' . $comment ) );
		$this->assertTrue( $r->getField( 't36b_featured', 'option' ) );
		$this->assertTrue( $r->getField( 't36b_featured', 'options' ) );
		// A language-specific options page isn't stored by NF: nothing is read for it.
		$this->assertNull( $r->getField( 't36b_featured', 'options_fr' ) );
	}

	/**
	 * Values NF doesn't hold are read from core meta and options, with ACF's reference rules.
	 *
	 * @return void
	 */
	public function test_core_fallback(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'legacy', 'Old' );
		update_post_meta( $id, '_legacy', 'field_t36b_legacy' );
		$this->local->addField(
			array(
				'key'    => 'field_t36b_legacy',
				'name'   => 'legacy',
				'type'   => 'text',
				'parent' => 'group_t36b',
			)
		);
		update_option( 'options_fr_legacy', 'Bonjour' );
		update_option( '_options_fr_legacy', 'field_t36b_legacy' );
		$r = $this->reader;
		$this->assertSame( 'Old', $r->getField( 'legacy', $id ) );
		$this->assertSame( 'field_t36b_legacy', $r->getFieldObject( 'legacy', $id )['key'] );
		$this->assertSame( 'Bonjour', $r->getField( 'legacy', 'options_fr' ) );
		// No reference row for an unknown option field: ACF refuses to load it.
		update_option( 'options_fr_stray', 'x' );
		$this->assertNull( $r->getField( 'stray', 'options_fr' ) );
	}

	/**
	 * HTML escaping: text is filtered with kses after formatting, URL escapes itself, and escaping without
	 * formatting is refused.
	 *
	 * @return void
	 */
	public function test_escape_html(): void {
		$id = $this->event();
		$r  = $this->reader;
		// Filtered with post-content kses (WordPress versions differ on keeping a removed script's text).
		$safe = wp_kses( 'Hello <b>world</b><script>x</script>', 'post' );
		$this->assertStringNotContainsString( '<script', $safe );
		$this->assertSame( $safe, $r->getField( 't36b_headline', $id, true, true ) );
		$this->assertSame( 'https://example.com/a%20b', $r->getField( 't36b_site', $id, true, true ) );
		$this->setExpectedIncorrectUsage( 'get_field' );
		$this->assertFalse( $r->getField( 't36b_headline', $id, false, true ) );
	}

	/**
	 * Field objects, every field of an object, and the format_value variations.
	 *
	 * @return void
	 */
	public function test_field_objects_and_get_fields(): void {
		$id     = $this->event();
		$r      = $this->reader;
		$object = $r->getFieldObject( 't36b_level', $id );
		$this->assertSame( 'field_t36b_select', $object['key'] );
		$this->assertSame( 'Professional', $object['value'] );
		$this->assertFalse( $r->getFieldObject( 't36b_unknown', $id ) );
		$this->assertArrayNotHasKey( 'value', $r->getFieldObject( 't36b_level', $id, true, false ) );

		$all = $r->getFields( $id );
		$this->assertSame( 'Professional', $all['t36b_level'] );
		$this->assertTrue( $all['t36b_featured'] );
		$this->assertArrayNotHasKey( 't36b_label', $all, 'fields without a value are not listed' );
		$this->assertSame( 'pro', $r->getFields( $id, false )['t36b_level'] );
		$this->assertFalse( $r->getFields( self::factory()->post->create() ) );

		add_filter( 'acf/format_value/name=t36b_headline', static fn( $value ) => strtoupper( (string) $value ) );
		$this->assertSame( 'Hello <b>world</b><script>x</script>', $r->getField( 't36b_headline', $id ), 'formatted values are kept for the request, as in ACF' );
		$this->assertSame( 'HELLO <B>WORLD</B><SCRIPT>X</SCRIPT>', $this->reader()->getField( 't36b_headline', $id ) );
	}

	/**
	 * While the NF schema is behind, nothing is read from NF tables: values fall back to core meta.
	 *
	 * @return void
	 */
	public function test_schema_behind_reads_core_only(): void {
		$id = $this->event();
		update_post_meta( $id, 't36b_headline', 'From core' );
		update_post_meta( $id, '_t36b_headline', 'field_t36b_text' );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		$this->assertSame( 'From core', $this->reader()->getField( 't36b_headline', $id ) );
		$this->assertNull( $this->reader()->getField( 't36b_level', $id ) );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->assertSame( 'Hello <b>world</b><script>x</script>', $this->reader()->getField( 't36b_headline', $id ) );
	}

	/**
	 * A name selector passes the field type to the loader, so the first load primes its targets.
	 *
	 * @return void
	 */
	public function test_name_selector_primes_targets(): void {
		$target = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$id     = self::factory()->post->create();
		$this->put( ObjectType::Post, $id, array( 'field_t36b_img' => $target ) );
		clean_post_cache( $target );
		$this->assertFalse( wp_cache_get( $target, 'posts' ) );
		$value = $this->reader->getField( 't36b_photo', $id );
		$this->assertSame( $target, $value['ID'] );
		$this->assertNotFalse( wp_cache_get( $target, 'posts' ), 'the image target was primed' );
	}

	/**
	 * Option reads are held for the request; an NF write drops them.
	 *
	 * @return void
	 */
	public function test_non_post_reads_are_held_for_the_request(): void {
		global $wpdb;
		$this->put( ObjectType::Option, 0, array( 'field_t36b_text' => 'Site name' ) );
		$this->reader->register();
		$this->assertSame( 'Site name', $this->reader->getField( 't36b_headline', 'option' ) );
		$before = $wpdb->num_queries;
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 'Site name', $this->reader->getField( 't36b_headline', 'option' ) );
		}
		$this->assertSame( 0, $wpdb->num_queries - $before );
		$this->store->set( ObjectType::Option, 0, 'field_t36b_text', 'New name' );
		$this->assertSame( 'New name', $this->reader->getField( 't36b_headline', 'option' ) );
		remove_action( 'nfields/store/changed', array( $this->reader, 'flush' ) );
		remove_action( 'nfields/loading/flush', array( $this->reader, 'flush' ) );
	}

	/**
	 * Formatting runs once per value and request, as ACF's value store does.
	 *
	 * @return void
	 */
	public function test_formatting_runs_once_per_request(): void {
		$id    = $this->event();
		$calls = 0;
		add_filter(
			'acf/format_value/name=t36b_headline',
			static function ( $value ) use ( &$calls ) {
				++$calls;
				return $value;
			}
		);
		$this->reader->getField( 't36b_headline', $id );
		$this->reader->getField( 't36b_headline', $id );
		$this->reader->getFieldObject( 't36b_headline', $id );
		$this->assertSame( 1, $calls );
	}

	/**
	 * Dates read as date_i18n() gives them, whatever the format, language, time zone and filters.
	 *
	 * @return void
	 */
	public function test_dates_match_date_i18n(): void {
		$format = new ReflectionMethod( \NFields\Acf\Formatters::class, 'formatDate' );
		$value  = static fn( string $f, mixed $v ) => $format->invoke( null, $v, $f );
		$check  = function ( string $label ) use ( $value ): void {
			foreach ( array( 'Ymd', 'd/m/Y', 'j.n.y', 'Y-m-d H:i:s', 'g:i a', 'F j, Y', 'D jS M', 'l', 'c', 'U', 'T P', '\\Y Y', 'Y \\d\\e m', 'L N z', 'G\\h' ) as $f ) {
				foreach ( array( '20260308', '2026-03-08 02:30:00', '19:05:00', '2026-12-31 23:59:59', 1780000000 ) as $v ) {
					$expected = date_i18n( $f, is_int( $v ) ? $v : strtotime( $v ) );
					for ( $i = 0; $i < 2; $i++ ) {
						$this->assertSame( $expected, $value( $f, $v ), "{$label}: {$f} of {$v}" );
					}
				}
			}
		};
		$check( 'UTC' );
		update_option( 'timezone_string', 'America/New_York' );
		$check( 'New York' );
		global $wp_locale;
		$english   = $wp_locale;
		$wp_locale = clone $english; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back below.

		$wp_locale->month['03']          = 'März';
		$wp_locale->month_genitive['03'] = 'März';
		$wp_locale->month_abbrev['März'] = 'Mär';
		$check( 'another language' );
		$this->assertSame( 'März 8, 2026', $value( 'F j, Y', '20260308' ) );
		$wp_locale = $english; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$filter    = static fn( string $date ): string => "<{$date}>";
		add_filter( 'date_i18n', $filter );
		$check( 'filtered' );
		$this->assertSame( '<08/03/2026>', $value( 'd/m/Y', '20260308' ) );
		remove_filter( 'date_i18n', $filter );
		$check( 'after' );
	}

	/**
	 * The field list is the same whether or not a plugin filters the loaded meta, and a callback added after a
	 * value was read still runs for the next one.
	 *
	 * @return void
	 */
	public function test_field_list_and_late_callbacks(): void {
		$id      = $this->event();
		$plain   = $this->reader->getFields( $id );
		$seen    = array();
		add_filter(
			'acf/load_meta',
			$spy = static function ( $meta ) use ( &$seen ) {
				$seen = $meta;
				return $meta;
			}
		);
		$this->assertSame( $plain, $this->reader()->getFields( $id ) );
		$this->assertSame( 'field_t36b_text', $seen['_t36b_headline'] );
		remove_filter( 'acf/load_meta', $spy );
		add_filter( 'acf/load_value/key=field_t36b_select', $late = static fn() => 'new' );
		$this->assertSame( 'Beginner', $this->reader()->getFields( $id )['t36b_level'] );
		remove_filter( 'acf/load_value/key=field_t36b_select', $late );
		$this->assertSame( 'Professional', $this->reader()->getFields( $id )['t36b_level'] );
		$this->store->set( ObjectType::Post, $id, 'field_t36b_select', 'new' );
		$this->reader->flush();
		$this->assertSame( 'Beginner', $this->reader()->getFields( $id )['t36b_level'] );
	}

	/**
	 * Echoing with the_field() joins lists, escapes and reports removed HTML.
	 *
	 * @return void
	 */
	public function test_the_field(): void {
		$id      = $this->event();
		$removed = 0;
		add_action(
			'acf/removed_unsafe_html',
			static function () use ( &$removed ) {
				++$removed;
			}
		);
		ob_start();
		$this->reader->theField( 't36b_headline', $id );
		$this->assertSame( wp_kses( 'Hello <b>world</b><script>x</script>', 'post' ), ob_get_clean() );
		$this->assertSame( 1, $removed );
		ob_start();
		$this->reader->theField( 't36b_tags', $id, false );
		$this->assertSame( 'a, b', ob_get_clean() );
	}

	/**
	 * The global functions are NF's when ACF is absent, and reads over a result set are batched.
	 *
	 * @return void
	 */
	public function test_global_functions_batch_a_result_set(): void {
		global $wpdb;
		$this->assertFalse( defined( 'ACF_VERSION' ) );
		foreach ( self::definitions() as [ $key, $name, , , $def ] ) {
			acf_add_local_field(
				array(
					'key'    => $key,
					'name'   => $name,
					'parent' => 'group_t36b_global',
				) + $def
			);
		}
		NFields\Plugin::fields()->flush();
		$ids = self::factory()->post->create_many( 5 );
		foreach ( $ids as $i => $id ) {
			$this->put( ObjectType::Post, $id, array( 'field_t36b_select' => 0 === $i % 2 ? 'pro' : 'new' ) );
		}
		NFields\Plugin::registry()->register( $ids );
		get_field( 't36b_level', $ids[0] ); // Field lookups and the batch for the whole set.
		$before = $wpdb->num_queries;
		$labels = array();
		foreach ( $ids as $id ) {
			$labels[] = get_field( 't36b_level', $id );
		}
		$this->assertSame( 0, $wpdb->num_queries - $before, 'the other posts of the set were loaded with the first' );
		$this->assertSame( array( 'Professional', 'Beginner', 'Professional', 'Beginner', 'Professional' ), $labels );
		$this->assertSame( 'new', get_field( 'field_t36b_select', $ids[1], false ) );
		$this->assertSame( 'Professional', get_field_object( 't36b_level', $ids[0] )['value'] );
		$this->assertSame( 'Professional', get_fields( $ids[0] )['t36b_level'] );
	}

	/**
	 * A field saved empty returns ACF's empty raw value, a reference, and ignores `default_value`; one never saved does not.
	 */
	public function test_saved_empty_values(): void {
		$id = self::factory()->post->create();
		$this->put( ObjectType::Post, $id, array() );
		foreach ( array( 'field_t36b_text', 'field_t36b_num', 'field_t36b_check', 'field_t36b_select', 'field_t36b_date', 'field_t36b_dflt' ) as $key ) {
			$this->store->setEmpty( ObjectType::Post, $id, $key );
		}
		$reader = $this->reader();
		$this->assertSame( '', $reader->getField( 't36b_headline', $id, false ) );
		$this->assertSame( '', $reader->getField( 't36b_price', $id, false ) );
		$this->assertSame( array(), $reader->getField( 't36b_tags', $id ) );
		$this->assertSame( '', $reader->getField( 't36b_label', $id ), 'A saved-empty field ignores default_value' );
		$this->assertNull( $reader->getField( 't36b_summary', $id, false ), 'Never saved: null' );
		$this->assertSame( 'field_t36b_text', $reader->reference( 't36b_headline', $id ) );
		$this->assertNull( $reader->reference( 't36b_summary', $id ) );
		$all = $reader->getFields( $id, false );
		$this->assertArrayHasKey( 't36b_headline', $all );
		$this->assertArrayHasKey( 't36b_tags', $all );
		$this->assertArrayNotHasKey( 't36b_summary', $all );
		$this->assertSame( 'Fallback', $reader->getField( 'field_t36b_dflt', self::factory()->post->create() ), 'Never saved: default value' );

		// Saved as an empty array, it reads back as that.
		$this->store->setEmpty( ObjectType::Post, $id, 'field_t36b_check', true );
		$this->assertSame( array(), $this->reader()->getField( 't36b_tags', $id, false ) );

		// A later value wins; the key is read from the new value.
		$this->store->set( ObjectType::Post, $id, 'field_t36b_text', 'Back' );
		$this->assertSame( 'Back', $this->reader()->getField( 't36b_headline', $id, false ) );
	}

	/**
	 * An array kept in a scalar field reads back exactly as stored, and an empty cell of a stored row reads as ''.
	 */
	public function test_off_type_array_and_empty_row_cell(): void {
		$this->fields->register( 'field_t36b_blob', 't36b_blob', DataTable::Str );
		$rows = $this->fields->register( 'field_t36b_rows', 't36b_rows', DataTable::Rows );
		$this->fields->register( 'field_t36b_rows_a', 'a', DataTable::Str, false, $rows->id );
		$this->fields->register( 'field_t36b_rows_b', 'b', DataTable::Str, false, $rows->id );
		$this->local->addGroup(
			array(
				'key'    => 'group_t36b_x',
				'title'  => 'X',
				'fields' => array(
					array(
						'key'  => 'field_t36b_blob',
						'name' => 't36b_blob',
						'type' => 'textarea',
					),
					array(
						'key'        => 'field_t36b_rows',
						'name'       => 't36b_rows',
						'type'       => 'repeater',
						'sub_fields' => array(
							array(
								'key'  => 'field_t36b_rows_a',
								'name' => 'a',
								'type' => 'text',
							),
							array(
								'key'  => 'field_t36b_rows_b',
								'name' => 'b',
								'type' => 'text',
							),
						),
					),
				),
			)
		);
		$id   = self::factory()->post->create();
		$blob = array(
			array(
				'on'   => true,
				'none' => null,
				'n'    => 3,
			),
		);
		$this->put( ObjectType::Post, $id, array( 'field_t36b_blob' => $blob ) );
		$this->store->setRows(
			ObjectType::Post,
			$id,
			'field_t36b_rows',
			array(
				array(
					'a' => 'x',
					'b' => null,
				),
			)
		);
		$reader = $this->reader();
		$this->assertSame( $blob, $reader->getField( 't36b_blob', $id, false ) );
		$this->assertSame(
			array(
				array(
					'field_t36b_rows_a' => 'x',
					'field_t36b_rows_b' => '',
				),
			),
			$reader->getField( 't36b_rows', $id, false )
		);
	}
}
