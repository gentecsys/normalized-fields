/**
 * Pure helpers for the edit form renderer (no React), so they can be tested with node:test.
 *
 * Values are the raw values the form route returns by field key: text as strings, a multi-select or checkbox as
 * an array of choice values, a true/false as 0 or 1, dates in ACF's storage formats, a Series as a list of rows and a
 * Group as one row (rows keyed by sub-field key).
 */

import { isContainer, prepare, stripIds } from './seriesHelpers.js';
import {
	MEDIA_TYPES,
	RELATION_TYPES,
	isBlank,
	linkValue,
	mapValue,
	startIds,
} from './controlHelpers.js';

/** Field types this renderer draws; other types are shown read-only and never sent back. */
export const SUPPORTED_TYPES = [
	'text',
	'textarea',
	'email',
	'url',
	'password',
	'number',
	'range',
	'select',
	'checkbox',
	'radio',
	'button_group',
	'true_false',
	'date_picker',
	'date_time_picker',
	'time_picker',
	'image',
	'file',
	'gallery',
	'post_object',
	'page_link',
	'relationship',
	'user',
	'taxonomy',
	'link',
	'google_map',
	'wysiwyg',
	'repeater',
	'group',
];

/**
 * Whether a text holds HTML tags.
 *
 * @param {string} text Text.
 * @return {boolean} True when it does; "5 < 10" does not.
 */
export function hasTags( text ) {
	return /<[a-z!/]/i.test( String( text ?? '' ) );
}

/** Types that hold no value: a Message shows its text, a Tab or Accordion starts a section. */
export const LAYOUT_TYPES = [ 'message', 'tab', 'accordion' ];

/**
 * Whether the renderer can edit a field type.
 *
 * @param {string} type Field type.
 * @return {boolean} True when drawn as a control.
 */
export function isSupported( type ) {
	return SUPPORTED_TYPES.includes( type );
}

/**
 * Whether a field holds several values (array).
 *
 * @param {Object} field Field definition.
 * @return {boolean} True for a checkbox or a multiple select.
 */
export function isMultiple( field ) {
	return (
		field.type === 'checkbox' ||
		( field.type === 'select' && Number( field.multiple ) === 1 )
	);
}

/**
 * Choices as `{ value, label }` options. ACF stores them as an object, value => label.
 *
 * @param {Object} field Field definition.
 * @return {{value: string, label: string}[]} Options in stored order.
 */
export function choiceOptions( field ) {
	const choices = field.choices;
	if ( ! choices || typeof choices !== 'object' ) {
		return [];
	}
	return Object.entries( choices ).map( ( [ value, label ] ) => ( {
		value: String( value ),
		label: String( label ),
	} ) );
}

/**
 * Value a control starts with: the stored value, or an empty value of the right shape.
 *
 * @param {Object}  field Field definition.
 * @param {unknown} value Raw stored value (may be undefined, null or '').
 * @return {unknown} Value for the control.
 */
export function initialValue( field, value ) {
	if ( isMultiple( field ) ) {
		if ( Array.isArray( value ) ) {
			return value.map( String );
		}
		return value === null || value === undefined || value === ''
			? []
			: [ String( value ) ];
	}
	if (
		MEDIA_TYPES.includes( field.type ) ||
		RELATION_TYPES.includes( field.type )
	) {
		return startIds( field, value );
	}
	if ( field.type === 'link' ) {
		return linkValue( value );
	}
	if ( field.type === 'google_map' ) {
		return mapValue( value );
	}
	if ( field.type === 'true_false' ) {
		return Number( value ) === 1 || value === true ? 1 : 0;
	}
	if ( value === null || value === undefined || Array.isArray( value ) ) {
		return '';
	}
	return typeof value === 'object' ? '' : value;
}

/**
 * Whether a setting is on, as PHP sees it (`'0'` is off).
 *
 * @param {unknown} setting Setting.
 * @return {boolean} True when on.
 */
const isOn = ( setting ) => Boolean( setting ) && setting !== '0';

/**
 * Whether PHP code disabled the whole field: it is shown, and never sent. A list names single choices instead.
 *
 * @param {Object} field Field definition.
 * @return {boolean} True when disabled.
 */
