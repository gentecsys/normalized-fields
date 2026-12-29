/**
 * Helpers for the taxonomies screens: pure functions, covered by node tests.
 */

export const MAX_KEY = 32;

/**
 * A taxonomy key from a label: lower case letters, digits, dashes and underscores, at most 32 characters.
 *
 * @param {string} label Singular label.
 * @return {string} Key.
 */
export function keyFromLabel( label ) {
	return String( label || '' )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' )
		.slice( 0, MAX_KEY )
		.replace( /_+$/, '' );
}

/**
 * Label fields of the editor, in display order. `from` says which label the generated text is built from.
 */
export const LABEL_FIELDS = [
	{ key: 'name', from: 'plural' },
	{ key: 'singular_name', from: 'singular' },
	{ key: 'menu_name', from: 'plural' },
	{ key: 'all_items', from: 'plural' },
	{ key: 'edit_item', from: 'singular' },
	{ key: 'view_item', from: 'singular' },
	{ key: 'add_new_item', from: 'singular' },
	{ key: 'new_item_name', from: 'singular' },
	{ key: 'parent_item', from: 'singular' },
	{ key: 'search_items', from: 'plural' },
	{ key: 'not_found', from: 'plural' },
	{ key: 'back_to_items', from: 'plural' },
];

/**
 * The label text NF generates from the singular and plural labels (the same English text the server uses).
 *
 * @param {string} singular Singular label.
 * @param {string} plural   Plural label.
 * @return {Object} Text by label key.
 */
export function generatedLabels( singular, plural ) {
	return {
		name: plural,
		singular_name: singular,
		menu_name: plural,
		all_items: `All ${ plural }`,
		edit_item: `Edit ${ singular }`,
		view_item: `View ${ singular }`,
		add_new_item: `Add new ${ singular }`,
		new_item_name: `New ${ singular } name`,
		parent_item: `Parent ${ singular }`,
		search_items: `Search ${ plural }`,
		not_found: `No ${ plural } found`,
		back_to_items: `Back to ${ plural }`,
	};
}

/**
 * Label text that differs from the generated text; the only labels that are sent.
 *
 * @param {Object} labels   Label text by key, as shown in the form.
 * @param {string} singular Singular label.
 * @param {string} plural   Plural label.
 * @return {Object} Overrides.
 */
export function labelOverrides( labels, singular, plural ) {
	const generated = generatedLabels( singular, plural );
	const out = {};
	Object.entries( labels || {} ).forEach( ( [ key, text ] ) => {
		const value = String( text ?? '' ).trim();
		if ( key in generated && value && value !== generated[ key ] ) {
			out[ key ] = value;
		}
	} );
	return out;
}

/**
 * Shape the REST answer for the list: stored taxonomies, then those registered in code.
 *
 * @param {Object} res REST answer of `GET /admin/taxonomies`.
 * @return {Object[]} Items.
 */
export function listItems( res ) {
	const stored = ( res.taxonomies || [] ).map( ( t ) => ( {
		...t,
		status: t.active ? 'active' : 'inactive',
		total: Number( t.terms || 0 ),
	} ) );
	const code = ( res.code || [] ).map( ( t ) => ( {
		...t,
		status: 'active',
		total: 0,
	} ) );
	return [ ...stored, ...code ];
}

/**
 * The runtime state of a list item: `nfields` (registered by NF), `code-only` (registered by code), `none`.
 *
 * @param {Object} item List item.
 * @return {string} State.
 */
export function runtimeState( item ) {
	if ( item.source === 'code' ) {
		return 'code-only';
	}
	return item.registered ? 'nfields' : 'none';
}

/**
 * The text to show for a failed request: the server's reason for each field when it sends them, else its message.
 *
 * @param {Object} error    Error thrown by apiFetch.
 * @param {string} fallback Text when the error has nothing to show.
 * @return {string} Message.
 */
export function errorText( error, fallback ) {
	const fields = error?.data?.errors;
	if ( fields && typeof fields === 'object' ) {
		const reasons = Object.values( fields ).filter(
			( reason ) => typeof reason === 'string' && reason !== ''
		);
		if ( reasons.length ) {
			return reasons.join( ' ' );
		}
	}
	return error?.message || fallback;
}

/**
 * The form state for a stored definition (or a new one).
 *
 * @param {Object} def Stored definition, or nothing for a new taxonomy.
 * @return {Object} Form values.
 */
export function formFromTaxonomy( def ) {
	const d = def || {};
	return {
		key: d.key || '',
		singular: d.singular || '',
		plural: d.plural || '',
		description: d.description || '',
		labels: { ...( d.labels || {} ) },
		object_types: [ ...( d.object_types || [ 'post' ] ) ],
		public: d.public ?? true,
		hierarchical: d.hierarchical ?? false,
		show_ui: d.show_ui ?? true,
		show_in_menu: d.show_in_menu ?? true,
		show_tagcloud: d.show_tagcloud ?? true,
		show_in_quick_edit: d.show_in_quick_edit ?? true,
		show_admin_column: d.show_admin_column ?? false,
		meta_box: d.meta_box || 'default',
		show_in_rest: d.show_in_rest ?? true,
		rest_base: d.rest_base || '',
		rewrite_slug: d.rewrite_slug || '',
		rewrite_with_front: d.rewrite_with_front ?? true,
		rewrite_hierarchical: d.rewrite_hierarchical ?? false,
		query_var: d.query_var || '',
		active: d.active ?? true,
	};
}

/**
 * The request body for a form: label overrides only.
 *
 * @param {Object} form Form values.
 * @return {Object} Body.
 */
export function payloadFromForm( form ) {
	return {
		...form,
		labels: labelOverrides( form.labels, form.singular, form.plural ),
	};
}

/**
 * Check a form before it is sent; the server checks again and has the final say.
 *
 * @param {Object} form Form values.
 * @return {Object} Error code by field (`format`, `length`, `required`); empty when the form is fine.
 */
export function validateForm( form ) {
	const errors = {};
	if ( ! /^[a-z0-9_-]+$/.test( form.key || '' ) ) {
		errors.key = 'format';
	} else if ( form.key.length > MAX_KEY ) {
		errors.key = 'length';
	}
	if ( ! String( form.singular || '' ).trim() ) {
		errors.singular = 'required';
	}
	if ( ! ( form.object_types || [] ).length ) {
		errors.object_types = 'required';
	}
	return errors;
}

/**
 * Add or remove one post type from a list of attached post types.
 *
 * @param {string[]} types Attached post types.
 * @param {string}   type  Post type key.
 * @param {boolean}  on    Whether it is attached.
 * @return {string[]} New list.
 */
export function toggleType( types, type, on ) {
	const rest = ( types || [] ).filter( ( t ) => t !== type );
	return on ? [ ...rest, type ] : rest;
}

/**
 * The taxonomies whose attached post types change when a post type's taxonomy ticks change.
 *
 * @param {Object[]} taxonomies Stored taxonomies (`key`, `object_types`).
 * @param {string}   postType   Post type key.
 * @param {string[]} wanted     Taxonomy keys that should be attached to the post type.
 * @return {Object[]} `{ key, object_types }` for each taxonomy that must be saved.
 */
export function attachmentChanges( taxonomies, postType, wanted ) {
	const out = [];
	( taxonomies || [] ).forEach( ( t ) => {
		const has = ( t.object_types || [] ).includes( postType );
		const wants = ( wanted || [] ).includes( t.key );
		if ( has !== wants ) {
			out.push( {
				key: t.key,
				object_types: toggleType( t.object_types, postType, wants ),
			} );
		}
	} );
	return out;
}
