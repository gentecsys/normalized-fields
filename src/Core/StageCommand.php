<?php
/**
 * WP-CLI: wp nfields stage (WP 3.18).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core;

use NFields\Install\Upgrader;
use NFields\Migration\AcfSource;
use NFields\Migration\BackFill;
use NFields\Migration\MetaBackup;
use NFields\Migration\SwitchReport;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Show or set the stage of collections on a bridge site.
 */
final class StageCommand {

	/**
	 * Constructor (WP-CLI builds it with no arguments).
	 *
	 * @param Ownership|null $owner       Ownership service.
	 * @param BackFill|null  $backfill    Back-fill.
	 * @param \Closure|null  $collections Every collection key: fn(): string[]. Defaults to ACF's field groups and the stored stages.
	 * @param \Closure|null  $acfLoaded   Whether ACF itself is loaded: fn(): bool.
	 * @param SwitchReport   $readiness   What stands between a collection and standalone.
	 * @param MetaBackup     $backup      Moves the collection's core meta rows out at standalone.
	 * @param \Closure|null  $fields      Top-level fields of a collection: fn( string ): array. Defaults to ACF's.
	 * @param \Closure|null  $mirrored    Field keys the postmeta mirror keeps: fn(): string[]. Defaults to the mirror's.
	 */
	public function __construct( private ?Ownership $owner = null, private ?BackFill $backfill = null, private ?\Closure $collections = null, private ?\Closure $acfLoaded = null, private SwitchReport $readiness = new SwitchReport(), private MetaBackup $backup = new MetaBackup(), private ?\Closure $fields = null, private ?\Closure $mirrored = null ) {}

