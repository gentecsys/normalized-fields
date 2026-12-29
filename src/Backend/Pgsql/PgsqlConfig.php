<?php
/**
 * Connection settings for the PostgreSQL backend.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Validated settings. Read from `NFIELDS_PGSQL_*` constants in wp-config.php or the environment (never from the database or the admin,
 * so a connection string cannot leak through an export). The password is kept apart from the DSN and is hidden from dumps.
 */
final class PgsqlConfig {

	/**
	 * SSL modes NF accepts. Only the first three check the server's certificate or encrypt the link.
	 */
	private const SSL_MODES = array( 'verify-full', 'verify-ca', 'require', 'prefer', 'allow', 'disable' );

	/**
	 * Constructor.
	 *
	 * @param string $host              Host name, IP address or socket directory.
	 * @param string $dbname            Database name.
	 * @param string $user              Role.
	 * @param string $password          Password (not part of the DSN).
	 * @param int    $port              Port.
	 * @param string $sslmode           libpq sslmode. Anything but an encrypted mode is refused for a remote host.
	 * @param string $sslrootcert       Path of a CA bundle, `system`, or empty to pick the host's store when the mode verifies the server.
	 * @param int    $connectTimeout    Seconds to wait for a connection.
	 * @param int    $statementTimeoutMs Milliseconds a statement may run.
	 * @param bool   $persistent        Reuse PDO connections between requests (leave off behind a pooler that dislikes it).
	 * @param string $schema            Schema holding the NF tables.
	 * @param int    $connectAttempts   Connection attempts per call (1 to 3).
	 * @throws InvalidArgumentException On an unsafe or unusable value.
	 */
	public function __construct(
		public readonly string $host,
		public readonly string $dbname,
		public readonly string $user,
		#[\SensitiveParameter] private readonly string $password,
		public readonly int $port = 5432,
		public readonly string $sslmode = 'verify-full',
		public readonly string $sslrootcert = '',
		public readonly int $connectTimeout = 3,
		public readonly int $statementTimeoutMs = 2000,
		public readonly bool $persistent = false,
		public readonly string $schema = 'public',
		public readonly int $connectAttempts = 2
	) {
		foreach ( array(
			'host'        => $host,
			'dbname'      => $dbname,
			'sslrootcert' => $sslrootcert,
		) as $name => $value ) {
			if ( 1 === preg_match( '/[\s;\'"\\\\]/', $value ) ) {
				throw new InvalidArgumentException( 'Invalid PostgreSQL ' . $name . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed names, not input.
			}
		}
		if ( '' === $host || '' === $dbname || '' === $user ) {
			throw new InvalidArgumentException( 'PostgreSQL host, database and user are required.' );
		}
		if ( $port < 1 || $port > 65535 ) {
			throw new InvalidArgumentException( 'Invalid PostgreSQL port.' );
		}
		if ( ! in_array( $sslmode, self::SSL_MODES, true ) ) {
			throw new InvalidArgumentException( 'Invalid PostgreSQL sslmode.' );
		}
		if ( ! in_array( $sslmode, array( 'verify-full', 'verify-ca' ), true ) && ! self::isLocal( $host ) ) {
			throw new InvalidArgumentException( 'A remote PostgreSQL host needs sslmode verify-full or verify-ca.' );
		}
		if ( 1 !== preg_match( '/^[a-z_][a-z0-9_]{0,62}$/', $schema ) ) {
			throw new InvalidArgumentException( 'Invalid PostgreSQL schema name.' );
		}
		if ( $connectTimeout < 1 || $connectTimeout > 30 || $statementTimeoutMs < 50 || $statementTimeoutMs > 600000 ) {
			throw new InvalidArgumentException( 'PostgreSQL timeouts are out of range.' );
		}
		if ( $connectAttempts < 1 || $connectAttempts > 3 ) {
			throw new InvalidArgumentException( 'PostgreSQL connect attempts must be 1 to 3.' );
		}
	}

	/**
	 * Build from the `NFIELDS_PGSQL_*` constants, then the environment.
	 *
	 * Each setting is the constant when it is defined, otherwise the environment variable of the same name (Docker,
	 * Kubernetes, host secret stores), otherwise the part of `NFIELDS_PGSQL_URL` that carries it, otherwise the default.
	 * Required: host, database name, user and password, from single settings or from the URL. Optional: NFIELDS_PGSQL_PORT,
	 * NFIELDS_PGSQL_SSLMODE, NFIELDS_PGSQL_SSLROOTCERT, NFIELDS_PGSQL_CONNECT_TIMEOUT, NFIELDS_PGSQL_STATEMENT_TIMEOUT_MS,
	 * NFIELDS_PGSQL_PERSISTENT, NFIELDS_PGSQL_SCHEMA, NFIELDS_PGSQL_CONNECT_ATTEMPTS.
	 *
	 * @return self|null Null when the backend is not configured.
	 * @throws InvalidArgumentException On an unsafe or unusable value.
	 */
	public static function fromConstants(): ?self {
		return self::fromLookup(
			// The names of the release candidates still work, so an update never leaves a site without its database.
			static fn( string $name ): ?string => self::setting( $name ) ?? self::setting( 'NF_' . substr( $name, strlen( 'NFIELDS_' ) ) )
		);
	}

	/**
	 * A setting from a constant or the environment.
	 *
	 * @param string $name Name.
	 * @return string|null Null when unset.
	 */
	private static function setting( string $name ): ?string {
		if ( defined( $name ) ) {
			$value = constant( $name );
			return is_bool( $value ) ? ( $value ? '1' : '0' ) : ( is_scalar( $value ) ? (string) $value : null );
		}
		$value = getenv( $name );
		return ( false === $value || '' === $value ) ? null : $value;
	}

	/**
	 * Build from any source of settings.
	 *
	 * @param callable $lookup Receives a setting name such as `NFIELDS_PGSQL_HOST` and returns its value, or null when unset.
	 * @return self|null Null when neither a host nor a URL is set.
	 * @throws InvalidArgumentException On an unsafe or unusable value.
	 */
	public static function fromLookup( callable $lookup ): ?self {
		$url   = $lookup( 'NFIELDS_PGSQL_URL' );
		$parts = null === $url || '' === $url ? array() : self::parseUrl( $url );
		$get   = static function ( string $name, string $key = '' ) use ( $lookup, $parts ): ?string {
			$value = $lookup( 'NFIELDS_PGSQL_' . $name );
			if ( null !== $value ) {
				return $value;
			}
			return '' !== $key && isset( $parts[ $key ] ) ? (string) $parts[ $key ] : null;
		};
		$host  = $get( 'HOST', 'host' );
		if ( null === $host ) {
			return null;
		}
		$int = static function ( ?string $value, int $default ): int {
			if ( null === $value ) {
				return $default;
			}
			if ( 1 !== preg_match( '/^\d{1,9}$/', $value ) ) {
				throw new InvalidArgumentException( 'A PostgreSQL setting must be a whole number.' );
			}
			return (int) $value;
		};
		return new self(
			$host,
			$get( 'DBNAME', 'dbname' ) ?? '',
			$get( 'USER', 'user' ) ?? '',
			$get( 'PASSWORD', 'password' ) ?? '',
			$int( $get( 'PORT', 'port' ), 5432 ),
			$get( 'SSLMODE', 'sslmode' ) ?? 'verify-full',
			$get( 'SSLROOTCERT', 'sslrootcert' ) ?? '',
			$int( $get( 'CONNECT_TIMEOUT', 'connect_timeout' ), 3 ),
			$int( $get( 'STATEMENT_TIMEOUT_MS' ), 2000 ),
			filter_var( $get( 'PERSISTENT' ) ?? '0', FILTER_VALIDATE_BOOLEAN ),
			$get( 'SCHEMA', 'schema' ) ?? 'public',
			$int( $get( 'CONNECT_ATTEMPTS' ), 2 )
		);
	}

	/**
	 * Split a `postgresql://user:password@host:port/dbname?sslmode=...` string.
	 *
	 * Understood query keys: sslmode, sslrootcert, connect_timeout, schema. Errors never repeat the string.
	 *
	 * @param string $url Connection string.
	 * @return array<string,string>
	 * @throws InvalidArgumentException When the string is not a usable PostgreSQL URL.
	 */
	private static function parseUrl( #[\SensitiveParameter] string $url ): array {
		if ( 1 !== preg_match( '#^postgres(?:ql)?://#i', $url ) ) {
			throw new InvalidArgumentException( 'NFIELDS_PGSQL_URL must start with postgresql://.' );
		}
		$parsed = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- runs before WordPress is needed; the result is validated below.
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			throw new InvalidArgumentException( 'NFIELDS_PGSQL_URL is not a valid connection string.' );
		}
		$out = array( 'host' => trim( (string) $parsed['host'], '[]' ) );
		if ( isset( $parsed['port'] ) ) {
			$out['port'] = (string) $parsed['port'];
		}
		if ( isset( $parsed['user'] ) ) {
			$out['user'] = rawurldecode( $parsed['user'] );
		}
		if ( isset( $parsed['pass'] ) ) {
			$out['password'] = rawurldecode( $parsed['pass'] );
		}
		if ( isset( $parsed['path'] ) && '' !== trim( $parsed['path'], '/' ) ) {
			$out['dbname'] = rawurldecode( trim( $parsed['path'], '/' ) );
		}
		if ( isset( $parsed['query'] ) ) {
			parse_str( $parsed['query'], $query );
			foreach ( array( 'sslmode', 'sslrootcert', 'connect_timeout', 'schema' ) as $key ) {
				if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) ) {
					$out[ $key ] = $query[ $key ];
				}
			}
		}
		return $out;
	}

	/**
	 * Names of the settings a connection string carries (never their values).
	 *
	 * @param string $url Connection string.
	 * @return string[] Keys such as `host`, `user`, `password`, `sslmode`; empty when the string is unusable.
	 */
	public static function urlKeys( #[\SensitiveParameter] string $url ): array {
		try {
			return array_keys( self::parseUrl( $url ) );
		} catch ( InvalidArgumentException ) {
			return array();
		}
	}

	/**
	 * DSN for PDO, without the password.
	 *
	 * @return string
	 */
	public function dsn(): string {
		$dsn  = sprintf( 'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=%d', $this->host, $this->port, $this->dbname, $this->sslmode, $this->connectTimeout );
		$cert = $this->effectiveRootCert();
		if ( '' !== $cert ) {
			$dsn .= ';sslrootcert=' . $cert;
		}
		return $dsn;
	}

	/**
	 * Whether the SSL mode checks the server certificate.
	 *
	 * @return bool
	 */
	public function verifiesServer(): bool {
		return str_starts_with( $this->sslmode, 'verify-' );
	}

	/**
	 * CA setting handed to libpq. An explicit setting is used as given. With none and a verifying mode, libpq would look
	 * for ~/.postgresql/root.crt, which most hosts lack: use `system` (libpq 16 and newer) or the first readable
	 * operating system bundle instead.
	 *
	 * @param int|null      $libpqMajor libpq major version; null detects it (0 when unknown).
	 * @param string[]|null $bundles    Candidate bundle paths; null uses the OpenSSL locations and common paths.
	 * @return string Value for `sslrootcert`, or empty to leave it to libpq.
	 */
	public function effectiveRootCert( ?int $libpqMajor = null, ?array $bundles = null ): string {
		if ( '' !== $this->sslrootcert || ! $this->verifiesServer() ) {
			return $this->sslrootcert;
		}
		if ( ( $libpqMajor ?? self::libpqMajor() ) >= 16 ) {
			return 'system';
		}
		foreach ( $bundles ?? self::bundlePaths() as $path ) {
			if ( is_readable( $path ) && is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Where the CA setting comes from, for the status report.
	 *
	 * @param int|null      $libpqMajor libpq major version; null detects it.
	 * @param string[]|null $bundles    Candidate bundle paths; null uses the defaults.
	 * @return string `configured`, `system`, a bundle path, `not needed` or `none found`.
	 */
	public function rootCertSource( ?int $libpqMajor = null, ?array $bundles = null ): string {
		if ( '' !== $this->sslrootcert ) {
			return 'configured';
		}
		if ( ! $this->verifiesServer() ) {
			return 'not needed';
		}
		$cert = $this->effectiveRootCert( $libpqMajor, $bundles );
		return '' === $cert ? 'none found' : $cert;
	}

	/**
	 * Major version of the installed libpq, 0 when it cannot be told.
	 *
	 * @return int
	 */
	private static function libpqMajor(): int {
		if ( defined( 'PGSQL_LIBPQ_VERSION' ) ) {
			return (int) constant( 'PGSQL_LIBPQ_VERSION' );
		}
		return 0;
	}

	/**
	 * Operating system CA bundles to try, most specific first.
	 *
	 * @return string[]
	 */
	private static function bundlePaths(): array {
		$paths = array();
		if ( function_exists( 'openssl_get_cert_locations' ) ) {
			$loc = openssl_get_cert_locations();
			foreach ( array( 'default_cert_file', 'ini_cafile' ) as $key ) {
				if ( isset( $loc[ $key ] ) && is_string( $loc[ $key ] ) && '' !== $loc[ $key ] ) {
					$paths[] = $loc[ $key ];
				}
			}
		}
		return array_merge( $paths, array( '/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem', '/etc/ssl/ca-bundle.pem' ) );
	}

	/**
	 * Password, for PDO only.
	 *
	 * @return string
	 */
	public function password(): string {
		return $this->password;
	}

	/**
	 * Keep the password out of var_dump, print_r and logs.
	 *
	 * @return array<string,mixed>
	 */
	public function __debugInfo(): array {
		return array(
			'host'     => $this->host,
			'dbname'   => $this->dbname,
			'user'     => $this->user,
			'password' => '***',
			'port'     => $this->port,
			'sslmode'  => $this->sslmode,
		);
	}

	/**
	 * Whether the host is this machine (loopback or a socket directory).
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private static function isLocal( string $host ): bool {
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || str_starts_with( $host, '/' );
	}
}
