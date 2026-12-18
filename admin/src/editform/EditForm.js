import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useSelect } from '@wordpress/data';
import {
	createPortal,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import FieldControl from './FieldControl';
import {
	dirtyValues,
	hostForm,
	saveJustFinished,
	startValue,
} from './formHelpers';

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
 * Put the changed values in a hidden input of the form that holds the mounts, as JSON.
 *
 * @param {Object[]} mounts  Collection mounts.
 * @param {Object}   changed Changed values by field key.
 */
function carryValues( mounts, changed ) {
	const host = hostForm( mounts, false );
	if ( ! host ) {
		return;
	}
	let input = host.querySelector( 'input[name="nf_new_values"]' );
	if ( ! input ) {
		input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = 'nf_new_values';
		host.appendChild( input );
	}
	input.value = JSON.stringify( changed );
}

/**
 * The NF fields for one object, drawn from the form route, saved with the post.
 *
 * @param {Object}   props        Props.
 * @param {string}   props.type   Object type (`post`).
 * @param {number}   props.id     Object ID.
 * @param {Object[]} props.mounts One per collection box: `{ el, collection, label, instructions }`.
 * @return {Element} The form.
 */
export default function EditForm( { type, id, mounts = [] } ) {
	const [ form, setForm ] = useState( null );
	const [ values, setValues ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const initial = useRef( {} );
	const live = useRef( { form: null, values: {} } );
	const base = `/nf/v1/admin/objects/${ type }/${ id }`;

	useEffect( () => {
		apiFetch( { path: `${ base }/form` } )
			.then( ( res ) => {
				const start = {};
				for ( const collection of res.collections ) {
					for ( const field of collection.fields ) {
						start[ field.key ] = startValue(
							field,
							res.values?.[ field.key ]
						);
					}
				}
				initial.current = start;
				setForm( res );
				setValues( start );
			} )
			.catch( ( e ) => setLoadError( e.message ) );
	}, [ base ] );

	live.current = { form, values };

	const save = useCallback( async () => {
		const { form: f, values: v } = live.current;
		if ( ! f ) {
			return true;
		}
		const fields = f.collections.flatMap( ( c ) => c.fields );
		const changed = dirtyValues( fields, initial.current, v );
		if ( Object.keys( changed ).length === 0 ) {
			return true;
		}
		if ( 'new' === id ) {
			// The object does not exist yet: the values travel with the screen's own form and PHP saves them.
			carryValues( mounts, changed );
			return true;
		}
		setStatus( __( 'Saving fields…', 'normalized-fields' ) );
		try {
			await apiFetch( {
				path: `${ base }/values`,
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
	}, [ base, id, mounts ] );

	// Block editor: save the fields when the post save completes.
	const state = useSelect( saveState, [] );
	const previous = useRef( state );
	useEffect( () => {
		if ( saveJustFinished( previous.current, state ) ) {
			setLoadError( '' );
			save();
		}
		previous.current = state;
	}, [ state, save ] );

	// Classic editor: hold the form submit until the fields are saved.
	useEffect( () => {
		const post = hostForm(
			mounts,
			document.body.classList.contains( 'block-editor-page' )
		);
		if ( ! post ) {
			return undefined;
		}
		let done = false;
		const onSubmit = async ( event ) => {
			if ( done ) {
				return;
			}
			event.preventDefault();
			const submitter = event.submitter;
			if ( await save() ) {
				done = true;
				if ( submitter ) {
					post.requestSubmit( submitter );
				} else {
					post.submit();
				}
			}
		};
		post.addEventListener( 'submit', onSubmit );
		return () => post.removeEventListener( 'submit', onSubmit );
	}, [ save, mounts ] );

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
						className={ `nf-edit-form nf-labels--${ labels } nf-instructions--${ help }` }
					>
						{ loadError && mount === mounts[ 0 ] && (
							<Notice status="error" isDismissible={ false }>
								{ loadError }
							</Notice>
						) }
						<fieldset className="nf-edit-collection">
							<legend className="screen-reader-text">
								{ collection.title }
							</legend>
							{ collection.fields.map( ( field ) => (
								<FieldControl
									key={ field.key }
									idBase="nf-edit"
									field={ field }
									value={ values[ field.key ] }
									errors={ errors }
									path={ field.key }
									onChange={ ( next ) =>
										setValues( ( old ) => ( {
											...old,
											[ field.key ]: next,
										} ) )
									}
								/>
							) ) }
						</fieldset>
					</div>,
					mount.el,
					collection.key
				);
			} ) }
			{ statusNote }
		</>
	);
}
