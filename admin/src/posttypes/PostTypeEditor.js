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
import CollectionLink from './CollectionLink';
import MenuIconPicker from './MenuIconPicker';
import { attachmentChanges } from '../taxonomies/taxonomyHelpers';
import {
	LABEL_FIELDS,
	errorText,
	formFromType,
	generatedLabels,
	keyChanged,
	linkPayload,
	payloadFromForm,
	toggleRole,
	validateForm,
} from './postTypeHelpers';

const BASE = '/nfields/v1/admin/post-types';

const SUPPORT_LABELS = {
	title: __( 'Title', 'normalized-fields' ),
	editor: __( 'Editor', 'normalized-fields' ),
	author: __( 'Author', 'normalized-fields' ),
	thumbnail: __( 'Featured image', 'normalized-fields' ),
	excerpt: __( 'Excerpt', 'normalized-fields' ),
	trackbacks: __( 'Trackbacks', 'normalized-fields' ),
	'custom-fields': __( 'Custom fields metabox', 'normalized-fields' ),
	comments: __( 'Comments', 'normalized-fields' ),
	revisions: __( 'Revisions', 'normalized-fields' ),
	'page-attributes': __( 'Page attributes', 'normalized-fields' ),
	'post-formats': __( 'Post formats', 'normalized-fields' ),
};

const LABEL_TEXT = {
	name: __( 'Plural name', 'normalized-fields' ),
	singular_name: __( 'Singular name', 'normalized-fields' ),
	menu_name: __( 'Menu name', 'normalized-fields' ),
	all_items: __( 'All items', 'normalized-fields' ),
	add_new_item: __( 'Add new item', 'normalized-fields' ),
	edit_item: __( 'Edit item', 'normalized-fields' ),
	new_item: __( 'New item', 'normalized-fields' ),
	view_item: __( 'View item', 'normalized-fields' ),
	search_items: __( 'Search items', 'normalized-fields' ),
	not_found: __( 'Not found', 'normalized-fields' ),
	not_found_in_trash: __( 'Not found in the trash', 'normalized-fields' ),
	archives: __( 'Archives', 'normalized-fields' ),
	items_list: __( 'Items list', 'normalized-fields' ),
};

