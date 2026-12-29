<?php
/**
 * Background removal of values a field held before its type changed.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Core\Jobs;

use NFields\Storage\FieldRetype;

defined( 'ABSPATH' ) || exit;

/**
 * Clears a retyped field's old values in chunks (FieldRetype::purgeChunk()).
 */
final class FieldPurgeJob implements JobInterface {

	/**
	 * Constructor.
	 *
	 * @param FieldRetype $retype Field type changes.
	 */
	public function __construct( private FieldRetype $retype ) {}

	/**
	 * Job key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'field_purge';
	}

	/**
	 * Initial state.
	 *
	 * @param array<string,mixed> $args `ids`: field ids.
	 * @return array<string,mixed>
	 */
	public function init( array $args ): array {
		return array(
			'ids'  => array_values( array_map( 'absint', (array) ( $args['ids'] ?? array() ) ) ),
			'done' => false,
		);
	}

	/**
	 * One chunk.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public function step( array $state ): array {
		$state['done'] = $this->retype->purgeChunk( array_map( 'absint', (array) ( $state['ids'] ?? array() ) ) );
		return $state;
	}
}
