import { __ } from '@wordpress/i18n';

/** Import modes, in the order they are offered. */
export const MODES = [
	{
		value: 'update',
		label: __(
			'Update: the file wins where it speaks',
			'normalized-fields'
		),
	},
	{
		value: 'create',
		label: __( 'Create: new collections only', 'normalized-fields' ),
	},
	{
		value: 'replace',
		label: __( 'Replace: the file wins entirely', 'normalized-fields' ),
	},
	{ value: 'skip', label: __( 'Skip', 'normalized-fields' ) },
];

/** Export formats. */
export const FORMATS = [
	{ value: 'nf', label: __( 'Normalized Fields JSON', 'normalized-fields' ) },
	{ value: 'acf', label: __( 'ACF JSON', 'normalized-fields' ) },
	{ value: 'php', label: __( 'PHP file', 'normalized-fields' ) },
];

const ACTIONS = {
	created: [ 'success', __( 'New', 'normalized-fields' ) ],
	updated: [ 'success', __( 'Updated', 'normalized-fields' ) ],
	replaced: [ 'success', __( 'Replaced', 'normalized-fields' ) ],
	unchanged: [ 'neutral', __( 'Unchanged', 'normalized-fields' ) ],
	skipped: [ 'neutral', __( 'Skipped', 'normalized-fields' ) ],
	refused: [ 'warning', __( 'Refused', 'normalized-fields' ) ],
};

/**
 * Badge tone and text for the action of a plan row.
 *
 * @param {string} action Action from the server.
 * @return {string[]} Tone and label.
 */
export function actionBadge( action ) {
	return ACTIONS[ action ] ?? [ 'neutral', String( action ) ];
}

/**
 * Collection keys to import: every key in the file the person has not unticked.
 *
 * @param {Array}  collections Collections of a preview.
 * @param {Object} unticked    Keys set to true when left out.
 * @return {string[]} Keys.
 */
export function chosenKeys( collections, unticked ) {
	return ( collections ?? [] )
		.map( ( c ) => c.key )
		.filter( ( key ) => ! unticked[ key ] );
}

/**
 * Whether the plan holds a change that moves stored values.
 *
 * @param {Object} preview Preview answer.
 * @return {boolean} True when the diff reports one.
 */
export function movesData( preview ) {
	return ( preview?.diff?.totals?.moves ?? 0 ) > 0;
}

/**
 * Whether an import may start.
 *
 * @param {Object}   preview Preview answer.
 * @param {string[]} keys    Chosen keys.
 * @return {boolean} True when the file has no problems and something is chosen.
 */
export function canImport( preview, keys ) {
	return (
		!! preview && ( preview.errors ?? [] ).length === 0 && keys.length > 0
	);
}

/**
 * A plan row for a collection, or none.
 *
 * @param {Array}  plan Plan of a preview or result.
 * @param {string} key  Collection key.
 * @return {Object|undefined} Row.
 */
export function planFor( plan, key ) {
	return ( plan ?? [] ).find( ( row ) => row.key === key );
}

/**
 * Text of one problem or warning from the reader.
 *
 * @param {Object} item Item with path and message.
 * @return {string} Text.
 */
export function problemText( item ) {
	return item.path ? `${ item.path }: ${ item.message }` : item.message;
}
