import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { notify } from '../toasts/store';
import { LockedNotice, definitionsLocked } from '../definitions/lock';
import { BASE, loadPages } from './loadPages';
import {
	ICONS,
	NEW_PAGE,
	capabilityChoices,
	emptyForm,
	formFromPage,
	parentChoices,
	payloadFromForm,
	slugFromTitle,
	validateForm,
} from './optionsPageHelpers';

const ERROR_TEXT = {
	title: __( 'Enter a title.', 'normalized-fields' ),
	slug: __(
		'Use lower case letters, numbers, dashes and underscores.',
		'normalized-fields'
	),
	post_id: __(
		'Use letters, numbers, dashes and underscores.',
		'normalized-fields'
	),
	position: __( 'Enter a whole number.', 'normalized-fields' ),
	parent: __( 'A page cannot be its own parent.', 'normalized-fields' ),
	parent_cycle: __(
		'This parent already has this page above it. Pick another parent.',
		'normalized-fields'
	),
};

function IconPicker( { value, onChange } ) {
	return (
		<fieldset className="nfields-icon-picker">
			<legend>{ __( 'Menu icon', 'normalized-fields' ) }</legend>
			<div className="nfields-icon-picker__grid">
				{ ICONS.map( ( icon ) => (
					<button
						key={ icon }
						type="button"
						className={ `nfields-icon-picker__item${
							icon === value ? ' is-selected' : ''
						}` }
						aria-pressed={ icon === value }
						aria-label={ icon.replace( 'dashicons-', '' ) }
						onClick={ () => onChange( icon ) }
					>
						<span
							className={ `dashicons ${ icon }` }
							aria-hidden="true"
						/>
					</button>
				) ) }
			</div>
		</fieldset>
	);
}

function names( titles ) {
	return titles.map( ( t ) => `“${ t }”` ).join( ', ' );
}

