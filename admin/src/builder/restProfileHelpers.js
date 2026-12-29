/**
 * Pure helpers for a field's REST profile.
 *
 * `show_in_rest` is stored on the field as 0 or 1 (ACF's format). `rest_filterable` is stored under the field's
 * `nfields` object and only has an effect while the field is exposed, so it is cleared when exposure is turned off.
 */

// Types that hold no value, so there is nothing to expose.
export const NO_REST_TYPES = [ 'message', 'tab', 'accordion' ];

/**
 * Whether a field type can be exposed over REST.
 *
 * @param {string} type Field type.
 * @return {boolean} True when the type stores a value.
 */
export function hasRestProfile( type ) {
	return ! NO_REST_TYPES.includes( type );
}

/**
 * The field's current REST profile.
 *
 * @param {Object} field Field object.
 * @return {{exposed: boolean, filterable: boolean}} Flags; filterable is false unless exposed.
 */
export function restProfile( field ) {
	const exposed = Number( field?.show_in_rest ) === 1;
	const nfields =
		field?.nfields && typeof field.nfields === 'object'
			? field.nfields
			: {};
	return {
		exposed,
		filterable: exposed && Number( nfields.rest_filterable ) === 1,
	};
}

/**
 * The field changes for a new REST profile, to pass to the builder's `onChange`.
 *
 * @param {Object} field  Field object.
 * @param {Object} change `{ exposed }` and/or `{ filterable }`.
 * @return {Object} Partial field: `show_in_rest` and `nfields`.
 */
export function applyRestProfile( field, change ) {
	const current = restProfile( field );
	const exposed = change.exposed ?? current.exposed;
	const filterable = exposed && ( change.filterable ?? current.filterable );
	const nfields = {
		...( field?.nfields && typeof field.nfields === 'object'
			? field.nfields
			: {} ),
	};
	if ( filterable ) {
		nfields.rest_filterable = 1;
	} else {
		delete nfields.rest_filterable;
	}
	const result = { show_in_rest: exposed ? 1 : 0 };
	if ( Object.keys( nfields ).length > 0 ) {
		result.nfields = nfields;
	} else if ( field?.nfields !== undefined ) {
		result.nfields = undefined;
	}
	return result;
}
