/**
 * Helpers for the post types list: pure functions, covered by node tests.
 */

export const MAX_KEY = 20;

/**
 * A post type key from a label: lower case letters, digits, dashes and underscores, at most 20 characters.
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
 * A plural label guessed from a singular one; the person can edit it.
 *
 * @param {string} singular Singular label.
 * @return {string} Plural label.
 */
export function pluralFromSingular( singular ) {
	const word = String( singular || '' ).trim();
	if ( ! word ) {
		return '';
	}
	if ( /[^aeiou]y$/i.test( word ) ) {
		return word.slice( 0, -1 ) + 'ies';
	}
	if ( /(s|x|z|ch|sh)$/i.test( word ) ) {
		return word + 'es';
	}
	return word + 's';
}

/**
 * Total posts across statuses.
 *
 * @param {Object} counts Post counts by status.
 * @return {number} Total.
 */
export function totalPosts( counts ) {
	return Object.values( counts || {} ).reduce(
		( sum, n ) => sum + Number( n || 0 ),
		0
	);
}

/**
 * The runtime state of a list item: `nfields` (registered by NF), `code` (another registration won, or a type that only
 * code registers) or `none` (not registered).
 *
 * @param {Object} item List item.
 * @return {string} State.
 */
export function runtimeState( item ) {
	if ( item.source === 'code' ) {
		return 'code-only';
	}
	return item.runtime?.state || 'none';
}

/**
 * Shape the REST answer for the list: stored types, then types registered in code.
 *
 * @param {Object} res REST answer of `GET /admin/post-types`.
 * @return {Object[]} Items.
 */
export function listItems( res ) {
	const stored = ( res.post_types || [] ).map( ( t ) => ( {
		...t,
		status: t.active ? 'active' : 'inactive',
		total: totalPosts( t.counts ),
	} ) );
	const code = ( res.code_types || [] ).map( ( t ) => ( {
		...t,
		status: 'active',
		total: totalPosts( t.counts ),
	} ) );
	return [ ...stored, ...code ];
}

/**
 * The text to show for a failed request: the server's reason for each field when it sends them
 * (for example "This key is reserved by WordPress."), else its message, else the fallback.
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
 * Label fields of the editor, in display order. `from` says which label the generated text is built from.
 */
export const LABEL_FIELDS = [
	{ key: 'name', from: 'plural' },
	{ key: 'singular_name', from: 'singular' },
	{ key: 'menu_name', from: 'plural' },
	{ key: 'all_items', from: 'plural' },
	{ key: 'add_new_item', from: 'singular' },
	{ key: 'edit_item', from: 'singular' },
	{ key: 'new_item', from: 'singular' },
	{ key: 'view_item', from: 'singular' },
	{ key: 'search_items', from: 'plural' },
	{ key: 'not_found', from: 'plural' },
	{ key: 'not_found_in_trash', from: 'plural' },
	{ key: 'archives', from: 'singular' },
	{ key: 'items_list', from: 'plural' },
];

/**
 * The label text NF generates from the singular and plural labels (the same text the server uses).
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
		all_items: plural,
		add_new_item: `Add new ${ singular }`,
		edit_item: `Edit ${ singular }`,
		new_item: `New ${ singular }`,
		view_item: `View ${ singular }`,
		search_items: `Search ${ plural }`,
		not_found: `No ${ plural } found`,
		not_found_in_trash: `No ${ plural } found in the trash`,
		archives: `${ singular } archives`,
		items_list: `${ plural } list`,
	};
}

/**
 * Keep only the labels that differ from the generated text, so a later change of the singular or plural label still
 * reaches the labels nobody edited.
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
 * The form state for a stored definition (or a new one).
 *
 * @param {Object} def Stored definition, or nothing for a new type.
 * @return {Object} Form values.
 */
export function formFromType( def ) {
	const d = def || {};
	return {
		key: d.key || '',
		singular: d.singular || '',
		plural: d.plural || '',
		description: d.description || '',
		labels: { ...( d.labels || {} ) },
		public: d.public ?? true,
		hierarchical: d.hierarchical ?? false,
		has_archive: d.has_archive ?? false,
		supports: d.supports || [ 'title', 'editor', 'thumbnail' ],
		menu_icon: d.menu_icon || 'dashicons-admin-post',
		menu_position:
			d.menu_position === null || d.menu_position === undefined
				? ''
				: String( d.menu_position ),
		show_in_rest: d.show_in_rest ?? true,
		rest_base: d.rest_base || '',
		rewrite_slug: d.rewrite_slug || '',
		rewrite_with_front: d.rewrite_with_front ?? true,
		query_var: d.query_var || '',
		capability_type: d.capability_type || 'post',
		capability_own: ! [ 'post', 'page' ].includes(
			d.capability_type || 'post'
		),
		capability_roles: toggleRole(
			d.capability_roles,
			'administrator',
			true
		),
		active: d.active ?? true,
	};
}

/**
 * The request body for a form: label overrides only, and an empty menu position as null.
 *
 * @param {Object} form Form values.
 * @return {Object} Body.
 */
export function payloadFromForm( form ) {
	return {
		...form,
		labels: labelOverrides( form.labels, form.singular, form.plural ),
		menu_position: form.menu_position === '' ? null : form.menu_position,
	};
}

/**
 * Check a form before it is sent; the server checks again and has the final say.
 *
 * @param {Object} form Form values.
 * @return {Object} Error code by field (`format`, `length`, `required`, `number`); empty when the form is fine.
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
	const position = String( form.menu_position ?? '' ).trim();
	if (
		position !== '' &&
		( ! /^\d+$/.test( position ) || +position < 1 || +position > 100 )
	) {
		errors.menu_position = 'number';
	}
	return errors;
}

/**
 * Whether a form changed the key of a stored type, which moves its posts.
 *
 * @param {string} original Stored key.
 * @param {string} current  Key in the form.
 * @return {boolean} True for a key change.
 */
export function keyChanged( original, current ) {
	return Boolean( original ) && original !== current;
}

/**
 * Add or remove a role in a list of roles; Administrator can never be removed, so some role can always edit.
 *
 * @param {string[]|undefined} roles Current roles.
 * @param {string}             role  Role slug.
 * @param {boolean}            on    Whether the role is ticked.
 * @return {string[]} New list, Administrator first.
 */
export function toggleRole( roles, role, on ) {
	const rest = ( roles || [] ).filter(
		( r ) => r !== role && r !== 'administrator'
	);
	if ( on && role !== 'administrator' ) {
		rest.push( role );
	}
	return [ 'administrator', ...rest ];
}

/**
 * The request body for linking a collection, or null when nothing is chosen or the choice is incomplete.
 *
 * @param {{action?:string, template?:string, collection?:string, title?:string}|null} choice Form choice.
 * @return {Object|null} Body with `action` and `template` or `collection`.
 */
export function linkPayload( choice ) {
	if ( ! choice ) {
		return null;
	}
	if ( choice.action === 'create' && choice.template ) {
		const body = { action: 'create', template: choice.template };
		if ( choice.title && choice.title.trim() ) {
			body.title = choice.title.trim();
		}
		return body;
	}
	if ( choice.action === 'attach' && choice.collection ) {
		return { action: 'attach', collection: choice.collection };
	}
	return null;
}
