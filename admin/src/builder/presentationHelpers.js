/**
 * Presentation settings of a collection (ACF field group keys), with defaults. Pure, tested with node:test.
 */

export const DEFAULTS = {
	position: 'normal',
	style: 'default',
	label_placement: 'top',
	instruction_placement: 'label',
	menu_order: 0,
	hide_on_screen: [],
};

const ALLOWED = {
	position: [ 'acf_after_title', 'normal', 'side' ],
	style: [ 'default', 'seamless' ],
	label_placement: [ 'top', 'left' ],
	instruction_placement: [ 'label', 'field' ],
};

/** Screen elements a collection can hide, in ACF's order. */
export const HIDE_ITEMS = [
	'permalink',
	'the_content',
	'excerpt',
	'discussion',
	'comments',
	'revisions',
	'slug',
	'author',
	'format',
	'page_attributes',
	'featured_image',
	'categories',
	'tags',
	'send-trackbacks',
];

/**
 * The presentation of a collection, each key valid.
 *
 * @param {Object} collection Collection draft.
 * @return {Object} Presentation keys.
 */
export function presentationOf( collection = {} ) {
	const out = { ...DEFAULTS };
	for ( const [ key, allowed ] of Object.entries( ALLOWED ) ) {
		if ( allowed.includes( collection[ key ] ) ) {
			out[ key ] = collection[ key ];
		}
	}
	const order = Number( collection.menu_order );
	out.menu_order = Number.isFinite( order ) ? Math.trunc( order ) : 0;
	out.hide_on_screen = Array.isArray( collection.hide_on_screen )
		? HIDE_ITEMS.filter( ( i ) => collection.hide_on_screen.includes( i ) )
		: [];
	return out;
}

/**
 * Toggle one hidden screen element.
 *
 * @param {string[]} list Hidden elements.
 * @param {string}   item Element.
 * @param {boolean}  on   Hide it.
 * @return {string[]} New list, in ACF's order.
 */
export function toggleHidden( list, item, on ) {
	const set = new Set( list );
	if ( on ) {
		set.add( item );
	} else {
		set.delete( item );
	}
	return HIDE_ITEMS.filter( ( i ) => set.has( i ) );
}
