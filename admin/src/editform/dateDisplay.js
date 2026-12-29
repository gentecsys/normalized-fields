import { formatDate } from '../settings/formatDate.js';
import { dateToInput, dateTimeToInput, timeToInput } from './formHelpers.js';

const KINDS = {
	date_picker: 'date',
	date_time_picker: 'date_time',
	time_picker: 'time',
};

const ACF_DEFAULTS = {
	date: 'd/m/Y',
	date_time: 'd/m/Y g:i a',
	time: 'g:i a',
};

/**
 * The display format of a date, date-time or time picker: the field's own, else the global one (sent by the
 * server in `window.nfieldsAdmin.site.dateFormats`), else ACF's default.
 *
 * @param {Object} field Field definition.
 * @return {string} PHP date format, or '' for another type.
 */
export function displayFormat( field ) {
	const kind = KINDS[ field.type ];
	if ( ! kind ) {
		return '';
	}
	const global =
		( typeof window !== 'undefined' &&
			window.nfieldsAdmin?.site?.dateFormats?.[ kind ]?.display ) ||
		'';
	return field.display_format || global || ACF_DEFAULTS[ kind ];
}

/**
 * A stored value as text in the field's display format.
 *
 * @param {Object} field  Field definition.
 * @param {string} stored Stored value (`Ymd`, `Y-m-d H:i:s` or `H:i:s`).
 * @return {string} Formatted text, or '' when there is no value.
 */
export function displayText( field, stored ) {
	const format = displayFormat( field );
	let input = '';
	if ( field.type === 'date_picker' ) {
		input = dateToInput( stored );
	} else if ( field.type === 'date_time_picker' ) {
		input = dateTimeToInput( stored );
	} else if ( field.type === 'time_picker' ) {
		input = `1970-01-01T${ timeToInput( stored ) }`;
	}
	if ( ! format || ! input || input.endsWith( 'T' ) ) {
		return '';
	}
	const date = new Date( input.includes( 'T' ) ? input : `${ input }T00:00` );
	return Number.isNaN( date.getTime() ) ? '' : formatDate( format, date );
}