const KEY_ERRORS = {
	format: __(
		'Use lower case letters, numbers, dashes and underscores.',
		'normalized-fields'
	),
	length: __(
		'The key can have at most 20 characters.',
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
	if ( codes.menu_position ) {
		out.menu_position = __(
			'Enter a whole number between 1 and 100.',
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

// The edit page of a stored post type inside the plugin: `typeKey` is its key; `onBack`, `onSaved( key )` and
// `onDirty( boolean )` connect it to the screen router, as in the options page editor.
export default function PostTypeEditor( {
	typeKey,
	onBack,
	onSaved,
	onDirty,
} ) {
	const locked = definitionsLocked();
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ stored, setStored ] = useState( null );
	const [ form, setForm ] = useState( formFromType() );
	const [ errors, setErrors ] = useState( {} );
	const [ notice, setNotice ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const formRef = useRef( null );
	const [ link, setLink ] = useState( { action: 'create' } );
	const [ linking, setLinking ] = useState( false );
	// Taxonomies NF stores, and the keys ticked for this type; the taxonomy keeps the list of its post types.
	const [ taxList, setTaxList ] = useState( [] );
	const [ taxWanted, setTaxWanted ] = useState( [] );

	useEffect( () => {
		let live = true;
		setState( { status: 'loading' } );
		apiFetch( { path: `${ BASE }/${ typeKey }` } )
			.then( ( def ) => {
				if ( live ) {
					setStored( def );
					setForm( formFromType( def ) );
					setState( { status: 'ready' } );
				}
			} )
			.catch( () => {
				if ( live ) {
					setState( { status: 'error' } );
				}
			} );
		return () => {
			live = false;
		};
	}, [ typeKey, attempt ] );

	useEffect( () => {
		let live = true;
		apiFetch( { path: '/nfields/v1/admin/taxonomies' } )
			.then( ( res ) => {
				if ( live ) {
					const list = res.taxonomies || [];
					setTaxList( list );
					setTaxWanted(
						list
							.filter( ( t ) =>
								( t.object_types || [] ).includes( typeKey )
							)
							.map( ( t ) => t.key )
					);
				}
			} )
			.catch( () => {} );
		return () => {
			live = false;
		};
	}, [ typeKey, attempt ] );

	const taxInitial = taxList
		.filter( ( t ) => ( t.object_types || [] ).includes( typeKey ) )
		.map( ( t ) => t.key );
	const taxDirty =
		JSON.stringify( [ ...taxWanted ].sort() ) !==
		JSON.stringify( [ ...taxInitial ].sort() );

	// The selects show their first option before anything is picked; send that one too.
	const attachable = ( stored?.collection_choices || [] ).filter(
		( c ) =>
			! ( stored?.collections || [] ).some( ( x ) => x.key === c.key )
	);
	const effectiveLink = {
		...link,
		template: link.template || stored?.templates?.[ 0 ]?.key || '',
		collection: link.collection || attachable[ 0 ]?.key || '',
	};

	const addLink = async () => {
		const body = linkPayload( effectiveLink );
		if ( ! body ) {
			return;
		}
		setLinking( true );
		try {
			const res = await apiFetch( {
				path: `${ BASE }/${ typeKey }/collections`,
				method: 'POST',
				data: body,
			} );
			setStored( ( def ) => ( {
				...def,
				collections: res.collections,
				collection_choices: res.collection_choices,
			} ) );
			setLink( { action: 'create' } );
			notify(
				'success',
				sprintf(
					/* translators: %s: collection title. */
					__(
						'Collection “%s” now applies to these posts.',
						'normalized-fields'
					),
					res.collection?.title || ''
				)
			);
		} catch ( e ) {
			notify(
				'error',
				errorText(
					e,
					__(
						'The collection could not be added.',
						'normalized-fields'
					)
				)
			);
		}
		setLinking( false );
	};

	const dirty =
		state.status === 'ready' &&
		( taxDirty ||
			JSON.stringify( form ) !==
				JSON.stringify( formFromType( stored ) ) );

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
					{ __( 'Loading the post type…', 'normalized-fields' ) }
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
								'Back to post types',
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
						'This post type could not be loaded. It may not be stored in the admin.',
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

	const toggleSupport = ( support, on ) =>
		set( 'supports' )(
			on
				? [ ...form.supports, support ]
				: form.supports.filter( ( s ) => s !== support )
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
				path: `${ BASE }/${ typeKey }`,
				method: 'PUT',
				data: payloadFromForm( form ),
			} );
			// Attach or detach the ticked taxonomies; each keeps its own list of post types.
			const changes = attachmentChanges( taxList, typeKey, taxWanted );
			try {
				// One at a time: each save rewrites the stored list of taxonomies.
				for ( const c of changes ) {
					await apiFetch( {
						path: `/nfields/v1/admin/taxonomies/${ c.key }`,
						method: 'PATCH',
						data: { object_types: c.object_types },
					} );
				}
				setTaxList( ( list ) =>
					list.map( ( t ) => {
						const c = changes.find( ( x ) => x.key === t.key );
						return c ? { ...t, object_types: c.object_types } : t;
					} )
				);
			} catch ( e ) {
				notify(
					'error',
					errorText(
						e,
						__(
							'The taxonomies could not be attached.',
							'normalized-fields'
						)
					)
				);
			}
			setBusy( false );
			notify(
				'success',
				sprintf(
					/* translators: %s: post type label. */
					__( 'Saved “%s”.', 'normalized-fields' ),
					saved.plural || saved.singular
				)
			);
			setStored( saved );
			setForm( formFromType( saved ) );
			if ( saved.key !== typeKey ) {
				onSaved( saved.key );
			}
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
						'The post type could not be saved.',
						'normalized-fields'
					)
				)
			);
		}
	};

	const moving = keyChanged( stored?.key, form.key );
	const posts = Object.values( stored?.counts || {} ).reduce(
		( sum, n ) => sum + Number( n || 0 ),
		0
	);

	const saveButton = (
		<Button
			variant="primary"
			type="submit"
			isBusy={ busy }
			disabled={ busy || locked }
			accessibleWhenDisabled
		>
			{ __( 'Save post type', 'normalized-fields' ) }
		</Button>
	);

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
						{ __( '← Post types', 'normalized-fields' ) }
					</Button>
					<h2 className="nfields-builder__heading">
						{ sprintf(
							/* translators: %s: post type label. */
							__( 'Edit post type: %s', 'normalized-fields' ),
							stored.plural || stored.singular
						) }
					</h2>
					{ saveButton }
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
							{ ...field( 'key' ) }
							label={ __( 'Key', 'normalized-fields' ) }
							required
						/>
						{ moving && (
							<Notice status="warning" isDismissible={ false }>
								{ posts > 0
									? sprintf(
											/* translators: 1: old key, 2: new key, 3: number of posts. */
											__(
												'Changing the key from “%1$s” to “%2$s” moves its %3$d posts to the new key in the background and updates the location rules of your collections. Theme templates and code that use the old key need the new one.',
												'normalized-fields'
											),
											stored.key,
											form.key,
											posts
										)
									: sprintf(
											/* translators: 1: old key, 2: new key. */
											__(
												'Changing the key from “%1$s” to “%2$s” updates the location rules of your collections. Theme templates and code that use the old key need the new one.',
												'normalized-fields'
											),
											stored.key,
											form.key
										) }
							</Notice>
						) }
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __( 'Description', 'normalized-fields' ) }
							value={ form.description }
							onChange={ set( 'description' ) }
						/>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Active', 'normalized-fields' ) }
							help={ __(
								'An inactive post type is not registered; its posts stay in the database.',
								'normalized-fields'
							) }
							checked={ form.active }
							onChange={ set( 'active' ) }
						/>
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
					<Panel title={ __( 'Supports', 'normalized-fields' ) }>
						<fieldset className="nfields-post-type-supports">
							<legend className="screen-reader-text">
								{ __( 'Editor features', 'normalized-fields' ) }
							</legend>
							{ Object.keys( SUPPORT_LABELS ).map(
								( support ) => (
									<CheckboxControl
										key={ support }
										__nextHasNoMarginBottom
										label={
											SUPPORT_LABELS[ support ] || support
										}
										checked={ form.supports.includes(
											support
										) }
										onChange={ ( on ) =>
											toggleSupport( support, on )
										}
									/>
								)
							) }
						</fieldset>
					</Panel>
					{ taxList.length > 0 && (
						<Panel
							title={ __( 'Taxonomies', 'normalized-fields' ) }
						>
							<fieldset className="nfields-post-type-supports">
								<legend className="screen-reader-text">
									{ __( 'Taxonomies', 'normalized-fields' ) }
								</legend>
								{ taxList.map( ( t ) => (
									<CheckboxControl
										key={ t.key }
										__nextHasNoMarginBottom
										label={ t.plural || t.singular }
										checked={ taxWanted.includes( t.key ) }
										onChange={ ( on ) =>
											setTaxWanted( ( keys ) =>
												on
													? [ ...keys, t.key ]
													: keys.filter(
															( k ) => k !== t.key
														)
											)
										}
									/>
								) ) }
							</fieldset>
						</Panel>
					) }
					<Panel title={ __( 'Visibility', 'normalized-fields' ) }>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Public', 'normalized-fields' ) }
							help={ __(
								'Visitors can see these posts on the site.',
								'normalized-fields'
							) }
							checked={ form.public }
							onChange={ set( 'public' ) }
						/>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Hierarchical', 'normalized-fields' ) }
							help={ __(
								'Posts can have a parent, like pages.',
								'normalized-fields'
							) }
							checked={ form.hierarchical }
							onChange={ set( 'hierarchical' ) }
						/>
						<MenuIconPicker
							value={ form.menu_icon }
							onChange={ set( 'menu_icon' ) }
						/>
						<TextControl
							{ ...field( 'menu_position' ) }
							label={ __( 'Menu position', 'normalized-fields' ) }
							inputMode="numeric"
						/>
					</Panel>
					<Panel title={ __( 'URLs', 'normalized-fields' ) }>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Has an archive page',
								'normalized-fields'
							) }
							checked={ form.has_archive }
							onChange={ set( 'has_archive' ) }
						/>
						<TextControl
							{ ...field( 'rewrite_slug' ) }
							label={ __( 'URL slug', 'normalized-fields' ) }
							help={
								errors.rewrite_slug ||
								__(
									'Leave empty to use the key.',
									'normalized-fields'
								)
							}
						/>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Put the blog front base before the slug',
								'normalized-fields'
							) }
							checked={ form.rewrite_with_front }
							onChange={ set( 'rewrite_with_front' ) }
						/>
						<TextControl
							{ ...field( 'query_var' ) }
							label={ __(
								'Query variable',
								'normalized-fields'
							) }
							help={
								errors.query_var ||
								__(
									'Leave empty to use the default.',
									'normalized-fields'
								)
							}
						/>
					</Panel>
					<Panel title={ __( 'REST API', 'normalized-fields' ) }>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Show in the REST API',
								'normalized-fields'
							) }
							help={ __(
								'Needed for the block editor.',
								'normalized-fields'
							) }
							checked={ form.show_in_rest }
							onChange={ set( 'show_in_rest' ) }
						/>
						<TextControl
							{ ...field( 'rest_base' ) }
							label={ __( 'REST base', 'normalized-fields' ) }
							help={
								errors.rest_base ||
								__(
									'Leave empty to use the key.',
									'normalized-fields'
								)
							}
						/>
					</Panel>
					<Panel title={ __( 'Permissions', 'normalized-fields' ) }>
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Capabilities like',
								'normalized-fields'
							) }
							value={
								form.capability_own
									? 'own'
									: form.capability_type
							}
							options={ [
								{
									value: 'post',
									label: __( 'Posts', 'normalized-fields' ),
								},
								{
									value: 'page',
									label: __( 'Pages', 'normalized-fields' ),
								},
								{
									value: 'own',
									label: __(
										'Its own capabilities',
										'normalized-fields'
									),
								},
							] }
							onChange={ ( value ) =>
								setForm( ( f ) => ( {
									...f,
									capability_own: value === 'own',
									capability_type:
										value === 'own'
											? f.capability_type
											: value,
								} ) )
							}
						/>
						{ form.capability_own && (
							<fieldset className="nfields-post-type-supports">
								<legend>
									{ __(
										'Roles that can manage these posts',
										'normalized-fields'
									) }
								</legend>
								{ ( stored?.roles || [] ).map( ( role ) => (
									<CheckboxControl
										key={ role.slug }
										__nextHasNoMarginBottom
										label={ role.name }
										checked={ form.capability_roles.includes(
											role.slug
										) }
										disabled={
											role.slug === 'administrator'
										}
										onChange={ ( on ) =>
											setForm( ( f ) => ( {
												...f,
												capability_roles: toggleRole(
													f.capability_roles,
													role.slug,
													on
												),
											} ) )
										}
									/>
								) ) }
								<p className="description">
									{ __(
										'Administrator always keeps access. Roles are granted the capabilities when you save.',
										'normalized-fields'
									) }
								</p>
							</fieldset>
						) }
					</Panel>
					<Panel title={ __( 'Collections', 'normalized-fields' ) }>
						{ ( stored?.collections || [] ).length === 0 ? (
							<p className="description">
								{ __(
									'No collection applies to these posts yet.',
									'normalized-fields'
								) }
							</p>
						) : (
							<ul className="nfields-post-type-collections">
								{ stored.collections.map( ( c ) => (
									<li key={ c.key }>
										<a
											href={ `?page=nfields&collection=${ encodeURIComponent( c.key ) }` }
										>
											{ c.title }
										</a>
										{ ! c.active && (
											<span className="nfields-badge nfields-badge--neutral">
												{ __(
													'Off',
													'normalized-fields'
												) }
											</span>
										) }
									</li>
								) ) }
							</ul>
						) }
						<CollectionLink
							withNone={ false }
							value={ effectiveLink }
							onChange={ setLink }
							templates={ stored?.templates || [] }
							choices={ attachable }
						/>
						<Button
							variant="secondary"
							onClick={ addLink }
							isBusy={ linking }
							disabled={
								linking || ! linkPayload( effectiveLink )
							}
							accessibleWhenDisabled
						>
							{ link.action === 'attach'
								? __( 'Attach collection', 'normalized-fields' )
								: __(
										'Create collection',
										'normalized-fields'
									) }
						</Button>
					</Panel>
				</fieldset>
				<div className="nfields-post-type-editor__actions">
					{ saveButton }
					<Button variant="tertiary" onClick={ onBack }>
						{ __( 'Cancel', 'normalized-fields' ) }
					</Button>
				</div>
			</form>
		</section>
	);
}
