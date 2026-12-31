/**
 * Pure helpers for Series (repeater) and Group values in the edit form (no React), tested with node:test.
 *
 * A Series value is a list of rows, each an object keyed by sub-field key; a Group value is one such object. While
 * editing, each row carries a client-only `ROW_ID` property so React keeps focus and state on the right row when
 * rows move; {@link stripIds} removes it before values are compared or sent.
 */

import { displayText } from './dateDisplay.js';

/** Client-only row identity, never sent to the server. */
export const ROW_ID = '__nfRow';

/** Rows drawn per page; longer Series page so large posts stay fast. */
export const PAGE_SIZE = 20;

/** Rows open on load when the Series has at most this many; larger Series start collapsed. */
export const OPEN_LIMIT = 5;

let counter = 0;

/**
 * A fresh row id.
 *
 * @return {string} Id unique on the page.
 */
export function nextRowId() {
	counter += 1;
	return `r${ counter }`;
}

/**
 * Whether a field holds sub-fields edited by the form.
 *
 * @param {Object} field Field definition.
 * @return {boolean} True for a Series or a Group with sub-fields.
 */
export function isContainer( field ) {
	return (
		( field?.type === 'repeater' || field?.type === 'group' ) &&
		Array.isArray( field.sub_fields )
	);
}

/**
 * Rows of a stored Series value (false, null or '' mean none).
 *
 * @param {unknown} value Raw value.
 * @return {Object[]} Rows.
 */
export function rowsOf( value ) {
	if ( ! Array.isArray( value ) ) {
		return [];
	}
	return value.filter( ( row ) => row && typeof row === 'object' );
}

/**
 * Remove client row ids, through nested Series and Groups.
 *
 * @param {unknown} value Value.
 * @return {unknown} The value without row ids.
 */
export function stripIds( value ) {
	if ( Array.isArray( value ) ) {
		return value.map( stripIds );
	}
	if ( value && typeof value === 'object' ) {
		const out = {};
		for ( const [ k, v ] of Object.entries( value ) ) {
			if ( k !== ROW_ID ) {
				out[ k ] = stripIds( v );
			}
		}
		return out;
	}
	return value;
}

/**
 * Add row ids to a Series value and its nested Series.
 *
 * @param {Object}                             field Series or Group definition.
 * @param {unknown}                            value Raw value.
 * @param {(f: Object, v: unknown) => unknown} start Starting value for a non-container sub-field.
 * @return {unknown} Value ready for editing.
 */
export function prepare( field, value, start ) {
	const subs = field.sub_fields ?? [];
	const fill = ( row ) => {
		const out = { ...row };
		for ( const sub of subs ) {
			out[ sub.key ] = isContainer( sub )
				? prepare( sub, row?.[ sub.key ], start )
				: start( sub, row?.[ sub.key ] );
		}
		return out;
	};
	if ( field.type === 'group' ) {
		return fill( value && typeof value === 'object' ? value : {} );
	}
	return rowsOf( value ).map( ( row ) => ( {
		...fill( row ),
		[ ROW_ID ]: nextRowId(),
	} ) );
}

/**
 * A new, empty row for a Series.
 *
 * @param {Object}                             field Series definition.
 * @param {(f: Object, v: unknown) => unknown} start Starting value for a non-container sub-field.
 * @return {Object} Row.
 */
export function blankRow( field, start ) {
	return {
		...prepare( { ...field, type: 'group' }, {}, start ),
		[ ROW_ID ]: nextRowId(),
	};
}

/**
 * A copy of a row with new ids (also in nested Series).
 *
 * @param {Object} row Row.
 * @return {Object} Copy.
 */
export function copyRow( row ) {
	const fresh = ( value ) => {
		if ( Array.isArray( value ) ) {
			return value.map( fresh );
		}
		if ( value && typeof value === 'object' ) {
			const out = {};
			for ( const [ k, v ] of Object.entries( value ) ) {
				out[ k ] = k === ROW_ID ? nextRowId() : fresh( v );
			}
			return out;
		}
		return value;
	};
	return fresh( row );
}

