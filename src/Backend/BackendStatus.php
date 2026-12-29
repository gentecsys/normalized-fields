<?php
/**
 * Read-only status of the configured backend, for the backend screen.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend;

use Closure;
use InvalidArgumentException;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Definitions\DefinitionReader;

defined( 'ABSPATH' ) || exit;

/**
 * Reports which backend is active, where each setting came from (constant, environment, connection string or default),
 * the breaker state and the definitions copy state. The password and the connection string are never part of a report.
 */
final class BackendStatus {

	/**
	 * Settings reported with their source.
	 */
	private const SETTINGS = array(
		'HOST'                 => 'host',
		'PORT'                 => 'port',
		'DBNAME'               => 'dbname',
		'USER'                 => 'user',
		'PASSWORD'             => 'password',
		'SSLMODE'              => 'sslmode',
		'SSLROOTCERT'          => 'sslrootcert',
		'CONNECT_TIMEOUT'      => 'connect_timeout',
		'STATEMENT_TIMEOUT_MS' => '',
		'PERSISTENT'           => '',
		'SCHEMA'               => 'schema',
		'CONNECT_ATTEMPTS'     => '',
	);

	/**
	 * Constant lookup.
	 *
	 * @var Closure
	 */
	private Closure $constant;

	/**
	 * Environment lookup.
	 *
	 * @var Closure
	 */
	private Closure $env;

	/**
	 * Constructor.
	 *
	 * @param Closure|null $constant   fn( string $name ): ?string; null for defined()/constant().
	 * @param Closure|null $env        fn( string $name ): ?string; null for getenv().
	 * @param Closure|null $connection fn(): ?PgsqlConnection; null for the factory's connection.
	 * @param Closure|null $copyState  fn(): string; null for the definitions reader's state.
	 */
	public function __construct(
		?Closure $constant = null,
		?Closure $env = null,
		private readonly ?Closure $connection = null,
		private readonly ?Closure $copyState = null
	) {
		$this->constant = $constant ?? static function ( string $name ): ?string {
			if ( ! defined( $name ) ) {
				return null;
			}
			$value = constant( $name );
			return is_bool( $value ) ? ( $value ? '1' : '0' ) : ( is_scalar( $value ) ? (string) $value : null );
		};
		$this->env      = $env ?? static function ( string $name ): ?string {
			$value = getenv( $name );
			return ( false === $value || '' === $value ) ? null : $value;
		};
	}

	/**
	 * The report.
	 *
	 * @return array<string,mixed>
	 */
	public function report(): array {
		$out = array(
			'backend'    => 'mysql',
			'configured' => false,
			'error'      => '',
			'settings'   => array(),
			'breaker'    => null,
			'copy_state' => $this->copyState(),
			// Most useful when NF sees no settings at all: variables set for the server but hidden from PHP.
			'fpm_note'   => __( 'NF reads the environment with getenv(). Under PHP-FPM, variables reach PHP only when the pool passes them (clear_env = no, or env[NAME] lines), and Apache SetEnv values are not visible to getenv().', 'normalized-fields' ),
		);
		try {
			$config = PgsqlConfig::fromLookup( fn( string $name ): ?string => $this->lookup( $name ) );
		} catch ( InvalidArgumentException $e ) {
			$out['configured'] = true;
			$out['error']      = $e->getMessage(); // Fixed texts that never repeat a value.
			$out['settings']   = $this->sources( null );
			return $out;
		}
		if ( null === $config ) {
			$out['settings'] = $this->sources( null );
			return $out;
		}
		$connection        = $this->connection();
		$out['backend']    = 'pgsql';
		$out['configured'] = true;
		$out['settings']   = $this->sources( $config );
		$out['breaker']    = null === $connection ? null : $connection->state();
		return $out;
	}

