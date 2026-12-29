/**
 * Helpers for the options pages form: pure functions, covered by node tests.
 */

export const DEFAULT_CAPABILITY = 'manage_options';
export const DEFAULT_ICON = 'dashicons-admin-settings';

// The edit page's address for a page being added. No menu slug has a dot.
export const NEW_PAGE = '.new';

export const CAPABILITIES = [
	'manage_options',
	'edit_pages',
	'edit_posts',
	'publish_posts',
	'upload_files',
];

export const ICONS = [
	'dashicons-admin-settings',
	'dashicons-admin-generic',
	'dashicons-admin-appearance',
	'dashicons-admin-home',
	'dashicons-admin-site',
	'dashicons-admin-tools',
	'dashicons-admin-users',
	'dashicons-admin-links',
	'dashicons-admin-media',
	'dashicons-admin-network',
	'dashicons-megaphone',
	'dashicons-email',
	'dashicons-star-filled',
	'dashicons-location',
	'dashicons-calendar-alt',
	'dashicons-cart',
	'dashicons-store',
	'dashicons-building',
	'dashicons-share',
	'dashicons-editor-code',
	'dashicons-layout',
	'dashicons-art',
	'dashicons-database',
	'dashicons-shield',
];

/**
 * A blank form.
 *
 * @return {Object} Form values.
 */
export function emptyForm() {
	return {
		title: '',
		menu_title: '',
		slug: '',
		parent: '',
		capability: DEFAULT_CAPABILITY,
		position: '',
		icon: DEFAULT_ICON,
		redirect: true,
		post_id: '',
		update_button: '',
		updated_message: '',
		active: true,
	};
}

/**
 * A form filled from a stored page.
 *
 * @param {Object} page Page from the REST route.
 * @return {Object} Form values.
 */
export function formFromPage( page ) {
	return {
		...emptyForm(),
		title: page.title ?? '',
		menu_title:
			page.menu_title === page.title ? '' : ( page.menu_title ?? '' ),
		slug: page.slug ?? '',
		parent: page.parent ?? '',
		capability: page.capability || DEFAULT_CAPABILITY,
		position:
			page.position === null || page.position === undefined
				? ''
				: String( page.position ),
		icon: page.icon || DEFAULT_ICON,
		redirect: page.redirect !== false,
		post_id: page.post_id ?? '',
		update_button: page.update_button ?? '',
		updated_message: page.updated_message ?? '',
		active: page.active !== false,
	};
}

/**
 * The slug a title makes, as the server makes it (lower case, dashes).
 *
 * @param {string} title Title.
 * @return {string} Slug, without the uniqueness suffix the server adds.
 */
export function slugFromTitle( title ) {
	return String( title )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' );
}

/**
 * Whether a menu slug has only the characters the server keeps.
 *
 * @param {string} slug Slug.
 * @return {boolean} True when valid or empty (empty means: made from the title).
 */
export function isValidSlug( slug ) {
	return slug === '' || /^[a-z0-9_-]+$/.test( slug );
}

/**
 * Whether a value location is an object ID or an option prefix.
 *
 * @param {string} postId Value location.
 * @return {boolean} True when valid or empty.
 */
export function isValidPostId( postId ) {
	return /^[A-Za-z0-9_-]{0,100}$/.test( postId );
}

/**
 * Form errors by field. An empty object means the form can be sent.
 *
 * @param {Object} form    Form values.
 * @param {Object} context `slug` the page has now and `pages` (slug and parent of each).
 * @return {Object} Field name to message.
 */
export function validateForm( form, context = {} ) {
	const errors = {};
	if ( form.title.trim() === '' ) {
		errors.title = 'title';
	}
	if ( ! isValidSlug( form.slug ) ) {
		errors.slug = 'slug';
	}
	if ( ! isValidPostId( form.post_id ) ) {
		errors.post_id = 'post_id';
	}
	if ( form.position !== '' && ! /^-?\d+$/.test( form.position ) ) {
		errors.position = 'position';
	}
	if ( form.slug !== '' && form.slug === form.parent ) {
		errors.parent = 'parent';
	} else if (
		form.parent !== '' &&
		parentCycles( context.slug ?? '', form.parent, context.pages ?? [] )
	) {
		errors.parent = 'parent_cycle';
	}
	return errors;
}

