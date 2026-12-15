/**
 * Pure state helpers for the toast stack (no WordPress imports, so they can be tested with node).
 */

export const KINDS = [ 'success', 'info', 'error' ];

/** Milliseconds a success or info toast stays. Errors stay until closed. */
export const DISMISS_AFTER = 4000;

/** Most toasts shown at once; older ones drop off first. */
export const MAX_TOASTS = 5;

/**
 * @param {string} kind success, info or error; anything else is info.
 * @return {string} A known kind.
 */
export function normalizeKind( kind ) {
	return KINDS.includes( kind ) ? kind : 'info';
}

/**
 * @param {string} kind Toast kind.
 * @return {number} Auto-dismiss delay in ms, or 0 when the toast stays until closed.
 */
export function dismissDelay( kind ) {
	return normalizeKind( kind ) === 'error' ? 0 : DISMISS_AFTER;
}

/**
 * Reducer for the toast list.
 *
 * @param {Object[]} state  Current toasts, oldest first.
 * @param {Object}   action `{ type: 'ADD', toast }` or `{ type: 'REMOVE', id }`.
 * @return {Object[]} Next toasts.
 */
export function reducer( state = [], action = {} ) {
	switch ( action.type ) {
		case 'ADD':
			return [ ...state, action.toast ].slice( -MAX_TOASTS );
		case 'REMOVE':
			return state.filter( ( t ) => t.id !== action.id );
		default:
			return state;
	}
}

/**
 * @param {number} id   Unique id.
 * @param {string} kind Toast kind.
 * @param {string} text Message.
 * @return {Object} Toast record.
 */
export function makeToast( id, kind, text ) {
	return { id, kind: normalizeKind( kind ), text: String( text ) };
}
