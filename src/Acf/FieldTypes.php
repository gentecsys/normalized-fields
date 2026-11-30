<?php
/**
 * Field type registry behind `acf_register_field_type()` and `acf_get_field_type()`, standalone mode only.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

/**
 * Registered field type instances by name. Only types registered through `acf_register_field_type()` are held; `acf/include_field_types` is not fired until an `acf_field` base class exists.
 */
final class FieldTypes {

	/**
	 * Registered types by name.
	 *
	 * @var array<string,object>
	 */
	private array $types = array();

	/**
	 * Register a field type from a class name or an instance.
	 *
	 * @param string|object $type Class name or instance. Its public `name` property is the type name.
	 * @return object|null The instance, or null when it has no name.
	 */
	public function add( string|object $type ): ?object {
		if ( is_string( $type ) ) {
			if ( ! class_exists( $type ) ) {
				return null;
			}
			$type = new $type();
		}
		$name = get_object_vars( $type )['name'] ?? '';
		if ( ! is_string( $name ) || '' === $name ) {
			return null;
		}
		$this->types[ $name ] = $type;
		return $type;
	}

	/**
	 * A registered type.
	 *
	 * @param string $name Type name.
	 * @return object|null
	 */
	public function get( string $name ): ?object {
		return $this->types[ $name ] ?? null;
	}

	/**
	 * Whether a type is registered.
	 *
	 * @param string $name Type name.
	 * @return bool
	 */
	public function has( string $name ): bool {
		return isset( $this->types[ $name ] );
	}

	/**
	 * ACF name of add().
	 *
	 * @param string|object $type Class name or instance.
	 * @return object|null
	 */
	public function register_field_type( string|object $type ): ?object { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName
		return $this->add( $type );
	}

	/**
	 * ACF name of get().
	 *
	 * @param string $name Type name.
	 * @return object|null
	 */
	public function get_field_type( string $name ): ?object { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName
		return $this->get( $name );
	}

	/**
	 * ACF name of has().
	 *
	 * @param string $name Type name.
	 * @return bool
	 */
	public function is_field_type( string $name ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName
		return $this->has( $name );
	}
}
