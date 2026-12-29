<?php
/**
 * Back-fill on demote: NF's values of a collection written back to ACF's rows (WP 3.18).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Core\Ownership;
use NFields\Core\Stage;
use NFields\Plugin;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Moving a collection from read-nf or standalone back to shadow or verify hands its values back to ACF. Edits made
 * while NF owned them may be in NF only (write-both off, standalone, or writes that bypass the meta API), so before
 * the stage changes every object holding the collection in NF or in wp_postmeta is read twice through ACF: once as
 * NF answers it (the stage it has), once from ACF's own rows (the target stage, this request only). Where they
 * differ, NF's value is written through `acf_update_value()`, so ACF stores it in its own format. A field NF holds
 * no value for while ACF's rows still hold a non-empty one is reported and left, unless deleting those rows was
 * asked for. Rows left by deleted objects are skipped.
 *
 * The stage is stored only when nothing failed and nothing was left; otherwise it stays as it was. Needs ACF (or
 * SCF) loaded; NF's own ACF API writes NF, not wp_postmeta.
 */
final class BackFill {

	public const CHUNK    = 50;
	public const MAX_LIST = 100;

	/**
	 * Constructor.
	 *
	 * @param Ownership     $owner    Ownership service (the same instance the meta interceptor asks).
	 * @param \Closure|null $fieldsOf Top-level ACF fields of a collection: fn( string $collection ): array. Defaults to acf_get_fields().
	 * @param \Closure|null $objects  ACF object IDs holding any of these fields in NF or in ACF's rows: fn( array $fields ): array. Defaults to the tables.
	 * @param \Closure|null $read     Raw read through ACF: fn( int|string $id, array $field ): array{0:bool,1:mixed}, held flag then value.
	 * @param \Closure|null $write    Write through ACF: fn( int|string $id, array $field, mixed $value ): void.
	 * @param \Closure|null $remove   Delete through ACF: fn( int|string $id, array $field ): void.
	 * @param \Closure|null $quiet    Runs a write with the bridge paused: fn( \Closure $callback ): mixed.
	 */
	public function __construct(
		private Ownership $owner,
		private ?\Closure $fieldsOf = null,
		private ?\Closure $objects = null,
		private ?\Closure $read = null,
		private ?\Closure $write = null,
		private ?\Closure $remove = null,
		private ?\Closure $quiet = null
	) {}

	/**
	 * Whether ACF itself is loaded (NF's shim of the ACF API does not count: it writes NF).
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return ! Plugin::standalone() && function_exists( 'acf_get_fields' ) && function_exists( 'acf_update_value' ) && function_exists( 'acf_delete_value' );
	}

	/**
	 * Whether moving between two stages hands a collection's values back to ACF.
	 *
	 * @param Stage $from Current stage.
	 * @param Stage $to   Target stage.
	 * @return bool
	 */
	public static function needed( Stage $from, Stage $to ): bool {
		return $from->ownsValues() && ! $to->ownsValues();
	}