	/**
	 * Try the connection once.
	 *
	 * @return array{ok:bool,latency_ms:float|null,message:string}
	 */
	public function test(): array {
		try {
			$connection = $this->connection();
		} catch ( InvalidArgumentException $e ) {
			return array(
				'ok'         => false,
				'latency_ms' => null,
				'message'    => $e->getMessage(),
			);
		}
		if ( null === $connection ) {
			return array(
				'ok'         => true,
				'latency_ms' => null,
				'message'    => __( 'NF uses the WordPress database (MySQL / MariaDB). There is no separate connection to test.', 'normalized-fields' ),
			);
		}
		try {
			$ms = $connection->latencyMs();
		} catch ( \Throwable ) {
			$ms = null; // Never pass a driver message on.
		}
		return null === $ms
			? array(
				'ok'         => false,
				'latency_ms' => null,
				'message'    => __( 'The PostgreSQL database did not answer. Check the host, port, role, password and SSL settings, and that the server accepts connections from this host.', 'normalized-fields' ),
			)
			: array(
				'ok'         => true,
				'latency_ms' => round( $ms, 1 ),
				'message'    => __( 'Connected.', 'normalized-fields' ),
			);
	}

	/**
	 * Constant, then environment.
	 *
	 * @param string $name Setting name.
	 * @return string|null
	 */
	private function lookup( string $name ): ?string {
		return ( $this->constant )( $name ) ?? ( $this->env )( $name );
	}

	/**
	 * Where each setting comes from. Values appear only for settings that are safe to show.
	 *
	 * @param PgsqlConfig|null $config Parsed settings, or null when none are usable.
	 * @return array<string,array{source:string,value:string|null}>
	 */
	private function sources( ?PgsqlConfig $config ): array {
		$url   = $this->lookup( 'NFIELDS_PGSQL_URL' );
		$keys  = null === $url ? array() : PgsqlConfig::urlKeys( $url );
		$shown = null === $config ? array() : array(
			'HOST'            => $config->host,
			'PORT'            => (string) $config->port,
			'DBNAME'          => $config->dbname,
			'USER'            => $config->user,
			'SSLMODE'         => $config->sslmode,
			'SSLROOTCERT'     => '' !== $config->sslrootcert ? $config->sslrootcert : $config->rootCertSource(),
			'CONNECT_TIMEOUT' => (string) $config->connectTimeout,
			'SCHEMA'          => $config->schema,
			'PERSISTENT'      => $config->persistent ? 'yes' : 'no',
		);
		$out   = array();
		foreach ( self::SETTINGS as $name => $urlKey ) {
			$source = 'default';
			if ( null !== ( $this->constant )( 'NFIELDS_PGSQL_' . $name ) ) {
				$source = 'constant';
			} elseif ( null !== ( $this->env )( 'NFIELDS_PGSQL_' . $name ) ) {
				$source = 'environment';
			} elseif ( '' !== $urlKey && in_array( $urlKey, $keys, true ) ) {
				$source = 'url';
			}
			$out[ strtolower( $name ) ] = array(
				'source' => $source,
				'value'  => 'PASSWORD' === $name ? null : ( $shown[ $name ] ?? null ),
			);
		}
		$out['url'] = array(
			'source' => null === ( $this->constant )( 'NFIELDS_PGSQL_URL' ) ? ( null === ( $this->env )( 'NFIELDS_PGSQL_URL' ) ? 'default' : 'environment' ) : 'constant',
			'value'  => null,
		);
		return $out;
	}

	/**
	 * The connection, or null on MySQL.
	 *
	 * @return PgsqlConnection|null
	 * @throws InvalidArgumentException On an unusable setting.
	 */
	private function connection(): ?PgsqlConnection {
		if ( null !== $this->connection ) {
			return ( $this->connection )();
		}
		return BackendFactory::connectionOrNull();
	}

	/**
	 * Definitions copy state: ok, snapshot (read from the last-good copy) or none.
	 *
	 * @return string
	 */
	private function copyState(): string {
		return null !== $this->copyState ? ( $this->copyState )() : DefinitionReader::state();
	}
}
