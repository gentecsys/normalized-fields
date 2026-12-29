/**
 * Pure helpers for the AI settings card and the builder's per-field AI toggle.
 */

/**
 * Field types the AI features never send, whatever the settings say (matches `NFields\Ai\FieldGuard`).
 */
export const BLOCKED_TYPES = [ 'password', 'user', 'email' ];

/**
 * Whether a field is kept from AI.
 *
 * @param {Object} field Field definition.
 * @return {{blocked: boolean, excluded: boolean}} `blocked` for types that are never sent, `excluded` for the toggle.
 */
export function aiProfile( field ) {
	const blocked = BLOCKED_TYPES.includes( field?.type );
	const flag = field?.nfields_ai_exclude;
	return {
		blocked,
		excluded: blocked || ( !! flag && flag !== '0' && flag !== 0 ),
	};
}

/**
 * Partial field for the toggle.
 *
 * @param {boolean} excluded Whether the field is kept from AI.
 * @return {Object} Partial field; `undefined` removes the key.
 */
export function applyAiExclude( excluded ) {
	return { nfields_ai_exclude: excluded ? 1 : undefined };
}

/**
 * Add or remove a value in a list, keeping each value once.
 *
 * @param {string[]} list  Current list.
 * @param {string}   value Value.
 * @param {boolean}  on    Whether the value should be in the list.
 * @return {string[]} New list.
 */
export function toggleIn( list, value, on ) {
	const rest = list.filter( ( item ) => item !== value );
	return on ? [ ...rest, value ] : rest;
}

/**
 * Names typed one per line or separated by commas, trimmed and unique.
 *
 * @param {string} text Raw text.
 * @return {string[]} Names.
 */
export function parseNames( text ) {
	return [
		...new Set(
			String( text )
				.split( /[\n,]/ )
				.map( ( name ) => name.trim() )
				.filter( Boolean )
		),
	];
}
