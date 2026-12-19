const MAX = 120;

/**
 * A stored value as short text for the history list.
 *
 * @param {unknown} value Raw value.
 * @return {string} Text; an empty value reads as "(empty)".
 */
export function summarize( value ) {
	if ( value === null || value === undefined || value === '' ) {
		return '(empty)';
	}
	const text =
		typeof value === 'string' ? value : ( JSON.stringify( value ) ?? '' );
	return text.length > MAX ? text.slice( 0, MAX - 1 ) + '…' : text;
}

/**
 * Whether an entry can be restored: at least one changed field kept an old value.
 *
 * @param {{fields: Array<{old: unknown}>}} entry History entry.
 * @return {boolean} True when restore has something to put back.
 */
export function canRestore( entry ) {
	return entry.fields.some( ( field ) => field.old !== null );
}
