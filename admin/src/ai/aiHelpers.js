// Helpers for the "Create with AI" box and the follow-up panel. No React here, so they can be tested with node.

export const MAX_PROMPT = 2000;

// A generated collection waiting to be opened in the builder as a new, unsaved one.
let pending = null;

/**
 * Keep a generated collection for the builder to pick up.
 *
 * @param {Object} result Route response: collection, changes, warnings.
 */
export function setPendingDraft( result ) {
	pending = result;
}

/**
 * The generated collection waiting for the builder. Reading does not clear it, so a repeated render sees it too.
 *
 * @return {Object|null} Route response, or null.
 */
export function peekPendingDraft() {
	return pending;
}

/**
 * Forget the waiting collection once the builder holds it.
 */
export function clearPendingDraft() {
	pending = null;
}

/**
 * The collection as the builder holds it: a generated one is never saved yet, so it has no key.
 *
 * @param {Object}  collection Collection from the route.
 * @param {boolean} keepKey    Keep the key (a follow-up on a saved collection).
 * @return {Object} Builder draft.
 */
export function toDraft( collection, keepKey = false ) {
	const draft = {
		...collection,
		fields: Array.isArray( collection.fields ) ? collection.fields : [],
		location: Array.isArray( collection.location )
			? collection.location
			: [],
	};
	if ( ! keepKey ) {
		draft.key = '';
	}
	return draft;
}

/**
 * Whether the prompt may be sent.
 *
 * @param {string} prompt Prompt text.
 * @return {boolean} True for 1 to 2000 characters after trimming.
 */
export function promptOk( prompt ) {
	const length = String( prompt ?? '' ).trim().length;
	return length > 0 && length <= MAX_PROMPT;
}

/**
 * What the screen says for an AI route error, by code. Server messages are used for nfields_ codes.
 *
 * @param {Object} err Error from api-fetch.
 * @return {{code:string,message:string}} Code and the text to show; the text is empty for codes the screen words itself.
 */
export function describeError( err ) {
	const code = String( err?.code ?? '' );
	if ( code === 'nfields_ai_off' || code === 'nfields_ai_unavailable' ) {
		return { code, message: '' };
	}
	if ( code.startsWith( 'nfields_' ) && err?.message ) {
		return { code, message: String( err.message ) };
	}
	return { code, message: '' };
}

/**
 * The follow-up changes as lines for a list: "Added: price", and so on.
 *
 * @param {Object} changes added, removed and changed field paths.
 * @return {{kind:string,paths:string[]}[]} Groups that have at least one path.
 */
export function changeGroups( changes ) {
	return [ 'added', 'changed', 'removed' ]
		.map( ( kind ) => ( {
			kind,
			paths: Array.isArray( changes?.[ kind ] ) ? changes[ kind ] : [],
		} ) )
		.filter( ( group ) => group.paths.length > 0 );
}
