/**
 * Helpers for the switch panel. Pure functions, no WordPress imports.
 */

export const DECISIONS = [ 'mirror', 'adapter', 'unsupported' ];

/**
 * Number of flagged fields without a decision.
 *
 * @param {Object} collection Collection from the switch route.
 * @return {number} Count.
 */
export function pendingCount( collection ) {
	return ( collection?.fields ?? [] ).filter(
		( field ) => ! DECISIONS.includes( field.decision )
	).length;
}

/**
 * The state of a collection on the screen.
 *
 * `blocked` while the route lists blockers, otherwise `ready`. A collection
 * already standalone is `standalone`.
 *
 * @param {Object} collection Collection from the switch route.
 * @return {string} `standalone`, `blocked` or `ready`.
 */
export function switchStatus( collection ) {
	if ( collection?.stage === 'standalone' ) {
		return 'standalone';
	}
	return ( collection?.blockers ?? [] ).length > 0 ? 'blocked' : 'ready';
}

/**
 * Collections that need attention first: blocked ones, then the rest.
 *
 * @param {Object[]} collections Collections from the switch route.
 * @return {Object[]} A sorted copy.
 */
export function sortCollections( collections ) {
	const rank = { blocked: 0, ready: 1, standalone: 2 };
	return [ ...( collections ?? [] ) ].sort(
		( a, b ) => rank[ switchStatus( a ) ] - rank[ switchStatus( b ) ]
	);
}

/**
 * Collections in the order the screen shows now, so that a card does not move away under the pointer after a decision.
 *
 * @param {Object[]} shown Collections on the screen.
 * @param {Object[]} next  The same collections with new data.
 * @return {Object[]} `next` in the order of `shown`; new ones last.
 */
export function inOrderOf( shown, next ) {
	const place = ( item ) => {
		const at = shown.findIndex( ( { key } ) => key === item.key );
		return at < 0 ? shown.length : at;
	};
	return [ ...next ].sort( ( a, b ) => place( a ) - place( b ) );
}

/**
 * Whether a collection can go standalone as it is.
 *
 * @param {Object} collection Collection from the switch route.
 * @return {boolean} True with no flagged field and no blocker, unless it is standalone already.
 */
export function nothingToDecide( collection ) {
	return (
		switchStatus( collection ) === 'ready' &&
		( collection.fields ?? [] ).length === 0
	);
}

/**
 * "file:line" split in two, for a clean display.
 *
 * @param {string} place A place as the route gives it.
 * @return {{file: string, line: string}} Parts.
 */
export function splitPlace( place ) {
	const text = String( place ?? '' );
	const at = text.lastIndexOf( ':' );
	if ( at > 0 && /^\d+$/.test( text.slice( at + 1 ) ) ) {
		return { file: text.slice( 0, at ), line: text.slice( at + 1 ) };
	}
	return { file: text, line: '' };
}
