<?php
/**
 * Connection settings for the PostgreSQL backend.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Backend\Pgsql;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Validated settings. Read from `NF_PGSQL_*` constants in wp-config.php (never from the database or the admin, so a
 * connection string cannot leak through an export). The password is kept apart from the DSN and is hidden from dumps.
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
	 * @param string $sslrootcert       Path of a CA bundle, or empty for the system store.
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
	 * Build from the `NF_PGSQL_*` constants.
	 *
	 * Required: NF_PGSQL_HOST, NF_PGSQL_DBNAME, NF_PGSQL_USER, NF_PGSQL_PASSWORD. Optional: NF_PGSQL_PORT, NF_PGSQL_SSLMODE,
	 * NF_PGSQL_SSLROOTCERT, NF_PGSQL_CONNECT_TIMEOUT, NF_PGSQL_STATEMENT_TIMEOUT_MS, NF_PGSQL_PERSISTENT, NF_PGSQL_SCHEMA,
	 * NF_PGSQL_CONNECT_ATTEMPTS.
	 *
	 * @return self|null Null when the backend is not configured.
	 * @throws InvalidArgumentException On an unsafe or unusable value.
	 */
	public static function fromConstants(): ?self {
		if ( ! defined( 'NF_PGSQL_HOST' ) ) {
			return null;
		}
		$get = static fn( string $name, mixed $default ): mixed => defined( $name ) ? constant( $name ) : $default;
		return new self(
			(string) $get( 'NF_PGSQL_HOST', '' ),
			(string) $get( 'NF_PGSQL_DBNAME', '' ),
			(string) $get( 'NF_PGSQL_USER', '' ),
			(string) $get( 'NF_PGSQL_PASSWORD', '' ),
			(int) $get( 'NF_PGSQL_PORT', 5432 ),
			(string) $get( 'NF_PGSQL_SSLMODE', 'verify-full' ),
			(string) $get( 'NF_PGSQL_SSLROOTCERT', '' ),
			(int) $get( 'NF_PGSQL_CONNECT_TIMEOUT', 3 ),
			(int) $get( 'NF_PGSQL_STATEMENT_TIMEOUT_MS', 2000 ),
			(bool) $get( 'NF_PGSQL_PERSISTENT', false ),
			(string) $get( 'NF_PGSQL_SCHEMA', 'public' ),
			(int) $get( 'NF_PGSQL_CONNECT_ATTEMPTS', 2 )
		);
	}

	/**
	 * DSN for PDO, without the password.
	 *
	 * @return string
	 */
	public function dsn(): string {
		$dsn = sprintf( 'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=%d', $this->host, $this->port, $this->dbname, $this->sslmode, $this->connectTimeout );
		if ( '' !== $this->sslrootcert ) {
			$dsn .= ';sslrootcert=' . $this->sslrootcert;
		}
		return $dsn;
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