	/**
	 * Back-fill a collection and, when it is clean, store the target stage.
	 *
	 * @param string        $collection    Collection key.
	 * @param Stage         $to            Target stage.
	 * @param bool          $dryRun        Compare only: write nothing, keep the stage.
	 * @param bool          $deleteMissing Delete ACF's rows of fields NF holds no value for.
	 * @param \Closure|null $progress      Called after each chunk: fn( int $done, int $total ): void.
	 * @return array{objects:int,fields:int,written:int,missing:int,deleted:int,failed:int,list:array<int,array{object:int|string,field:string,kind:string}>,applied:bool}
	 */
	public function run( string $collection, Stage $to, bool $dryRun = false, bool $deleteMissing = false, ?\Closure $progress = null ): array {
		$from   = $this->owner->stage( $collection );
		$report = array(
			'objects' => 0,
			'fields'  => 0,
			'written' => 0,
			'missing' => 0,
			'deleted' => 0,
			'failed'  => 0,
			'list'    => array(),
			'applied' => false,
		);
		$fields = array_values( array_filter( $this->fieldsOf( $collection ), static fn( $f ): bool => is_array( $f ) && ! empty( $f['key'] ) && ! empty( $f['name'] ) ) );
		$ids    = array() === $fields ? array() : $this->objects( $fields );
		$total  = count( $ids );
		try {
			foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
				// NF's side: what ACF reads while NF owns the collection.
				$this->owner->setStage( $collection, $from, false );
				$nf = array();
				foreach ( $chunk as $i => $id ) {
					foreach ( $fields as $j => $field ) {
						$nf[ $i ][ $j ] = $this->read( $id, $field );
					}
				}
				// ACF's side: its own rows, with the collection handed back for this request.
				$this->owner->setStage( $collection, $to, false );
				foreach ( $chunk as $i => $id ) {
					++$report['objects'];
					foreach ( $fields as $j => $field ) {
						++$report['fields'];
						$this->settle( $report, $id, $field, $nf[ $i ][ $j ], $this->read( $id, $field ), $dryRun, $deleteMissing );
					}
				}
				if ( null !== $progress ) {
					$progress( $report['objects'], $total );
				}
			}
		} finally {
			$this->owner->setStage( $collection, $from, false );
		}
		if ( ! $dryRun && 0 === $report['failed'] && ( 0 === $report['missing'] || $deleteMissing ) ) {
			$this->owner->setStage( $collection, $to );
			$report['applied'] = true;
		}
		return $report;
	}

	/**
	 * Compare one field of one object and write NF's value to ACF's rows when they differ.
	 *
	 * @param array<string,mixed>   $report        Report, updated.
	 * @param int|string            $id            ACF object ID.
	 * @param array<string,mixed>   $field         ACF field.
	 * @param array{0:bool,1:mixed} $nf            NF's held flag and value.
	 * @param array{0:bool,1:mixed} $acf           ACF's held flag and value.
	 * @param bool                  $dryRun        Write nothing.
	 * @param bool                  $deleteMissing Delete ACF's rows of a field NF holds no value for.
	 * @return void
	 */
	private function settle( array &$report, int|string $id, array $field, array $nf, array $acf, bool $dryRun, bool $deleteMissing ): void {
		if ( $nf[0] ) {
			if ( $acf[0] && array() === ValueComparer::diff( $acf[1], $nf[1] ) && ! self::blankButOther( $acf[1], $nf[1] ) ) {
				return;
			}
			$kind = 'written';
		} elseif ( $acf[0] && ! self::blank( $acf[1] ) ) {
			// An empty value ACF saved reads the same as none (NF keeps no empty marker for links or groups).
			$kind = 'missing';
		} else {
			return;
		}
		try {
			if ( 'written' === $kind && ! $dryRun ) {
				$this->quiet( fn() => $this->write( $id, $field, $nf[1] ) );
			} elseif ( 'missing' === $kind && $deleteMissing && ! $dryRun ) {
				$this->quiet( fn() => $this->remove( $id, $field ) );
				$kind = 'deleted';
			}
		} catch ( \Throwable $e ) {
			do_action( 'nfields/backfill/error', $e, $field, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$kind = 'failed';
		}
		++$report[ $kind ];
		if ( count( $report['list'] ) < self::MAX_LIST ) {
			$report['list'][] = array(
				'object' => $id,
				'field'  => (string) $field['name'],
				'kind'   => $kind,
			);
		}
	}

	/**
	 * Whether a raw value holds nothing: null, '', false (ACF's empty Series), or a list of such values. '0' is a value.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function blank( mixed $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $part ) {
				if ( ! self::blank( $part ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $value || '' === $value || false === $value;
	}

	/**
	 * Whether two lists that hold nothing differ in shape (other keys, or another count of empty rows).
	 *
	 * @param mixed $a Raw value.
	 * @param mixed $b Raw value.
	 * @return bool
	 */
	private static function blankButOther( mixed $a, mixed $b ): bool {
		return is_array( $a ) && is_array( $b ) && self::blank( $a ) && self::blank( $b ) && $a != $b; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- '' and null are the same nothing.
	}

	/**
	 * Top-level ACF fields of a collection.
	 *
	 * @param string $collection Collection key.
	 * @return array<int,mixed>
	 */
	private function fieldsOf( string $collection ): array {
		if ( null !== $this->fieldsOf ) {
			return (array) ( $this->fieldsOf )( $collection );
		}
		return \NFields\Plugin::registeredFields( $collection );
	}

	/**
	 * Raw read through ACF, and whether ACF (or NF answering for it) holds a value: the `_name` row names the field.
	 *
	 * @param int|string          $id    ACF object ID.
	 * @param array<string,mixed> $field ACF field.
	 * @return array{0:bool,1:mixed}
	 */
	private function read( int|string $id, array $field ): array {
		if ( null !== $this->read ) {
			return ( $this->read )( $id, $field );
		}
		// ACF caches loaded values per request; each side must be read fresh.
		if ( function_exists( 'acf_get_store' ) ) {
			acf_get_store( 'values' )->reset();
		}
		$ref    = acf_get_metadata( $id, (string) $field['name'], true );
		$source = (string) ( $field['__key'] ?? $field['key'] );
		if ( $ref !== $field['key'] && $ref !== $source ) {
			return array( false, null );
		}
		return array( true, acf_get_value( $id, $field ) );
	}

	/**
	 * Write a value through ACF.
	 *
	 * @param int|string          $id    ACF object ID.
	 * @param array<string,mixed> $field ACF field.
	 * @param mixed               $value Raw value.
	 * @return void
	 */
	private function write( int|string $id, array $field, mixed $value ): void {
		if ( null !== $this->write ) {
			( $this->write )( $id, $field, $value );
			return;
		}
		acf_update_value( $value, $id, $field );
	}

	/**
	 * Delete a value through ACF.
	 *
	 * @param int|string          $id    ACF object ID.
	 * @param array<string,mixed> $field ACF field.
	 * @return void
	 */
	private function remove( int|string $id, array $field ): void {
		if ( null !== $this->remove ) {
			( $this->remove )( $id, $field );
			return;
		}
		acf_delete_value( $id, $field );
	}

	/**
	 * Run a write with the bridge paused.
	 *
	 * @param \Closure $callback Write.
	 * @return mixed
	 */
	private function quiet( \Closure $callback ): mixed {
		return null !== $this->quiet ? ( $this->quiet )( $callback ) : Plugin::bridge()->paused( $callback );
	}

	/**
	 * ACF object IDs that hold any of the fields, in NF (any value, row or saved-empty marker of the fields or
	 * their sub-fields) or in ACF's rows (a `_name` reference naming the field).
	 *
	 * @param array<int,array<string,mixed>> $fields Top-level ACF fields.
	 * @return array<int,int|string>
	 */
	private function objects( array $fields ): array {
		if ( null !== $this->objects ) {
			return array_values( (array) ( $this->objects )( $fields ) );
		}
		$keys  = array();
		$names = array();
		foreach ( $fields as $field ) {
			$keys[]  = (string) $field['key'];
			$keys[]  = (string) ( $field['__key'] ?? $field['key'] );
			$names[] = '_' . (string) $field['name'];
		}
		$keys  = array_values( array_unique( $keys ) );
		$names = array_values( array_unique( $names ) );
		$found = array();
		foreach ( $this->nfieldsObjects( $keys ) as [ $type, $id ] ) {
			$found[ $type ][ $id ] = true;
		}
		foreach ( $this->acfObjects( $names, $keys ) as [ $type, $id ] ) {
			$found[ $type ][ $id ] = true;
		}
		ksort( $found );
		$out = array();
		foreach ( $found as $type => $ids ) {
			$ids = $this->existing( (int) $type, array_keys( $ids ) );
			sort( $ids );
			foreach ( $ids as $id ) {
				$acfId = match ( ObjectType::tryFrom( (int) $type ) ) {
					ObjectType::Post    => (int) $id,
					ObjectType::Term    => 'term_' . $id,
					ObjectType::User    => 'user_' . $id,
					ObjectType::Comment => 'comment_' . $id,
					ObjectType::Option  => 'options',
					default             => null,
				};
				if ( null !== $acfId ) {
					$out[] = $acfId;
				}
			}
		}
		return $out;
	}

	/**
	 * The IDs among these that still exist: rows left by a deleted object are not written back.
	 *
	 * @param int   $type Object type value.
	 * @param int[] $ids  IDs.
	 * @return int[]
	 */
	private function existing( int $type, array $ids ): array {
		global $wpdb;
		$tables = array(
			ObjectType::Post->value    => array( $wpdb->posts, 'ID' ),
			ObjectType::Term->value    => array( $wpdb->terms, 'term_id' ),
			ObjectType::User->value    => array( $wpdb->users, 'ID' ),
			ObjectType::Comment->value => array( $wpdb->comments, 'comment_ID' ),
		);
		if ( ! isset( $tables[ $type ] ) ) {
			return $ids;
		}
		[ $table, $column ] = $tables[ $type ];
		$out                = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 1000 ) as $chunk ) {
			// Core table, so $wpdb (ADR-0009); the IDs are integers.
			$found = $wpdb->get_col( "SELECT {$column} FROM {$table} WHERE {$column} IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			foreach ( (array) $found as $id ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Objects holding NF data for the fields with these keys or any of their sub-fields.
	 *
	 * @param string[] $keys Top-level field keys.
	 * @return array<int,array{0:int,1:int}> Object type value and ID.
	 */
	private function nfieldsObjects( array $keys ): array {
		$db       = Plugin::db();
		$children = array();
		$ids      = array();
		foreach ( $db->select( 'SELECT field_id, field_key, parent_id FROM ' . $db->table( 'nfields_fields' ) ) as $row ) {
			$children[ (int) $row['parent_id'] ][] = (int) $row['field_id'];
			if ( 0 === (int) $row['parent_id'] && in_array( (string) $row['field_key'], $keys, true ) ) {
				$ids[] = (int) $row['field_id'];
			}
		}
		for ( $i = 0; $i < count( $ids ); $i++ ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found,Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed -- The list grows while walked.
			foreach ( $children[ $ids[ $i ] ] ?? array() as $child ) {
				$ids[] = $child;
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		$in     = implode( ', ', array_fill( 0, count( $ids ), '?' ) );
		$parts  = array();
		$params = array();
		$tables = array( 'nfields_rows' );
		foreach ( DataTable::cases() as $t ) {
			if ( $t->hasValues() ) {
				$tables[] = $t->table();
			}
		}
		foreach ( $tables as $table ) {
			$parts[] = 'SELECT object_type, object_id FROM ' . $db->table( $table ) . ' WHERE field_id IN (' . $in . ')';
			array_push( $params, ...$ids );
		}
		$out = array();
		foreach ( $db->select( implode( ' UNION ', $parts ), $params ) as $row ) {
			$out[] = array( (int) $row['object_type'], (int) $row['object_id'] );
		}
		return $out;
	}

	/**
	 * Objects whose ACF rows hold the fields: a `_name` reference row naming one of the keys.
	 *
	 * @param string[] $names Reference row names (`_name`).
	 * @param string[] $keys  Field keys.
	 * @return array<int,array{0:int,1:int}> Object type value and ID.
	 */
	private function acfObjects( array $names, array $keys ): array {
		global $wpdb;
		$tables = array(
			ObjectType::Post->value    => array( $wpdb->postmeta, 'post_id' ),
			ObjectType::Term->value    => array( $wpdb->termmeta, 'term_id' ),
			ObjectType::User->value    => array( $wpdb->usermeta, 'user_id' ),
			ObjectType::Comment->value => array( $wpdb->commentmeta, 'comment_id' ),
		);
		$n      = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$k      = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$out    = array();
		// Core tables, so $wpdb (ADR-0009).
		foreach ( $tables as $type => [ $table, $column ] ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$column} FROM {$table} WHERE meta_key IN ({$n}) AND meta_value IN ({$k})", ...$names, ...$keys ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( (array) $ids as $id ) {
				$out[] = array( $type, (int) $id );
			}
		}
		$options = array_map( static fn( string $name ): string => '_options' . $name, $names );
		$found   = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name IN (" . implode( ', ', array_fill( 0, count( $options ), '%s' ) ) . ") AND option_value IN ({$k}) LIMIT 1", ...$options, ...$keys ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( null !== $found ) {
			$out[] = array( ObjectType::Option->value, 0 );
		}
		return $out;
	}
}
