<?php
/**
 * Site mode detection and field ownership.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Answers "who owns this field right now?" from the stored site mode and the per-collection stages.
 *
 * Nothing is detected on a request: `refresh()` runs on activation and after a schema upgrade only.
 * With no stored mode (a site that has not been activated or upgraded since this existed) NF owns nothing,
 * so behaviour is unchanged until detection has run.
 */
final class Ownership {

	public const MODE_OPTION   = 'nf_site_mode';
	public const STAGES_OPTION = 'nf_collection_stages';

	/**
	 * Memoised stage map.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $stages = null;

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $collectionOf Collection key of a field key: fn( string ): string ('' when unknown).
	 */
	public function __construct( private ?\Closure $collectionOf = null ) {}

	/**
	 * The stage map anyOwned() last answered for, and its answer.
	 *
	 * @var array{0:array<string,string>,1:bool}|null
	 */
	private ?array $anyOwned = null;

	/**
	 * Detect the mode of this site.
	 *
	 * @param bool $acfActive  Whether ACF or SCF is active.
	 * @param bool $acfData    Whether ACF definitions exist (field group posts or acf-json files).
	 * @return SiteMode
	 */
	public static function detect( bool $acfActive, bool $acfData ): SiteMode {
		if ( $acfActive ) {
			return SiteMode::Bridge;
		}
		return $acfData ? SiteMode::AcfDataOnly : SiteMode::Native;
	}

	/**
	 * Detect from the running site and store the result.
	 *
	 * @return SiteMode
	 */
	public static function refresh(): SiteMode {
		$mode = self::detect( defined( 'ACF_VERSION' ), self::hasAcfData() );
		update_option( self::MODE_OPTION, $mode->value, true );
		return $mode;
	}

	/**
	 * Whether ACF definitions exist: field group or field posts (any status), or acf-json files in the theme.
	 *
	 * @return bool
	 */
	public static function hasAcfData(): bool {
		global $wpdb;
		$found = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('acf-field-group','acf-field') LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null !== $found && '' !== $found ) {
			return true;
		}
		$dirs = array_unique( array( get_stylesheet_directory(), get_template_directory() ) );
		foreach ( $dirs as $dir ) {
			$files = glob( trailingslashit( $dir ) . 'acf-json/*.json' );
			if ( is_array( $files ) && array() !== $files ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stored mode, or null when detection has not run yet.
	 *
	 * @return SiteMode|null
	 */
	public function mode(): ?SiteMode {
		$value = get_option( self::MODE_OPTION, '' );
		return is_string( $value ) ? SiteMode::tryFrom( $value ) : null;
	}

	/**
	 * Stage of a collection on a bridge site (shadow until set).
	 *
	 * @param string $collection Collection (group) key.
	 * @return Stage
	 */
	public function stage( string $collection ): Stage {
		$stages = $this->stageMap();
		return Stage::tryFrom( $stages[ $collection ] ?? '' ) ?? Stage::Shadow;
	}

	/**
	 * Set a collection's stage.
	 *
	 * @param string $collection Collection key.
	 * @param Stage  $stage      Stage.
	 * @return void
	 */
	public function setStage( string $collection, Stage $stage ): void {
		$stages                = $this->stageMap();
		$stages[ $collection ] = $stage->value;
		update_option( self::STAGES_OPTION, $stages, true );
		$this->stages = $stages;
	}

	/**
	 * Whether a collection's values are owned by NF.
	 *
	 * @param string $collection Collection key.
	 * @return bool
	 */
	public function ownsCollection( string $collection ): bool {
		return match ( $this->mode() ) {
			SiteMode::Native => true,
			SiteMode::Bridge => '' !== $collection && $this->stage( $collection )->ownsValues(),
			default          => false,
		};
	}

	/**
	 * Whether NF owns a field: an array lookup on the stored mode and stages.
	 *
	 * @param string $fieldKey Field key.
	 * @return bool
	 */
	public function owns( string $fieldKey ): bool {
		$mode = $this->mode();
		if ( SiteMode::Native === $mode ) {
			return true;
		}
		if ( SiteMode::Bridge !== $mode || null === $this->collectionOf ) {
			return false;
		}
		return $this->ownsCollection( (string) ( $this->collectionOf )( $fieldKey ) );
	}

	/**
	 * Whether NF owns anything on this site (decides the default of the meta and query filters).
	 *
	 * @return bool
	 */
	public function anyOwned(): bool {
		return $this->anyOwnedIn( $this->mode() );
	}

	/**
	 * Whether NF owns anything under a mode already read (saves an option read on hot paths).
	 *
	 * @param SiteMode|null $mode Stored mode.
	 * @return bool
	 */
	public function anyOwnedIn( ?SiteMode $mode ): bool {
		if ( SiteMode::Bridge !== $mode ) {
			return SiteMode::Native === $mode;
		}
		// Asked on every meta read: computed once per stage map.
		$stages = $this->stageMap();
		if ( null === $this->anyOwned || $this->anyOwned[0] !== $stages ) {
			$this->anyOwned = array( $stages, array() !== array_filter( $stages, static fn( string $s ): bool => Stage::tryFrom( $s )?->ownsValues() ?? false ) );
		}
		return $this->anyOwned[1];
	}

	/**
	 * Whether every field is NF-owned (native sites).
	 *
	 * @return bool
	 */
	public function ownsAll(): bool {
		return SiteMode::Native === $this->mode();
	}

	/**
	 * Stored stage map.
	 *
	 * @return array<string,string>
	 */
	private function stageMap(): array {
		if ( null === $this->stages ) {
			$stored       = get_option( self::STAGES_OPTION, array() );
			$this->stages = is_array( $stored ) ? array_map( 'strval', $stored ) : array();
		}
		return $this->stages;
	}
}