// The edit page of an options page, inside the plugin: `slug` is a menu slug or NEW_PAGE; `onBack`, `onSaved( slug )` and
// `onDirty( boolean )` connect it to the screen router, as in the collection builder.
export default function OptionsPageEditor( {
	slug,
	onBack,
	onSaved,
	onDirty,
} ) {
	const locked = definitionsLocked();
	const isNew = slug === NEW_PAGE;
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ page, setPage ] = useState( null );
	const [ form, setForm ] = useState( emptyForm );
	const [ slugTouched, setSlugTouched ] = useState( ! isNew );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const formRef = useRef( null );
	const { parents = [], capabilities, items = [] } = state;

	useEffect( () => {
		let live = true;
		setState( { status: 'loading' } );
		loadPages()
			.then( ( lists ) => {
				if ( ! live ) {
					return;
				}
				const found = lists.items.find( ( p ) => p.slug === slug );
				if ( ! isNew && ( ! found || found.read_only ) ) {
					setState( {
						status: 'error',
						message: found
							? __(
									'This page cannot be edited here: it is not stored in the admin.',
									'normalized-fields'
								)
							: __(
									'This options page does not exist.',
									'normalized-fields'
								),
					} );
					return;
				}
				if ( found ) {
					setPage( found );
					setForm( formFromPage( found ) );
				}
				setState( { status: 'ready', ...lists } );
			} )
			.catch( () => {
				if ( live ) {
					setState( {
						status: 'error',
						message: __(
							'The options page could not be loaded.',
							'normalized-fields'
						),
					} );
				}
			} );
		return () => {
			live = false;
		};
	}, [ slug, isNew, attempt ] );

	const dirty =
		state.status === 'ready' &&
		JSON.stringify( form ) !==
			JSON.stringify( page ? formFromPage( page ) : emptyForm() );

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
					{ __( 'Loading the options page…', 'normalized-fields' ) }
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
								'Back to options pages',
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
					{ state.message }
				</Notice>
			</section>
		);
	}

	const set = ( name, value ) =>
		setForm( ( f ) => ( { ...f, [ name ]: value } ) );
	const slugShown = slugTouched ? form.slug : slugFromTitle( form.title );
	// Rules of collections held in the database follow a new slug by themselves.
	const fixedRules = page?.fixed_rules ?? [];
	const slugChanged = ! isNew && form.slug !== '' && form.slug !== page.slug;

	const parentOptions = [
		{ label: __( 'Top level menu', 'normalized-fields' ), value: '' },
		...parentChoices( parents, page?.slug ?? '', page?.parent ?? '' ).map(
			( p ) => ( {
				label:
					p.kind === 'nfields'
						? sprintf(
								/* translators: %s: options page title. */
								__( '%s (options page)', 'normalized-fields' ),
								p.label
							)
						: p.label,
				value: p.value,
			} )
		),
	];
	const capabilityOptions = capabilityChoices(
		capabilities,
		form.capability
	).map( ( c ) => ( { label: c, value: c } ) );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( busy || ( ! dirty && ! isNew ) ) {
			return;
		}
		const found = validateForm( form, {
			slug: page?.slug ?? '',
			pages: items,
		} );
		setErrors( found );
		if ( Object.keys( found ).length ) {
			return;
		}
		setBusy( true );
		try {
			const saved = await apiFetch( {
				path: isNew ? BASE : `${ BASE }/${ page.slug }`,
				method: isNew ? 'POST' : 'PUT',
				data: payloadFromForm( form ),
			} );
			notify(
				'success',
				isNew
					? sprintf(
							/* translators: %s: options page title. */
							__( 'Added “%s”.', 'normalized-fields' ),
							saved.title
						)
					: sprintf(
							/* translators: %s: options page title. */
							__( 'Saved “%s”.', 'normalized-fields' ),
							saved.title
						)
			);
			if ( saved.slug !== slug ) {
				onDirty( false );
				onSaved( saved.slug );
				return;
			}
			setPage( saved );
			setForm( formFromPage( saved ) );
			// The other pages and the builder's choices may name this page.
			loadPages()
				.then( ( lists ) => setState( { status: 'ready', ...lists } ) )
				.catch( () => {} );
		} catch ( e ) {
			notify(
				'error',
				e?.message ||
					__( 'The page could not be saved.', 'normalized-fields' )
			);
		}
		setBusy( false );
	};

	const help = ( name, text ) =>
		errors[ name ] ? (
			<span className="nfields-options-form__error">
				{ ERROR_TEXT[ errors[ name ] ] }
			</span>
		) : (
			text
		);

	const saveButton = (
		<Button
			variant="primary"
			type="submit"
			isBusy={ busy }
			disabled={ busy || locked || ( ! dirty && ! isNew ) }
			accessibleWhenDisabled
		>
			{ isNew
				? __( 'Add page', 'normalized-fields' )
				: __( 'Save page', 'normalized-fields' ) }
		</Button>
	);
	let statusText = __( 'All changes saved', 'normalized-fields' );
	if ( dirty ) {
		statusText = __( 'Unsaved changes', 'normalized-fields' );
	} else if ( isNew ) {
		statusText = '';
	}

	return (
		<section className="nfields-admin__panel nfields-builder">
			<form
				ref={ formRef }
				className="nfields-options-form"
				onSubmit={ submit }
				noValidate
			>
				<div className="nfields-builder__bar">
					<Button variant="tertiary" onClick={ onBack }>
						{ __( '← Options pages', 'normalized-fields' ) }
					</Button>
					<h2 className="nfields-builder__heading">
						{ isNew
							? __( 'New options page', 'normalized-fields' )
							: __( 'Edit options page', 'normalized-fields' ) }
					</h2>
					<span className="nfields-builder__status" role="status">
						{ statusText }
					</span>
					{ page?.url && (
						<Button variant="secondary" href={ page.url }>
							{ __( 'Open page', 'normalized-fields' ) }
						</Button>
					) }
					{ saveButton }
				</div>
				{ locked && <LockedNotice /> }
				<fieldset disabled={ locked } className="nfields-lock-fieldset">
					<div className="nfields-builder__layout">
						<div className="nfields-builder__main">
							<div className="nfields-card nfields-builder__card">
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Page title',
										'normalized-fields'
									) }
									value={ form.title }
									onChange={ ( v ) => set( 'title', v ) }
									required
									aria-invalid={ Boolean( errors.title ) }
									help={ help( 'title', '' ) }
								/>
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Menu slug',
										'normalized-fields'
									) }
									value={ slugShown }
									onChange={ ( v ) => {
										setSlugTouched( true );
										set( 'slug', v );
									} }
									aria-invalid={ Boolean( errors.slug ) }
									help={ help(
										'slug',
										__(
											'Made from the title. Changing it keeps saved values and updates location rules.',
											'normalized-fields'
										)
									) }
								/>
								{ slugChanged && fixedRules.length > 0 && (
									<Notice
										className="nfields-options-form__note"
										status="warning"
										isDismissible={ false }
									>
										{ sprintf(
											/* translators: %s: collection titles. */
											__(
												'These collections are added in code, so their location rules keep the old slug: %s. Change the slug there too.',
												'normalized-fields'
											),
											names( fixedRules )
										) }
									</Notice>
								) }
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ __(
										'Active',
										'normalized-fields'
									) }
									checked={ form.active }
									onChange={ ( v ) => set( 'active', v ) }
									help={ __(
										'An inactive page leaves the admin menu. Its values stay.',
										'normalized-fields'
									) }
								/>
							</div>
							<div className="nfields-card nfields-builder__card">
								<h3 className="nfields-builder__subheading">
									{ __( 'Saving', 'normalized-fields' ) }
								</h3>
								<div className="nfields-settings__grid">
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __(
											'Update button',
											'normalized-fields'
										) }
										value={ form.update_button }
										placeholder={ __(
											'Save changes',
											'normalized-fields'
										) }
										onChange={ ( v ) =>
											set( 'update_button', v )
										}
									/>
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __(
											'Saved message',
											'normalized-fields'
										) }
										value={ form.updated_message }
										placeholder={ __(
											'Changes saved.',
											'normalized-fields'
										) }
										onChange={ ( v ) =>
											set( 'updated_message', v )
										}
									/>
								</div>
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Value location',
										'normalized-fields'
									) }
									value={ form.post_id }
									onChange={ ( v ) => set( 'post_id', v ) }
									aria-invalid={ Boolean( errors.post_id ) }
									help={ help(
										'post_id',
										__(
											'Leave empty to keep values with the other options pages. Enter a prefix such as my_store to keep them apart.',
											'normalized-fields'
										)
									) }
								/>
							</div>
						</div>
						<aside
							className="nfields-builder__side"
							aria-label={ __(
								'Menu settings',
								'normalized-fields'
							) }
						>
							<div className="nfields-card nfields-builder__card">
								<h3 className="nfields-builder__subheading">
									{ __( 'Menu', 'normalized-fields' ) }
								</h3>
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Menu title',
										'normalized-fields'
									) }
									value={ form.menu_title }
									onChange={ ( v ) => set( 'menu_title', v ) }
									help={ __(
										'Shown in the admin menu. Leave empty to use the page title.',
										'normalized-fields'
									) }
								/>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Parent',
										'normalized-fields'
									) }
									value={ form.parent }
									options={ parentOptions }
									onChange={ ( v ) => set( 'parent', v ) }
									aria-invalid={ Boolean( errors.parent ) }
									help={ help( 'parent', '' ) }
								/>
								<TextControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Menu position',
										'normalized-fields'
									) }
									value={ form.position }
									onChange={ ( v ) => set( 'position', v ) }
									inputMode="numeric"
									aria-invalid={ Boolean( errors.position ) }
									help={ help(
										'position',
										__(
											'Leave empty to place it after the other menus.',
											'normalized-fields'
										)
									) }
								/>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ __(
										'Capability',
										'normalized-fields'
									) }
									value={ form.capability }
									options={ capabilityOptions }
									onChange={ ( v ) => set( 'capability', v ) }
									help={ __(
										'Who can open the page and save its values.',
										'normalized-fields'
									) }
								/>
								<IconPicker
									value={ form.icon }
									onChange={ ( v ) => set( 'icon', v ) }
								/>
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ __(
										'Open the first sub page from this menu',
										'normalized-fields'
									) }
									checked={ form.redirect }
									onChange={ ( v ) => set( 'redirect', v ) }
								/>
							</div>
						</aside>
					</div>
				</fieldset>
				<div className="nfields-builder__footer">
					<span className="nfields-builder__status">
						{ statusText }
					</span>
					{ saveButton }
				</div>
			</form>
		</section>
	);
}