	/**
	 * Show the collection stages, or move collections to a stage.
	 *
	 * Moving a collection from read-nf or standalone back to shadow or verify first writes the values NF holds
	 * back to ACF's rows where they differ (the back-fill), then stores the stage. When a field has rows in ACF
	 * but no value in NF (it was deleted while NF owned it), or a write fails, the stage is left as it was and
	 * the fields are listed. ACF must be active for the back-fill.
	 *
	 * Moving a collection to standalone is refused while it holds flexible content, or while a field that code reads
	 * with raw SQL, or of a type NF does not know, has no decision (see the Tools screen). It then moves the collection's
	 * core meta rows that the postmeta mirror does not keep (values and `_name` references) into NF's backup table;
	 * restore them with `wp nfields meta-backup restore <collection>`.
	 *
	 * ## OPTIONS
	 *
	 * [<collection>]
	 * : Collection (field group) key. Leave out with --all.
	 *
	 * [<stage>]
	 * : shadow, verify, read-nf or standalone.
	 *
	 * [--all]
	 * : Every collection.
	 *
	 * [--dry-run]
	 * : Report what the back-fill would write; change nothing.
	 *
	 * [--delete-missing]
	 * : Also delete ACF's rows of fields NF holds no value for.
	 *
	 * [--skip-backfill]
	 * : Move back to shadow or verify without writing NF's values to ACF's rows.
	 *
	 * [--keep-meta]
	 * : Moving to standalone: leave the collection's core meta rows where they are (they stay as dead weight in wp_postmeta).
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields stage
	 *     wp nfields stage group_5f1a2b read-nf
	 *     wp nfields stage --all shadow --dry-run
	 *
	 * @param string[]                  $args  Positional arguments.
	 * @param array<string,string|bool> $assoc Options.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc ): void {
		$owner = $this->owner ?? Plugin::ownership();
		$all   = isset( $assoc['all'] );
		if ( array() === $args && ! $all ) {
			$this->listStages( $owner );
			return;
		}
		$stage = Stage::tryFrom( (string) ( $all ? ( $args[0] ?? '' ) : ( $args[1] ?? '' ) ) );
		if ( null === $stage ) {
			\WP_CLI::error( 'Name a stage: shadow, verify, read-nf or standalone. Usage: wp nfields stage <collection> <stage>, or wp nfields stage --all <stage>.' );
		}
		if ( ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind. Run wp nfields upgrade first.' );
		}
		$mode = $owner->mode();
		if ( SiteMode::Bridge !== $mode ) {
			\WP_CLI::warning( sprintf( 'The site mode is %s: stages take effect on bridge sites only.', null === $mode ? 'not detected' : $mode->value ) );
		}
		$dryRun  = isset( $assoc['dry-run'] );
		$refused = 0;
		foreach ( $all ? $this->collections( $owner ) : array( (string) $args[0] ) as $collection ) {
			$refused += $this->move( $owner, $collection, $stage, $dryRun, isset( $assoc['delete-missing'] ), isset( $assoc['skip-backfill'] ), isset( $assoc['keep-meta'] ) ) ? 0 : 1;
		}
		if ( $refused > 0 ) {
			\WP_CLI::error( sprintf( '%d collection(s) not moved.', $refused ) );
		}
		\WP_CLI::success( $dryRun ? 'Dry run: nothing changed.' : 'Done.' );
	}

	/**
	 * Move one collection.
	 *
	 * @param Ownership $owner         Ownership.
	 * @param string    $collection    Collection key.
	 * @param Stage     $to            Target stage.
	 * @param bool      $dryRun        Change nothing.
	 * @param bool      $deleteMissing Delete ACF's rows of fields NF holds no value for.
	 * @param bool      $skip          Skip the back-fill.
	 * @param bool      $keepMeta      Leave the core meta rows in place at standalone.
	 * @return bool False when the collection was refused.
	 */
	private function move( Ownership $owner, string $collection, Stage $to, bool $dryRun, bool $deleteMissing, bool $skip, bool $keepMeta = false ): bool {
		$from = $owner->stage( $collection );
		if ( $from === $to ) {
			\WP_CLI::log( sprintf( '%s: already %s.', $collection, $to->value ) );
			return true;
		}
		$blockers = Stage::Standalone === $to ? $this->blockers( $collection ) : array();
		if ( array() !== $blockers ) {
			foreach ( $blockers as $text ) {
				\WP_CLI::warning( sprintf( '%s: not moved to standalone. %s', $collection, $text ) );
			}
			return false;
		}
		if ( ! BackFill::needed( $from, $to ) || $skip ) {
			if ( $dryRun ) {
				\WP_CLI::log( sprintf( '%s: would move %s -> %s.', $collection, $from->value, $to->value ) );
				if ( Stage::Standalone === $to ) {
					$this->backUpMeta( $collection, $keepMeta, true );
				}
				return true;
			}
			if ( Stage::Standalone === $to && ! $this->backUpMeta( $collection, $keepMeta ) ) {
				return false;
			}
			$owner->setStage( $collection, $to );
			\WP_CLI::log( sprintf( '%s: %s -> %s.', $collection, $from->value, $to->value ) );
			if ( BackFill::needed( $from, $to ) ) {
				\WP_CLI::warning( sprintf( '%s: moved without a back-fill. ACF now reads its own rows, which miss any edit made only in NF.', $collection ) );
			}
			return true;
		}
		if ( ! ( null !== $this->acfLoaded ? ( $this->acfLoaded )() : BackFill::available() ) ) {
			\WP_CLI::warning( sprintf( '%s: ACF is not active. Activate ACF (it reads these values after the move) and run this again, or pass --skip-backfill.', $collection ) );
			return false;
		}
		$report = ( $this->backfill ?? new BackFill( $owner ) )->run( $collection, $to, $dryRun, $deleteMissing );
		foreach ( $report['list'] as $item ) {
			\WP_CLI::log( sprintf( '  object %s, field %s: %s', (string) $item['object'], $item['field'], $item['kind'] ) );
		}
		\WP_CLI::log(
			sprintf(
				'%s: %d object(s), %d value(s) compared, %d %s back to ACF, %d deleted, %d only in ACF, %d failed.',
				$collection,
				$report['objects'],
				$report['fields'],
				$report['written'],
				$dryRun ? 'to write' : 'written',
				$report['deleted'],
				$report['missing'],
				$report['failed']
			)
		);
		if ( $report['applied'] ) {
			\WP_CLI::log( sprintf( '%s: %s -> %s.', $collection, $from->value, $to->value ) );
			return true;
		}
		if ( $dryRun ) {
			return true;
		}
		\WP_CLI::warning(
			sprintf(
				'%s: left at %s. %s',
				$collection,
				$from->value,
				$report['failed'] > 0 ? 'Some writes failed (see the nfields/backfill/error action).' : 'Fields listed as "missing" have rows in ACF but no value in NF; pass --delete-missing to delete them.'
			)
		);
		return false;
	}

