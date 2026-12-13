<?php
/**
 * In-memory registry of locally registered ACF field groups and fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Holds groups and fields added through `acf_add_local_field_group()` and `acf_add_local_field()`.
 */
final class LocalRegistry {

	/**
	 * Field types whose children live in `sub_fields`.
	 *
	 * @var string[]
	 */
	private const CONTAINERS = array( 'repeater', 'group' );

	/**
	 * Groups by key.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $groups = array();

	/**
	 * Fields by key.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $fields = array();

	/**
	 * Field key by name: the field added last under a name wins, as in ACF's local store aliases.
	 *
	 * @var array<string,string>
	 */
	private array $aliases = array();

	/**
	 * Children by parent key, as fields() returns them; emptied whenever a group or field is added.
	 *
	 * @var array<string,array<int,array<string,mixed>>>
	 */
	private array $children = array();

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $stored Stored field groups to load on init: fn(): array. Defaults to the database and acf-json.
	 */
	public function __construct( private ?\Closure $stored = null ) {}

	/**
	 * Hook the ACF init actions when ACF itself is not loaded.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'fireInit' ), 5 );
	}

	/**
	 * Fire `acf/init` and `acf/include_fields` once, as ACF does, so theme registrations run.
	 *
	 * @return void
	 */
	public function fireInit(): void {
		if ( did_action( 'acf/init' ) ) {
			return;
		}
		$this->loadStored();
		do_action( 'acf/init' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		do_action( 'acf/include_fields' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Add the active field groups ACF kept in the database and acf-json files: ACF loads them itself, so NF does when
	 * ACF is absent. Runs before `acf/init`, so PHP registrations of the same key replace them, as local groups do in
	 * ACF; a key already registered is left alone.
	 *
	 * @return void
	 */
	public function loadStored(): void {
		$default = static fn(): array => array_merge( ( new \NF\Collections\CollectionRepository() )->groups(), ( new \NF\Migration\StoredDefinitions() )->groups() );
		foreach ( ( $this->stored ?? $default )() as $group ) {
			if ( is_array( $group ) && ! empty( $group['active'] ) && ! isset( $this->groups[ (string) ( $group['key'] ?? '' ) ] ) ) {
				$this->addGroup( $group );
			}
		}
	}

	/**
	 * Add a field group and its nested fields. Re-adding a key replaces the group and its fields.
	 *
	 * @param array<string,mixed> $group ACF field group array.
	 * @return array<string,mixed>|false The stored group, or false when the key is missing.
	 */
	public function addGroup( array $group ): array|false {
		$key = isset( $group['key'] ) ? (string) $group['key'] : '';
		if ( '' === $key ) {
			return false;
		}
		$children = isset( $group['fields'] ) && is_array( $group['fields'] ) ? $group['fields'] : array();
		unset( $group['fields'] );
		$this->removeChildren( $key );
		$group           = array_merge(
			array(
				'ID'                    => 0,
				'title'                 => '',
				'location'              => array(),
				'menu_order'            => 0,
				'position'              => 'normal',
				'style'                 => 'default',
				'label_placement'       => 'top',
				'instruction_placement' => 'label',
				'hide_on_screen'        => '',
				'active'                => true,
				'description'           => '',
			),
			$group
		);
		$group['local']  = 'php';
		$group['_valid'] = true;
		unset( $group['fields'] );
		$this->groups[ $key ] = $group;
		foreach ( array_values( $children ) as $i => $child ) {
			if ( is_array( $child ) ) {
				$child['parent']     = $key;
				$child['menu_order'] = $i;
				$this->addField( $child );
			}
		}
		return $group;
	}

	/**
	 * Add one field, and its `sub_fields` recursively.
	 *
	 * @param array<string,mixed> $field ACF field array; `parent` is a group or field key.
	 * @return array<string,mixed>|false The stored field, or false when the key is missing.
	 */
	public function addField( array $field ): array|false {
		$key = isset( $field['key'] ) ? (string) $field['key'] : '';
		if ( '' === $key ) {
			return false;
		}
		$subs = isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ? $field['sub_fields'] : array();
		unset( $field['sub_fields'] );
		$this->removeChildren( $key );
		$field                = array_merge(
			array(
				'ID'                => 0,
				'label'             => '',
				'name'              => '',
				'type'              => 'text',
				'instructions'      => '',
				'required'          => 0,
				'conditional_logic' => 0,
				'wrapper'           => array(
					'width' => '',
					'class' => '',
					'id'    => '',
				),
				'menu_order'        => 0,
				'parent'            => 0,
			),
			$field
		);
		$this->children       = array();
		$field['_name']       = $field['name'];
		$field['local']       = 'php';
		$field['_valid']      = 1;
		$this->fields[ $key ] = $field;
		if ( '' !== (string) $field['name'] ) {
			$this->aliases[ (string) $field['name'] ] = $key;
		}
		foreach ( array_values( $subs ) as $i => $sub ) {
			if ( is_array( $sub ) ) {
				$sub['parent']     = $key;
				$sub['menu_order'] = $i;
				$this->addField( $sub );
			}
		}
		return $field;
	}

	/**
	 * Drop the fields below a parent key before it is re-added.
	 *
	 * @param string $owner Parent group or field key.
	 * @return void
	 */
	private function removeChildren( string $owner ): void {
		$this->children = array();
		foreach ( $this->childKeys( $owner ) as $key ) {
			$this->removeChildren( $key );
			if ( ( $this->aliases[ (string) $this->fields[ $key ]['name'] ] ?? null ) === $key ) {
				unset( $this->aliases[ (string) $this->fields[ $key ]['name'] ] );
			}
			unset( $this->fields[ $key ] );
		}
	}

	/**
	 * Keys of the direct children of a group or field, in menu order.
	 *
	 * @param string $owner Parent key.
	 * @return string[]
	 */
	private function childKeys( string $owner ): array {
		$out = array();
		foreach ( $this->fields as $key => $field ) {
			if ( (string) $field['parent'] === $owner ) {
				$out[ $key ] = (int) $field['menu_order'];
			}
		}
		asort( $out );
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * A group by key.
	 *
	 * @param string $key Group key.
	 * @return array<string,mixed>|false
	 */
	public function group( string $key ): array|false {
		return $this->groups[ $key ] ?? false;
	}

	/**
	 * Active and inactive groups matching a screen, ordered by menu order then title.
	 *
	 * @param array<string,mixed> $filter Screen params such as `post_type`; empty returns every group.
	 * @return array<int,array<string,mixed>>
	 */
	public function groups( array $filter = array() ): array {
		$out = array();
		foreach ( $this->groups as $group ) {
			if ( array() === $filter || $this->matches( $group['location'], $filter ) ) {
				$out[] = $group;
			}
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => array( (int) $a['menu_order'], (string) $a['title'] ) <=> array( (int) $b['menu_order'], (string) $b['title'] )
		);
		return $out;
	}

	/**
	 * Whether a location (OR of AND rule sets) matches the screen params.
	 *
	 * @param mixed               $location ACF location array.
	 * @param array<string,mixed> $screen   Screen params.
	 * @return bool
	 */
	private function matches( mixed $location, array $screen ): bool {
		if ( ! is_array( $location ) ) {
			return false;
		}
		foreach ( $location as $rules ) {
			if ( ! is_array( $rules ) || array() === $rules ) {
				continue;
			}
			$all = true;
			foreach ( $rules as $rule ) {
				$param = (string) ( $rule['param'] ?? '' );
				$have  = array_key_exists( $param, $screen ) ? (string) $screen[ $param ] : null;
				$equal = null !== $have && (string) ( $rule['value'] ?? '' ) === $have;
				$ok    = '!=' === ( $rule['operator'] ?? '==' ) ? ! $equal : $equal;
				if ( ! $ok ) {
					$all = false;
					break;
				}
			}
			if ( $all ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Direct child fields of a group or container field, with `sub_fields` filled in.
	 *
	 * @param string $owner Group or field key.
	 * @return array<int,array<string,mixed>>
	 */
	public function fields( string $owner ): array {
		if ( isset( $this->children[ $owner ] ) ) {
			return $this->children[ $owner ];
		}
		$out = array();
		foreach ( $this->childKeys( $owner ) as $key ) {
			$field = $this->field( $key );
			if ( false !== $field ) {
				$out[] = $field;
			}
		}
		$this->children[ $owner ] = $out;
		return $out;
	}

	/**
	 * A field by key, or by name when no key matches; container types carry `sub_fields`.
	 *
	 * @param string $selector Field key or name.
	 * @return array<string,mixed>|false
	 */
	public function field( string $selector ): array|false {
		$field = $this->fields[ $selector ] ?? null;
		if ( null === $field && isset( $this->aliases[ $selector ], $this->fields[ $this->aliases[ $selector ] ] ) ) {
			$field = $this->fields[ $this->aliases[ $selector ] ];
		}
		if ( null === $field ) {
			return false;
		}
		if ( in_array( $field['type'], self::CONTAINERS, true ) ) {
			$field['sub_fields'] = $this->fields( (string) $field['key'] );
		}
		return $field;
	}
}
