import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { notify } from '../toasts/store';
import { LockedNotice, definitionsLocked } from '../definitions/lock';
import { TypeChoices } from './TaxonomiesScreen';
import {
	LABEL_FIELDS,
	errorText,
	formFromTaxonomy,
	generatedLabels,
	payloadFromForm,
	validateForm,
} from './taxonomyHelpers';

const BASE = '/nfields/v1/admin/taxonomies';

const LABEL_TEXT = {
	name: __( 'Plural name', 'normalized-fields' ),
	singular_name: __( 'Singular name', 'normalized-fields' ),
	menu_name: __( 'Menu name', 'normalized-fields' ),
	all_items: __( 'All items', 'normalized-fields' ),
	edit_item: __( 'Edit item', 'normalized-fields' ),
	view_item: __( 'View item', 'normalized-fields' ),
	add_new_item: __( 'Add new item', 'normalized-fields' ),
	new_item_name: __( 'New item name', 'normalized-fields' ),
	parent_item: __( 'Parent item', 'normalized-fields' ),
	search_items: __( 'Search items', 'normalized-fields' ),
	not_found: __( 'Not found', 'normalized-fields' ),
	back_to_items: __( 'Back to items', 'normalized-fields' ),
};

const META_BOX_OPTIONS = [
	{
		value: 'default',
		label: __( 'Default (WordPress box)', 'normalized-fields' ),
	},
	{ value: 'none', label: __( 'None (hidden)', 'normalized-fields' ) },
];

const KEY_ERRORS = {
	format: __(
		'Use lower case letters, numbers, dashes and underscores.',
		'normalized-fields'
	),
	length: __(
		'The key can have at most 32 characters.',
		'normalized-fields'
	),
};

// The text for each code `validateForm()` returns.
function errorTexts( codes ) {
	const out = {};
	if ( codes.key ) {
		out.key = KEY_ERRORS[ codes.key ];
	}
	if ( codes.singular ) {
		out.singular = __( 'Enter a singular label.', 'normalized-fields' );
	}
	if ( codes.object_types ) {
		out.object_types = __(
			'Pick at least one post type.',
			'normalized-fields'
		);
	}
	return out;
}

function Panel( { title, children } ) {
	return (
		<section className="nfields-card nfields-post-type-panel">
			<h2 className="nfields-post-type-panel__title">{ title }</h2>
			{ children }
		</section>
	);
}