export function isDisabled( field ) {
	return ! Array.isArray( field?.disabled ) && isOn( field?.disabled );
}

/**
 * Whether the field's control can't be changed (disabled or read-only).
 *
 * @param {Object} field Field definition.
 * @return {boolean} True when locked.
 */
export function isLocked( field ) {
	return isDisabled( field ) || isOn( field?.readonly );
}

/**
 * Value a field starts with in the form: the control's starting value for types the form edits, Series and Groups
 * prepared row by row, and the raw value kept as it is for types it cannot edit yet (so a row sent back keeps it).
 *
 * @param {Object}  field Field definition.
 * @param {unknown} value Raw stored value.
 * @return {unknown} Value to edit.
 */
export function startValue( field, value ) {
	if ( isContainer( field ) ) {
		return prepare( field, value, startValue );
	}
	return isSupported( field.type ) ? initialValue( field, value ) : value;
}

/**
 * ACF stores a date as `Ymd`; the date input wants `Y-m-d`.
 *
 * @param {string} stored Stored date (`20261215`) or ''.
 * @return {string} Input value (`2026-12-15`) or ''.
 */
export function dateToInput( stored ) {
	const s = String( stored ?? '' );
	return /^\d{8}$/.test( s )
		? `${ s.slice( 0, 4 ) }-${ s.slice( 4, 6 ) }-${ s.slice( 6, 8 ) }`
		: '';
}

/**
 * Inverse of {@link dateToInput}.
 *
 * @param {string} input Input value (`2026-12-15`) or ''.
 * @return {string} Stored date (`20261215`) or ''.
 */
export function inputToDate( input ) {
	return /^\d{4}-\d{2}-\d{2}$/.test( String( input ) )
		? String( input ).replace( /-/g, '' )
		: '';
}

/**
 * A stored date-time (`Y-m-d H:i:s`) as a `datetime-local` input value.
 *
 * @param {string} stored Stored value or ''.
 * @return {string} `Y-m-dTH:i` or ''.
 */
export function dateTimeToInput( stored ) {
	const m = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/.exec(
		String( stored ?? '' )
	);
	return m ? `${ m[ 1 ] }T${ m[ 2 ] }` : '';
}

/**
 * Inverse of {@link dateTimeToInput}.
 *
 * @param {string} input `datetime-local` value or ''.
 * @return {string} Stored value `Y-m-d H:i:s` or ''.
 */
export function inputToDateTime( input ) {
	const m = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/.exec( String( input ) );
	return m ? `${ m[ 1 ] } ${ m[ 2 ] }:00` : '';
}

/**
 * A stored time (`H:i:s`) as a `time` input value.
 *
 * @param {string} stored Stored value or ''.
 * @return {string} `H:i` or ''.
 */
export function timeToInput( stored ) {
	const m = /^(\d{2}:\d{2})/.exec( String( stored ?? '' ) );
	return m ? m[ 1 ] : '';
}

/**
 * Inverse of {@link timeToInput}.
 *
 * @param {string} input `H:i` or ''.
 * @return {string} `H:i:s` or ''.
 */
export function inputToTime( input ) {
	return /^\d{2}:\d{2}$/.test( String( input ) ) ? `${ input }:00` : '';
}

/**
 * Whether two values are the same for dirty tracking (arrays compared in order).
 *
 * @param {unknown} a Value.
 * @param {unknown} b Value.
 * @return {boolean} True when equal.
 */
export function sameValue( a, b ) {
	const deep = ( v ) =>
		( v && typeof v === 'object' && ! Array.isArray( v ) ) ||
		( Array.isArray( v ) &&
			v.some( ( x ) => x !== null && typeof x === 'object' ) );
	if ( deep( a ) || deep( b ) ) {
		return (
			JSON.stringify( stripIds( a ) ?? null ) ===
			JSON.stringify( stripIds( b ) ?? null )
		);
	}
	if ( Array.isArray( a ) || Array.isArray( b ) ) {
		return (
			Array.isArray( a ) &&
			Array.isArray( b ) &&
			a.length === b.length &&
			a.every( ( v, i ) => String( v ) === String( b[ i ] ) )
		);
	}
	return String( a ?? '' ) === String( b ?? '' );
}

