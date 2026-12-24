import { isContainer } from '../editform/seriesHelpers.js';

/**
 * Block data key that holds a field's field key, as ACF stores it (`_name` next to `name`).
 *
 * @param {string} name Field name.
 * @return {string} Reference key.
 */
export function referenceKey( name ) {
	return `_${ name }`;
}

/**
 * Current raw value of a field in the block's data.
 *
 * @param {Object} field ACF-format field definition.
 * @param {Object} data  Block `data` attribute.
 * @return {unknown} Saved value, or undefined when none is saved.
 */
export function valueOf( field, data ) {
	return data?.[ field.name ];
}

/**
 * Block data with one field's value set, and its reference key kept beside it so `get_field()` finds the field.
 *
 * @param {Object}  data  Block `data` attribute.
 * @param {Object}  field ACF-format field definition.
 * @param {unknown} value New raw value.
 * @return {Object} New data (the old object is not changed).
 */
export function withValue( data, field, value ) {
	return {
		...( data ?? {} ),
		[ field.name ]: value,
		[ referenceKey( field.name ) ]: field.key,
	};
}

/**
 * Split the form's fields into those the inspector can edit and those it cannot yet. Series and Group values are
 * stored flat in block data (`name_0_sub`), which the inspector does not write yet.
 *
 * @param {Object[]} collections Collections from the block form route.
 * @return {{editable: Object[], skipped: Object[]}} Fields in order.
 */
export function splitFields( collections ) {
	const editable = [];
	const skipped = [];
	for ( const collection of collections ?? [] ) {
		for ( const field of collection.fields ?? [] ) {
			( isContainer( field ) ? skipped : editable ).push( field );
		}
	}
	return { editable, skipped };
}

/**
 * The mode a block is shown in: its own attribute, else the registered default.
 *
 * @param {Object} attributes Block attributes.
 * @param {string} fallback   Registered mode.
 * @return {string} `preview`, `edit` or `auto`.
 */
export function blockMode( attributes, fallback ) {
	const mode = attributes?.mode || fallback || 'preview';
	return [ 'preview', 'edit', 'auto' ].includes( mode ) ? mode : 'preview';
}

/**
 * A block's id in ACF's shape, so server code reads it as a block id.
 *
 * @param {string} clientId Editor client id.
 * @return {string} `block_` and a short hash-like token.
 */
export function newBlockId( clientId ) {
	return `block_${ String( clientId )
		.replace( /[^a-z0-9]/gi, '' )
		.slice( 0, 13 ) }`;
}
