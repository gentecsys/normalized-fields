<?php
/**
 * Optional JSON sync for database-held collections (WP 4.2b2).
 *
 * @package NF
 */

use NFields\Collections\CollectionRepository;
use NFields\Collections\JsonSync;

/**
 * Files are written when the sync is on, read back when changed, and never touched when it is off.
 */
class JsonSyncTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Temporary folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Point the sync at a fresh folder.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		$this->dir = get_temp_dir() . 'nfields-json-' . wp_generate_password( 8, false );
		add_filter( 'nfields/collections/json_dir', fn() => $this->dir );
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		$files = glob( $this->dir . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $f ) {
			wp_delete_file( $f );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		$this->reset_definitions();
		delete_option( JsonSync::OPTION );
		delete_option( JsonSync::HASHES );
		remove_all_actions( 'nfields/collections/saved' );
		remove_all_actions( 'nfields/collections/deleted' );
		parent::tear_down();
	}

	/**
	 * A sync wired to the repository hooks.
	 *
	 * @return array{0:JsonSync,1:CollectionRepository}
	 */
	private function sync(): array {
		$repo = new CollectionRepository();
		$sync = new JsonSync( $repo );
		add_action( 'nfields/collections/saved', array( $sync, 'onSaved' ) );
		add_action( 'nfields/collections/deleted', array( $sync, 'onDeleted' ) );
		return array( $sync, $repo );
	}

	/**
	 * A collection.
	 *
	 * @param string $title Title.
	 * @return array<string,mixed>
	 */
	private function group( string $title = 'Events' ): array {
		return array(
			'key'      => 'group_events',
			'title'    => $title,
			'active'   => true,
			'location' => array(),
			'fields'   => array(
				array(
					'key'  => 'field_title2',
					'name' => 'venue',
					'type' => 'text',
				),
			),
		);
	}

	/**
	 * Off by default: saving writes no file.
	 */
	public function test_off_by_default_writes_nothing(): void {
		list( , $repo ) = $this->sync();
		$repo->save( $this->group() );
		$this->assertFalse( is_dir( $this->dir ) );
	}

	/**
	 * On: save writes NF JSON; delete removes it.
	 */
	public function test_save_writes_and_delete_removes_file(): void {
		update_option( JsonSync::OPTION, '1' );
		list( , $repo ) = $this->sync();
		$repo->save( $this->group() );
		$file = $this->dir . '/group_events.json';
		$this->assertFileExists( $file );
		$doc = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( JsonSync::SCHEMA_VERSION, $doc['nfields_schema_version'] );
		$this->assertSame( 'group_events', $doc['collections'][0]['key'] );
		$repo->delete( 'group_events' );
		$this->assertFileDoesNotExist( $file );
	}

	/**
	 * A file edited on disk is read back; an unchanged one is not.
	 */
	public function test_import_reads_changed_file_only(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->group() );
		$this->assertSame( array(), $sync->import()['imported'] );

		$file                           = $this->dir . '/group_events.json';
		$doc                            = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$doc['collections'][0]['title'] = 'Shows';
		file_put_contents( $file, wp_json_encode( $doc ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( array( 'group_events' ), $sync->import()['imported'] );
		$this->assertSame( 'Shows', $repo->get( 'group_events' )['title'] );
	}

	/**
	 * A new file becomes a collection, and the round trip keeps the fields.
	 */
	public function test_import_adds_new_file_and_round_trips(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		wp_mkdir_p( $this->dir );
		file_put_contents( $this->dir . '/group_new.json', wp_json_encode( JsonSync::document( array_merge( $this->group( 'New' ), array( 'key' => 'group_new' ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( array( 'group_new' ), $sync->import()['imported'] );
		$stored = $repo->get( 'group_new' );
		$this->assertSame( 'venue', $stored['fields'][0]['name'] );
		$this->assertSame( array(), $sync->import()['imported'] );
	}

	/**
	 * Bad files are reported, not stored: invalid JSON, key not matching the file name, flexible content.
	 */
	public function test_invalid_files_are_skipped(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		wp_mkdir_p( $this->dir );
		file_put_contents( $this->dir . '/group_a.json', '{not json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->dir . '/group_b.json', wp_json_encode( JsonSync::document( $this->group() ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$bad            = array(
			'key'  => 'field_x1',
			'name' => 'x',
			'type' => 'flexible_content',
		);
		$flex           = $this->group();
		$flex['key']    = 'group_c';
		$flex['fields'] = array( $bad );
		file_put_contents( $this->dir . '/group_c.json', wp_json_encode( JsonSync::document( $flex ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = $sync->import();
		$this->assertSame( array(), $result['imported'] );
		$this->assertCount( 3, $result['errors'] );
		$this->assertSame( array(), $repo->all() );
	}

	/**
	 * Importing never writes the file back, and the import hook does nothing for a visitor.
	 */
	public function test_visitor_request_imports_nothing(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		wp_mkdir_p( $this->dir );
		file_put_contents( $this->dir . '/group_new.json', wp_json_encode( JsonSync::document( array_merge( $this->group(), array( 'key' => 'group_new' ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		wp_set_current_user( 0 );
		$sync->maybeImport();
		$this->assertSame( array(), $repo->all() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$sync->maybeImport();
		$this->assertArrayHasKey( 'group_new', $repo->all() );
	}

	/**
	 * A stale file never overwrites a newer database state, and a conflict is reported.
	 */
	public function test_stale_file_does_not_overwrite_database(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->group( 'One' ) );
		$file = $this->dir . '/group_events.json';

		// The database moves on but the file write fails (simulated by dropping the save hook).
		remove_all_actions( 'nfields/collections/saved' );
		$repo->save( $this->group( 'Two' ) );
		$this->assertSame( array(), $sync->import()['imported'] );
		$this->assertSame( 'Two', $repo->get( 'group_events' )['title'] );

		// File edited while the database also changed: conflict, nothing imported.
		$doc                            = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$doc['collections'][0]['title'] = 'Three';
		file_put_contents( $file, wp_json_encode( $doc ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = $sync->import();
		$this->assertSame( array(), $result['imported'] );
		$this->assertSame( array( 'group_events.json' ), $result['errors'] );
		$this->assertSame( 'Two', $repo->get( 'group_events' )['title'] );
	}

	/**
	 * Importing rewrites the file in sanitised form and fires no save action.
	 */
	public function test_import_does_not_loop_and_normalises_file(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync ) = $this->sync();
		$fired        = 0;
		add_action(
			'nfields/collections/saved',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		wp_mkdir_p( $this->dir );
		file_put_contents( $this->dir . '/group_new.json', wp_json_encode( JsonSync::document( array_merge( $this->group(), array( 'key' => 'group_new' ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( array( 'group_new' ), $sync->import()['imported'] );
		$this->assertSame( 0, $fired );
		$this->assertSame( array(), $sync->import()['imported'] ); // Without an export in between.
	}

	/**
	 * No folder yet: import does nothing and raises no warning.
	 */
	public function test_import_without_folder_is_empty(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync ) = $this->sync();
		$this->assertSame(
			array(
				'imported' => array(),
				'errors'   => array(),
				'pending'  => array(),
			),
			$sync->import()
		);
	}

	/**
	 * A never-synced file for an existing, different collection is a conflict.
	 */
	public function test_unsynced_file_for_existing_collection_is_conflict(): void {
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->group( 'Db' ) ); // Sync off: no file, no hash.
		update_option( JsonSync::OPTION, '1' );
		wp_mkdir_p( $this->dir );
		file_put_contents( $this->dir . '/group_events.json', wp_json_encode( JsonSync::document( $this->group( 'File' ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = $sync->import();
		$this->assertSame( array( 'group_events.json' ), $result['errors'] );
		$this->assertSame( 'Db', $repo->get( 'group_events' )['title'] );
	}

	/**
	 * A collection with one number field.
	 *
	 * @return array<string,mixed>
	 */
	private function priced(): array {
		$group           = $this->group( 'Prices' );
		$group['key']    = 'group_prices';
		$group['fields'] = array(
			array(
				'key'  => 'field_syncprice',
				'name' => 'price',
				'type' => 'number',
			),
		);
		return $group;
	}

	/**
	 * Edit a collection's file on disk.
	 *
	 * @param string              $key   Collection key.
	 * @param array<string,mixed> $patch Top-level or first-field changes.
	 */
	private function edit_file( string $key, array $patch ): void {
		$file                               = $this->dir . '/' . $key . '.json';
		$doc                                = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$doc['collections'][0]['fields'][0] = array_merge( $doc['collections'][0]['fields'][0], $patch );
		file_put_contents( $file, wp_json_encode( $doc ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * A file whose field key belongs to another collection is held, never imported.
	 */
	public function test_import_holds_a_file_with_a_key_used_elsewhere(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->group() );
		wp_mkdir_p( $this->dir );
		$other        = $this->group( 'Other' );
		$other['key'] = 'group_other';
		file_put_contents( $this->dir . '/group_other.json', wp_json_encode( JsonSync::document( $other ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$res = $sync->import();
		$this->assertSame( array( 'group_other' ), $res['pending'] );
		$this->assertSame( array(), $res['imported'] );
		$this->assertNull( $repo->get( 'group_other' ) );
		$this->assertSame( 'key', $sync->pending()['group_other']['reason'] );
		$this->assertFalse( $sync->resolve( 'group_other', true ), 'A taken key cannot be accepted.' );
		$this->assertTrue( $sync->resolve( 'group_other', false ) );
		$this->assertSame( array(), $sync->pending() );
		$this->assertFileDoesNotExist( $this->dir . '/group_other.json' );
	}

	/**
	 * A type change over saved values waits for confirmation; accepting clears them, discarding keeps them.
	 */
	public function test_type_change_over_values_is_held_until_confirmed(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->priced() );
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $this->priced()['fields'][0] );
		$def  = \NFields\Plugin::fields()->byKey( 'field_syncprice' );
		$post = self::factory()->post->create();
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '3' ) );

		$this->edit_file( 'group_prices', array( 'type' => 'text' ) );
		$res = $sync->import();
		$this->assertSame( array( 'group_prices' ), $res['pending'] );
		$this->assertSame( 'number', $repo->get( 'group_prices' )['fields'][0]['type'] );
		$held = $sync->pending()['group_prices'];
		$this->assertSame( 'type', $held['reason'] );
		$this->assertSame( 1, $held['fields'][0]['values'] );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $def ), 'Values are still there.' );
		$this->assertSame( array( 'group_prices' ), $sync->import()['pending'], 'Held again on the next read.' );

		$this->assertTrue( $sync->resolve( 'group_prices', true ) );
		$this->assertSame( 'text', $repo->get( 'group_prices' )['fields'][0]['type'] );
		$this->assertSame( \NFields\Storage\DataTable::Str, \NFields\Plugin::fields()->byKey( 'field_syncprice' )->table );
		$this->assertSame( 0, (int) nfields_db()->select( 'SELECT COUNT(*) AS n FROM ' . nfields_db()->table( 'nfields_dec' ) . ' WHERE field_id = ?', array( $def->id ) )[0]['n'] );
		$this->assertSame( array(), $sync->pending() );
	}

	/**
	 * Discarding a held type change rewrites the file from the database and keeps the values.
	 */
	public function test_discard_restores_the_file(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->priced() );
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $this->priced()['fields'][0] );
		$def  = \NFields\Plugin::fields()->byKey( 'field_syncprice' );
		$post = self::factory()->post->create();
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '3' ) );
		$this->edit_file( 'group_prices', array( 'type' => 'text' ) );
		$sync->import();
		$this->assertTrue( $sync->resolve( 'group_prices', false ) );
		$this->assertSame( array(), $sync->import()['pending'] );
		$this->assertSame( 'number', $repo->get( 'group_prices' )['fields'][0]['type'] );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $def ) );
	}

	/**
	 * A type change over a field with no values is applied straight away.
	 */
	public function test_type_change_without_values_imports(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->priced() );
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $this->priced()['fields'][0] );
		$this->edit_file( 'group_prices', array( 'type' => 'text' ) );
		$this->assertSame( array( 'group_prices' ), $sync->import()['imported'] );
		$this->assertSame( \NFields\Storage\DataTable::Str, \NFields\Plugin::fields()->byKey( 'field_syncprice' )->table );
	}

	/**
	 * When the database refuses the save, neither an import nor an accepted file clears values, and the file stays held.
	 */
	public function test_failed_save_keeps_values_and_file(): void {
		update_option( JsonSync::OPTION, '1' );
		list( $sync, $repo ) = $this->sync();
		$repo->save( $this->priced() );
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $this->priced()['fields'][0] );
		$def    = \NFields\Plugin::fields()->byKey( 'field_syncprice' );
		$failed = new class( nfields_db() ) extends \NFields\Definitions\DefinitionStore {
			/**
			 * Refuse every write.
			 *
			 * @param \NFields\Definitions\DefinitionKind $kind      Kind.
			 * @param string                              $key       Key.
			 * @param array<mixed>                        $settings  Settings.
			 * @param bool                                $active    Active.
			 * @param int|null                            $updated_by User id.
			 * @return bool
			 */
			public function put( \NFields\Definitions\DefinitionKind $kind, string $key, array $settings, bool $active = true, ?int $updated_by = null ): bool {
				unset( $kind, $key, $settings, $active, $updated_by );
				return false;
			}
		};

		$this->edit_file( 'group_prices', array( 'type' => 'text' ) );
		$file = (string) file_get_contents( $this->dir . '/group_prices.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		\NFields\Definitions\DefinitionReader::useStore( $failed );
		$res = $sync->import();
		$this->assertSame( array(), $res['imported'] );
		$this->assertSame( array( 'group_prices.json' ), $res['errors'] );
		$this->assertStringEqualsFile( $this->dir . '/group_prices.json', $file );
		$this->assertSame( $def->table, \NFields\Plugin::fields()->byKey( 'field_syncprice' )->table );

		\NFields\Definitions\DefinitionReader::useStore( null );
		$post = self::factory()->post->create();
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '3' ) );
		$this->assertSame( array( 'group_prices' ), $sync->import()['pending'] );
		\NFields\Definitions\DefinitionReader::useStore( $failed );
		$this->assertFalse( $sync->resolve( 'group_prices', true ) );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $def ) );
		$this->assertArrayHasKey( 'group_prices', $sync->pending() );
		\NFields\Definitions\DefinitionReader::useStore( null );
	}

	/**
	 * The notice says what is lost: every value for a type change, all but the first for a field that stops allowing several.
	 */
	public function test_notice_tells_a_type_change_from_a_single_value_change(): void {
		update_option( JsonSync::OPTION, '1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$held = static fn( bool ...$flags ): array => array(
			'group_x' => array(
				'reason' => 'type',
				'hash'   => 'x',
				'fields' => array_map(
					static fn( bool $flag ): array => array(
						'key'    => 'field_x',
						'label'  => $flag ? 'Colours' : 'Price',
						'values' => 2,
						'flag'   => $flag,
					),
					$flags
				),
			),
		);
		$html = function ( array $pending ): string {
			update_option( JsonSync::PENDING, $pending );
			return get_echo( array( $this->sync()[0], 'notice' ) );
		};
		$flag = $html( $held( true ) );
		$this->assertStringContainsString( 'keeps only the first of each list: Colours (2 saved values)', $flag );
		$this->assertStringContainsString( 'keep the first values', $flag );
		$this->assertStringNotContainsString( 'remove the values', $flag );
		$both = $html( $held( true, false ) );
		$this->assertStringContainsString( 'which removes them: Price (2 saved values)', $both );
		$this->assertStringContainsString( 'keeps only the first of each list: Colours', $both );
		$this->assertStringContainsString( 'remove the values', $both );
		delete_option( JsonSync::PENDING );
	}
}
