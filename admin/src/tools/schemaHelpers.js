import { __, _n, sprintf } from '@wordpress/i18n';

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
	{
		value: 'nfields',
		label: __( 'Normalized Fields JSON', 'normalized-fields' ),
	},
	{ value: 'acf', label: __( 'ACF JSON', 'normalized-fields' ) },
	{ value: 'php', label: __( 'PHP file', 'normalized-fields' ) },
];

/**
 * Short parts saying how a collection in the file differs from the site's: only the parts that are not zero.
 *
 * @param {Object|undefined} diff Diff entry of one collection.
 * @return {string[]} Parts, such as `2 fields added`.
 */
export function changeSummary( diff ) {
	if ( diff?.status !== 'changed' ) {
		return [];
	}
	const parts = [];
	const count = ( list ) => ( list ?? [] ).length;
	if ( count( diff.added ) ) {
		parts.push(
			sprintf(
				/* translators: %d: number of fields. */
				_n(
					'%d field added',
					'%d fields added',
					count( diff.added ),
					'normalized-fields'
				),
				count( diff.added )
			)
		);
	}
	if ( count( diff.removed ) ) {
		parts.push(
			sprintf(
				/* translators: %d: number of fields. */
				_n(
					'%d field not in the file',
					'%d fields not in the file',
					count( diff.removed ),
					'normalized-fields'
				),
				count( diff.removed )
			)
		);
	}
	const changed = count( diff.changed ) + count( diff.renamed );
	if ( changed ) {
		parts.push(
			sprintf(
				/* translators: %d: number of fields. */
				_n(
					'%d field changed',
					'%d fields changed',
					changed,
					'normalized-fields'
				),
				changed
			)
		);
	}
	if ( count( diff.group ) ) {
		parts.push( __( 'collection settings changed', 'normalized-fields' ) );
	}
	return parts;
}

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
 * Whether the file changes a field's type in a way that moves stored values (the only refusal the person can lift;
 * fields moved into or out of a Series or group stay refused).
 *
 * @param {Object} preview Preview answer.
 * @return {boolean} True when the diff reports one.
 */
export function movesData( preview ) {
	return ( preview?.diff?.collections ?? [] ).some( ( c ) =>
		( c.type_changes ?? [] ).some( ( t ) => t.moves_data )
	);
}

/**
 * A plan reason from the server in words. Codes may carry the fields they are about after a colon.
 *
 * @param {string} reason Reason, such as `type_change: field_a, field_b`.
 * @return {string} Text.
 */
export function reasonText( reason ) {
	const text = String( reason );
	const at = text.indexOf( ': ' );
	const code = at < 0 ? text : text.slice( 0, at );
	const detail = at < 0 ? '' : text.slice( at + 2 );
	switch ( code ) {
		case 'skip':
			return __( 'Left out: the mode is Skip.', 'normalized-fields' );
		case 'exists':
			return __(
				'Already on this site. Create only adds new collections.',
				'normalized-fields'
			);
		case 'mode':
			return __( 'The mode is not one NF knows.', 'normalized-fields' );
		case 'key_collision':
			return sprintf(
				/* translators: %s: field keys. */
				__(
					'Field keys already used by another collection: %s',
					'normalized-fields'
				),
				detail
			);
		case 'type_change':
			return sprintf(
				/* translators: %s: field keys. */
				__(
					'Type changes that would remove saved values: %s',
					'normalized-fields'
				),
				detail
			);
		case 'field_moved':
			return sprintf(
				/* translators: %s: field keys. */
				__(
					'Fields moved into or out of a Series or group (not supported yet): %s',
					'normalized-fields'
				),
				detail
			);
		default:
			return text;
	}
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

/**
 * Collection keys for an export: empty when every collection is ticked (the server's "all").
 *
 * @param {Array<{key:string}>}    collections Collections offered.
 * @param {Object<string,boolean>} unticked    Keys the person unticked.
 * @return {string[]} Keys to send.
 */
export function exportKeys( collections, unticked ) {
	const keys = chosenKeys( collections, unticked );
	return keys.length === ( collections ?? [] ).length ? [] : keys;
}

/**
 * Label of a download button for the ticked collections.
 *
 * @param {string}                 what        'collections' or 'content'.
 * @param {Array<{key:string}>}    collections Collections offered.
 * @param {Object<string,boolean>} unticked    Keys the person unticked.
 * @return {string} Label.
 */
export function downloadLabel( what, collections, unticked ) {
	const total = ( collections ?? [] ).length;
	const n = chosenKeys( collections, unticked ).length;
	if ( total > 0 && n === 0 ) {
		return __( 'Choose at least one collection', 'normalized-fields' );
	}
	if ( what === 'content' ) {
		return n === total
			? __( 'Download content package', 'normalized-fields' )
			: sprintf(
					/* translators: %d: number of collections. */
					_n(
						'Download content of %d collection',
						'Download content of %d collections',
						n,
						'normalized-fields'
					),
					n
				);
	}
	return n === total
		? __( 'Download all collections', 'normalized-fields' )
		: sprintf(
				/* translators: %d: number of collections. */
				_n(
					'Download %d collection',
					'Download %d collections',
					n,
					'normalized-fields'
				),
				n
			);
}
