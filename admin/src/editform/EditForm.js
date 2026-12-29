import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, useSelect } from '@wordpress/data';
import {
	createPortal,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import FieldControl from './FieldControl';
import AiFillPanel from './AiFillPanel';
import { applyFill } from './fillHelpers';
import { holdSubmit, openMenuItem } from './submitHold';
import { installAcfCompat } from '../acfCompat/acfCompat';
import {
	LIVE_STORE,
	fromBlockEdits,
	goneBlockEdits,
	liveValues,
} from '../bindings/bindingsHelpers';
import {
	hostForm,
	valuesToSend,
	saveJustFinished,
	startValue,
} from './formHelpers';

/** Id of the block editor notice shown while the fields are not saved. */
const FIELDS_NOTICE = 'nfields-fields-not-saved';

/**
 * Selector for the block editor's save state; both are undefined in the classic editor.
 *
 * @param {(store: string) => Object} select Data registry select.
 * @return {{saving: boolean, succeeded: boolean}} Save state.
 */
function saveState( select ) {
	const editor = select( 'core/editor' );
	return {
		saving:
			Boolean( editor?.isSavingPost?.() ) &&
			! editor?.isAutosavingPost?.(),
		succeeded: Boolean( editor?.didPostSaveRequestSucceed?.() ),
	};
}

/**
 * Put the values in a hidden input of the form that holds the mounts, as JSON.
 *
 * @param {Object[]} mounts Collection mounts.
 * @param {Object}   values Values by field key.
 */
function carryValues( mounts, values ) {
	const host = hostForm( mounts, false );
	if ( ! host ) {
		return;
	}
	let input = host.querySelector( 'input[name="nfields_new_values"]' );
	if ( ! input ) {
		input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = 'nfields_new_values';
		host.appendChild( input );
	}
	input.value = JSON.stringify( values );
}

/**
 * Whether the form is for an object that does not exist yet (`new`, or `new-<taxonomy>`).
 *
 * @param {number|string} id Object ID or `new…`.
 * @return {boolean} True for an object being added.
 */
function isNewObject( id ) {
	return typeof id === 'string' && id.startsWith( 'new' );
}

/**
 * The NF fields for one object, drawn from the form route, saved with the post.
 *
 * @param {Object}        props         Props.
 * @param {string}        props.type    Object type (`post`).
 * @param {number|string} props.id      Object ID, an options page slug, or `new` for an object being added.
 * @param {Object[]}      props.mounts  One per collection box: `{ el, collection, label, instructions }`.
 * @param {Object|null}   props.refused Values and errors of a refused new object: `{ values, errors }`.
 * @param {number}        props.menu    Menu a new menu item is added to (it is in no menu until the menu is saved).
 * @return {Element} The form.
 */
export default function EditForm( {
	type,
	id,
	mounts = [],
	refused = null,
	menu = 0,
} ) {
	const [ form, setForm ] = useState( null );
	const [ values, setValues ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	// Counts the terms added on this screen; a new round draws the controls afresh.
	const [ round, setRound ] = useState( 0 );
	// Keys of the fields the AI filled and the editor has not touched since.
	const [ filled, setFilled ] = useState( [] );
	const initial = useRef( {} );
	// The values the form opened with; they differ from the saved ones where PHP code filled a field in.
	const opened = useRef( {} );
	const live = useRef( { form: null, values: {} } );
	const base = `/nfields/v1/admin/objects/${ type }/${ id }`;
	const query = menu > 0 ? `?menu=${ menu }` : '';

	useEffect( () => {
		apiFetch( { path: `${ base }/form${ query }` } )
			.then( ( res ) => {
				const start = {};
				const shown = {};
				const typed = {};
				for ( const collection of res.collections ) {
					for ( const field of collection.fields ) {
						shown[ field.key ] = startValue(
							field,
							res.values?.[ field.key ]
						);
						start[ field.key ] =
							res.stored && field.key in res.stored
								? startValue( field, res.stored[ field.key ] )
								: shown[ field.key ];
						if ( refused && field.key in refused.values ) {
							typed[ field.key ] = startValue(
								field,
								refused.values[ field.key ]
							);
						}
					}
				}
				initial.current = start;
				opened.current = shown;
				setForm( res );
				setValues( { ...shown, ...typed } );
				setErrors( refused?.errors ?? {} );
			} )
			.catch( ( e ) => setLoadError( e.message ) );
	}, [ base, query, refused ] );

	live.current = { form, values };

	// AI fill: place the returned values in the form and mark them; the post save carries them.
	const fillForm = useCallback( ( result ) => {
		const fields = ( live.current.form?.collections ?? [] ).flatMap(
			( c ) => c.fields
		);
		const next = applyFill( fields, live.current.values, result );
		setValues( next.values );
		setFilled( next.filled );
	}, [] );
	const canFill = 'post' === type && ! isNewObject( id );

	const save = useCallback( async () => {
		const { form: f, values: v } = live.current;
		if ( ! f ) {
			return true;
		}
		const fields = f.collections.flatMap( ( c ) => c.fields );
		if ( isNewObject( id ) ) {
			// The object does not exist yet: the values travel with the screen's own form and PHP saves them.
			carryValues( mounts, valuesToSend( fields, initial.current, v ) );
			return true;
		}
		const changed = valuesToSend( fields, initial.current, v );
		if ( Object.keys( changed ).length === 0 ) {
			setErrors( {} );
			return true;
		}
		setStatus( __( 'Saving fields…', 'normalized-fields' ) );
		try {
			await apiFetch( {
				path: `${ base }/values${ query }`,
				method: 'PUT',
				data: { values: changed },
			} );
			initial.current = { ...initial.current, ...changed };
			setErrors( {} );
			setStatus( __( 'Fields saved.', 'normalized-fields' ) );
			return true;
		} catch ( e ) {
			setErrors( e.data?.errors ?? {} );
			setStatus( '' );
			setLoadError( e.message );
			return false;
		}
	}, [ base, query, id, mounts ] );

	// Content-analysis plugins read the fields through `window.acf` (unless ACF's own object is there). Each form
	// (a menu screen has several) publishes its own fields.
	const compatSource = `${ type }:${ id }`;
	useEffect( () => {
		const compat = installAcfCompat( window );
		if ( ! compat || ! form ) {
			return undefined;
		}
		compat.set(
			form.collections.flatMap( ( c ) => c.fields ),
			values,
			compatSource
		);
		return undefined;
	}, [ form, values, compatSource ] );
	useEffect(
		() => () => window.nfieldsAcfCompat?.clear( compatSource ),
		[ compatSource ]
	);

	// Block editor: blocks bound to this post's fields show what the panel holds before the post is saved.
	const isPost = 'post' === type && ! isNewObject( id );
	useEffect( () => {
		if ( ! isPost || ! form ) {
			return;
		}
		const shown = liveValues(
			form.collections.flatMap( ( c ) => c.fields ),
			values
		);
		if ( Object.keys( shown ).length > 0 ) {
			// The store is there only when the editor loaded NF's binding source.
			dispatch( LIVE_STORE )?.merge?.( id, shown );
		}
	}, [ isPost, id, form, values ] );

	// ... and text typed into a bound block shows here. The post save writes it, so the panel does not send it again.
	const blockEdits = useSelect(
		( sel ) => {
			const editor = sel( 'core/editor' );
			if ( ! isPost || editor?.getCurrentPostId?.() !== id ) {
				return undefined;
			}
			return sel( 'core' ).getEntityRecordEdits(
				'postType',
				editor.getCurrentPostType(),
				id
			)?.nfields;
		},
		[ isPost, id ]
	);
	const postSaving = useSelect(
		( sel ) => isPost && !! sel( 'core/editor' )?.isSavingPost?.(),
		[ isPost ]
	);
	const seenEdits = useRef( undefined );
	const wasSaving = useRef( false );
	// What the panel held before a block edit, by field key: an undone edit puts it back.
	const beforeEdits = useRef( {} );
	useEffect( () => {
		if ( ! form ) {
			return;
		}
		const fields = form.collections.flatMap( ( c ) => c.fields );
		const now = live.current.values;
		const taken = fromBlockEdits( fields, blockEdits, seenEdits.current );
		const gone = goneBlockEdits( fields, blockEdits, seenEdits.current );
		// A post save also clears the edits; the values it wrote stay.
		const saved = postSaving || wasSaving.current;
		seenEdits.current = blockEdits;
		wasSaving.current = postSaving;

		const next = { ...taken };
		for ( const key of Object.keys( taken ) ) {
			beforeEdits.current[ key ] ??= {
				value: now[ key ],
				initial: initial.current[ key ],
			};
			initial.current = { ...initial.current, [ key ]: taken[ key ] };
		}
		for ( const [ key, edit ] of Object.entries( gone ) ) {
			const before = beforeEdits.current[ key ];
			delete beforeEdits.current[ key ];
			if ( saved || ! before ) {
				continue;
			}
			initial.current = { ...initial.current, [ key ]: before.initial };
			// A value typed in the panel after the block edit stays.
			if ( now[ key ] === edit ) {
				next[ key ] = before.value;
			}
		}
		if ( Object.keys( next ).length > 0 ) {
			setValues( ( old ) => ( { ...old, ...next } ) );
		}
	}, [ form, blockEdits, postSaving ] );

	// Block editor: save the fields when the post save completes.
	const state = useSelect( saveState, [] );
	const previous = useRef( state );
	useEffect( () => {
		if ( saveJustFinished( previous.current, state ) ) {
			setLoadError( '' );
			save().then( ( ok ) => {
				// The post itself is saved by now and the editor says so; say clearly that the fields are not.
				const notices = dispatch( 'core/notices' );
				if ( ok ) {
					notices.removeNotice( FIELDS_NOTICE );
				} else {
					notices.createErrorNotice(
						__(
							'The post was saved, but its fields were not. Correct the marked fields and save again.',
							'normalized-fields'
						),
						{ id: FIELDS_NOTICE }
					);
				}
			} );
		}
		previous.current = state;
	}, [ state, save ] );

	// Add New Category / Tag: the screen adds the term over AJAX and stays open. Empty the fields once WordPress has
	// added it, so the next term does not inherit them; other changes to the list leave them alone.
	const addingTerm = 'term' === type && isNewObject( id );
	useEffect( () => {
		const jQuery = window.jQuery;
		if ( ! addingTerm || ! jQuery ) {
			return undefined;
		}
		const onSuccess = ( event, xhr, settings ) => {
			const sent = new URLSearchParams( String( settings?.data ?? '' ) );
			const answer = xhr.responseXML;
			if (
				'add-tag' === sent.get( 'action' ) &&
				answer &&
				! answer.querySelector( 'wp_error' )
			) {
				setValues( { ...opened.current } );
				setErrors( {} );
				setRound( ( n ) => n + 1 );
			}
		};
		jQuery( document ).on( 'ajaxSuccess', onSuccess );
		return () => jQuery( document ).off( 'ajaxSuccess', onSuccess );
	}, [ addingTerm ] );

	// Keep the hidden input current on every change, since WordPress reads the form from a click
	// handler and cancels its submit.
	useEffect( () => {
		if ( addingTerm && form ) {
			carryValues(
				mounts,
				valuesToSend(
					form.collections.flatMap( ( c ) => c.fields ),
					initial.current,
					values
				)
			);
		}
	}, [ addingTerm, form, values, mounts ] );

	// Classic editor: hold the form submit until the fields are saved.
	useEffect( () => {
		if ( addingTerm ) {
			return undefined;
		}
		const post = hostForm(
			mounts,
			document.body.classList.contains( 'block-editor-page' )
		);
		if ( ! post ) {
			return undefined;
		}
		// A menu item's panel is collapsed when its fields are refused: open it.
		const reveal = () => openMenuItem( mounts[ 0 ]?.el );
		return holdSubmit( post, save, reveal );
	}, [ save, mounts, addingTerm ] );

	const first = mounts[ 0 ]?.el;
	const statusNote = (
		<p className="screen-reader-text" role="status">
			{ status }
		</p>
	);

	if ( ! form ) {
		return (
			<>
				{ first &&
					createPortal(
						loadError ? (
							<Notice status="error" isDismissible={ false }>
								{ loadError }
							</Notice>
						) : (
							<Spinner />
						),
						first
					) }
			</>
		);
	}

	return (
		<>
			{ form.collections.map( ( collection, n ) => {
				const mount =
					mounts.find( ( m ) => m.collection === collection.key ) ??
					( n === 0 ? mounts[ 0 ] : null );
				if ( ! mount ) {
					return null;
				}
				const labels = mount.label === 'left' ? 'left' : 'top';
				const help = mount.instructions === 'field' ? 'field' : 'label';
				return createPortal(
					<div
						className={ `nfields-edit-form nfields-labels--${ labels } nfields-instructions--${ help }` }
					>
						{ loadError && mount === mounts[ 0 ] && (
							<Notice status="error" isDismissible={ false }>
								{ loadError }
							</Notice>
						) }
						{ canFill && mount === mounts[ 0 ] && (
							<AiFillPanel base={ base } onResult={ fillForm } />
						) }
						<fieldset className="nfields-edit-collection">
							<legend className="screen-reader-text">
								{ collection.title }
							</legend>
							{ collection.fields.map( ( field ) => (
								<FieldControl
									key={ field.key }
									idBase={ `nfields-edit-${ type }-${ id }` }
									field={ field }
									value={ values[ field.key ] }
									errors={ errors }
									path={ field.key }
									filled={ filled.includes( field.key ) }
									onChange={ ( next ) => {
										setFilled( ( old ) =>
											old.filter(
												( k ) => k !== field.key
											)
										);
										setValues( ( old ) => ( {
											...old,
											[ field.key ]: next,
										} ) );
									} }
								/>
							) ) }
						</fieldset>
					</div>,
					mount.el,
					`${ collection.key }-${ round }`
				);
			} ) }
			{ statusNote }
		</>
	);
}
