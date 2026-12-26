import { __ } from '@wordpress/i18n';

// Bundle kinds, with the key field each uses and its heading.
export const KINDS = [
	{
		kind: 'post_types',
		field: 'key',
		label: __( 'Post types', 'normalized-fields' ),
	},
	{
		kind: 'taxonomies',
		field: 'key',
		label: __( 'Taxonomies', 'normalized-fields' ),
	},
	{
		kind: 'options_pages',
		field: 'slug',
		label: __( 'Options pages', 'normalized-fields' ),
	},
];

/**
 * The items of a bundle as a flat list.
 *
 * @param {Object} bundle Bundle as the export route returns it.
 * @return {Array<{id:string,kind:string,key:string,label:string}>} Items.
 */
export function bundleItems( bundle ) {
	const out = [];
	KINDS.forEach( ( { kind, field } ) => {
		( Array.isArray( bundle?.[ kind ] ) ? bundle[ kind ] : [] ).forEach(
			( def ) => {
				const key = String( def?.[ field ] ?? '' );
				out.push( {
					id: `${ kind }:${ key }`,
					kind,
					key,
					label: String(
						def?.plural || def?.singular || def?.title || key
					),
				} );
			}
		);
	} );
	return out;
}

/**
 * Turn ticked item ids into the selection the routes take (kind => keys).
 *
 * @param {string[]} ids Item ids, `kind:key`.
 * @return {Object<string,string[]>} Selection; empty when nothing is ticked.
 */
export function selectionFrom( ids ) {
	const selection = {};
	ids.forEach( ( id ) => {
		const at = id.indexOf( ':' );
		const kind = id.slice( 0, at );
		( selection[ kind ] = selection[ kind ] || [] ).push(
			id.slice( at + 1 )
		);
	} );
	return selection;
}

/**
 * Choices for the import route from what the user picked per item.
 *
 * @param {Object<string,{action?:string,key?:string}>} picked Picks by item id.
 * @return {Object<string,{action:string,key?:string}>} Choices; items without a pick are left out.
 */
export function choicesFrom( picked ) {
	const out = {};
	Object.entries( picked ).forEach( ( [ id, pick ] ) => {
		if ( pick?.action ) {
			out[ id ] =
				pick.action === 'new_key'
					? { action: 'new_key', key: pick.key || '' }
					: { action: pick.action };
		}
	} );
	return out;
}

/**
 * Whether an import can be sent: something is chosen to write, and every new key is filled in.
 *
 * @param {Array}  rows   Preview rows.
 * @param {Object} picked Picks by item id.
 * @return {boolean} True when the import may run.
 */
export function canApply( rows, picked ) {
	let writes = 0;
	for ( const row of rows ) {
		const id = `${ row.kind }:${ row.key }`;
		const pick = picked[ id ]?.action;
		const action = pick || ( row.status === 'new' ? 'import' : 'skip' );
		if ( action === 'skip' || ( row.status === 'invalid' && ! pick ) ) {
			continue;
		}
		if ( action === 'new_key' && ! picked[ id ]?.key ) {
			return false;
		}
		writes++;
	}
	return writes > 0;
}

// Plain-language label for a preview status.
export function statusLabel( status ) {
	return (
		{
			new: __( 'New', 'normalized-fields' ),
			identical: __( 'Identical', 'normalized-fields' ),
			changed: __( 'Changed', 'normalized-fields' ),
			invalid: __( 'Not valid', 'normalized-fields' ),
		}[ status ] || status
	);
}

// Plain-language label for a code-registration status.
export function codeStatusLabel( status ) {
	return (
		{
			confirmed: __( 'Registered in code', 'normalized-fields' ),
			missing: __(
				'Code not found, NF registers it',
				'normalized-fields'
			),
			unknown: __( 'Waiting for the code', 'normalized-fields' ),
		}[ status ] || status
	);
}

/**
 * A download URL for text.
 *
 * @param {string} text Content.
 * @param {string} type MIME type.
 * @return {string} Object URL.
 */
export function textUrl( text, type ) {
	return window.URL.createObjectURL( new window.Blob( [ text ], { type } ) );
}

// Plain-language name for where a take-over item comes from.
export function sourceLabel( source ) {
	return (
		{
			acf: __( 'ACF', 'normalized-fields' ),
			cptui: __( 'CPT UI', 'normalized-fields' ),
			code: __( 'Theme or plugin code', 'normalized-fields' ),
		}[ source ] || source
	);
}
