<?php
/**
 * Provider presets and the wp-config.php snippet for the PostgreSQL backend.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Safe defaults per provider and a snippet to copy into wp-config.php. NF never writes wp-config.php, and the snippet
 * never holds the password: it reads it from the environment.
 */
final class ProviderPresets {

	/**
	 * Provider ids.
	 */
	public const MYSQL    = 'mysql';
	public const NEON     = 'neon';
	public const SUPABASE = 'supabase';
	public const RDS      = 'rds';
	public const OTHER    = 'other';

	/**
	 * The presets.
	 *
	 * @return array<string,array{label:string,pgsql:bool,host:string,port:int,dbname:string,user:string,sslmode:string,sslrootcert:string,persistent:bool,hint:string}>
	 */
	public static function all(): array {
		return array(
			self::MYSQL    => self::preset( __( 'MySQL / MariaDB', 'normalized-fields' ), false, '', 0, '', '', 'none', '', __( 'The default. NF keeps its tables in the WordPress database and needs no connection settings. Remove any NFIELDS_PGSQL_* settings from wp-config.php and the environment to use it.', 'normalized-fields' ) ),
			self::NEON     => self::preset( __( 'Neon', 'normalized-fields' ), true, 'ep-your-endpoint-pooler.your-region.aws.neon.tech', 5432, 'neondb', 'your_role', 'verify-full', '', __( 'Use the pooled host (the name contains -pooler). Persistent connections stay off behind the pooler. With no CA path, NF checks the certificate against the trusted certificates on this server.', 'normalized-fields' ) ),
			self::SUPABASE => self::preset( __( 'Supabase', 'normalized-fields' ), true, 'aws-0-your-region.pooler.supabase.com', 6543, 'postgres', 'postgres.your_project_ref', 'verify-full', '', __( 'Use the pooler host. The role name carries the project reference. Persistent connections stay off.', 'normalized-fields' ) ),
			self::RDS      => self::preset( __( 'Amazon RDS', 'normalized-fields' ), true, 'your-instance.xxxxxxxx.your-region.rds.amazonaws.com', 5432, 'postgres', 'your_role', 'verify-full', '/path/to/global-bundle.pem', __( 'Download the RDS CA bundle to the server and give its path.', 'normalized-fields' ) ), // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A sample database host name, nothing is loaded from it.
			self::OTHER    => self::preset( __( 'Other PostgreSQL', 'normalized-fields' ), true, '', 5432, '', '', 'verify-full', '', __( 'For Cloud SQL, Azure, DigitalOcean or your own server. Give the host, port and, when your provider uses a private CA, the path of its certificate.', 'normalized-fields' ) ),
		);
	}

	/**
	 * Build the snippet for one provider.
	 *
	 * @param string               $provider Provider id.
	 * @param array<string,string> $values   Optional overrides: host, port, dbname, user, sslrootcert.
	 * @return string PHP to paste into wp-config.php (empty text for MySQL / MariaDB).
	 * @throws InvalidArgumentException On an unknown provider or an unsafe value.
	 */
	public static function snippet( string $provider, array $values = array() ): string {
		$presets = self::all();
		if ( ! isset( $presets[ $provider ] ) ) {
			throw new InvalidArgumentException( 'Unknown provider.' );
		}
		$preset = $presets[ $provider ];
		if ( ! $preset['pgsql'] ) {
			return "// MySQL / MariaDB is the default. Remove every NFIELDS_PGSQL_* define from this file\n// and unset NFIELDS_PGSQL_* in the server environment.\n";
		}
		$host = self::value( $values, 'host', '' !== $preset['host'] ? $preset['host'] : 'your-host' );
		$port = self::value( $values, 'port', (string) $preset['port'] );
		$name = self::value( $values, 'dbname', '' !== $preset['dbname'] ? $preset['dbname'] : 'your_database' );
		$user = self::value( $values, 'user', '' !== $preset['user'] ? $preset['user'] : 'your_role' );
		$cert = self::value( $values, 'sslrootcert', $preset['sslrootcert'] );
		if ( 1 !== preg_match( '/^\d{1,5}$/', $port ) || (int) $port < 1 || (int) $port > 65535 ) {
			throw new InvalidArgumentException( 'Invalid port.' );
		}
		$lines   = array();
		$lines[] = "define( 'NFIELDS_PGSQL_HOST', '" . $host . "' );";
		$lines[] = "define( 'NFIELDS_PGSQL_PORT', " . (int) $port . ' );';
		$lines[] = "define( 'NFIELDS_PGSQL_DBNAME', '" . $name . "' );";
		$lines[] = "define( 'NFIELDS_PGSQL_USER', '" . $user . "' );";
		// No define for the password: NF reads NFIELDS_PGSQL_PASSWORD from the server environment by itself, and a constant
		// would win over the environment and the URL, so a missing variable would become an empty password.
		$lines[] = '// NFIELDS_PGSQL_PASSWORD: set it in the server environment (or a secret manager), not in this file.';
		$lines[] = "define( 'NFIELDS_PGSQL_SSLMODE', '" . $preset['sslmode'] . "' );";
		if ( '' !== $cert ) {
			$lines[] = "define( 'NFIELDS_PGSQL_SSLROOTCERT', '" . $cert . "' );";
		}
		$lines[] = "define( 'NFIELDS_PGSQL_PERSISTENT', false );";
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * One preset.
	 *
	 * @param string $label       Name.
	 * @param bool   $pgsql       Whether it needs connection settings.
	 * @param string $host        Placeholder host.
	 * @param int    $port        Port.
	 * @param string $dbname      Database.
	 * @param string $user        Role.
	 * @param string $sslmode     sslmode.
	 * @param string $sslrootcert CA path placeholder.
	 * @param string $hint        Help text.
	 * @return array{label:string,pgsql:bool,host:string,port:int,dbname:string,user:string,sslmode:string,sslrootcert:string,persistent:bool,hint:string}
	 */
	private static function preset( string $label, bool $pgsql, string $host, int $port, string $dbname, string $user, string $sslmode, string $sslrootcert, string $hint ): array {
		return array(
			'label'       => $label,
			'pgsql'       => $pgsql,
			'host'        => $host,
			'port'        => $port,
			'dbname'      => $dbname,
			'user'        => $user,
			'sslmode'     => $sslmode,
			'sslrootcert' => $sslrootcert,
			'persistent'  => false,
			'hint'        => $hint,
		);
	}

	/**
	 * A value for the snippet: the override, else the default. Nothing that could break out of a quoted string.
	 *
	 * @param array<string,string> $values  Overrides.
	 * @param string               $key     Key.
	 * @param string               $default Default.
	 * @return string
	 * @throws InvalidArgumentException On whitespace, quotes, semicolons or backslashes.
	 */
	private static function value( array $values, string $key, string $default ): string {
		$value = isset( $values[ $key ] ) && is_string( $values[ $key ] ) && '' !== trim( $values[ $key ] ) ? trim( $values[ $key ] ) : $default;
		if ( 1 === preg_match( '/[\s;\'"\\\\$`]/', $value ) ) {
			throw new InvalidArgumentException( 'Invalid ' . $key . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed key names.
		}
		return $value;
	}
}