	/**
	 * Move the collection's unmirrored core meta rows into the backup (or count them on a dry run).
	 *
	 * @param string $collection Collection key.
	 * @param bool   $keep       Leave the rows where they are.
	 * @param bool   $dryRun     Count only.
	 * @return bool False when the move failed and the stage must stay.
	 */
	private function backUpMeta( string $collection, bool $keep, bool $dryRun = false ): bool {
		if ( $keep ) {
			\WP_CLI::warning( sprintf( '%s: its meta rows stay in the core meta tables (--keep-meta); nothing reads them any more.', $collection ) );
			return true;
		}
		$fields = null !== $this->fields ? ( $this->fields )( $collection ) : ( ( new AcfSource() )->only( $collection )[0]['fields'] ?? array() );
		$keys   = null !== $this->mirrored ? ( $this->mirrored )() : Plugin::mirror()->mirroredKeys();
		$report = $this->backup->move( $collection, array_values( array_filter( (array) $fields, 'is_array' ) ), $keys, get_current_user_id(), $dryRun );
		if ( null === $report ) {
			\WP_CLI::warning( sprintf( '%s: the NF schema is behind; its meta rows were not moved.', $collection ) );
			return false;
		}
		\WP_CLI::log( sprintf( '%s: %s %d meta row(s) of %d object(s) %s.', $collection, $dryRun ? 'would move' : 'moved', $report['rows'], $report['objects'], 'into the NF meta backup' ) );
		if ( $report['shared'] > 0 ) {
			\WP_CLI::log( sprintf( '%s: %d user meta row(s) stay where they are: every site of the network shares them.', $collection, $report['shared'] ) );
		}
		if ( $report['failed'] > 0 ) {
			\WP_CLI::warning( sprintf( '%s: %d meta row(s) could not be moved; the stage is left as it was. Run it again.', $collection, $report['failed'] ) );
			return false;
		}
		return true;
	}

	/**
	 * Why a collection cannot go standalone yet. Refused too when its fields are not loaded: nothing can be checked.
	 *
	 * @param string $key Collection key.
	 * @return string[]
	 */
	private function blockers( string $key ): array {
		$collection = $this->readiness->collection( $key );
		if ( null === $collection ) {
			return array( 'Its fields are not loaded, so they cannot be checked. Check the key, and that ACF is active.' );
		}
		$names = static fn( string $decision ): string => implode(
			', ',
			array_map(
				static fn( array $f ): string => $f['name'] . ' (' . ( array() === $f['places'] ? 'type ' . $f['type'] : 'read in ' . $f['places'][0] ) . ')',
				array_filter( $collection['fields'], static fn( array $f ): bool => $f['decision'] === $decision )
			)
		);
		$texts = array(
			SwitchReport::FLEXIBLE  => 'It holds flexible content, which NF does not store.',
			SwitchReport::UNDECIDED => 'These fields need a decision (mirror, adapter or unsupported): ' . $names( '' ) . '.',
			SwitchReport::NO_MIRROR => 'These fields are set to mirror, but wp_postmeta is not kept current for standalone collections: ' . $names( 'mirror' ) . '. Run "wp option update nfields_write_both owned", or decide again.',
		);
		return array_values( array_intersect_key( $texts, array_flip( $collection['blockers'] ) ) );
	}

	/**
	 * Print every collection with its stage.
	 *
	 * @param Ownership $owner Ownership.
	 * @return void
	 */
	private function listStages( Ownership $owner ): void {
		$mode = $owner->mode();
		\WP_CLI::log( sprintf( 'Site mode: %s. Write-both: %s.', null === $mode ? 'not detected' : $mode->value, $owner->writeBothSetting() ) );
		foreach ( $this->collections( $owner ) as $collection ) {
			$group = function_exists( 'acf_get_field_group' ) ? acf_get_field_group( $collection ) : null;
			$title = is_array( $group ) ? (string) ( $group['title'] ?? '' ) : '';
			\WP_CLI::log( sprintf( '%s  %s  %s', $collection, $owner->stage( $collection )->value, $title ) );
		}
	}

	/**
	 * Every collection key: ACF's field groups and any with a stored stage.
	 *
	 * @param Ownership $owner Ownership.
	 * @return string[]
	 */
	private function collections( Ownership $owner ): array {
		if ( null !== $this->collections ) {
			return array_map( 'strval', (array) ( $this->collections )() );
		}
		$keys = array_keys( $owner->stages() );
		if ( function_exists( 'acf_get_field_groups' ) ) {
			foreach ( (array) acf_get_field_groups() as $group ) {
				if ( is_array( $group ) && ! empty( $group['key'] ) ) {
					$keys[] = (string) $group['key'];
				}
			}
		}
		$keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
		sort( $keys );
		return $keys;
	}
}
