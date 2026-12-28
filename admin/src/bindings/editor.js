import { registerBlockBindingsSource } from '@wordpress/blocks';
import {
	createReduxStore,
	dispatch as dataDispatch,
	register,
	select as dataSelect,
	subscribe,
} from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import {
	LIVE_STORE,
	bindingArgs,
	editedValue,
	fieldsList,
	isEditable,
	newValues,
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

/*
 * The NF panel under the editor keeps its own values and saves them after the post. It puts what it holds here, by
 * post ID and field name, so a bound block shows a value typed in the panel at once; a block edit goes here too, so
 * both read the same text while the post is unsaved.
 */
const NONE = {};
register(
	createReduxStore( LIVE_STORE, {
		reducer( state = {}, action ) {
			if ( 'NF_LIVE_MERGE' !== action.type ) {
				return state;
			}
			return {
				...state,
				[ action.id ]: {
					...( state[ action.id ] ?? {} ),
					...action.values,
				},
			};
		},
		actions: {
			merge: ( id, values ) => ( {
				type: 'NF_LIVE_MERGE',
				id: String( id ),
				values,
			} ),
		},
		selectors: {
			values: ( state, id ) => state[ String( id ) ] ?? NONE,
		},
	} )
);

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

/*
 * WordPress 7.0 undoes the first block edit by putting the whole `nf` map the post was read with into the edits. That
 * map is no edit: it would be sent with the post save and overwrite values saved since. Take it out again, as later
 * versions do.
 */
const readMaps = new WeakSet();
const watched = new Map();

/**
 * Take read maps out of the edits of the posts bound blocks wrote to.
 */
function dropReadMaps() {
	for ( const [ postType, postId ] of watched.values() ) {
		const nf = dataSelect( 'core' ).getEntityRecordEdits(
			'postType',
			postType,
			postId
		)?.nf;
		if ( nf && readMaps.has( nf ) ) {
			dataDispatch( 'core' ).editEntityRecord(
				'postType',
				postType,
				postId,
				{ nf: undefined },
				{ undoIgnore: true }
			);
		}
	}
}

registerBlockBindingsSource( {
	name: 'nf/field',
	label: __( 'NF field', 'normalized-fields' ),
	usesContext: [ 'postId', 'postType' ],
	getValues( { select, context, bindings } ) {
		const nf = {
			...( record( select, context )?.nf ?? {} ),
			...select( LIVE_STORE ).values( context?.postId ),
		};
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
		const written = newValues( bindings, values );
		// Only what was edited so far is sent with the post save, never the whole read map.
		const pending =
			select( 'core' ).getEntityRecordEdits?.(
				'postType',
				postType,
				postId
			)?.nf ?? {};
		const read = record( select, context )?.nf;
		const nf = { ...( read ?? {} ), ...pending };
		let edits = {};
		for ( const [ attribute, binding ] of Object.entries( bindings ) ) {
			const args = bindingArgs( binding );
			if (
				! isEditable( args, byName[ args.key ] ) ||
				! ( attribute in written )
			) {
				continue;
			}
			edits = {
				...edits,
				...editedValue(
					{ ...nf, ...edits },
					args,
					written[ attribute ]
				),
			};
		}
		if ( postType && postId && Object.keys( edits ).length > 0 ) {
			if ( read && Object.keys( pending ).length === 0 ) {
				readMaps.add( read );
			}
			if ( watched.size === 0 ) {
				subscribe( dropReadMaps, 'core' );
			}
			watched.set( `${ postType }:${ postId }`, [ postType, postId ] );
			dispatch( 'core' ).editEntityRecord( 'postType', postType, postId, {
				nf: { ...pending, ...edits },
			} );
			// Plain values also replace what the panel last put in, so the block keeps the text being typed.
			const plain = Object.fromEntries(
				Object.entries( edits ).filter(
					( [ , v ] ) => ! Array.isArray( v )
				)
			);
			dispatch( LIVE_STORE ).merge( postId, plain );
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
