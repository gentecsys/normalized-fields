<?php
/**
 * Plugin service wiring.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields;

defined( 'ABSPATH' ) || exit;

/**
 * Wires services. Later WPs add their services to services() and each registers its own hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Boot NF once.
	 *
	 * @return Plugin
	 */
	public static function boot(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			add_action( 'plugins_loaded', array( self::$instance, 'register' ) );
		}
		return self::$instance;
	}

	/**
	 * Backend adapter (ADR-0009), created on first use.
	 *
	 * @var Backend\BackendInterface|null
	 */
	private static ?Backend\BackendInterface $db = null;

	/**
	 * The backend adapter behind nfields_db().
	 *
	 * @return Backend\BackendInterface
	 */
	public static function db(): Backend\BackendInterface {
		return self::$db ??= Backend\BackendFactory::create();
	}

	/**
	 * Field map, created on first use.
	 *
	 * @var Storage\FieldMap|null
	 */
	private static ?Storage\FieldMap $fieldMap = null;

	/**
	 * Field type changes: new storage, old values cleared (large fields by the field_purge job).
	 *
	 * @return Storage\FieldRetype
	 */
	public static function retype(): Storage\FieldRetype {
		return new Storage\FieldRetype(
			self::db(),
			self::fields(),
			static function ( array $ids ): void {
				self::jobs()->start( 'field_purge', array( 'ids' => $ids ) );
			}
		);
	}

	/**
	 * Row sorter, created on first use.
	 *
	 * @var Storage\RowSorter|null
	 */
	private static ?Storage\RowSorter $sorter = null;

	/**
	 * Block Bindings attribute registry.
	 *
	 * @var Bindings\Registry|null
	 */
	private static ?Bindings\Registry $bindings = null;

	/**
	 * Block Bindings attribute registry.
	 *
	 * @return Bindings\Registry
	 */
	public static function bindings(): Bindings\Registry {
		return self::$bindings ??= new Bindings\Registry();
	}

	/**
	 * Series row sorter and its registered custom sorters.
	 *
	 * @return Storage\RowSorter
	 */
	public static function sorter(): Storage\RowSorter {
		return self::$sorter ??= new Storage\RowSorter(
			null,
			static function ( string $key ): ?Storage\RowSortRule {
				$field = self::registeredField( $key );
				return is_array( $field ) && is_array( $field['nfields_sort'] ?? null ) ? Storage\RowSortRule::fromArray( $field['nfields_sort'] ) : null;
			}
		);
	}

	/**
	 * Store, created on first use.
	 *
	 * @var Storage\Store|null
	 */
	private static ?Storage\Store $store = null;

	/**
	 * The field map.
	 *
	 * @return Storage\FieldMap
	 */
	public static function fields(): Storage\FieldMap {
		return self::$fieldMap ??= new Storage\FieldMap( self::db() );
	}

	/**
	 * The typed-table store.
	 *
	 * @return Storage\Store
	 */
	public static function store(): Storage\Store {
		return self::$store ??= new Storage\Store( self::db(), self::fields(), self::sorter() );
	}

	/**
	 * Query context, created on first use.
	 *
	 * @var Query\QueryContext|null
	 */
	private static ?Query\QueryContext $queryContext = null;

	/**
	 * The query context behind nfields_query().
	 *
	 * @return Query\QueryContext
	 */
	public static function queryContext(): Query\QueryContext {
		if ( null === self::$queryContext ) {
			$pivot              = new Pivot\Pivot( self::db(), self::fields(), self::store() );
			self::$queryContext = new Query\QueryContext( self::db(), $pivot, $pivot->dictionary() );
		}
		return self::$queryContext;
	}

	/**
	 * ACF bridge, created on first use.
	 *
	 * @var Acf\Bridge|null
	 */
	private static ?Acf\Bridge $bridge = null;

	/**
	 * The ACF bridge (the instance whose hooks are registered).
	 *
	 * @return Acf\Bridge
	 */
	public static function bridge(): Acf\Bridge {
		return self::$bridge ??= new Acf\Bridge( self::store(), self::fields() );
	}

	/**
	 * Job runner, created on first use.
	 *
	 * @var Core\Jobs\JobRunner|null
	 */
	private static ?Core\Jobs\JobRunner $jobs = null;

	/**
	 * The translation adapter (Polylang, WPML).
	 *
	 * @return Compat\TranslationAdapter
	 */
	public static function translationAdapter(): Compat\TranslationAdapter {
		return new Compat\TranslationAdapter(
			self::store(),
			self::fields(),
			static function ( int $post_id ): array {
				$out = array();
				foreach ( self::localRegistry()->groups(
					array(
						'post'      => $post_id,
						'post_type' => (string) get_post_type( $post_id ),
					)
				) as $group ) {
					if ( isset( $group['active'] ) && ! $group['active'] ) {
						continue;
					}
					foreach ( self::localRegistry()->fields( (string) $group['key'] ) as $field ) {
						$out[] = $field;
					}
				}
				return $out;
			}
		);
	}

	/**
	 * The postmeta mirror (Layer 4).
	 *
	 * @var Compat\PostmetaMirror|null
	 */
	private static ?Compat\PostmetaMirror $mirror = null;

	/**
	 * The postmeta mirror.
	 *
	 * @return Compat\PostmetaMirror
	 */
	public static function mirror(): Compat\PostmetaMirror {
		return self::$mirror ??= new Compat\PostmetaMirror(
			self::store(),
			self::fields(),
			static fn( string $key ): array|false => self::reader()->definition( $key ),
			null,
			static fn( array $args ): string => self::jobs()->start( 'mirror_drift', $args )
		);
	}

	/**
	 * Tells WordPress and other plugins about changed values.
	 *
	 * @var Loading\ChangeSignal|null
	 */
	private static ?Loading\ChangeSignal $change_signal = null;

	/**
	 * Tells WordPress and other plugins about changed values.
	 *
	 * @return Loading\ChangeSignal
	 */
	public static function changeSignal(): Loading\ChangeSignal {
		return self::$change_signal ??= new Loading\ChangeSignal( self::db() );
	}

	/**
	 * Pivot sync, shared so adapters can hold and release it.
	 *
	 * @var Pivot\PivotSync|null
	 */
	private static ?Pivot\PivotSync $pivot_sync = null;

	/**
	 * The pivot sync service.
	 *
	 * @return Pivot\PivotSync
	 */
	public static function pivotSync(): Pivot\PivotSync {
		return self::$pivot_sync ??= new Pivot\PivotSync( new Pivot\Pivot( self::db(), self::fields(), self::store() ) );
	}

	/**
	 * Source and target backends of a backend copy, or null when PostgreSQL is not configured.
	 *
	 * @param string $direction from-mysql or to-mysql.
	 * @return array{0:Backend\BackendInterface,1:Backend\BackendInterface}|null
	 */
	public static function copyBackends( string $direction ): ?array {
		if ( ! Backend\BackendFactory::isPgsql() ) {
			return null;
		}
		$mysql = new Backend\MysqlBackend();
		$pgsql = Backend\BackendFactory::create();
		return Migration\Backend\BackendCopyJob::TO_MYSQL === $direction ? array( $pgsql, $mysql ) : array( $mysql, $pgsql );
	}

	/**
	 * The AI bulk fill job, which needs the object form and so exists only in standalone mode.
	 *
	 * @return Ai\BulkFillJob[]
	 */
	private static function aiBulkJobs(): array {
		if ( ! self::standalone() ) {
			return array();
		}
		$settings = new Ai\AiSettings();
		$guard    = new Ai\FieldGuard( $settings );
		return array( new Ai\BulkFillJob( self::aiFill(), self::aiBulkSource(), $guard ) );
	}

	/**
	 * Posts, values and writes for the AI bulk fill.
	 *
	 * @return Ai\BulkFillSource
	 */
	public static function aiBulkSource(): Ai\BulkFillSource {
		return new Ai\WpBulkFillSource( new Rest\AdminObjectFormController( self::localRegistry(), new Rest\Headers() ) );
	}

	/**
	 * Bulk AI fill entry points: dry run, start, pause, resume and undo.
	 *
	 * @return Ai\BulkFill
	 */
	public static function aiBulk(): Ai\BulkFill {
		$settings = new Ai\AiSettings();
		return new Ai\BulkFill( self::aiFill(), self::aiBulkSource(), $settings, new Ai\FieldGuard( $settings ), self::jobs() );
	}

	/**
	 * The background job runner.
	 *
	 * @return Core\Jobs\JobRunner
	 */
	public static function jobs(): Core\Jobs\JobRunner {
		return self::$jobs ??= new Core\Jobs\JobRunner(
			array(
				new Core\Jobs\PivotRebuildJob( new Pivot\Pivot( self::db(), self::fields(), self::store() ) ),
				new Core\Jobs\CountCacheCleanupJob( self::db() ),
				new Outbox\ReconcileJob( self::db(), self::store(), new Pivot\Pivot( self::db(), self::fields(), self::store() ), new Storage\Archive( self::db(), self::fields(), self::store() ), new Outbox\OutboxStore() ),
				new Compat\MirrorDriftJob( self::mirror() ),
				new Core\Jobs\FieldPurgeJob( self::retype() ),
				new PostTypes\PostTypePostsJob(),
				...self::aiBulkJobs(),
				self::countRecomputeJob(),
				new Migration\PostPortJob( new Migration\AcfSource(), new Migration\AcfCopier( self::bridge() ) ),
				new Migration\ObjectPortJob( new Migration\AcfSource(), new Migration\AcfCopier( self::bridge() ) ),
				new Migration\Backend\BackendCopyJob( \Closure::fromCallable( array( self::class, 'copyBackends' ) ), new Migration\Backend\CopyGuard( new Outbox\OutboxStore() ) ),
				new Migration\PortVerifyJob( new Migration\AcfSource(), new Migration\PortVerifier( self::store(), self::fields(), null, null, self::sorter() ) ),
				new Migration\GroupPortJob( Migration\GroupPortJob::PORT, new Migration\AcfSource(), new Migration\AcfCopier( self::bridge() ), new Migration\PortVerifier( self::store(), self::fields(), null, null, self::sorter() ) ),
				new Migration\GroupPortJob( Migration\GroupPortJob::VERIFY, new Migration\AcfSource(), new Migration\AcfCopier( self::bridge() ), new Migration\PortVerifier( self::store(), self::fields(), null, null, self::sorter() ) ),
			)
		);
	}

	/**
	 * Count recompute job, shared by the runner and the scheduler service.
	 *
	 * @var Core\Jobs\CountRecomputeJob|null
	 */
	private static ?Core\Jobs\CountRecomputeJob $countRecompute = null;

	/**
	 * The count recompute job.
	 *
	 * @return Core\Jobs\CountRecomputeJob
	 */
	public static function countRecomputeJob(): Core\Jobs\CountRecomputeJob {
		return self::$countRecompute ??= new Core\Jobs\CountRecomputeJob( self::db(), static fn(): Query\QueryContext => self::queryContext() );
	}

	/**
	 * Field loader, created on first use.
	 *
	 * @var Loading\FieldLoader|null
	 */
	private static ?Loading\FieldLoader $loader = null;

	/**
	 * The lazy per-field loader.
	 *
	 * @return Loading\FieldLoader
	 */
	public static function loader(): Loading\FieldLoader {
		return self::$loader ??= new Loading\FieldLoader( self::store(), self::registry(), new Loading\Primer(), new Loading\Detector() );
	}

	/**
	 * Eager loader.
	 *
	 * @var Loading\With|null
	 */
	private static ?Loading\With $with = null;

	/**
	 * Eager loader (`nfields_with`).
	 *
	 * @return Loading\With
	 */
	public static function with(): Loading\With {
		return self::$with ??= new Loading\With( self::loader(), new Loading\Primer(), self::registry() );
	}

	/**
	 * Result-set registry, created on first use.
	 *
	 * @var Loading\ResultSetRegistry|null
	 */
	private static ?Loading\ResultSetRegistry $registry = null;

	/**
	 * The request-level result-set registry.
	 *
	 * @return Loading\ResultSetRegistry
	 */
	public static function registry(): Loading\ResultSetRegistry {
		return self::$registry ??= new Loading\ResultSetRegistry();
	}

	/**
	 * Local ACF registry.
	 *
	 * @var Acf\LocalRegistry|null
	 */
	private static ?Acf\LocalRegistry $local_registry = null;

	/**
	 * The AI fill service.
	 *
	 * @return Ai\FillService
	 */
	public static function aiFill(): Ai\FillService {
		$settings = new Ai\AiSettings();
		$guard    = new Ai\FieldGuard( $settings );
		return new Ai\FillService( new Ai\AiService( $settings, $guard, new Ai\SchemaBuilder(), new Ai\ResponseValidator(), new Ai\CallLog(), new Ai\CoreModel() ), $guard );
	}

	/**
	 * The shared local field group registry.
	 *
	 * @return Acf\LocalRegistry
	 */
	public static function localRegistry(): Acf\LocalRegistry {
		return self::$local_registry ??= new Acf\LocalRegistry();
	}

	/**
	 * Options page definitions.
	 *
	 * @var Admin\OptionsPageRegistry|null
	 */
	private static ?Admin\OptionsPageRegistry $optionsPages = null;

	/**
	 * Options page definitions: stored pages and pages added in code.
	 *
	 * @return Admin\OptionsPageRegistry
	 */
	public static function optionsPageRegistry(): Admin\OptionsPageRegistry {
		return self::$optionsPages ??= new Admin\OptionsPageRegistry();
	}

	/**
	 * Site mode and field ownership.
	 *
	 * @var Core\Ownership|null
	 */
	private static ?Core\Ownership $ownership = null;

	/**
	 * Field ownership service: the stored site mode and per-collection stages.
	 *
	 * @return Core\Ownership
	 */
	public static function ownership(): Core\Ownership {
		return self::$ownership ??= new Core\Ownership(
			static function ( string $key ): string {
				// Walk up the parent chain to the collection (group) key.
				$i = 0;
				while ( $i++ < 10 && '' !== $key && ! str_starts_with( $key, 'group_' ) ) {
					$field  = self::registeredField( $key );
					$parent = is_array( $field ) ? ( $field['parent'] ?? '' ) : '';
					// Database fields carry the parent's post ID; its post_name is the key.
					$key = is_int( $parent ) || ( is_string( $parent ) && ctype_digit( $parent ) ) ? (string) get_post_field( 'post_name', (int) $parent ) : (string) $parent;
				}
				return str_starts_with( $key, 'group_' ) ? $key : '';
			}
		);
	}

	/**
	 * ACF read API.
	 *
	 * @var Acf\Reader|null
	 */
	private static ?Acf\Reader $reader = null;

	/**
	 * The ACF template read API (`get_field()` and its family) used when ACF is not loaded.
	 *
	 * @return Acf\Reader
	 */
	public static function reader(): Acf\Reader {
		return self::$reader ??= new Acf\Reader( self::store(), self::loader(), self::names() );
	}

	/**
	 * Top-level field lookup shared by the ACF read and write APIs.
	 *
	 * @var Acf\FieldNames|null
	 */
	private static ?Acf\FieldNames $names = null;

	/**
	 * The field name and key lookup.
	 *
	 * @return Acf\FieldNames
	 */
	public static function names(): Acf\FieldNames {
		return self::$names ??= new Acf\FieldNames(
			self::db(),
			self::fields(),
			null,
			// Options are one object with ID 0.
			static fn( Storage\ObjectType $type, int $id, array $row ): bool => ( $id > 0 || Storage\ObjectType::Option === $type ) && isset( ( Storage\ObjectType::Post === $type ? self::loader()->present( $id ) : self::store()->topLevelWithValues( $type, $id ) )[ (int) $row['field_id'] ] )
		);
	}

	/**
	 * The ACF write API.
	 *
	 * @var Acf\Writer|null
	 */
	private static ?Acf\Writer $writer = null;

	/**
	 * The ACF template write API (`update_field()` and its family) used when ACF is not loaded.
	 *
	 * @return Acf\Writer
	 */
	public static function writer(): Acf\Writer {
		return self::$writer ??= new Acf\Writer( self::store(), self::reader(), self::names(), self::loop(), self::standalone() ? new Acf\FieldRegistrar( self::fields() ) : null );
	}

	/**
	 * The Series loop state.
	 *
	 * @var Acf\Loop|null
	 */
	private static ?Acf\Loop $loop = null;

	/**
	 * Whether ACF is absent, decided once before the `ACF` shim class is declared.
	 *
	 * @var bool|null
	 */
	private static ?bool $standalone = null;

	/**
	 * Settings, created on first use.
	 *
	 * @var Acf\Settings|null
	 */
	private static ?Acf\Settings $settings = null;

	/**
	 * Field type registry, created on first use.
	 *
	 * @var Acf\FieldTypes|null
	 */
	private static ?Acf\FieldTypes $fieldTypes = null;

	/**
	 * Raw meta helpers, created on first use.
	 *
	 * @var Acf\Metadata|null
	 */
	private static ?Acf\Metadata $metadata = null;

	/**
	 * True when ACF is not loaded and NF serves the ACF API itself (an `ACF` class that is NF's own shim counts as absent).
	 *
	 * @return bool
	 */
	public static function standalone(): bool {
		return self::$standalone ??= ! defined( 'ACF_VERSION' ) && ( ! class_exists( 'ACF', false ) || defined( 'ACF::NFIELDS_SHIM' ) );
	}

	/**
	 * Data of the ACF block being rendered.
	 *
	 * @var Acf\BlockData|null
	 */
	private static ?Acf\BlockData $blockData = null;

	/**
	 * ACF block types.
	 *
	 * @var Acf\Blocks|null
	 */
	private static ?Acf\Blocks $blocks = null;

	/**
	 * Data of the ACF block being rendered.
	 *
	 * @return Acf\BlockData
	 */
	public static function blockData(): Acf\BlockData {
		return self::$blockData ??= new Acf\BlockData( self::reader() );
	}

	/**
	 * ACF block types (`acf_register_block_type()`).
	 *
	 * @return Acf\Blocks
	 */
	public static function blocks(): Acf\Blocks {
		return self::$blocks ??= new Acf\Blocks( self::blockData() );
	}

	/**
	 * Front-end ACF form.
	 *
	 * @var Acf\Form|null
	 */
	private static ?Acf\Form $form = null;

	/**
	 * Front-end ACF form (`acf_form()`).
	 *
	 * @return Acf\Form
	 */
	public static function form(): Acf\Form {
		return self::$form ??= new Acf\Form( self::localRegistry() );
	}

	/**
	 * ACF settings store.
	 *
	 * @return Acf\Settings
	 */
	public static function settings(): Acf\Settings {
		return self::$settings ??= new Acf\Settings();
	}

	/**
	 * ACF field type registry.
	 *
	 * @return Acf\FieldTypes
	 */
	public static function fieldTypes(): Acf\FieldTypes {
		return self::$fieldTypes ??= new Acf\FieldTypes();
	}

	/**
	 * A field as it was registered, without the `acf/load_field` callbacks NF runs for templates and forms (ACF, when
	 * active, always runs its own).
	 *
	 * @param string $key Field key or name.
	 * @return array<string,mixed>|false
	 */
	public static function registeredField( string $key ): array|false {
		if ( self::standalone() || ! function_exists( 'acf_get_field' ) ) {
			return self::localRegistry()->field( $key );
		}
		$field = acf_get_field( $key );
		return is_array( $field ) ? $field : false;
	}

	/**
	 * Top-level fields of a collection as they were registered (see registeredField()).
	 *
	 * @param array<string,mixed>|string $group Collection or its key.
	 * @return array<int,mixed>
	 */
	public static function registeredFields( array|string $group ): array {
		if ( self::standalone() || ! function_exists( 'acf_get_fields' ) ) {
			return self::localRegistry()->fields( is_array( $group ) ? (string) ( $group['key'] ?? '' ) : $group );
		}
		return (array) acf_get_fields( $group );
	}

	/**
	 * Raw meta helpers.
	 *
	 * @return Acf\Metadata
	 */
	public static function metadata(): Acf\Metadata {
		return self::$metadata ??= new Acf\Metadata( self::settings() );
	}

	/**
	 * The ACF Series loop (`have_rows()` and friends) used when ACF is not loaded.
	 *
	 * @return Acf\Loop
	 */
	public static function loop(): Acf\Loop {
		return self::$loop ??= new Acf\Loop( self::reader(), self::settings() );
	}

	/**
	 * ACF's field groups with their field count and where each is defined, for the admin list while ACF is active.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function acfFieldGroups(): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) acf_get_field_groups() as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$local                        = (string) ( $group['local'] ?? '' );
			$group['nfields_source']      = '' !== $local ? $local : ( ! empty( $group['ID'] ) ? 'database' : 'code' );
			$group['nfields_field_count'] = count( (array) acf_get_fields( $group ) );
			$out[]                        = $group;
		}
		return $out;
	}

	/**
	 * Content package exporter over the NF store (WP 4.6d).
	 *
	 * @param string[] $only Collection keys whose fields are exported; every collection when empty.
	 * @return Migration\ContentExporter
	 */
	public static function contentExporter( array $only = array() ): Migration\ContentExporter {
		return new Migration\ContentExporter( self::store(), static fn(): array => self::topLevelFields( $only ), Migration\ContentObjects::list( ... ) );
	}

	/**
	 * Definitions inside a content package (WP 5.10a): post types, taxonomies and options pages as `definitions.json`.
	 *
	 * @return Migration\DefinitionsPackage
	 */
	public static function definitionsPackage(): Migration\DefinitionsPackage {
		$bundle = static fn(): Definitions\Bundle => new Definitions\Bundle( new PostTypes\PostTypeRegistry(), new Taxonomies\TaxonomyRegistry(), self::optionsPageRegistry() );
		return new Migration\DefinitionsPackage(
			static fn(): array => $bundle()->export(),
			static fn( array $data ) => $bundle()->preview( $data ),
			static fn( array $data, array $choices ) => $bundle()->apply( $data, $choices )
		);
	}

	/**
	 * Collections inside a content package (WP 5.10b1).
	 *
	 * @return Migration\SchemaPackage
	 */
	public static function schemaPackage(): Migration\SchemaPackage {
		return new Migration\SchemaPackage(
			static fn( array $collections, bool $dryRun ) => ( new SchemaIO\SchemaApplier( new Collections\CollectionRepository(), new SchemaIO\StoredValueCounter( nfields_db(), self::fields() ) ) )
				->apply( $collections, array(), 'update', $dryRun ),
			// The registry was filled when the request started: add the new and changed collections so their values
			// are matched in the same import. A dry run adds the package's copy, in memory only; a real one the stored
			// copy, then registers the fields in storage now (LocalSync would otherwise do it on the next request).
			// Only WP-CLI and the capability-checked Tools REST route import packages, so the caller is trusted.
			static function ( array $collections, bool $dryRun ): void {
				$stored = $dryRun ? array() : ( new Collections\CollectionRepository() )->all();
				foreach ( $collections as $group ) {
					$group = $stored[ (string) ( $group['key'] ?? '' ) ] ?? $group;
					if ( ! array_key_exists( 'active', $group ) || ! empty( $group['active'] ) ) {
						self::localRegistry()->addGroup( $group );
					}
				}
				if ( ! $dryRun ) {
					( new Pivot\LocalSync( self::localRegistry() ) )->maybeSync( true );
				}
			}
		);
	}

	/**
	 * Content package importer over the NF store (WP 4.6e).
	 *
	 * @return Migration\ContentImporter
	 */
	public static function contentImporter(): Migration\ContentImporter {
		return new Migration\ContentImporter( self::store(), static fn(): array => self::topLevelFields(), Migration\ContentResolver::find( ... ) );
	}

	/**
	 * Top-level fields of every collection, with `sub_fields` filled in (ACF when it is active, else NF's registry).
	 *
	 * @param string[] $only Collection keys to keep; every collection when empty.
	 * @return array<int,array<string,mixed>>
	 */
	private static function topLevelFields( array $only = array() ): array {
		$out = array();
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			foreach ( (array) acf_get_field_groups() as $group ) {
				if ( array() !== $only && ! in_array( (string) ( $group['key'] ?? '' ), $only, true ) ) {
					continue;
				}
				foreach ( self::registeredFields( $group ) as $field ) {
					$out[] = $field;
				}
			}
			return $out;
		}
		$registry = self::localRegistry();
		foreach ( $registry->groups() as $group ) {
			if ( array() !== $only && ! in_array( (string) $group['key'], $only, true ) ) {
				continue;
			}
			foreach ( $registry->fields( (string) $group['key'] ) as $field ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	/**
	 * Services to register. Each exposes a register() method that adds its hooks.
	 *
	 * @return object[]
	 */
	private function services(): array {
		$services = array( new Install\Upgrader(), new Install\UpgradedFollowUp(), new Core\ModeNotice(), new Definitions\DefinitionsNotice(), new Admin\AdminPage( static fn(): bool => self::standalone(), self::localRegistry() ), self::jobs(), self::bridge(), new Storage\Lifecycle( self::db(), self::fields(), self::store() ), new Pivot\SlotSync(), self::pivotSync(), new Pivot\LocalSync( self::localRegistry() ), new Query\CountRecompute( self::jobs(), self::countRecomputeJob() ), new Loading\QueryWatcher( self::registry() ), self::changeSignal(), new Loading\MenuItems( self::store() ), self::loader(), self::with(), self::bindings() );
		if ( Backend\BackendFactory::isPgsql() ) {
			$services[] = new Outbox\OutboxNotice();
			$services[] = new Outbox\OutboxCron();
			$services[] = new Outbox\ReconcileCron( static fn( array $args ): string => self::jobs()->start( 'pgsql_reconcile', $args ) );
		}
		if ( self::standalone() ) {
			$services[] = self::fieldTypes();
			$services[] = new Acf\Shortcode( self::reader(), self::settings(), self::fieldTypes() );
			$services[] = self::localRegistry();
			$services[] = new Acf\Formatters();
			$services[] = new Acf\CommentFields( self::form() );
			$services[] = new Acf\RegisterFields( self::form() );
			$services[] = self::blockData();
			$services[] = self::blocks();
			$services[] = new Rest\BlockEditor( self::blocks(), self::localRegistry(), new Rest\Headers() );
			$services[] = new Acf\ComplexFormatters();
			$services[] = new Acf\TaxonomyTerms();
			$services[] = new Acf\FieldDescriber( self::localRegistry(), new Loading\Primer(), self::registry() );
			$services[] = self::reader();
			$services[] = new Timber\Registrar();
			$services[] = new Rest\CacheHealth();
			$exposure   = new Rest\Exposure();
			$objects    = new Rest\ObjectFieldsController( self::localRegistry(), $exposure, new Rest\Headers() );
			$services[] = new Bindings\Source( $objects, $exposure );
			$services[] = new Rest\Server(
				new Rest\CollectionsController( self::localRegistry(), $exposure ),
				$objects,
				new Rest\QueryController( self::localRegistry(), $exposure, new Rest\Headers(), null, null, null, null, null, Rest\LoadControl::fromEnvironment() )
			);
			$services[] = new Abilities\Registrar( new Rest\CollectionsController( self::localRegistry(), $exposure ), new Rest\AdminHealthController() );
		}
		if ( self::standalone() ) {
			$json_sync  = new Collections\JsonSync( new Collections\CollectionRepository() );
			$services[] = $json_sync;
			$services[] = new Admin\OptionsPagesJsonSync( self::optionsPageRegistry(), $json_sync );
			$services[] = new Collections\OptionsPageRules( new Collections\CollectionRepository() );
		}
		if ( self::standalone() ) {
			$history     = new Admin\OptionsHistory( new Core\PluginSettings() );
			$services[]  = $history;
			$object_form = new Rest\AdminObjectFormController( self::localRegistry(), new Rest\Headers(), null, null, $history );
			$services[]  = $object_form;
			$services[]  = new Rest\AdminAiFillController( $object_form, self::aiFill() );
			$services[]  = new Rest\AdminAiBulkController( self::aiBulk(), self::aiBulkSource(), new Ai\FieldGuard( new Ai\AiSettings() ), self::jobs() );
			$services[]  = new Admin\EditFormBox( self::localRegistry() );
			$services[]  = new Admin\ObjectFormScreens( self::localRegistry(), $object_form );
			$services[]  = new Admin\OptionsPages( self::localRegistry() );
			$services[]  = new Admin\PersonalData( $object_form, new Admin\HistoryText( new Core\PluginSettings() ) );
		}
		$adapters   = new Compat\AdapterRegistry(
			array(
				new Compat\SeoAnalysisAdapter(),
				self::translationAdapter(),
				new Compat\BulkImportAdapter( array( self::pivotSync(), 'beginBulk' ), array( self::pivotSync(), 'endBulk' ) ),
				new Compat\SearchIndexAdapter( self::store(), static fn(): array => Storage\FieldMap::rows( self::db() ) ),
				new Compat\FacetIndexAdapter( self::store(), static fn(): array => Storage\FieldMap::rows( self::db() ), definition: static fn( string $key ): array|false => self::reader()->definition( $key ) ),
				new Compat\SearchWpAdapter( self::store(), static fn(): array => Storage\FieldMap::rows( self::db() ) ),
			)
		);
		$services[] = $adapters;
		$services[] = self::mirror();
		$services[] = new Rest\AdminSettingsController( new Core\PluginSettings() );
		$services[] = new Definitions\ProductionLock( new Core\PluginSettings() );
		$services[] = new Rest\AdminToolsController( self::jobs(), new Migration\ScanReport(), adapters: $adapters );
		$services[] = new Rest\AdminMetaBackupController();
		$services[] = new Rest\AdminSchemaController( self::localRegistry() );
		$services[] = new Rest\AdminAiController( new Ai\CollectionGenerator( new Ai\AiSettings(), new Ai\CallLog(), new Ai\CoreModel() ) );
		$services[] = new Rest\AdminAiSettingsController( new Ai\AiSettings(), new Ai\CallLog() );
		$guide      = new Rest\AdminAgentGuideController( new Rest\CollectionsController( self::localRegistry(), new Rest\Exposure() ) );
		$services[] = $guide;
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'nfields abilities', new Abilities\AbilitiesCommand( $guide ) );
		}
		$services[] = new Rest\AdminContentController();
		$services[] = new Admin\ContentDownload();
		$services[] = new Rest\AdminHealthController();
		$services[] = new Rest\AdminBackendController();
		if ( self::standalone() ) {
			$services[] = new Rest\AdminOptionsPagesController( self::optionsPageRegistry(), self::localRegistry() );
		}
		if ( self::standalone() ) {
			$services[] = new PostTypes\PostTypeRegistrar();
			$services[] = new PostTypes\PostTypesJsonSync( new PostTypes\PostTypeRegistry(), $json_sync );
			$services[] = new Rest\AdminPostTypesController( new PostTypes\PostTypeRegistry(), self::jobs(), new PostTypes\LocationRules( new Collections\CollectionRepository() ), new PostTypes\PostTypeCollections( new Collections\CollectionRepository() ) );
			$services[] = new Taxonomies\TaxonomyRegistrar();
			$services[] = new Abilities\DefinitionAbilities( new PostTypes\PostTypeRegistry(), new Taxonomies\TaxonomyRegistry() );
			$services[] = new Rest\AdminTaxonomiesController( new Taxonomies\TaxonomyRegistry() );
			$bundle     = new Definitions\Bundle( new PostTypes\PostTypeRegistry(), new Taxonomies\TaxonomyRegistry(), self::optionsPageRegistry() );
			$services[] = new Rest\AdminDefinitionsController( $bundle, new Definitions\CodeRegistrations( $bundle, self::optionsPageRegistry() ), new Definitions\TakeOver( new PostTypes\PostTypeRegistry(), new Taxonomies\TaxonomyRegistry() ) );
			if ( is_multisite() ) {
				$sync       = new Definitions\NetworkSync( static fn(): Definitions\Bundle => new Definitions\Bundle( new PostTypes\PostTypeRegistry(), new Taxonomies\TaxonomyRegistry(), new Admin\OptionsPageRegistry() ) );
				$services[] = new Rest\AdminNetworkSyncController( $bundle, $sync );
				$services[] = new Admin\NetworkSyncPage();
			}
			if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
				\WP_CLI::add_command( 'nfields ai', new Ai\BulkFillCommand( self::aiBulk(), self::jobs() ) );
				\WP_CLI::add_command( 'nfields post-type', new Definitions\DefinitionsCommand( 'post_types', $bundle ) );
				\WP_CLI::add_command( 'nfields taxonomy', new Definitions\DefinitionsCommand( 'taxonomies', $bundle ) );
				if ( is_multisite() ) {
					\WP_CLI::add_command( 'nfields sync', new Definitions\SyncCommand( $bundle, new Definitions\NetworkSync( static fn(): Definitions\Bundle => new Definitions\Bundle( new PostTypes\PostTypeRegistry(), new Taxonomies\TaxonomyRegistry(), new Admin\OptionsPageRegistry() ) ) ) );
				}
			}
		}
		$services[] = new Rest\AdminCollectionsController(
			self::localRegistry(),
			self::standalone() ? null : static fn(): array => self::acfFieldGroups(),
			static fn( string $key ): bool => self::ownership()->ownsCollection( $key ),
			self::standalone() ? new Collections\CollectionRepository() : null
		);
		$owner      = self::ownership();
		/**
		 * Whether NF answers the core meta API for its fields (Layer 1). Defaults to on when the stored site mode says NF owns a field.
		 *
		 * @param bool $on Default from the site mode.
		 */
		if ( apply_filters( 'nfields/meta/intercept', $owner->anyOwned() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$services[] = new Acf\MetaInterceptor( self::store(), self::db(), $owner->anyOwned() ? null : static fn(): bool => true, null, $owner, self::loader() ); // A forced filter turns interception on; ownership still limits fields once a mode is stored.
			$services[] = new Migration\ImportRemapper( self::store(), static fn(): array => self::topLevelFields() );
			$services[] = new Migration\ExportMeta();
		}
		/**
		 * Whether NF answers WP_Query objects on its fields from the pivot (full short-circuit, or hybrid with core).
		 * On bridge sites only fields of NF-owned collections are answered; core keeps the rest and plain post queries.
		 *
		 * @param bool $on Default on when the stored site mode says NF owns a field.
		 */
		if ( apply_filters( 'nfields/query/short_circuit', $owner->anyOwned() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$bridge     = Core\SiteMode::Bridge === $owner->mode();
			$context    = $bridge ? self::queryContext()->scoped( static fn( string $key ): bool => self::ownership()->owns( $key ) ) : self::queryContext();
			$pre        = new Query\PreQuery( $context, $bridge );
			$services[] = $pre;
			$services[] = new Query\Hybrid( $context, $pre, static fn( string $key ): bool => self::ownership()->writesBoth( $key ) );
		}
		return $services;
	}

	/**
	 * Register every service, then announce that NF has loaded.
	 *
	 * @return void
	 */
	public function register(): void {
		// Loaded here, after every plugin file, so real ACF (which declares its functions unguarded) is never redeclared.
		if ( self::standalone() && ! function_exists( 'acf_get_field' ) ) {
			require_once __DIR__ . '/functions/acf.php';
			require_once __DIR__ . '/functions/acf-class.php';
			require_once __DIR__ . '/functions/acf-field.php';
		}
		// PostgreSQL is configured but this database has no NF tables yet: every other service would read or write
		// tables that do not exist. Only the upgrade (admin notice, button, `wp nfields upgrade`) runs until it creates them.
		if ( Install\Upgrader::pgsqlSchemaPending() ) {
			( new Install\Upgrader() )->register();
			return;
		}
		foreach ( $this->services() as $service ) {
			$service->register();
		}
		/**
		 * Fires once NF has loaded.
		 */
		do_action( 'nfields_loaded' );
	}
}
