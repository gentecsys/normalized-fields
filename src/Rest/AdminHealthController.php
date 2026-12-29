<?php
/**
 * `nfields/v1/admin/health`: schema, background jobs, cron, visitor limits and query columns for the Health tab.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Backend\BackendFactory;
use NFields\Compat\PostmetaMirror;
use NFields\Core\Jobs\JobRunner;
use NFields\Core\Jobs\Scheduler;
use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;
use NFields\Install\DefinitionsMover;
use NFields\Install\Upgrader;
use NFields\Migration\AcfSource;
use NFields\Pivot\Pivot;
use NFields\Pivot\SlotAssigner;
use NFields\Outbox\OutboxStore;
use NFields\Outbox\ReconcileJob;
use NFields\Plugin;
use NFields\Storage\ObjectType;

/**
 * Read-only. Reports what the existing services already know; nothing is written.
 */
final class AdminHealthController {

	/**
	 * Most jobs listed.
	 */
	public const MAX_JOBS = 50;

	/**
	 * Constructor.
	 *
	 * @param AcfSource $source Field groups.
	 */
	public function __construct( private readonly AcfSource $source = new AcfSource() ) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'health' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The report.
	 *
	 * @return \WP_REST_Response
	 */
	public function health(): \WP_REST_Response {
		$slots    = new ColdSlots();
		$data     = array(
			'schema'      => $this->schema(),
			'definitions' => DefinitionsMover::locations() + array( 'source' => $this->definitionsSource() ),
			'cron'        => $this->cron(),
			'jobs'        => $this->jobs(),
			'cache'       => array(
				'object_cache' => function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache(),
				'apcu'         => function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) && filter_var( ini_get( 'apc.enabled' ), FILTER_VALIDATE_BOOLEAN ),
				'counters'     => CacheHealth::hasStore(),
			),
			'limits'      => array(
				'count' => $slots->size( ColdSlots::COUNT ),
				'list'  => $slots->size( ColdSlots::LIST ),
			),
			'slots'       => $this->slots(),
			'mirror'      => $this->mirror(),
			'reconcile'   => $this->reconcile(),
		);
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Mirrored fields with their row counts, and the result of the last drift check. Empty while the schema is behind
	 * or nothing is mirrored.
	 *
	 * @return array<string,mixed>
	 */
	private function mirror(): array {
		if ( ! Upgrader::isCurrent() ) {
			return array();
		}
		$fields = Plugin::mirror()->usage();
		if ( array() === $fields ) {
			return array();
		}
		$last = get_option( PostmetaMirror::DRIFT_OPTION, array() );
		$last = is_array( $last ) ? $last : array();
		return array(
			'fields' => $fields,
			'last'   => array() === $last ? null : array(
				'time'    => absint( $last['time'] ?? 0 ),
				'fix'     => ! empty( $last['fix'] ),
				'checked' => absint( $last['checked'] ?? 0 ),
				'drifted' => absint( $last['drifted'] ?? 0 ),
				'fixed'   => absint( $last['fixed'] ?? 0 ),
			),
		);
	}

	/**
	 * Writes waiting for PostgreSQL and the result of the last reconcile run. `enabled` is false unless NF data is on
	 * PostgreSQL; nothing is read from NF tables while the schema is behind.
	 *
	 * @return array<string,mixed>
	 */
	private function reconcile(): array {
		if ( ! BackendFactory::isPgsql() ) {
			return array( 'enabled' => false );
		}
		$last = get_option( ReconcileJob::RESULT_OPTION, array() );
		$last = is_array( $last ) ? $last : array();
		return array(
			'enabled' => true,
			'waiting' => Upgrader::isCurrent() ? ( new OutboxStore() )->count() : 0,
			'last'    => array() === $last ? null : array(
				'time'    => absint( $last['time'] ?? 0 ),
				'fix'     => ! empty( $last['fix'] ),
				'checked' => absint( $last['checked'] ?? 0 ),
				'orphans' => absint( $last['orphans'] ?? 0 ),
				'removed' => absint( $last['removed'] ?? 0 ),
				'waiting' => absint( $last['waiting'] ?? 0 ),
				'failed'  => absint( $last['failed'] ?? 0 ),
			),
		);
	}

	/**
	 * Schema version state.
	 *
	 * @return array<string,mixed>
	 */
	private function schema(): array {
		return array(
			'installed'  => (int) get_option( Upgrader::OPTION, 0 ),
			'current'    => Upgrader::SCHEMA_VERSION,
			'up_to_date' => Upgrader::isCurrent(),
			'failed'     => false !== get_option( Upgrader::FAILED, false ),
			'resync'     => Upgrader::resyncPending(),
		);
	}

	/**
	 * Where this request's definitions came from: `ok` (database), `snapshot` (backend down, last-good copy) or `none`.
	 *
	 * @return string
	 */
	private function definitionsSource(): string {
		DefinitionReader::active( DefinitionKind::Collection );
		return DefinitionReader::state();
	}

