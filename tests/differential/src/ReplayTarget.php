<?php
/**
 * Target that answers steps from results recorded by another process (real ACF).
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

final class ReplayTarget implements TargetInterface {

	/**
	 * @param array<string,mixed> $results Results by step label.
	 */
	public function __construct( private readonly array $results ) {}

	public function name(): string {
		return 'acf-recorded';
	}

	public function reset(): void {}

	public function call( Step $step ): mixed {
		if ( ! array_key_exists( $step->label, $this->results ) ) {
			throw new \OutOfBoundsException( 'No recorded result for step ' . $step->label ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $this->results[ $step->label ];
	}
}
