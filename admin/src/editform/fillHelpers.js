/**
 * Pure helpers for the AI fill panel (no React), tested with node:test.
 */

import { startValue } from './formHelpers.js';

/** Longest source text the panel sends; the route cuts it at the same size. */
export const MAX_FILL_TEXT = 60000;

/**
 * Whether the pasted text can be sent.
 *
 * @param {string} text Pasted text.
 * @return {boolean} True when there is something to read and it is not over the limit.
 */
export function fillTextOk( text ) {
	const length = String( text ?? '' ).trim().length;
	return length > 0 && length <= MAX_FILL_TEXT;
}

/**
 * Whether the fill can be sent: a chosen PDF, or readable text. They are alternatives; a chosen PDF wins.
 *
 * @param {string}      text Pasted text.
 * @param {number|null} pdf  Attachment id of the chosen PDF, or null.
 * @return {boolean} True when there is a source to send.
 */
export function fillSourceOk( text, pdf ) {
	return Number( pdf ) > 0 || fillTextOk( text );
}

/**
 * The request body for the fill route: `attachment_id` when a PDF is chosen, otherwise `text`.
 *
 * @param {string}      text Pasted text.
 * @param {number|null} pdf  Attachment id of the chosen PDF, or null.
 * @return {Object} Body to send.
 */
export function fillBody( text, pdf ) {
	return Number( pdf ) > 0
		? { attachment_id: Number( pdf ) }
		: { text: String( text ?? '' ).trim() };
}

/**
 * Read the chosen media item as `{ id, name }`; null unless it is a PDF.
 *
 * @param {Object} attachment Attachment JSON from the media frame.
 * @return {{id: number, name: string}|null} The picked PDF.
 */
export function pickedPdf( attachment ) {
	if ( ! attachment || attachment.mime !== 'application/pdf' ) {
		return null;
	}
	const id = Number( attachment.id );
	if ( ! ( id > 0 ) ) {
		return null;
	}
	const name = String(
		attachment.filename || attachment.title || `#${ id }`
	);
	return { id, name };
}

/**
 * Place the values the route returned into the form's values. Only fields the form has are touched; a key the form
 * does not know is ignored. Nothing is saved: the editor still saves the post.
 *
 * @param {Object[]} fields   The form's top-level fields.
 * @param {Object}   current  Current values by field key.
 * @param {Object}   response Route response: `{ values, dropped, skipped }`.
 * @return {{values: Object, filled: string[], dropped: string[]}} New values, the keys that were filled and the names the route dropped.
 */
export function applyFill( fields, current, response ) {
	const returned =
		response?.values && typeof response.values === 'object'
			? response.values
			: {};
	const values = { ...current };
	const filled = [];
	for ( const field of fields ) {
		if ( ! Object.prototype.hasOwnProperty.call( returned, field.key ) ) {
			continue;
		}
		values[ field.key ] = startValue( field, returned[ field.key ] );
		filled.push( field.key );
	}
	return {
		values,
		filled,
		dropped: Array.isArray( response?.dropped )
			? response.dropped.map( String )
			: [],
	};
}
