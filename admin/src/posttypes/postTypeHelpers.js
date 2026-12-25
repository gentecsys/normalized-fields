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
 * The runtime state of a list item: `nf` (registered by NF), `code` (another registration won, or a type that only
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