	/**
	 * Fast query columns (pivot slots) per post type, taxonomy and for users, from a dry run of the slot assignment.
	 *
	 * @return array<int,array<string,mixed>> `used` columns, fields `missing` one, fields for which none is free (`full`),
	 *                                        and columns still being `filled`. Empty while the schema is behind.
	 */
	private function slots(): array {
		if ( ! Upgrader::isCurrent() || ! $this->source->available() ) {
			return array();
		}
		$pivot  = new Pivot( Plugin::db(), Plugin::fields(), Plugin::store() );
		$assign = new SlotAssigner( $pivot, Plugin::fields() );
		$out    = array();
		foreach ( SlotAssigner::fieldsByTarget( $this->source->groups() ) as $type => $fields ) {
			$type = (string) $type;
			try {
				$plan = $assign->assign( $type, $fields, true );
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}
			$names = array_column( $fields, 'name', 'key' );
			foreach ( $fields as $field ) {
				foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
					if ( is_array( $sub ) && isset( $sub['key'] ) ) {
						$names[ $sub['key'] ] = ( $field['name'] ?? '' ) . ' / ' . ( $sub['name'] ?? '' );
					}
				}
			}
			[ $of, $subtype ] = SlotAssigner::parse( $type );

			$name   = static fn( string $key ): string => (string) ( $names[ $key ] ?? $key );
			$set    = $pivot->findSetId( $of, $subtype );
			$object = ObjectType::Term === $of ? get_taxonomy( $subtype ) : ( ObjectType::Post === $of ? get_post_type_object( $subtype ) : null );
			$out[]  = array(
				'post_type' => $type,
				'label'     => ObjectType::User === $of ? __( 'Users', 'normalized-fields' ) : ( $object ? (string) $object->labels->name : $subtype ),
				'used'      => null === $set ? 0 : count( $pivot->slots( $set ) ) + count( $pivot->rows()->rowSlots( $set ) ),
				'missing'   => array_map( $name, array_map( 'strval', array_keys( $plan['assigned'] + $plan['rows'] ) ) ),
				'full'      => array_map( $name, array_map( 'strval', array_merge( $plan['skipped'], $plan['rows_skipped'] ) ) ),
				'filled'    => null === $set ? 0 : count( array_diff( $pivot->pendingSlots( $set ), array( SlotAssigner::FILLING ) ) ),
			);
		}
		return $out;
	}

	/**
	 * WP-Cron state.
	 *
	 * @return array<string,mixed>
	 */
	private function cron(): array {
		$next = null;
		$now  = time();
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( isset( $hooks[ Scheduler::HOOK ] ) && ( null === $next || (int) $timestamp < $next ) ) {
				$next = (int) $timestamp;
			}
		}
		return array(
			'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'next'     => $next,
			// A job event more than five minutes late: cron is not firing often enough (docs/cron.md).
			'late'     => null !== $next && $next < $now - 300,
		);
	}

	/**
	 * Background jobs, most recently updated first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function jobs(): array {
		global $wpdb;
		$like = $wpdb->esc_like( JobRunner::OPTION_PREFIX ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s ORDER BY option_id DESC LIMIT %d", $like, '%\_lock', 200 ) );
		wp_prime_option_caches( array_map( 'strval', (array) $names ) );
		$jobs = array();
		foreach ( (array) $names as $name ) {
			$id     = substr( (string) $name, strlen( JobRunner::OPTION_PREFIX ) );
			$record = get_option( (string) $name );
			if ( ! is_array( $record ) || ! isset( $record['key'], $record['status'] ) ) {
				continue;
			}
			$state  = is_array( $record['state'] ?? null ) ? $record['state'] : array();
			$args   = is_array( $record['args'] ?? null ) ? $record['args'] : array();
			$about  = $args['group'] ?? $args['post_type'] ?? $args['kind'] ?? '';
			$status = sanitize_key( (string) $record['status'] );
			$error  = (string) ( $record['error'] ?? $state['error'] ?? '' );
			$jobs[] = array(
				'id'      => sanitize_key( $id ),
				'key'     => sanitize_key( (string) $record['key'] ),
				'about'   => is_scalar( $about ) ? sanitize_text_field( (string) $about ) : '',
				// A job can end with an error of its own, such as ACF being switched off halfway.
				'status'  => 'done' === $status && '' !== $error ? 'failed' : $status,
				'steps'   => (int) ( $record['steps'] ?? 0 ),
				'started' => (int) ( $record['started'] ?? 0 ),
				'updated' => (int) ( $record['updated'] ?? 0 ),
				'error'   => sanitize_text_field( $error ),
			);
		}
		usort( $jobs, static fn( array $a, array $b ): int => $b['updated'] <=> $a['updated'] );
		return array_slice( $jobs, 0, self::MAX_JOBS );
	}
}