/**
 * Whether choosing `parent` for the page `slug` would make the parents run in a circle.
 *
 * @param {string}                           slug   Slug the page has now ('' for a new page).
 * @param {string}                           parent Chosen parent.
 * @param {{slug: string, parent: string}[]} pages  Every page with its parent.
 * @return {boolean} True when following the parents leads back to the page.
 */
export function parentCycles( slug, parent, pages ) {
	// A new page has no children yet, so it cannot close a circle.
	const seen = slug === '' ? [] : [ slug ];
	let current = slug === '' ? '' : parent;
	while ( current ) {
		if ( seen.includes( current ) ) {
			return true;
		}
		seen.push( current );
		current = pages.find( ( p ) => p.slug === current )?.parent;
	}
	return false;
}

/**
 * The body to send. Empty optional settings are left out so the server's defaults apply; a position is sent as a number.
 *
 * @param {Object} form Form values.
 * @return {Object} Request body.
 */
export function payloadFromForm( form ) {
	const body = {
		title: form.title.trim(),
		menu_title: form.menu_title.trim(),
		parent: form.parent,
		capability: form.capability,
		icon: form.icon,
		redirect: Boolean( form.redirect ),
		post_id: form.post_id,
		update_button: form.update_button.trim(),
		updated_message: form.updated_message.trim(),
		active: Boolean( form.active ),
		position: form.position === '' ? null : Number( form.position ),
	};
	if ( form.slug !== '' ) {
		body.slug = form.slug;
	}
	return body;
}

/**
 * The parent as people read it: a menu's name, or a page's title.
 *
 * @param {string}   parent  Parent slug.
 * @param {Object[]} parents Choices from the REST route.
 * @return {string} Label, or an empty string for a top-level page.
 */
export function parentLabel( parent, parents ) {
	if ( ! parent ) {
		return '';
	}
	return parents.find( ( p ) => p.value === parent )?.label ?? parent;
}

/**
 * Every parent on offer: the admin menus of this site (plugins' menus included) when the page sent them, else the core
 * menus the route knows, then the options pages.
 *
 * @param {Object[]} parents Choices from the REST route.
 * @param {Object[]} menus   Top level admin menus, from the page.
 * @return {Object[]} Choices.
 */
export function withAdminMenus( parents, menus ) {
	if ( ! menus?.length ) {
		return parents;
	}
	return [
		...menus.map( ( m ) => ( { ...m, kind: 'core' } ) ),
		...parents.filter( ( p ) => p.kind === 'nfields' ),
	];
}

/**
 * The parent choices a page may use: never itself. A saved parent that is gone stays in the list, so saving the form does not
 * change it unseen.
 *
 * @param {Object[]} parents Choices.
 * @param {string}   slug    Slug of the page being edited.
 * @param {string}   current Parent saved for the page.
 * @return {Object[]} Choices.
 */
export function parentChoices( parents, slug, current = '' ) {
	const out = parents.filter( ( p ) => p.value !== slug );
	if ( current && ! out.some( ( p ) => p.value === current ) ) {
		out.push( { value: current, label: current, kind: 'missing' } );
	}
	return out;
}

/**
 * The capabilities to choose from: the usual ones first, then the site's others, and always the page's own.
 *
 * @param {string[]} all     Capabilities from the REST route.
 * @param {string}   current Capability of the page.
 * @return {string[]} Capabilities, each once.
 */
export function capabilityChoices( all, current ) {
	return [ ...new Set( [ ...CAPABILITIES, ...( all ?? [] ), current ] ) ];
}