/**
 * Insert a row.
 *
 * @param {Object[]} rows Rows.
 * @param {Object}   row  New row.
 * @param {number}   at   Index; past the end appends.
 * @return {Object[]} New rows.
 */
export function insertRow( rows, row, at = rows.length ) {
	const out = [ ...rows ];
	out.splice( Math.min( Math.max( at, 0 ), rows.length ), 0, row );
	return out;
}

/**
 * Remove a row.
 *
 * @param {Object[]} rows Rows.
 * @param {number}   at   Index.
 * @return {Object[]} New rows.
 */
export function removeRow( rows, at ) {
	return rows.filter( ( _, i ) => i !== at );
}

/**
 * Move a row by one place.
 *
 * @param {Object[]} rows Rows.
 * @param {number}   at   Index.
 * @param {number}   by   -1 (up) or 1 (down).
 * @return {Object[]} New rows (unchanged when the move leaves the list).
 */
export function moveRow( rows, at, by ) {
	const to = at + by;
	if ( to < 0 || to >= rows.length ) {
		return rows;
	}
	const out = [ ...rows ];
	[ out[ at ], out[ to ] ] = [ out[ to ], out[ at ] ];
	return out;
}

/**
 * Replace one sub-value of a row.
 *
 * @param {Object[]} rows  Rows.
 * @param {number}   at    Row index.
 * @param {string}   key   Sub-field key.
 * @param {unknown}  value New value.
 * @return {Object[]} New rows.
 */
export function setCell( rows, at, key, value ) {
	return rows.map( ( row, i ) =>
		i === at ? { ...row, [ key ]: value } : row
	);
}

/**
 * Row limits from the Series settings (0 or '' means none).
 *
 * @param {Object} field Series definition.
 * @return {{min: number, max: number}} Limits; max 0 means no limit.
 */
export function limits( field ) {
	return {
		min: Math.max( 0, Number( field.min ) || 0 ),
		max: Math.max( 0, Number( field.max ) || 0 ),
	};
}

/**
 * Whether another row may be added.
 *
 * @param {Object} field Series definition.
 * @param {number} count Rows now.
 * @return {boolean} False at the maximum.
 */
export function canAdd( field, count ) {
	const { max } = limits( field );
	return max === 0 || count < max;
}

/**
 * Whether a row may be removed.
 *
 * @param {Object} field Series definition.
 * @param {number} count Rows now.
 * @return {boolean} False at the minimum.
 */
export function canRemove( field, count ) {
	return count > limits( field ).min;
}

/**
 * Text shown in a row's header: the collapsed-title sub-field's value when set, else the first text. Dates and times are
 * in the field's display format.
 *
 * @param {Object} field Series definition.
 * @param {Object} row   Row.
 * @return {string} Summary, at most 60 characters.
 */
export function rowSummary( field, row ) {
	const subs = field.sub_fields ?? [];
	const chosen = subs.find( ( s ) => s.key === field.collapsed );
	const pick =
		chosen ??
		subs.find(
			( s ) =>
				! isContainer( s ) &&
				typeof row?.[ s.key ] === 'string' &&
				row[ s.key ].trim() !== ''
		);
	if ( ! pick ) {
		return '';
	}
	const v = row?.[ pick.key ];
	const text = Array.isArray( v )
		? v.join( ', ' )
		: displayText( pick, v ) || String( v ?? '' );
	const clean = text.replace( /<[^>]*>/g, '' ).trim();
	return clean.length > 60 ? `${ clean.slice( 0, 59 ) }…` : clean;
}

/**
 * Page count and the slice of rows on a page.
 *
 * @param {number} count Rows.
 * @param {number} page  Page (0-based), clamped to the last page.
 * @param {number} size  Rows per page.
 * @return {{pages: number, page: number, start: number, end: number}} Page bounds (end exclusive).
 */
export function pageBounds( count, page, size = PAGE_SIZE ) {
	const pages = Math.max( 1, Math.ceil( count / size ) );
	const p = Math.min( Math.max( page, 0 ), pages - 1 );
	return {
		pages,
		page: p,
		start: p * size,
		end: Math.min( count, ( p + 1 ) * size ),
	};
}
