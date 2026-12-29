<?php
/**
 * What stands between a collection and standalone.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Core\Ownership;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the flagged fields of every collection with their decisions. The Tools screen and `wp nfields stage` both ask here.
 */
final class SwitchReport {

	/**
	 * Reasons to flag a field: a type NF does not know, or code that reads it with raw SQL.
	 */
	public const TYPE = 'type';
	public const SQL  = 'sql';

	/**
	 * What blocks a collection: flexible content (NF stores none of it), fields without a decision, and fields to mirror
	 * while nothing keeps wp_postmeta current.
	 */
	public const FLEXIBLE  = 'flexible';
	public const UNDECIDED = 'undecided';
	public const NO_MIRROR = 'no-mirror';

	/**
	 * The report of this request.
	 *
	 * @var array{collections:array<int,array<string,mixed>>,other:string[],other_total:int}|null
	 */
	private ?array $report = null;

	/**
	 * Constructor.
	 *
	 * @param AcfSource       $source    Field groups.
	 * @param SwitchDecisions $decisions Stored decisions.
	 * @param PostmetaReaders $code      Code search.
	 */
	public function __construct( private readonly AcfSource $source = new AcfSource(), private readonly SwitchDecisions $decisions = new SwitchDecisions(), private readonly PostmetaReaders $code = new PostmetaReaders() ) {}

	/**
	 * Every collection with its flagged fields and what blocks it.
	 *
	 * @param bool $fresh Search the code again.
	 * @return array{collections:array<int,array<string,mixed>>,other:string[],other_total:int}
	 */
	public function build( bool $fresh = false ): array {
		if ( null !== $this->report && ! $fresh ) {
			return $this->report;
		}
		$groups = $this->source->groups();
		$names  = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( '' !== (string) ( $field['name'] ?? '' ) ) {
					$names[ (string) $field['name'] ] = (string) ( $field['type'] ?? '' );
				}
			}
		}
		$code        = $this->code->find( $names, $fresh );
		$collections = array();
		foreach ( $groups as $group ) {
			$fields = array();
			$this->flag( (array) ( $group['fields'] ?? array() ), $code['fields'], $fields );
			$collection             = array(
				'key'      => (string) ( $group['key'] ?? '' ),
				'title'    => (string) ( $group['title'] ?? '' ),
				'flexible' => self::hasFlexible( (array) ( $group['fields'] ?? array() ) ),
				'fields'   => array_values( $fields ),
			);
			$collection['blockers'] = $this->blockers( $collection );
			$collections[]          = $collection;
		}
		$this->report = array(
			'collections' => $collections,
			'other'       => $code['other'],
			'other_total' => $code['other_total'],
		);
		return $this->report;
	}

	/**
	 * One collection, for the guard: the code is searched now, once per request, never taken from an earlier search.
	 *
	 * @param string $key Collection key.
	 * @return array<string,mixed>|null Null when no such collection is loaded.
	 */
	public function collection( string $key ): ?array {
		foreach ( ( $this->report ?? $this->build( true ) )['collections'] as $collection ) {
			if ( $collection['key'] === $key ) {
				return $collection;
			}
		}
		return null;
	}

	/**
	 * Decide for a flagged field, wherever it is used.
	 *
	 * @param string $fieldKey Field key.
	 * @param string $decision Decision.
	 * @param int    $userId   Deciding user.
	 * @return bool|null Null when the field is not flagged; false for an unknown decision.
	 */
	public function decide( string $fieldKey, string $decision, int $userId ): ?bool {
		foreach ( $this->build()['collections'] as $collection ) {
			foreach ( $collection['fields'] as $field ) {
				if ( $field['key'] === $fieldKey ) {
					$this->report = null;
					return $this->decisions->decide( $fieldKey, $decision, $field['reasons'], $userId );
				}
			}
		}
		return null;
	}

	/**
	 * What blocks a collection.
	 *
	 * @param array<string,mixed> $collection Collection with `flexible` and `fields`.
	 * @return string[]
	 */
	private function blockers( array $collection ): array {
		$decisions = array_column( $collection['fields'], 'decision' );
		$out       = $collection['flexible'] ? array( self::FLEXIBLE ) : array();
		if ( in_array( '', $decisions, true ) ) {
			$out[] = self::UNDECIDED;
		}
		if ( in_array( SwitchDecisions::MIRROR, $decisions, true ) && Ownership::WRITE_BOTH_OWNED !== Plugin::ownership()->writeBothSetting() ) {
			$out[] = self::NO_MIRROR;
		}
		return $out;
	}

	/**
	 * Collect the flagged fields of a list, nested ones included.
	 *
	 * @param array<int|string,mixed>           $fields Fields.
	 * @param array<string,string[]>            $code   Places in code by top-level field name.
	 * @param array<string,array<string,mixed>> $out    Flagged fields by key.
	 * @return void
	 */
	private function flag( array $fields, array $code, array &$out ): void {
		$decided = $this->decisions->all();
		foreach ( $fields as $field ) {
			$key = is_array( $field ) ? (string) ( $field['key'] ?? '' ) : '';
			if ( '' === $key ) {
				continue;
			}
			$type    = (string) ( $field['type'] ?? '' );
			$places  = $code[ (string) ( $field['name'] ?? '' ) ] ?? array();
			$reasons = array();
			if ( '' !== $type && 'flexible_content' !== $type && ! in_array( $type, Scanner::KNOWN_TYPES, true ) ) {
				$reasons[] = self::TYPE;
			}
			if ( array() !== $places ) {
				$reasons[] = self::SQL;
			}
			if ( array() !== $reasons ) {
				$row         = $decided[ $key ] ?? null;
				$valid       = null !== $row && array() === array_diff( $reasons, $row['reasons'] );
				$out[ $key ] = array(
					'key'        => $key,
					'name'       => (string) ( $field['name'] ?? '' ),
					'label'      => (string) ( $field['label'] ?? '' ),
					'type'       => $type,
					'reasons'    => $reasons,
					'places'     => $places,
					'decision'   => $valid ? $row['decision'] : '',
					'decided_by' => $valid ? $row['user'] : 0,
					'decided_at' => $valid ? $row['time'] : 0,
				);
			}
			if ( is_array( $field['sub_fields'] ?? null ) ) {
				$this->flag( $field['sub_fields'], array(), $out );
			}
		}
	}

	/**
	 * Whether a list holds flexible content at any level.
	 *
	 * @param array<int|string,mixed> $fields Fields.
	 * @return bool
	 */
	private static function hasFlexible( array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && ( 'flexible_content' === ( $field['type'] ?? '' ) || self::hasFlexible( (array) ( $field['sub_fields'] ?? array() ) ) ) ) {
				return true;
			}
		}
		return false;
	}
}
