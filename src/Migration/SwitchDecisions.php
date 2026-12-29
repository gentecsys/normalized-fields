<?php
/**
 * Decisions for flagged fields, needed before a collection goes standalone.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Stores who decided what for a flagged field, when, and for which reasons it was flagged then.
 */
final class SwitchDecisions {

	public const OPTION = 'nfields_switch_decisions';

	/**
	 * Keep the field's wp_postmeta rows current.
	 */
	public const MIRROR = 'mirror';

	/**
	 * Other code covers the field.
	 */
	public const ADAPTER = 'adapter';

	/**
	 * Accept that the field stops working where it was flagged.
	 */
	public const UNSUPPORTED = 'unsupported';

	public const DECISIONS = array( self::MIRROR, self::ADAPTER, self::UNSUPPORTED );

	/**
	 * Every decision stored.
	 *
	 * @return array<string,array{decision:string,user:int,time:int,reasons:string[]}> By field key.
	 */
	public function all(): array {
		$out = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $key => $row ) {
			if ( is_array( $row ) && in_array( $row['decision'] ?? '', self::DECISIONS, true ) ) {
				$out[ (string) $key ] = array(
					'decision' => (string) $row['decision'],
					'user'     => (int) ( $row['user'] ?? 0 ),
					'time'     => (int) ( $row['time'] ?? 0 ),
					'reasons'  => array_map( 'strval', (array) ( $row['reasons'] ?? array() ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Record a decision.
	 *
	 * @param string   $fieldKey Field key.
	 * @param string   $decision One of DECISIONS.
	 * @param string[] $reasons  Why the field is flagged now. A new reason later asks for a new decision.
	 * @param int      $userId   Deciding user.
	 * @return bool False for an unknown decision or an empty key.
	 */
	public function decide( string $fieldKey, string $decision, array $reasons, int $userId ): bool {
		if ( '' === $fieldKey || ! in_array( $decision, self::DECISIONS, true ) ) {
			return false;
		}
		$all              = $this->all();
		$all[ $fieldKey ] = array(
			'decision' => $decision,
			'user'     => $userId,
			'time'     => time(),
			'reasons'  => $reasons,
		);
		update_option( self::OPTION, $all, false );
		return true;
	}
}