/**
 * Values to send: supported fields whose value differs from the loaded one. Unsupported types are never sent, so
 * saving cannot overwrite what this renderer cannot show.
 *
 * @param {Object[]} fields  Field definitions of every collection.
 * @param {Object}   initial Values as loaded, by field key.
 * @param {Object}   current Values as edited, by field key.
 * @return {Object} Changed values by field key.
 */
export function dirtyValues( fields, initial, current ) {
	const out = {};
	for ( const field of fields ) {
		if ( ! isSupported( field.type ) || ! ( field.key in current ) ) {
			continue;
		}
		if ( ! sameValue( initial[ field.key ], current[ field.key ] ) ) {
			const next = stripIds( current[ field.key ] );
			// A link or map with nothing in it is stored as empty.
			out[ field.key ] =
				( field.type === 'link' || field.type === 'google_map' ) &&
				next &&
				isBlank( next )
					? ''
					: next;
		}
	}
	return out;
}

/**
 * Whether a required value is missing: the field's own, or one inside its Group or Series rows. Types the form cannot
 * edit are skipped.
 *
 * @param {Object}  field Field definition.
 * @param {unknown} value Value as edited.
 * @return {boolean} True when the server would refuse the value as required.
 */
export function missesRequired( field, value ) {
	if ( ! isSupported( field.type ) ) {
		return false;
	}
	const empty =
		value === null ||
		value === undefined ||
		value === '' ||
		( Array.isArray( value ) && value.length === 0 ) ||
		( [ 'link', 'google_map' ].includes( field.type ) && isBlank( value ) );
	if ( Number( field.required ) && empty ) {
		return true;
	}
	if ( ! isContainer( field ) || empty ) {
		return false;
	}
	const rows = Array.isArray( value ) ? value : [ value ];
	return rows.some( ( row ) =>
		( field.sub_fields ?? [] ).some( ( sub ) =>
			missesRequired( sub, row?.[ sub.key ] )
		)
	);
}

/**
 * Values to send: the changed ones, and fields with a required value missing so the server can refuse them. A filled
 * field that did not change is left out, so saving cannot undo what someone else stored in it meanwhile.
 *
 * @param {Object[]} fields  Field definitions of every collection.
 * @param {Object}   initial Values as loaded, by field key.
 * @param {Object}   current Values as edited, by field key.
 * @return {Object} Values by field key.
 */
export function valuesToSend( fields, initial, current ) {
	const sent = fields.filter( ( field ) => ! isDisabled( field ) );
	const out = dirtyValues( sent, initial, current );
	for ( const field of sent ) {
		const value = current[ field.key ];
		if (
			! ( field.key in out ) &&
			field.key in current &&
			missesRequired( field, value )
		) {
			out[ field.key ] =
				field.type === 'link' || field.type === 'google_map'
					? ''
					: stripIds( value );
		}
	}
	return out;
}

/**
 * Turn a 422 response's `errors` (key => message) into a lookup for one field.
 *
 * @param {Object} errors Error messages by field key or dotted path.
 * @param {string} key    Field key.
 * @return {string} Message for the field, or ''.
 */
export function errorFor( errors, key ) {
	return errors && typeof errors[ key ] === 'string' ? errors[ key ] : '';
}

/**
 * Whether the block editor has just finished saving the post: it was saving and now is not, without an error.
 *
 * @param {{saving: boolean}}                     prev State before.
 * @param {{saving: boolean, succeeded: boolean}} curr State now.
 * @return {boolean} True once, when a save completes.
 */
export function saveJustFinished( prev, curr ) {
	return Boolean( prev.saving ) && ! curr.saving && Boolean( curr.succeeded );
}

/**
 * The form whose submit the edit form holds until the fields are saved: the form enclosing the first mount.
 * None in the block editor (it saves through the editor store) or when the mount is not inside a form.
 *
 * @param {Object[]} mounts      Mounts, each `{ el }`.
 * @param {boolean}  blockEditor Whether the block editor screen is active.
 * @return {?Element} The form, or null.
 */
export function hostForm( mounts, blockEditor ) {
	if ( blockEditor ) {
		return null;
	}
	return mounts?.[ 0 ]?.el?.closest?.( 'form' ) ?? null;
}
