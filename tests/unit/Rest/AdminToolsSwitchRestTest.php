<?php
/**
 * `nfields/v1/admin/tools/switch` and the standalone guard of `wp nfields stage`.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.WP.AlternativeFunctions

use NFields\Core\Jobs\JobRunner;
use NFields\Core\Ownership;
use NFields\Core\Stage;
use NFields\Core\StageCommand;
use NFields\Install\Upgrader;
use NFields\Migration\AcfSource;
use NFields\Migration\PostmetaReaders;
use NFields\Migration\ScanReport;
use NFields\Migration\SwitchDecisions;
use NFields\Migration\SwitchReport;
use NFields\Pivot\SlotSync;
use NFields\Rest\AdminToolsController;

require_once dirname( __DIR__ ) . '/Core/JobCommandTestCli.php';

/**
 * Flagged fields need a decision, recorded with user and time, before their collection goes standalone.
 */
class AdminToolsSwitchRestTest extends WP_UnitTestCase {

	/**
	 * Directory with the code to search.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Code that reads fields with raw SQL.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->dir = get_temp_dir() . 'nfields-switch-' . wp_generate_password( 6, false );
		mkdir( $this->dir );
		$this->code( 'report.php', "<?php\n// price_note is only named in a comment.\n\$wpdb->get_col( \"SELECT meta_value FROM {\$wpdb->postmeta}\n\tWHERE meta_key = 'Price' OR meta_key LIKE 'hours\\_%'\" );\n" );
		$this->code( 'any.php', "<?php\n\$wpdb->query( \"DELETE FROM {\$wpdb->postmeta} WHERE post_id = 1\" );\n" );
		$this->code( 'api.php', "<?php\necho get_post_meta( 1, 'plain', true );\n" );
	}

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		array_map( 'unlink', (array) glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Write a file to search.
	 *
	 * @param string $name File name.
	 * @param string $code Source.
	 */
	private function code( string $name, string $code ): void {
		file_put_contents( $this->dir . '/' . $name, $code );
	}

	/**
	 * Field groups as ACF would give them.
	 *
	 * @param bool $on Whether ACF counts as active.
	 * @return AcfSource
	 */
	private function source( bool $on = true ): AcfSource {
		return new class( $on ) extends AcfSource {
			/**
			 * Constructor.
			 *
			 * @param bool $on Available.
			 */
			public function __construct( private bool $on ) {}

			/**
			 * Available.
			 *
			 * @return bool
			 */
			public function available(): bool {
				return $this->on;
			}

			/**
			 * Groups.
			 *
			 * @return array<int,array<string,mixed>>
			 */
			public function groups(): array {
				$field = static fn( string $key, string $name, string $type, array $sub = array() ): array => array( 'key' => $key, 'name' => $name, 'label' => ucfirst( $name ), 'type' => $type ) + ( array() === $sub ? array() : array( 'sub_fields' => $sub ) );
				return array(
					array( 'key' => 'group_a', 'title' => 'A', 'fields' => array( $field( 'field_Price', 'Price', 'number' ), $field( 'field_note', 'price_note', 'text' ), $field( 'field_hours', 'hours', 'repeater', array( $field( 'field_cal', 'cal', 'calendar_pro' ) ) ) ) ),
					array( 'key' => 'group_b', 'title' => 'B', 'fields' => array( $field( 'field_plain', 'plain', 'text' ) ) ),
					array( 'key' => 'group_c', 'title' => 'C', 'fields' => array( $field( 'field_flex', 'flex', 'flexible_content' ) ) ),
				);
			}
		};
	}

	/**
	 * A report over the test code.
	 *
	 * @param bool $acf Whether ACF is active.
	 * @return SwitchReport
	 */
	private function report( bool $acf = true ): SwitchReport {
		return new SwitchReport( $this->source( $acf ), new SwitchDecisions(), new PostmetaReaders( array( 'themes/t' => $this->dir ) ) );
	}

