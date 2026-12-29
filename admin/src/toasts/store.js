import { createReduxStore, dispatch, register } from '@wordpress/data';
import { speak } from '@wordpress/a11y';
import { makeToast, reducer } from './toastHelpers';

export const STORE = 'nfields/toasts';

let nextId = 1;

const store = createReduxStore( STORE, {
	reducer,
	actions: {
		add: ( toast ) => ( { type: 'ADD', toast } ),
		remove: ( id ) => ( { type: 'REMOVE', id } ),
	},
	selectors: {
		getToasts: ( state ) => state,
	},
} );

register( store );

/**
 * Show a toast and announce it to assistive technology.
 *
 * @param {string} kind success, info or error.
 * @param {string} text Message.
 * @return {number} Toast id.
 */
export function notify( kind, text ) {
	const toast = makeToast( nextId++, kind, text );
	dispatch( STORE ).add( toast );
	speak( toast.text, toast.kind === 'error' ? 'assertive' : 'polite' );
	return toast.id;
}
