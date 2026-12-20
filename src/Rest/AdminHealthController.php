<?php
/**
 * `nf/v1/admin/health`: schema, background jobs, cache and slot state for the Health tab.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Core\Jobs\JobRunner;
use NF\Core\Jobs\Scheduler;
use NF\Install\Upgrader;

/**
 * Read-only. Reports what the existing services already know; nothing is written, no NF table is read, and no slot is taken.
 */
final class AdminHealthController {

	/**
	 * Most jobs listed.
	 */
	public const MAX_JOBS = 50;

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
		$slots = new ColdSlots();
		$data  = array(
			'schema' => $this->schema(),
			'cron'   => $this->cron(),
			'jobs'   => $this->jobs(),
			'cache'  => array(
				'object_cache' => function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache(),
				'apcu'         => function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) && filter_var( ini_get( 'apc.enabled' ), FILTER_VALIDATE_BOOLEAN ),
				'counters'     => CacheHealth::hasStore(),
			),
			'slots'  => array(
				'count' => array(
					'size'  => $slots->size( ColdSlots::COUNT ),
					'share' => $slots->share( ColdSlots::COUNT ),
				),
				'list'  => array(
					'size'  => $slots->size( ColdSlots::LIST ),
					'share' => $slots->share( ColdSlots::LIST ),
				),
			),
		);
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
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
		$jobs  = array();
		foreach ( (array) $names as $name ) {
			$id     = substr( (string) $name, strlen( JobRunner::OPTION_PREFIX ) );
			$record = get_option( (string) $name );
			if ( ! is_array( $record ) || ! isset( $record['key'], $record['status'] ) ) {
				continue;
			}
			$state  = is_array( $record['state'] ?? null ) ? $record['state'] : array();
			$jobs[] = array(
				'id'      => sanitize_key( $id ),
				'key'     => sanitize_key( (string) $record['key'] ),
				'status'  => sanitize_key( (string) $record['status'] ),
				'steps'   => (int) ( $record['steps'] ?? 0 ),
				'started' => (int) ( $record['started'] ?? 0 ),
				'updated' => (int) ( $record['updated'] ?? 0 ),
				'error'   => sanitize_text_field( (string) ( $record['error'] ?? $state['error'] ?? '' ) ),
			);
		}
		usort( $jobs, static fn( array $a, array $b ): int => $b['updated'] <=> $a['updated'] );
		return array_slice( $jobs, 0, self::MAX_JOBS );
	}
}