	/**
	 * Register the routes and sign in as an administrator.
	 *
	 * @param bool $acf Whether ACF is active.
	 */
	private function boot( bool $acf = true ): void {
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminToolsController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		( new AdminToolsController( new JobRunner( array() ), new ScanReport( $this->source( $acf ), false ), new SlotSync(), $this->report( $acf ) ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Ada' ) ) );
	}

	/**
	 * Send a request.
	 *
	 * @param string              $method Method.
	 * @param array<string,mixed> $body   JSON body.
	 * @param bool                $fresh  Search the code again.
	 * @return WP_REST_Response
	 */
	private function send( string $method, array $body = array(), bool $fresh = false ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/tools/switch' );
		if ( 'POST' === $method ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		} elseif ( $fresh ) {
			$request->set_query_params( array( 'fresh' => '1' ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Run `wp nfields stage`.
	 *
	 * @param string $collection Collection key.
	 * @return string[] Lines.
	 */
	private function standalone( string $collection ): array {
		WP_CLI::$lines = array();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		update_option( Ownership::MODE_OPTION, 'bridge' );
		try {
			( new StageCommand( new Ownership(), null, null, null, $this->report() ) )( array( $collection, 'standalone' ), array() );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		return WP_CLI::$lines;
	}

	/**
	 * Fields named in a file with raw SQL and fields of unknown types are flagged, with the place or type.
	 */
	public function test_lists_flagged_fields(): void {
		$this->boot();
		$response = $this->send( 'GET' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$data = $response->get_data();
		$this->assertSame(
			array( 'field_Price' => array( 'sql' ), 'field_hours' => array( 'sql' ), 'field_cal' => array( 'type' ) ),
			array_column( $data['collections'][0]['fields'], 'reasons', 'key' )
		);
		$this->assertSame( array( 'themes/t/report.php:4' ), $data['collections'][0]['fields'][0]['places'] );
		$this->assertSame( array( array( 'undecided' ), array(), array( 'flexible' ) ), array_column( $data['collections'], 'blockers' ) );
		$this->assertSame( array( array( 'themes/t/any.php:2' ), 1 ), array( $data['other'], $data['other_total'] ) );
	}

	/**
	 * A decision is stored with user and time; a new reason asks again.
	 */
	public function test_decide(): void {
		$this->boot();
		$field = $this->send( 'POST', array( 'field_key' => 'field_Price', 'decision' => 'unsupported' ) )->get_data()['collections'][0]['fields'][0];
		$this->assertSame( array( 'unsupported', 'Ada' ), array( $field['decision'], $field['decided_by'] ) );
		$this->assertNotSame( '', $field['decided_at'] );

		$this->send( 'POST', array( 'field_key' => 'field_cal', 'decision' => 'adapter' ) );
		$decided = fn(): array => array_column( $this->send( 'GET', array(), true )->get_data()['collections'][0]['fields'], 'decision', 'key' );
		$this->assertSame( array( 'field_Price' => 'unsupported', 'field_hours' => '', 'field_cal' => 'adapter' ), $decided() );
		( new SwitchDecisions() )->decide( 'field_Price', 'unsupported', array( 'type' ), 1 );
		$this->assertSame( '', $decided()['field_Price'], 'It was decided before code read the field.' );
	}

	/**
	 * Bad input is refused and nothing is stored.
	 */
	public function test_refuses_bad_input(): void {
		$this->boot();
		foreach ( array( array( 'field_Price', 'later' ), array( 'field_plain', 'mirror' ), array( array( 'x' ), 'mirror' ) ) as [ $key, $decision ] ) {
			$this->assertSame( 400, $this->send( 'POST', array( 'field_key' => $key, 'decision' => $decision ) )->get_status() );
		}
		$this->assertSame( array(), ( new SwitchDecisions() )->all() );
	}

	/**
	 * Only administrators, and only with ACF.
	 */
	public function test_needs_acf_and_admin(): void {
		$this->boot( false );
		$this->assertSame( 409, $this->send( 'GET' )->get_status() );
		$this->assertSame( 409, $this->send( 'POST', array( 'field_key' => 'field_Price', 'decision' => 'mirror' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( 'GET' )->get_status() );
		$this->assertSame( 403, $this->send( 'POST' )->get_status() );
	}

	/**
	 * The command refuses until every flagged field is decided, and until a mirror is really kept.
	 */
	public function test_stage_command_guard(): void {
		$this->assertStringContainsString( 'need a decision (mirror, adapter or unsupported): Price (read in themes/t/report.php:4), hours (read in themes/t/report.php:4), cal (type calendar_pro).', $this->standalone( 'group_a' )[0] );
		$this->assertStringContainsString( 'flexible content', $this->standalone( 'group_c' )[0] );
		$this->assertStringContainsString( 'not loaded', $this->standalone( 'group_gone' )[0] );
		$this->assertContains( 'group_b: shadow -> standalone.', $this->standalone( 'group_b' ) );

		$report = $this->report();
		foreach ( array( 'field_Price' => 'mirror', 'field_hours' => 'unsupported', 'field_cal' => 'adapter' ) as $key => $decision ) {
			$this->assertTrue( $report->decide( $key, $decision, 1 ) );
		}
		$this->assertStringContainsString( 'nfields_write_both owned', $this->standalone( 'group_a' )[0] );
		$this->assertSame( Stage::Shadow, ( new Ownership() )->stage( 'group_a' ) );
		update_option( Ownership::WRITE_BOTH_OPTION, Ownership::WRITE_BOTH_OWNED );
		$this->assertContains( 'group_a: shadow -> standalone.', $this->standalone( 'group_a' ) );
	}

	/**
	 * The command searches the code itself: a reader added since the screen's search still blocks.
	 */
	public function test_stage_command_searches_again(): void {
		$this->report()->build();
		$this->code( 'new.php', "<?php\n\$wpdb->get_var( \"SELECT meta_value FROM {\$wpdb->postmeta} WHERE meta_key = 'plain'\" );\n" );
		$this->assertStringContainsString( 'plain (read in themes/t/new.php:2)', $this->standalone( 'group_b' )[0] );
	}

	/**
	 * The code of this site is found, without NF and ACF.
	 */
	public function test_active_code(): void {
		$code = PostmetaReaders::activeCode();
		$this->assertContains( get_stylesheet_directory(), $code );
		$this->assertArrayNotHasKey( 'plugins/normalized-fields', $code );
	}
}
