<?php
/**
 * How a collection is shown on edit screens: box position, style, label and instruction placement, order, and the
 * screen elements it hides. Stored under ACF's field group keys, so exported collections keep their meaning.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises the presentation keys of a collection.
 */
final class Presentation {

	public const POSITIONS    = array( 'acf_after_title', 'normal', 'side' );
	public const STYLES       = array( 'default', 'seamless' );
	public const LABELS       = array( 'top', 'left' );
	public const INSTRUCTIONS = array( 'label', 'field' );

	/**
	 * Screen elements a collection can hide, with the classic editor selectors that hide them (ACF's list).
	 *
	 * @var array<string,string>
	 */
	public const HIDE = array(
		'permalink'       => '#edit-slug-box',
		'the_content'     => '#postdivrich',
		'excerpt'         => '#postexcerpt, #screen-meta label[for="postexcerpt-hide"]',
		'custom_fields'   => '#postcustom, #screen-meta label[for="postcustom-hide"]',
		'discussion'      => '#commentstatusdiv, #screen-meta label[for="commentstatusdiv-hide"]',
		'comments'        => '#commentsdiv, #screen-meta label[for="commentsdiv-hide"]',
		'revisions'       => '#revisionsdiv, #screen-meta label[for="revisionsdiv-hide"]',
		'slug'            => '#slugdiv, #screen-meta label[for="slugdiv-hide"]',
		'author'          => '#authordiv, #screen-meta label[for="authordiv-hide"]',
		'format'          => '#formatdiv, #screen-meta label[for="formatdiv-hide"]',
		'page_attributes' => '#pageparentdiv',
		'featured_image'  => '#postimagediv, #screen-meta label[for="postimagediv-hide"]',
		'categories'      => '#categorydiv, #screen-meta label[for="categorydiv-hide"]',
		'tags'            => '#tagsdiv-post_tag, #screen-meta label[for="tagsdiv-post_tag-hide"]',
		'send-trackbacks' => '#trackbacksdiv, #screen-meta label[for="trackbacksdiv-hide"]',
	);

	/**
	 * The presentation keys of a collection, each valid (unknown values fall back to the defaults).
	 *
	 * @param array<string,mixed> $group Collection.
	 * @return array{position: string, style: string, label_placement: string, instruction_placement: string, menu_order: int, hide_on_screen: string[]}
	 */
	public static function of( array $group ): array {
		$pick = static fn( string $key, array $allowed ): string => in_array( $group[ $key ] ?? null, $allowed, true ) ? (string) $group[ $key ] : $allowed[0];
		$hide = is_array( $group['hide_on_screen'] ?? null ) ? $group['hide_on_screen'] : array();
		return array(
			'position'              => in_array( $group['position'] ?? null, self::POSITIONS, true ) ? (string) $group['position'] : 'normal',
			'style'                 => $pick( 'style', self::STYLES ),
			'label_placement'       => $pick( 'label_placement', self::LABELS ),
			'instruction_placement' => $pick( 'instruction_placement', self::INSTRUCTIONS ),
			'menu_order'            => (int) ( is_numeric( $group['menu_order'] ?? null ) ? $group['menu_order'] : 0 ),
			'hide_on_screen'        => array_values( array_intersect( array_keys( self::HIDE ), array_map( 'strval', $hide ) ) ),
		);
	}

	/**
	 * Order collections as their boxes appear: by `menu_order`, then title.
	 *
	 * @param array<int,array<string,mixed>> $groups Collections.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sort( array $groups ): array {
		usort(
			$groups,
			static fn( array $a, array $b ): int => array( self::of( $a )['menu_order'], (string) ( $a['title'] ?? '' ) ) <=> array( self::of( $b )['menu_order'], (string) ( $b['title'] ?? '' ) )
		);
		return $groups;
	}
}
