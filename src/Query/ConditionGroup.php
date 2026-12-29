<?php
/**
 * Conditions joined by AND or OR (WP 3.23).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

defined( 'ABSPATH' ) || exit;

/**
 * A nested group: every part holds (AND), or at least one does (OR).
 */
final class ConditionGroup {

	/**
	 * Constructor.
	 *
	 * @param string                                            $relation AND or OR.
	 * @param array<int,Condition|MaskCondition|ConditionGroup> $parts    Parts, at least one.
	 * @throws \InvalidArgumentException When the relation is unknown or there are no parts.
	 */
	public function __construct( public readonly string $relation, public readonly array $parts ) {
		if ( ! in_array( $relation, array( 'AND', 'OR' ), true ) || array() === $parts ) {
			throw new \InvalidArgumentException( 'A group needs a relation and parts.' );
		}
	}

	/**
	 * Names of the fields in the group.
	 *
	 * @return string[]
	 */
	public function fields(): array {
		$out = array();
		foreach ( $this->parts as $part ) {
			array_push( $out, ...( $part instanceof self ? $part->fields() : array( $part->field ) ) );
		}
		return $out;
	}
}
