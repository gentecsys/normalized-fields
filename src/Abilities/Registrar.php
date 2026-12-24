<?php
/**
 * Registers NF's read-only abilities with the WordPress Abilities API.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Abilities;

use NF\Rest\AdminHealthController;
use NF\Rest\CollectionsController;

/**
 * Category `nf`, abilities `nf/health` and `nf/describe-schema`. Nothing here writes: both abilities only read what
 * the matching REST routes already report. Without the Abilities API the service does nothing.
 */
final class Registrar {

	/**
	 * Category slug.
	 */
	public const CATEGORY = 'nf';

	/**
	 * Constructor.
	 *
	 * @param CollectionsController $collections Source of the exposed schema.
	 * @param AdminHealthController $health      Source of the health report.
	 */
	public function __construct(
		private readonly CollectionsController $collections,
		private readonly AdminHealthController $health
	) {}

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'registerCategory' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
	}

	/**
	 * Add the `nf` category.
	 *
	 * @return void
	 */
	public function registerCategory(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Normalized Fields', 'normalized-fields' ),
				'description' => __( 'Read what Normalized Fields exposes about the site.', 'normalized-fields' ),
			)
		);
	}

	/**
	 * Add the abilities.
	 *
	 * @return void
	 */
	public function registerAbilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		wp_register_ability(
			'nf/describe-schema',
			array(
				'label'               => __( 'Describe the field schema', 'normalized-fields' ),
				'description'         => __( 'Lists the collections and fields that the REST API exposes, with their types.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => new \stdClass(),
					'additionalProperties' => false,
					// A call without input (GET .../run with no `input`, an MCP tool call with no arguments) is valid.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'collections' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
					'required'   => array( 'collections' ),
				),
				'execute_callback'    => array( $this, 'describeSchema' ),
				'permission_callback' => array( $this, 'canRead' ),
				'meta'                => self::meta(),
			)
		);
		wp_register_ability(
			'nf/health',
			array(
				'label'               => __( 'Report NF health', 'normalized-fields' ),
				'description'         => __( 'Reports the schema version, background jobs, cache and limits.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => new \stdClass(),
					'additionalProperties' => false,
					// A call without input (GET .../run with no `input`, an MCP tool call with no arguments) is valid.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'schema' => array( 'type' => 'object' ),
						'jobs'   => array( 'type' => 'array' ),
					),
					'required'   => array( 'schema' ),
				),
				'execute_callback'    => array( $this, 'health' ),
				'permission_callback' => array( $this, 'canManage' ),
				'meta'                => self::meta(),
			)
		);
	}

	/**
	 * Logged-in users who can edit content. Never true for a visitor.
	 *
	 * @return bool
	 */
	public function canRead(): bool {
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * Administrators only. Never true for a visitor.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	/**
	 * The exposed schema, as `GET /nf/v1/collections` returns it.
	 *
	 * @return array<string,mixed>
	 */
	public function describeSchema(): array {
		$data = $this->collections->index()->get_data();
		return is_array( $data ) ? $data : array( 'collections' => array() );
	}

	/**
	 * The health report, as `GET /nf/v1/admin/health` returns it.
	 *
	 * @return array<string,mixed>
	 */
	public function health(): array {
		$data = $this->health->health()->get_data();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Annotations for a read-only ability, flagged for the MCP Adapter.
	 *
	 * @return array<string,mixed>
	 */
	private static function meta(): array {
		return array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}
}
