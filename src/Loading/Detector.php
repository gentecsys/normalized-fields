<?php
/**
 * N+1 detector for single-object field loads (WP 3.5e).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Loading;

defined( 'ABSPATH' ) || exit;

/**
 * Counts field loads that hit one object only. When the same field is read for more than THRESHOLD
 * different objects one at a time, it fires `nfields/debug/n_plus_one` once for that field. Active only in
 * debug mode: WP_DEBUG, Query Monitor for a user who may view it, or the `nfields/debug/enabled` filter.
 *
 * Counts last for the whole request. They are not cleared by `nfields/loading/flush` (chunks, switch_blog), so a
 * loop that flushes between reads is still caught and still reported once.
 */
final class Detector {

	/**
	 * Lone loads that are tolerated per field.
	 */
	public const THRESHOLD = 5;

	/**
	 * Caller frames passed in the trail.
	 */
	private const TRAIL = 5;

	/**
	 * Distinct objects loaded alone ("blog:post"), by kind and field key.
	 *
	 * @var array<string,array<string,true>>
	 */
	private array $lone = array();

	/**
	 * Fields already reported this request, by kind and field key.
	 *
	 * @var array<string,true>
	 */
	private array $reported = array();

	/**
	 * Cached result of enabled(), once the current user is known.
	 *
	 * @var bool|null
	 */
	private ?bool $enabled = null;

	/**
	 * Whether detection is on. The result is kept for the request once `init` has run.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		if ( null !== $this->enabled ) {
			return $this->enabled;
		}
		$on = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || self::queryMonitorActive();
		$on = (bool) apply_filters( 'nfields/debug/enabled', $on ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( did_action( 'init' ) ) {
			$this->enabled = $on;
		}
		return $on;
	}

	/**
	 * Note a load that read one object.
	 *
	 * @param string $field   Field key.
	 * @param int    $post_id Object ID.
	 * @param string $kind    'value' for a field value, 'rows' for Series rows.
	 * @return void
	 */
	public function note( string $field, int $post_id, string $kind = 'value' ): void {
		$slot = $kind . ':' . $field;
		if ( isset( $this->reported[ $slot ] ) || ! $this->enabled() ) {
			return;
		}
		$this->lone[ $slot ][ get_current_blog_id() . ':' . $post_id ] = true;

		$count = count( $this->lone[ $slot ] );
		if ( $count <= self::THRESHOLD ) {
			return;
		}
		$this->reported[ $slot ] = true;
		unset( $this->lone[ $slot ] );
		/**
		 * A field was read one object at a time more than five times in a request. Fires once per field and kind.
		 *
		 * @param string $field  Field key.
		 * @param int    $count  Objects loaded alone.
		 * @param array  $caller First frame outside NF and WordPress core: 'file' and 'line' ('' and 0 when none),
		 *                       plus 'trail', the first few such frames as array( 'file' => ..., 'line' => ... ).
		 * @param string $kind   'value' for a field value, 'rows' for Series rows.
		 */
		do_action( 'nfields/debug/n_plus_one', $field, $count, $this->caller(), $kind ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Forget counts and reports (a new request scope). Not called on `nfields/loading/flush`.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->lone     = array();
		$this->reported = array();
		$this->enabled  = null;
	}

	/**
	 * Pick the calling code from backtrace frames: frames in NF's own code, WordPress core and Composer
	 * vendor directories are skipped. Paths are compared with forward slashes, so Windows paths match too.
	 *
	 * @internal Public for tests.
	 *
	 * @param array<int,array<string,mixed>> $frames Backtrace frames.
	 * @param string                         $root   NF plugin directory.
	 * @return array{file:string,line:int,trail:array<int,array{file:string,line:int}>}
	 */
	public static function pick( array $frames, string $root ): array {
		$root  = rtrim( wp_normalize_path( $root ), '/' ) . '/';
		$trail = array();
		foreach ( $frames as $frame ) {
			$file = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			if ( '' === $file || self::internal( $file, $root ) ) {
				continue;
			}
			$trail[] = array(
				'file' => (string) $frame['file'],
				'line' => (int) ( $frame['line'] ?? 0 ),
			);
			if ( count( $trail ) >= self::TRAIL ) {
				break;
			}
		}
		return array(
			'file'  => $trail[0]['file'] ?? '',
			'line'  => $trail[0]['line'] ?? 0,
			'trail' => $trail,
		);
	}

	/**
	 * Whether Query Monitor is loaded and the current user may view its output.
	 *
	 * @return bool
	 */
	private static function queryMonitorActive(): bool {
		// Query Monitor maps its own meta capability to manage_options (manage_network_options on multisite).
		return class_exists( 'QM_Collectors', false ) && did_action( 'init' ) && current_user_can( 'view_query_monitor' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
	}

	/**
	 * Whether a normalised path is NF's own code, WordPress core, or a Composer dependency.
	 *
	 * @param string $file Normalised file path.
	 * @param string $root Normalised NF directory, with a trailing slash.
	 * @return bool
	 */
	private static function internal( string $file, string $root ): bool {
		if ( str_starts_with( $file, $root . 'src/' ) || $file === $root . 'normalized-fields.php' ) {
			return true;
		}
		return str_contains( $file, '/wp-includes/' ) || str_contains( $file, '/wp-admin/' ) || str_contains( $file, '/vendor/' );
	}

	/**
	 * First frames outside NF's own code.
	 *
	 * @return array{file:string,line:int,trail:array<int,array{file:string,line:int}>}
	 */
	private function caller(): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		return self::pick( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), dirname( __DIR__, 2 ) );
	}
}
