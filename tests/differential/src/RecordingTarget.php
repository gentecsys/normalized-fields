<?php
/**
 * Target decorator that remembers every result by step label, so a later process can replay them.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

final class RecordingTarget implements TargetInterface {

	/**
	 * Results by step label.
	 *
	 * @var array<string,mixed>
	 */
	private array $results = array();

	public function __construct( private readonly TargetInterface $inner ) {}

	public function name(): string {
		return $this->inner->name() . '-recorded';
	}

	public function reset(): void {
		$this->inner->reset();
	}

	public function call( Step $step ): mixed {
		try {
			$result = $this->inner->call( $step );
		} catch ( \Throwable $e ) {
			$result = array( '__exception' => get_class( $e ) );
		}
		$this->results[ $step->label ] = $result;
		return $result;
	}

	/**
	 * Recorded results, serialised for TraceFile.
	 *
	 * @return array<string,mixed>
	 */
	public function results(): array {
		return $this->results;
	}
}
