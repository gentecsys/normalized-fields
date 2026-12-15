import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import FieldControl from './FieldControl';
import {
	dirtyValues,
	errorFor,
	initialValue,
	saveJustFinished,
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
 * The NF fields for one object, drawn from the form route, saved with the post.
 *
 * @param {Object} props      Props.
 * @param {string} props.type Object type (`post`).
 * @param {number} props.id   Object ID.
 * @return {Element} The form.
 */
export default function EditForm( { type, id } ) {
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
						start[ field.key ] = initialValue(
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
	}, [ base ] );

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
		const post = document.getElementById( 'post' );
		if (
			! post ||
			document.body.classList.contains( 'block-editor-page' )
		) {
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
	}, [ save ] );

	if ( loadError && ! form ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ loadError }
			</Notice>
		);
	}
	if ( ! form ) {
		return <Spinner />;
	}

	return (
		<div className="nf-edit-form">
			{ loadError && (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) }
			{ form.collections.map( ( collection ) => (
				<fieldset key={ collection.key } className="nf-edit-collection">
					<legend>{ collection.title }</legend>
					{ collection.fields.map( ( field ) => (
						<FieldControl
							key={ field.key }
							idBase="nf-edit"
							field={ field }
							value={ values[ field.key ] }
							error={ errorFor( errors, field.key ) }
							onChange={ ( next ) =>
								setValues( ( old ) => ( {
									...old,
									[ field.key ]: next,
								} ) )
							}
						/>
					) ) }
				</fieldset>
			) ) }
			<p className="screen-reader-text" role="status">
				{ status }
			</p>
		</div>
	);
}
