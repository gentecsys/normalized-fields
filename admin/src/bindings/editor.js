import { registerBlockBindingsSource } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import {
	bindingArgs,
	editedValue,
	fieldsList,
	isEditable,
	readBinding,
} from './bindingsHelpers';

/*
 * Editor side of the `nf/field` binding source. Values come from the `nf` field of the edited post entity, so a bound
 * block shows unsaved edits, and setValues edits the same entity: the values go out with the post save (PATCH on the
 * post route), nothing is saved on its own. Other objects (terms, users, options) keep the block's own text in the
 * editor; the front end still renders them. Options are read-only.
 */
const fields = window.nfBindings?.fields ?? [];
const byName = Object.fromEntries( fields.map( ( f ) => [ f.name, f ] ) );

/**
 * The edited post's record.
 *
 * @param {Object} select  Data registry select.
 * @param {Object} context Block context (postType, postId).
 * @return {?Object} Edited record, or null.
 */
function record( select, context ) {
	const { postType, postId } = context ?? {};
	return postType && postId
		? select( 'core' ).getEditedEntityRecord( 'postType', postType, postId )
		: null;
}

registerBlockBindingsSource( {
	name: 'nf/field',
	label: __( 'NF field', 'normalized-fields' ),
	usesContext: [ 'postId', 'postType' ],
	getValues( { select, context, bindings } ) {
		const nf = record( select, context )?.nf;
		const values = {};
		for ( const [ attribute, binding ] of Object.entries( bindings ) ) {
			const text = readBinding( nf, bindingArgs( binding ), attribute );
			if ( text !== undefined ) {
				values[ attribute ] = text;
			}
		}
		return values;
	},
	setValues( { dispatch, select, context, bindings, values } ) {
		const { postType, postId } = context ?? {};
		// Only what was edited so far is sent with the post save, never the whole read map.
		const pending =
			select( 'core' ).getEntityRecordEdits?.(
				'postType',
				postType,
				postId
			)?.nf ?? {};
		const nf = { ...( record( select, context )?.nf ?? {} ), ...pending };
		let edits = {};
		for ( const [ attribute, binding ] of Object.entries( bindings ) ) {
			const args = bindingArgs( binding );
			if (
				! isEditable( args, byName[ args.key ] ) ||
				! ( attribute in values )
			) {
				continue;
			}
			edits = {
				...edits,
				...editedValue(
					{ ...nf, ...edits },
					args,
					values[ attribute ]
				),
			};
		}
		if ( postType && postId && Object.keys( edits ).length > 0 ) {
			dispatch( 'core' ).editEntityRecord( 'postType', postType, postId, {
				nf: { ...pending, ...edits },
			} );
		}
	},
	canUserEditValue( { select, context, args } ) {
		const bound = bindingArgs( { args } );
		return (
			Boolean( record( select, context ) ) &&
			isEditable( bound, byName[ bound.key ] )
		);
	},
	getFieldsList() {
		return fieldsList( fields );
	},
} );
