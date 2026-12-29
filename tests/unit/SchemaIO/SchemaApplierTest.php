<?php
/**
 * Schema apply (WP 4.5d).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment

use NFields\Collections\CollectionRepository;
use NFields\SchemaIO\SchemaApplier;
use NFields\SchemaIO\SchemaExporter;

/**
 * Create, update, replace and skip.
 */
class SchemaApplierTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Empty the definitions table.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Applying needs NF to hold the collections.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		if ( ! \NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is active.' );
		}
	}

	/**
	 * A collection.
	 *
	 * @param array<int,array<string,mixed>> $fields Fields.
	 * @param string                         $key    Key.
	 * @return array<string,mixed>
	 */
	private function group( array $fields, string $key = 'group_a' ): array {
		return array( 'key' => $key, 'title' => 'T ' . $key, 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ), 'fields' => $fields );
	}

	/**
	 * A text field.
	 *
	 * @param string              $key  Key.
	 * @param string              $name Name.
	 * @param array<string,mixed> $more More settings.
	 * @return array<string,mixed>
	 */
	private function text( string $key, string $name, array $more = array() ): array {
		return array( 'key' => $key, 'label' => ucfirst( $name ), 'name' => $name, 'type' => 'text' ) + $more;
	}

	/**
	 * Create adds, skips existing ones, and keeps field keys with capital letters.
	 */
	public function test_create_keeps_field_keys(): void {
		$repo = new CollectionRepository();
		$new  = $this->group( array( $this->text( 'field_Mixed_Case', 'one' ) ), 'group_Caps' );
		$out  = ( new SchemaApplier( $repo ) )->apply( array( $new ), array(), 'create' );
		$this->assertSame( 'created', $out['results'][0]['action'] );
		$this->assertSame( 'field_Mixed_Case', $repo->get( 'group_Caps' )['fields'][0]['key'] );
		$again = ( new SchemaApplier( $repo ) )->apply( array( $new ), array(), 'create' );
		$this->assertSame( 'skipped', $again['results'][0]['action'] );
		$this->assertSame( array( 'exists' ), $again['results'][0]['reasons'] );
	}

	/**
	 * A file read without `location` leaves the site's rules alone on update; an unchanged collection is not written.
	 */
	public function test_update_from_file_without_location(): void {
		$repo = new CollectionRepository();
		$repo->save( ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $this->group( array( $this->text( 'field_a', 'a' ) ) ), 'group_a' ) );
		$read = ( new \NFields\SchemaIO\SchemaReader() )->read( (string) wp_json_encode( array( 'key' => 'group_a', 'title' => 'T group_a', 'fields' => array( $this->text( 'field_a', 'a', array( 'required' => 0 ) ) ) ) ) );
		$this->assertArrayNotHasKey( 'location', $read['collections'][0] );
		$out = ( new SchemaApplier( $repo ) )->apply( $read['collections'] );
		$this->assertSame( 'unchanged', $out['results'][0]['action'] );
		$this->assertSame( 0, $out['written'] );

		$read['collections'][0]['title'] = 'Renamed';
		$out                             = ( new SchemaApplier( $repo ) )->apply( $read['collections'] );
		$this->assertSame( 'updated', $out['results'][0]['action'] );
		$this->assertSame( 'Renamed', $repo->get( 'group_a' )['title'] );
		$this->assertSame( 'post', $repo->get( 'group_a' )['location'][0][0]['value'] );
	}

	/**
	 * Update keeps what the file leaves out; replace drops it.
	 */
	public function test_update_keeps_and_replace_drops(): void {
		$repo = new CollectionRepository();
		$base = $this->group( array( $this->text( 'field_a', 'a', array( 'instructions' => 'keep me' ) ), $this->text( 'field_b', 'b' ) ) );
		$repo->save( ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $base, 'group_a' ) );
		$file = $this->group( array( $this->text( 'field_a', 'a2' ) ) );
		( new SchemaApplier( $repo ) )->apply( array( $file ), array(), 'update' );
		$stored = $repo->get( 'group_a' );
		$this->assertSame( array( 'field_a', 'field_b' ), array_column( $stored['fields'], 'key' ) );
		$this->assertSame( 'a2', $stored['fields'][0]['name'] );
		$this->assertSame( 'keep me', $stored['fields'][0]['instructions'] );
		$out = ( new SchemaApplier( $repo ) )->apply( array( $file ), array(), 'replace' );
		$this->assertSame( 'replaced', $out['results'][0]['action'] );
		$this->assertSame( array( 'field_a' ), array_column( $repo->get( 'group_a' )['fields'], 'key' ) );
		$this->assertArrayNotHasKey( 'instructions', $repo->get( 'group_a' )['fields'][0] );
	}

	/**
	 * A dry run and skip write nothing.
	 */
	public function test_dry_run_and_skip_write_nothing(): void {
		$repo = new CollectionRepository();
		$file = $this->group( array( $this->text( 'field_a', 'a' ) ) );
		$out  = ( new SchemaApplier( $repo ) )->apply( array( $file ), array(), 'update', true );
		$this->assertSame( 'created', $out['results'][0]['action'] );
		$this->assertSame( 0, $out['written'] );
		$this->assertNull( $repo->get( 'group_a' ) );
		( new SchemaApplier( $repo ) )->apply( array( $file ), array( 'group_a' => 'skip' ) );
		$this->assertNull( $repo->get( 'group_a' ) );
	}

	/**
	 * Type changes that move data and moved fields are refused unless allowed.
	 */
	public function test_data_moves_are_refused(): void {
		$repo = new CollectionRepository();
		$repo->save( ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $this->group( array( $this->text( 'field_a', 'a' ) ) ), 'group_a' ) );
		$file = $this->group( array( $this->text( 'field_a', 'a', array( 'instructions' => 'Other' ) ) ) );
		$out  = ( new SchemaApplier( $repo ) )->apply( array( $file ) );
		$this->assertSame( 'updated', $out['results'][0]['action'] ); // Same type: no data moves.
		$file['fields'][0]['type'] = 'checkbox'; // Multi-valued: other storage.
		$out                       = ( new SchemaApplier( $repo ) )->apply( array( $file ) );
		$this->assertSame( 'refused', $out['results'][0]['action'] );
		$this->assertStringStartsWith( 'type_change', $out['results'][0]['reasons'][0] );
		$allowed = ( new SchemaApplier( $repo ) )->apply( array( $file ), array(), 'update', false, true );
		$this->assertSame( 'updated', $allowed['results'][0]['action'] );
	}

	/**
	 * An import that only turns Select multiple on keeps the saved value.
	 */
	public function test_multiple_change_keeps_values(): void {
		$repo   = new CollectionRepository();
		$select = array( 'type' => 'select', 'multiple' => 0, 'choices' => array( 'a' => 'A' ) ) + $this->text( 'field_t418i_sel', 't418i_sel' );
		$repo->save( $this->group( array( $select ) ) );
		$def  = ( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $select );
		$post = self::factory()->post->create();
		// The import commits, so a row of an earlier run may still be there.
		$clean = static fn(): int => nfields_db()->execute( 'DELETE FROM ' . nfields_db()->table( 'nfields_str' ) . ' WHERE field_id = ?', array( $def->id ) );
		$clean();
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_str' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, 'a' ) );
		$out = ( new SchemaApplier( $repo ) )->apply( array( $this->group( array( array( 'multiple' => 1 ) + $select ) ) ), array(), 'update', false, true );
		$this->assertSame( 'updated', $out['results'][0]['action'] );
		$after = \NFields\Plugin::fields()->byKey( $select['key'] );
		$left  = \NFields\Plugin::retype()->valueCount( $after );
		$clean();
		$this->assertTrue( $after->multi );
		$this->assertSame( $def->id, $after->id );
		$this->assertSame( 1, $left );
	}

	/**
	 * When the data step fails, the old definitions are put back, so they still match the stored values.
	 */
	public function test_failed_data_step_restores_the_definitions(): void {
		$repo  = new CollectionRepository();
		$field = $this->text( 'field_a', 'a' );
		$repo->save( ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $this->group( array( $field ) ), 'group_a' ) );
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $field );
		$before                    = $repo->all();
		$file                      = $this->group( array( $field ) );
		$file['fields'][0]['type'] = 'checkbox';
		$fail                      = static function ( string $sql ): string {
			if ( str_starts_with( ltrim( $sql ), 'DELETE' ) && str_contains( $sql, 'nfields_' ) ) {
				throw new \RuntimeException( 'Lock wait timeout' );
			}
			return $sql;
		};
		add_filter( 'query', $fail );
		try {
			( new SchemaApplier( $repo ) )->apply( array( $file ), array(), 'update', false, true );
			$this->fail( 'The failure is not swallowed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Lock wait timeout', $e->getMessage() );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( $before, $repo->all() );
		$this->assertSame( 'text', $repo->get( 'group_a' )['fields'][0]['type'] );
	}

	/**
	 * A field moved into a Series is always refused.
	 */
	public function test_moved_field_is_refused(): void {
		$repo = new CollectionRepository();
		$repo->save( ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $this->group( array( $this->text( 'field_a', 'a' ), array( 'key' => 'field_r', 'name' => 'r', 'label' => 'R', 'type' => 'repeater', 'sub_fields' => array() ) ) ), 'group_a' ) );
		$file = $this->group( array( array( 'key' => 'field_r', 'name' => 'r', 'label' => 'R', 'type' => 'repeater', 'sub_fields' => array( $this->text( 'field_a', 'a' ) ) ) ) );
		$out  = ( new SchemaApplier( $repo ) )->apply( array( $file ), array(), 'update', false, true );
		$this->assertSame( 'refused', $out['results'][0]['action'] );
		$this->assertStringStartsWith( 'field_moved', $out['results'][0]['reasons'][0] );
	}

	/**
	 * Update merges `nfields` settings per name.
	 */
	public function test_merge_nfields_settings(): void {
		$site = $this->group( array( $this->text( 'field_a', 'a', array( 'nfields' => array( 'filterable' => 1, 'slot' => 's1' ) ) ) ) );
		$file = $this->group( array( $this->text( 'field_a', 'a', array( 'nfields' => array( 'filterable' => 0 ) ) ) ) );
		$out  = SchemaApplier::merge( $file, $site );
		$this->assertSame( array( 'filterable' => 0, 'slot' => 's1' ), $out['fields'][0]['nfields'] );
	}

	/**
	 * A field key another collection owns refuses the collection.
	 */
	public function test_key_collision_is_refused(): void {
		$repo = new CollectionRepository();
		$repo->save( ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $this->group( array( $this->text( 'field_a', 'a' ) ), 'group_a' ), 'group_a' ) );
		$out = ( new SchemaApplier( $repo ) )->apply( array( $this->group( array( $this->text( 'field_a', 'a' ) ), 'group_b' ) ) );
		$this->assertSame( 'refused', $out['results'][0]['action'] );
		$this->assertStringStartsWith( 'key_collision', $out['results'][0]['reasons'][0] );
		$this->assertNull( $repo->get( 'group_b' ) );
	}

	/**
	 * Merge puts the file's order first and keeps sub fields of a Series the file leaves out.
	 */
	public function test_merge_series_sub_fields(): void {
		$site = $this->group( array( array( 'key' => 'field_r', 'name' => 'r', 'label' => 'R', 'type' => 'repeater', 'sub_fields' => array( $this->text( 'field_s1', 's1' ), $this->text( 'field_s2', 's2' ) ) ) ) );
		$file = $this->group( array( array( 'key' => 'field_r', 'name' => 'r', 'label' => 'R2', 'type' => 'repeater', 'sub_fields' => array( $this->text( 'field_s2', 's2', array( 'label' => 'S two' ) ) ) ) ) );
		$out  = SchemaApplier::merge( $file, $site );
		$this->assertSame( 'R2', $out['fields'][0]['label'] );
		$this->assertSame( array( 'field_s2', 'field_s1' ), array_column( $out['fields'][0]['sub_fields'], 'key' ) );
	}

	/**
	 * The PHP export is valid PHP that holds the collection.
	 */
	public function test_php_export(): void {
		$code = SchemaExporter::php( array( $this->group( array( $this->text( 'field_a', "it's" ) ) ) ) );
		$this->assertStringContainsString( 'acf_add_local_field_group(', $code );
		$this->assertStringContainsString( "'field_a'", $code );
		$file = wp_tempnam( 'nfields-php-export' );
		file_put_contents( $file, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		exec( 'php -l ' . escapeshellarg( $file ), $lines, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		wp_delete_file( $file );
		$this->assertSame( 0, $status, implode( "\n", $lines ) );
	}
}
