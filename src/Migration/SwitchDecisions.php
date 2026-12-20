<?php
/**
 * Decisions for the fields the scan flagged, needed before a collection goes standalone.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Stores who decided what for each flagged field, and lists the fields still waiting.
 */
final class SwitchDecisions {

	public const OPTION = 'nf_switch_decisions';

	public const MIRROR      = 'mirror';
	public const ADAPTER     = 'adapter';
	public const UNSUPPORTED = 'unsupported';

	/**
	 * Allowed decisions.
	 */
	public const DECISIONS = array( self::MIRROR, self::ADAPTER, self::UNSUPPORTED );

	/**
	 * Fields of a collection whose type NF does not know (they need a decision), nested fields included.
	 *
	 * @param array<string,mixed> $group An ACF field group with its fields.
	 * @return array<int,array{key:string,name:string,label:string,type:string}>
	 */
	public function flagged( array $group ): array {
		$out = array();
		$this->walk( (array) ( $group['fields'] ?? array() ), $out );
		return $out;
	}

	/**
	 * Every decision stored.
	 *
	 * @return array<string,array{decision:string,user:int,time:int}>
	 */
	public function all(): array {
		$out = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $key => $row ) {
			if ( is_array( $row ) && in_array( $row['decision'] ?? '', self::DECISIONS, true ) ) {
				$out[ (string) $key ] = array(
					'decision' => (string) $row['decision'],
					'user'     => (int) ( $row['user'] ?? 0 ),
					'time'     => (int) ( $row['time'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Record a decision, with who made it and when.
	 *
	 * @param string $fieldKey Field key.
	 * @param string $decision One of DECISIONS.
	 * @param int    $userId   Deciding user.
	 * @param int    $time     Unix time.
	 * @return bool False for an unknown decision or an empty key.
	 */
	public function decide( string $fieldKey, string $decision, int $userId, int $time ): bool {
		if ( '' === $fieldKey || ! in_array( $decision, self::DECISIONS, true ) ) {
			return false;
		}
		$all              = $this->all();
		$all[ $fieldKey ] = array(
			'decision' => $decision,
			'user'     => $userId,
			'time'     => $time,
		);
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * Flagged fields of a collection that have no decision yet.
	 *
	 * @param array<string,mixed> $group An ACF field group with its fields.
	 * @return array<int,array{key:string,name:string,label:string,type:string}>
	 */
	public function pending( array $group ): array {
		$decided = $this->all();
		return array_values(
			array_filter(
				$this->flagged( $group ),
				static fn( array $field ): bool => ! isset( $decided[ $field['key'] ] )
			)
		);
	}

	/**
	 * Walk a field list.
	 *
	 * @param array<int,mixed>                                                  $fields Fields.
	 * @param array<int,array{key:string,name:string,label:string,type:string}> $out    Accumulator.
	 * @return void
	 */
	private function walk( array $fields, array &$out ): void {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type = (string) ( $field['type'] ?? '' );
			if ( '' !== $type && 'flexible_content' !== $type && ! in_array( $type, Scanner::KNOWN_TYPES, true ) && '' !== (string) ( $field['key'] ?? '' ) ) {
				$out[] = array(
					'key'   => (string) $field['key'],
					'name'  => (string) ( $field['name'] ?? '' ),
					'label' => (string) ( $field['label'] ?? '' ),
					'type'  => $type,
				);
			}
			if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$this->walk( $field['sub_fields'], $out );
			}
		}
	}
}
