const MONTHS = [
	'January',
	'February',
	'March',
	'April',
	'May',
	'June',
	'July',
	'August',
	'September',
	'October',
	'November',
	'December',
];
const DAYS = [
	'Sunday',
	'Monday',
	'Tuesday',
	'Wednesday',
	'Thursday',
	'Friday',
	'Saturday',
];

const pad = ( n ) => String( n ).padStart( 2, '0' );

/**
 * Format a date with a PHP `date()` format string (the common tokens).
 *
 * Unknown letters are left as typed; a backslash escapes the next character.
 *
 * @param {string} format PHP date format.
 * @param {Date}   date   Date to format.
 * @return {string} Formatted text.
 */
export function formatDate( format, date ) {
	const h24 = date.getHours();
	const h12 = h24 % 12 === 0 ? 12 : h24 % 12;
	const tokens = {
		d: () => pad( date.getDate() ),
		j: () => String( date.getDate() ),
		D: () => DAYS[ date.getDay() ].slice( 0, 3 ),
		l: () => DAYS[ date.getDay() ],
		S: () => {
			const d = date.getDate();
			if ( d % 100 >= 11 && d % 100 <= 13 ) {
				return 'th';
			}
			return { 1: 'st', 2: 'nd', 3: 'rd' }[ d % 10 ] ?? 'th';
		},
		N: () => String( date.getDay() === 0 ? 7 : date.getDay() ),
		w: () => String( date.getDay() ),
		m: () => pad( date.getMonth() + 1 ),
		n: () => String( date.getMonth() + 1 ),
		M: () => MONTHS[ date.getMonth() ].slice( 0, 3 ),
		F: () => MONTHS[ date.getMonth() ],
		Y: () => String( date.getFullYear() ),
		y: () => pad( date.getFullYear() % 100 ),
		a: () => ( h24 < 12 ? 'am' : 'pm' ),
		A: () => ( h24 < 12 ? 'AM' : 'PM' ),
		g: () => String( h12 ),
		G: () => String( h24 ),
		h: () => pad( h12 ),
		H: () => pad( h24 ),
		i: () => pad( date.getMinutes() ),
		s: () => pad( date.getSeconds() ),
	};
	let out = '';
	for ( let i = 0; i < format.length; i++ ) {
		const ch = format[ i ];
		if ( ch === '\\' && i + 1 < format.length ) {
			out += format[ ++i ];
		} else {
			out += tokens[ ch ] ? tokens[ ch ]() : ch;
		}
	}
	return out;
}
