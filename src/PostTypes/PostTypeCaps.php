<?php
/**
 * Grants the capabilities of post types with their own capability names to the chosen roles.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * A type whose capability type is not `post` or `page` has capabilities (`edit_books`, ...) that no role holds.
 * Each definition lists the roles that get them; Administrator is always one, so some role can always edit.
 * The grants are written when definitions are saved, never on a request, and what was granted is remembered so a
 * change or a delete takes back exactly that.
 */
final class PostTypeCaps {

	/**
	 * Option with the capabilities this class granted, by role.
	 */
	public const OPTION = 'nfields_post_type_caps';

	/**
	 * Capability types WordPress roles already hold.
	 */
	private const CORE = array( 'post', 'page' );

	/**
	 * Names a custom capability type must not produce: they would hand out WordPress's own capabilities
	 * (the type `user` gives `edit_users`, `plugin` gives `edit_plugins`).
	 */
	private const CORE_CAPS = array(
		'edit_users',
		'delete_users',
		'create_users',
		'list_users',
		'remove_users',
		'promote_users',
		'edit_plugins',
		'delete_plugins',
		'install_plugins',
		'activate_plugins',
		'update_plugins',
		'edit_themes',
		'delete_themes',
		'install_themes',
		'switch_themes',
		'update_themes',
		'edit_files',
		'edit_dashboard',
		'moderate_comments',
		'manage_options',
		'manage_categories',
		'manage_links',
		'unfiltered_html',
		'upload_files',
		'update_core',
		'delete_site',
		'import',
		'export',
		'customize',
		'edit_theme_options',
		'resume_plugins',
		'resume_themes',
		'read',
		// Multisite network capabilities: the type `site` would otherwise hand out `delete_sites`.
		'create_sites',
		'delete_sites',
		'manage_sites',
		'manage_network',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'upgrade_network',
		'setup_network',
	);

	/**
	 * Whether a custom capability type would clash with a WordPress capability.
	 *
	 * @param string $capability_type Capability type.
	 * @return bool
	 */
	public static function clashes( string $capability_type ): bool {
		return self::isCustom( $capability_type ) && array() !== array_intersect( self::names( $capability_type ), self::CORE_CAPS );
	}

	/**
	 * Whether a capability type needs grants.
	 *
	 * @param string $capability_type Capability type of a definition.
	 * @return bool
	 */
	public static function isCustom( string $capability_type ): bool {
		return '' !== $capability_type && ! in_array( $capability_type, self::CORE, true );
	}

	/**
	 * The role capabilities of a capability type (not the meta capabilities WordPress maps from them).
	 *
	 * @param string $capability_type Capability type.
	 * @return string[]
	 */
	public static function names( string $capability_type ): array {
		$caps = (array) get_post_type_capabilities(
			(object) array(
				'capability_type' => $capability_type,
				'capabilities'    => array(),
				'map_meta_cap'    => true,
			)
		);
		$skip = array( 'edit_post', 'read_post', 'delete_post', 'read' );
		$out  = array();
		foreach ( $caps as $name => $cap ) {
			if ( ! in_array( $name, $skip, true ) && is_string( $cap ) && '' !== $cap ) {
				$out[ $cap ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * The capabilities each role should hold for the given definitions.
	 *
	 * @param array<string,array<string,mixed>> $defs Stored definitions.
	 * @return array<string,string[]> Capabilities by role.
	 */
	public static function wanted( array $defs ): array {
		$out = array();
		foreach ( $defs as $def ) {
			$type = (string) ( $def['capability_type'] ?? 'post' );
			if ( ! self::isCustom( $type ) || self::clashes( $type ) ) {
				continue;
			}
			$roles = array_merge( array( 'administrator' ), array_map( 'strval', (array) ( $def['capability_roles'] ?? array() ) ) );
			foreach ( array_unique( $roles ) as $role ) {
				$out[ $role ] = array_values( array_unique( array_merge( $out[ $role ] ?? array(), self::names( $type ) ) ) );
			}
		}
		return $out;
	}

	/**
	 * Bring the roles in line with the definitions: grant what is new, take back what this class granted and is no
	 * longer wanted. Capabilities a person gave a role by hand stay, since only the remembered grants are removed.
	 *
	 * @param array<string,array<string,mixed>> $defs Stored definitions.
	 * @return void
	 */
	public static function sync( array $defs ): void {
		$wanted = self::wanted( $defs );
		$given  = get_option( self::OPTION, array() );
		$given  = is_array( $given ) ? $given : array();
		$roles  = wp_roles();
		foreach ( $given as $role => $caps ) {
			$object = $roles->get_role( (string) $role );
			foreach ( array_diff( (array) $caps, $wanted[ $role ] ?? array() ) as $cap ) {
				if ( null !== $object ) {
					$object->remove_cap( (string) $cap );
				}
			}
		}
		$next = array();
		foreach ( $wanted as $role => $caps ) {
			$object = $roles->get_role( (string) $role );
			if ( null === $object ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				if ( ! $object->has_cap( $cap ) ) {
					$object->add_cap( $cap );
					$next[ $role ][] = $cap;
				} elseif ( in_array( $cap, (array) ( $given[ $role ] ?? array() ), true ) ) {
					$next[ $role ][] = $cap;
				}
			}
		}
		if ( $next !== $given ) {
			update_option( self::OPTION, $next, false );
		}
	}

	/**
	 * Take back every capability this class granted, and forget the record. Used on uninstall, so no role keeps
	 * capabilities for post types that no longer exist.
	 *
	 * @return void
	 */
	public static function revokeAll(): void {
		$given = get_option( self::OPTION, array() );
		foreach ( is_array( $given ) ? $given : array() as $role => $caps ) {
			$object = wp_roles()->get_role( (string) $role );
			if ( null === $object ) {
				continue;
			}
			foreach ( (array) $caps as $cap ) {
				$object->remove_cap( (string) $cap );
			}
		}
		delete_option( self::OPTION );
	}

	/**
	 * Roles that can be chosen: slug and name.
	 *
	 * @return array<int,array{slug:string,name:string}>
	 */
	public static function choices(): array {
		$out = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$out[] = array(
				'slug' => (string) $slug,
				'name' => translate_user_role( (string) $name ),
			);
		}
		return $out;
	}
}
