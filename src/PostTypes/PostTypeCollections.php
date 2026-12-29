<?php
/**
 * Links collections to a post type through their location rules.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\PostTypes;

use NFields\Collections\ChangeCheck;
use NFields\Collections\CollectionRepository;
use NFields\Collections\CollectionSanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the stored collections that target a post type, attaches one, or creates one from a starter template.
 */
final class PostTypeCollections {

	/**
	 * Constructor.
	 *
	 * @param CollectionRepository $collections Stored collections.
	 */
	public function __construct( private readonly CollectionRepository $collections ) {}

	/**
	 * Starter templates: key => label and fields.
	 *
	 * @return array<string,array{label:string,fields:array<int,array<string,string>>}>
	 */
	public static function templates(): array {
		return array(
			'blank'   => array(
				'label'  => __( 'Empty collection', 'normalized-fields' ),
				'fields' => array(),
			),
			'details' => array(
				'label'  => __( 'Subtitle, summary and image', 'normalized-fields' ),
				'fields' => array(
					array(
						'type'  => 'text',
						'label' => __( 'Subtitle', 'normalized-fields' ),
						'name'  => 'subtitle',
					),
					array(
						'type'  => 'textarea',
						'label' => __( 'Summary', 'normalized-fields' ),
						'name'  => 'summary',
					),
					array(
						'type'  => 'image',
						'label' => __( 'Image', 'normalized-fields' ),
						'name'  => 'image',
					),
				),
			),
			'link'    => array(
				'label'  => __( 'Link and caption', 'normalized-fields' ),
				'fields' => array(
					array(
						'type'  => 'url',
						'label' => __( 'Link', 'normalized-fields' ),
						'name'  => 'link',
					),
					array(
						'type'  => 'text',
						'label' => __( 'Caption', 'normalized-fields' ),
						'name'  => 'caption',
					),
				),
			),
		);
	}

	/**
	 * Every stored collection, for the attach list.
	 *
	 * @return array<int,array{key:string,title:string}>
	 */
	public function choices(): array {
		$out = array();
		foreach ( $this->collections->all() as $key => $group ) {
			$out[] = array(
				'key'   => (string) $key,
				'title' => sanitize_text_field( (string) ( $group['title'] ?? $key ) ),
			);
		}
		return $out;
	}

	/**
	 * The stored collections whose location rules name the post type.
	 *
	 * @param string $type Post type key.
	 * @return array<int,array{key:string,title:string,active:bool}>
	 */
	public function forType( string $type ): array {
		$out = array();
		foreach ( $this->collections->all() as $key => $group ) {
			if ( ! self::targets( $group, $type ) ) {
				continue;
			}
			$out[] = array(
				'key'    => (string) $key,
				'title'  => sanitize_text_field( (string) ( $group['title'] ?? $key ) ),
				'active' => ! isset( $group['active'] ) || (bool) $group['active'],
			);
		}
		return $out;
	}

	/**
	 * Add a location rule for the post type to a stored collection (an extra OR group); nothing changes when it already targets it.
	 *
	 * @param string $collection Collection key.
	 * @param string $type       Post type key.
	 * @return true|\WP_Error
	 */
	public function attach( string $collection, string $type ): bool|\WP_Error {
		$group = $this->collections->get( $collection );
		if ( null === $group ) {
			return new \WP_Error( 'nfields_collection_not_found', __( 'That collection does not exist.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( self::targets( $group, $type ) ) {
			return true;
		}
		$location          = is_array( $group['location'] ?? null ) ? $group['location'] : array();
		$location[]        = array( self::rule( $type ) );
		$group['location'] = $location;
		$this->collections->save( $group );
		return true;
	}

	/**
	 * Create a collection from a starter template, located on the post type.
	 *
	 * @param string $type     Post type key.
	 * @param string $template Template key.
	 * @param string $title    Collection title; empty for "<type> fields".
	 * @return array<string,mixed>|\WP_Error The stored collection.
	 */
	public function create( string $type, string $template, string $title = '' ): array|\WP_Error {
		$templates = self::templates();
		if ( ! isset( $templates[ $template ] ) ) {
			return new \WP_Error( 'nfields_collection_template', __( 'Choose a starter template from the list.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$title = sanitize_text_field( $title );
		if ( '' === $title ) {
			/* translators: %s: post type key. */
			$title = sprintf( __( '%s fields', 'normalized-fields' ), $type );
		}
		$group = ( new CollectionSanitizer() )->sanitize(
			array(
				'title'    => $title,
				'fields'   => $templates[ $template ]['fields'],
				'location' => array( array( self::rule( $type ) ) ),
			),
			null,
			true
		);
		if ( $group instanceof \WP_Error ) {
			return $group;
		}
		$this->collections->save( $group );
		( new ChangeCheck( $this->collections ) )->apply( $group, null );
		return $group;
	}

	/**
	 * Whether a collection has a location rule `post_type == $type`.
	 *
	 * @param array<string,mixed> $group Collection.
	 * @param string              $type  Post type key.
	 * @return bool
	 */
	private static function targets( array $group, string $type ): bool {
		foreach ( is_array( $group['location'] ?? null ) ? $group['location'] : array() as $and ) {
			foreach ( is_array( $and ) ? $and : array() as $rule ) {
				if ( is_array( $rule ) && 'post_type' === ( $rule['param'] ?? '' ) && '==' === ( $rule['operator'] ?? '==' ) && ( $rule['value'] ?? '' ) === $type ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * A `post_type == $type` rule.
	 *
	 * @param string $type Post type key.
	 * @return array<string,string>
	 */
	private static function rule( string $type ): array {
		return array(
			'param'    => 'post_type',
			'operator' => '==',
			'value'    => $type,
		);
	}
}