// The edit page of a stored taxonomy: `taxKey` is its key; `onBack` and `onDirty( boolean )`
// connect it to the screen router, as in the post type editor.
export default function TaxonomyEditor( { taxKey, onBack, onDirty } ) {
	const locked = definitionsLocked();
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ stored, setStored ] = useState( null );
	const [ choices, setChoices ] = useState( [] );
	const [ form, setForm ] = useState( formFromTaxonomy() );
	const [ errors, setErrors ] = useState( {} );
	const [ notice, setNotice ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const formRef = useRef( null );

	useEffect( () => {
		let live = true;
		setState( { status: 'loading' } );
		apiFetch( { path: BASE } )
			.then( ( res ) => {
				if ( ! live ) {
					return;
				}
				const def = ( res.taxonomies || [] ).find(
					( t ) => t.key === taxKey
				);
				if ( ! def ) {
					setState( { status: 'error' } );
					return;
				}
				setChoices( res.object_choices || [] );
				setStored( def );
				setForm( formFromTaxonomy( def ) );
				setState( { status: 'ready' } );
			} )
			.catch( () => {
				if ( live ) {
					setState( { status: 'error' } );
				}
			} );
		return () => {
			live = false;
		};
	}, [ taxKey, attempt ] );

	const dirty =
		state.status === 'ready' &&
		JSON.stringify( form ) !== JSON.stringify( formFromTaxonomy( stored ) );

	useEffect( () => {
		onDirty( dirty );
		if ( ! dirty ) {
			return undefined;
		}
		const guard = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', guard );
		return () => {
			window.removeEventListener( 'beforeunload', guard );
			onDirty( false );
		};
	}, [ dirty, onDirty ] );

	useEffect( () => {
		if ( Object.keys( errors ).length ) {
			formRef.current?.querySelector( '[aria-invalid="true"]' )?.focus();
		}
	}, [ errors ] );

	if ( state.status === 'loading' ) {
		return (
			<section className="nfields-admin__panel">
				<p className="nfields-muted">
					{ __( 'Loading the taxonomy…', 'normalized-fields' ) }
				</p>
			</section>
		);
	}
	if ( state.status === 'error' ) {
		return (
			<section className="nfields-admin__panel">
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __(
								'Back to taxonomies',
								'normalized-fields'
							),
							onClick: onBack,
						},
						{
							label: __( 'Try again', 'normalized-fields' ),
							onClick: () => setAttempt( attempt + 1 ),
						},
					] }
				>
					{ __(
						'This taxonomy could not be loaded. It may not be stored in the admin.',
						'normalized-fields'
					) }
				</Notice>
			</section>
		);
	}

	const set = ( name ) => ( value ) =>
		setForm( ( f ) => ( { ...f, [ name ]: value } ) );
	const setLabel = ( name ) => ( value ) =>
		setForm( ( f ) => ( {
			...f,
			labels: { ...f.labels, [ name ]: value },
		} ) );
	const generated = generatedLabels( form.singular, form.plural );
	const labelValue = ( name ) => form.labels[ name ] ?? generated[ name ];
	const field = ( name ) => ( {
		__nextHasNoMarginBottom: true,
		__next40pxDefaultSize: true,
		value: form[ name ],
		onChange: set( name ),
		'aria-invalid': errors[ name ] ? 'true' : undefined,
		help: errors[ name ] ? (
			<span className="nfields-options-form__error">
				{ errors[ name ] }
			</span>
		) : undefined,
	} );
	const check = ( name, label, help ) => (
		<CheckboxControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			checked={ form[ name ] }
			onChange={ set( name ) }
		/>
	);

	const submit = async ( event ) => {
		event.preventDefault();
		const codes = validateForm( form );
		setNotice( '' );
		if ( Object.keys( codes ).length ) {
			setErrors( errorTexts( codes ) );
			return;
		}
		setErrors( {} );
		setBusy( true );
		try {
			const saved = await apiFetch( {
				path: `${ BASE }/${ taxKey }`,
				method: 'PUT',
				data: payloadFromForm( form ),
			} );
			setBusy( false );
			notify(
				'success',
				sprintf(
					/* translators: %s: taxonomy label. */
					__( 'Saved “%s”.', 'normalized-fields' ),
					saved.plural || saved.singular
				)
			);
			setStored( saved );
			setForm( formFromTaxonomy( saved ) );
		} catch ( e ) {
			setBusy( false );
			const fields = e?.data?.errors;
			if ( fields && typeof fields === 'object' ) {
				setErrors( fields );
			}
			setNotice(
				errorText(
					e,
					__(
						'The taxonomy could not be saved.',
						'normalized-fields'
					)
				)
			);
		}
	};

	return (
		<section className="nfields-admin__panel">
			<form
				ref={ formRef }
				onSubmit={ submit }
				noValidate
				className="nfields-post-type-editor"
			>
				<div className="nfields-builder__bar">
					<Button variant="tertiary" onClick={ onBack }>
						{ __( '← Taxonomies', 'normalized-fields' ) }
					</Button>
					<h2 className="nfields-builder__heading">
						{ sprintf(
							/* translators: %s: taxonomy label. */
							__( 'Edit taxonomy: %s', 'normalized-fields' ),
							stored.plural || stored.singular
						) }
					</h2>
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy || locked }
						accessibleWhenDisabled
					>
						{ __( 'Save taxonomy', 'normalized-fields' ) }
					</Button>
				</div>
				{ notice && (
					<Notice status="error" isDismissible={ false }>
						{ notice }
					</Notice>
				) }
				{ locked && <LockedNotice /> }
				<fieldset disabled={ locked } className="nfields-lock-fieldset">
					<Panel
						title={ __( 'Basic settings', 'normalized-fields' ) }
					>
						<TextControl
							{ ...field( 'singular' ) }
							label={ __(
								'Singular label',
								'normalized-fields'
							) }
							required
						/>
						<TextControl
							{ ...field( 'plural' ) }
							label={ __( 'Plural label', 'normalized-fields' ) }
						/>
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Key', 'normalized-fields' ) }
							help={ __(
								'The key is fixed after the taxonomy is created: its terms are stored under it.',
								'normalized-fields'
							) }
							value={ form.key }
							readOnly
						/>
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __( 'Description', 'normalized-fields' ) }
							value={ form.description }
							onChange={ set( 'description' ) }
						/>
						{ check(
							'active',
							__( 'Active', 'normalized-fields' ),
							__(
								'An inactive taxonomy is not registered; its terms stay in the database.',
								'normalized-fields'
							)
						) }
					</Panel>
					<Panel title={ __( 'Post types', 'normalized-fields' ) }>
						<p className="nfields-muted">
							{ __(
								'Terms of this taxonomy can be set on these post types, including post types made in NF.',
								'normalized-fields'
							) }
						</p>
						<TypeChoices
							choices={ choices }
							value={ form.object_types }
							onChange={ set( 'object_types' ) }
							invalid={ !! errors.object_types }
						/>
						{ errors.object_types && (
							<p
								className="nfields-options-form__error"
								role="alert"
							>
								{ errors.object_types }
							</p>
						) }
						{ check(
							'hierarchical',
							__( 'Hierarchical', 'normalized-fields' ),
							__(
								'Terms can have a parent, like categories. Off: flat, like tags.',
								'normalized-fields'
							)
						) }
					</Panel>
					<Panel title={ __( 'Labels', 'normalized-fields' ) }>
						<p className="nfields-muted">
							{ __(
								'Labels are made from the singular and plural labels. Change one to use your own text; clear it to go back to the generated text.',
								'normalized-fields'
							) }
						</p>
						<div className="nfields-post-type-labels">
							{ LABEL_FIELDS.map( ( { key } ) => (
								<TextControl
									key={ key }
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ LABEL_TEXT[ key ] }
									value={ labelValue( key ) }
									onChange={ setLabel( key ) }
								/>
							) ) }
						</div>
					</Panel>
					<Panel title={ __( 'Visibility', 'normalized-fields' ) }>
						{ check(
							'public',
							__( 'Public', 'normalized-fields' ),
							__(
								'Visitors can see term pages on the site.',
								'normalized-fields'
							)
						) }
						{ check(
							'show_ui',
							__( 'Show an admin screen', 'normalized-fields' )
						) }
						{ check(
							'show_in_menu',
							__( 'Show in the admin menu', 'normalized-fields' )
						) }
						{ check(
							'show_tagcloud',
							__( 'Allow in tag clouds', 'normalized-fields' )
						) }
						{ check(
							'show_in_quick_edit',
							__( 'Show in quick edit', 'normalized-fields' )
						) }
						{ check(
							'show_admin_column',
							__(
								'Show a column in the post list',
								'normalized-fields'
							)
						) }
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Box on the edit screen',
								'normalized-fields'
							) }
							value={
								META_BOX_OPTIONS.some(
									( o ) => o.value === form.meta_box
								)
									? form.meta_box
									: 'default'
							}
							options={ META_BOX_OPTIONS }
							onChange={ set( 'meta_box' ) }
						/>
					</Panel>
					<Panel title={ __( 'URLs', 'normalized-fields' ) }>
						<TextControl
							{ ...field( 'rewrite_slug' ) }
							label={ __( 'URL slug', 'normalized-fields' ) }
							help={
								errors.rewrite_slug ? (
									<span className="nfields-options-form__error">
										{ errors.rewrite_slug }
									</span>
								) : (
									__(
										'Leave empty to use the key.',
										'normalized-fields'
									)
								)
							}
						/>
						{ check(
							'rewrite_with_front',
							__(
								'Use the permalink front base',
								'normalized-fields'
							)
						) }
						{ check(
							'rewrite_hierarchical',
							__( 'Hierarchical URLs', 'normalized-fields' ),
							__(
								'Child terms show their parents in the URL.',
								'normalized-fields'
							)
						) }
						<TextControl
							{ ...field( 'query_var' ) }
							label={ __(
								'Query variable',
								'normalized-fields'
							) }
							help={
								errors.query_var ? (
									<span className="nfields-options-form__error">
										{ errors.query_var }
									</span>
								) : (
									__(
										'Leave empty to use the key.',
										'normalized-fields'
									)
								)
							}
						/>
					</Panel>
					<Panel title={ __( 'REST API', 'normalized-fields' ) }>
						{ check(
							'show_in_rest',
							__( 'Show in the REST API', 'normalized-fields' ),
							__(
								'Needed for the block editor to show the terms box.',
								'normalized-fields'
							)
						) }
						<TextControl
							{ ...field( 'rest_base' ) }
							label={ __( 'REST base', 'normalized-fields' ) }
							help={
								errors.rest_base ? (
									<span className="nfields-options-form__error">
										{ errors.rest_base }
									</span>
								) : (
									__(
										'Leave empty to use the key.',
										'normalized-fields'
									)
								)
							}
						/>
					</Panel>
				</fieldset>
				<div className="nfields-builder__bar">
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy || locked }
						accessibleWhenDisabled
					>
						{ __( 'Save taxonomy', 'normalized-fields' ) }
					</Button>
				</div>
			</form>
		</section>
	);
}
