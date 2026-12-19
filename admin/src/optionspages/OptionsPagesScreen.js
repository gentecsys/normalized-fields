import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { __, sprintf } from '@wordpress/i18n';
import {
	copy,
	external,
	pencil,
	plus,
	seen,
	trash,
	unseen,
} from '@wordpress/icons';
import { notify } from '../toasts/store';
import {
	ICONS,
	capabilityChoices,
	emptyForm,
	formFromPage,
	parentChoices,
	parentLabel,
	payloadFromForm,
	slugFromTitle,
	validateForm,
	withAdminMenus,
} from './optionsPageHelpers';

const BASE = '/nf/v1/admin/options-pages';

const STATUSES = [
	{ value: 'active', label: __( 'Active', 'normalized-fields' ) },
	{ value: 'inactive', label: __( 'Inactive', 'normalized-fields' ) },
];

const SOURCES = [
	{ value: 'db', label: __( 'Admin', 'normalized-fields' ) },
	{ value: 'code', label: __( 'Registered in code', 'normalized-fields' ) },
	{ value: 'rule', label: __( 'Named by a rule', 'normalized-fields' ) },
];

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 20,
	sort: { field: 'title', direction: 'asc' },
	titleField: 'title',
	fields: [ 'slug', 'parent_label', 'capability', 'source', 'status' ],
	layout: {},
};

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

function Badge( { tone, children } ) {
	return (
		<span className={ `nf-badge nf-badge--${ tone }` }>{ children }</span>
	);
}

function IconPicker( { value, onChange } ) {
	return (
		<fieldset className="nf-icon-picker">
			<legend>{ __( 'Menu icon', 'normalized-fields' ) }</legend>
			<div className="nf-icon-picker__grid">
				{ ICONS.map( ( icon ) => (
					<button
						key={ icon }
						type="button"
						className={ `nf-icon-picker__item${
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

function PageForm( { page, pages, parents, capabilities, onClose, onSaved } ) {
	const editing = Boolean( page );
	const [ form, setForm ] = useState( () =>
		editing ? formFromPage( page ) : emptyForm()
	);
	const [ slugTouched, setSlugTouched ] = useState( editing );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ serverError, setServerError ] = useState( '' );
	const formRef = useRef( null );
	const set = ( name, value ) =>
		setForm( ( f ) => ( { ...f, [ name ]: value } ) );
	const slugShown = slugTouched ? form.slug : slugFromTitle( form.title );
	// Rules of collections held in the database follow a new slug by themselves.
	const fixedRules = page?.fixed_rules ?? [];
	const slugChanged = editing && form.slug !== '' && form.slug !== page.slug;

	useEffect( () => {
		if ( Object.keys( errors ).length ) {
			formRef.current?.querySelector( '[aria-invalid="true"]' )?.focus();
		}
	}, [ errors ] );

	const parentOptions = [
		{ label: __( 'Top level menu', 'normalized-fields' ), value: '' },
		...parentChoices( parents, page?.slug ?? '', page?.parent ?? '' ).map(
			( p ) => ( {
				label:
					p.kind === 'nf'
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
		const found = validateForm( form, {
			slug: page?.slug ?? '',
			pages: pages ?? [],
		} );
		setErrors( found );
		if ( Object.keys( found ).length ) {
			return;
		}
		setBusy( true );
		setServerError( '' );
		try {
			const body = payloadFromForm( form );
			if ( ! editing && slugTouched && form.slug === '' ) {
				delete body.slug;
			}
			const saved = await apiFetch( {
				path: editing ? `${ BASE }/${ page.slug }` : BASE,
				method: editing ? 'PUT' : 'POST',
				data: body,
			} );
			onSaved( saved, editing );
		} catch ( e ) {
			setBusy( false );
			setServerError(
				e?.message ||
					__( 'The page could not be saved.', 'normalized-fields' )
			);
		}
	};

	const help = ( name, text ) =>
		errors[ name ] ? (
			<span className="nf-options-form__error">
				{ ERROR_TEXT[ errors[ name ] ] }
			</span>
		) : (
			text
		);

	return (
		<Modal
			title={
				editing
					? __( 'Edit options page', 'normalized-fields' )
					: __( 'Add options page', 'normalized-fields' )
			}
			onRequestClose={ onClose }
			size="large"
		>
			<form
				ref={ formRef }
				className="nf-options-form"
				onSubmit={ submit }
				noValidate
			>
				{ serverError && (
					<Notice status="error" isDismissible={ false }>
						{ serverError }
					</Notice>
				) }
				<div className="nf-settings__grid">
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Page title', 'normalized-fields' ) }
						value={ form.title }
						onChange={ ( v ) => set( 'title', v ) }
						required
						aria-invalid={ Boolean( errors.title ) }
						help={ help( 'title', '' ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Menu title', 'normalized-fields' ) }
						value={ form.menu_title }
						onChange={ ( v ) => set( 'menu_title', v ) }
						help={ __(
							'Shown in the admin menu. Leave empty to use the page title.',
							'normalized-fields'
						) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Menu slug', 'normalized-fields' ) }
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
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Parent', 'normalized-fields' ) }
						value={ form.parent }
						options={ parentOptions }
						onChange={ ( v ) => set( 'parent', v ) }
						aria-invalid={ Boolean( errors.parent ) }
						help={ help( 'parent', '' ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Capability', 'normalized-fields' ) }
						value={ form.capability }
						options={ capabilityOptions }
						onChange={ ( v ) => set( 'capability', v ) }
						help={ __(
							'Who can open the page and save its values.',
							'normalized-fields'
						) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Menu position', 'normalized-fields' ) }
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
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Update button', 'normalized-fields' ) }
						value={ form.update_button }
						placeholder={ __(
							'Save changes',
							'normalized-fields'
						) }
						onChange={ ( v ) => set( 'update_button', v ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Saved message', 'normalized-fields' ) }
						value={ form.updated_message }
						placeholder={ __(
							'Changes saved.',
							'normalized-fields'
						) }
						onChange={ ( v ) => set( 'updated_message', v ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Value location', 'normalized-fields' ) }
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
				{ slugChanged && fixedRules.length > 0 && (
					<Notice
						className="nf-options-form__note"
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
				<div className="nf-confirm__actions">
					<Button
						variant="tertiary"
						onClick={ onClose }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Cancel', 'normalized-fields' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ editing
							? __( 'Save page', 'normalized-fields' )
							: __( 'Add page', 'normalized-fields' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

function DeleteModal( { items, closeModal, onDeleted } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const item = items[ 0 ];
	const remove = async () => {
		setBusy( true );
		try {
			await apiFetch( {
				path: `${ BASE }/${ item.slug }`,
				method: 'DELETE',
			} );
			closeModal();
			onDeleted( item );
		} catch ( e ) {
			setBusy( false );
			setError(
				e?.message ||
					__( 'The page could not be deleted.', 'normalized-fields' )
			);
		}
	};
	return (
		<div className="nf-confirm">
			<p className="nf-confirm__text">
				{ sprintf(
					/* translators: %s: options page title. */
					__(
						'Delete “%s”? Values already saved stay in the database.',
						'normalized-fields'
					),
					item.title
				) }
			</p>
			{ item.collections.length > 0 && (
				<p className="nf-confirm__text">
					{ sprintf(
						/* translators: %s: collection titles. */
						__(
							'The menu entry stays, with default settings, until you change the location rules of: %s.',
							'normalized-fields'
						),
						names( item.collections )
					) }
				</p>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="nf-confirm__actions">
				<Button
					variant="tertiary"
					onClick={ closeModal }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Cancel', 'normalized-fields' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					onClick={ remove }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Delete', 'normalized-fields' ) }
				</Button>
			</div>
		</div>
	);
}

export default function OptionsPagesScreen() {
	const [ state, setState ] = useState( {
		status: 'loading',
		items: [],
		parents: [],
	} );
	const [ view, setView ] = useState( DEFAULT_VIEW );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ form, setForm ] = useState( null );

	useEffect( () => {
		let live = true;
		apiFetch( { path: BASE } )
			.then( ( res ) => {
				if ( live ) {
					const parents = withAdminMenus(
						res.parents,
						window.nfAdmin?.adminMenus
					);
					if ( window.nfAdmin?.site ) {
						// The collection builder offers the pages as they are now.
						window.nfAdmin.site.optionsPages = res.rule_choices;
					}
					setState( {
						status: 'ready',
						parents,
						capabilities: res.capabilities,
						items: res.pages.map( ( p ) => ( {
							...p,
							status: p.active ? 'active' : 'inactive',
							parent_label: parentLabel( p.parent, parents ),
						} ) ),
					} );
				}
			} )
			.catch( () => {
				if ( live ) {
					setState( { status: 'error', items: [], parents: [] } );
				}
			} );
		return () => {
			live = false;
		};
	}, [ attempt ] );

	const reload = () => setAttempt( ( a ) => a + 1 );
	const call = async ( item, action, message ) => {
		try {
			await apiFetch( {
				path: `${ BASE }/${ item.slug }/${ action }`,
				method: 'POST',
			} );
			notify( 'success', message );
			reload();
		} catch ( e ) {
			notify(
				'error',
				e?.message ||
					__( 'The page could not be changed.', 'normalized-fields' )
			);
		}
	};

	// A page only a location rule names becomes a stored page with the title and slug it already has.
	const adopt = async ( item ) => {
		try {
			await apiFetch( {
				path: BASE,
				method: 'POST',
				data: { title: item.title, slug: item.slug },
			} );
			notify(
				'success',
				__( 'Added as an options page.', 'normalized-fields' )
			);
			reload();
		} catch ( e ) {
			notify(
				'error',
				e?.message ||
					__( 'The page could not be added.', 'normalized-fields' )
			);
		}
	};

	const stored = ( item ) => ! item.read_only;
	const actions = useMemo(
		() => [
			{
				id: 'open',
				label: __( 'Open', 'normalized-fields' ),
				icon: external,
				isPrimary: true,
				isEligible: ( item ) => item.url !== '',
				callback: ( items ) => window.location.assign( items[ 0 ].url ),
			},
			{
				id: 'edit',
				label: __( 'Edit', 'normalized-fields' ),
				icon: pencil,
				isPrimary: true,
				isEligible: stored,
				callback: ( items ) => setForm( { page: items[ 0 ] } ),
			},
			{
				id: 'adopt',
				label: __( 'Add as page', 'normalized-fields' ),
				icon: plus,
				isPrimary: true,
				isEligible: ( item ) => item.source === 'rule',
				callback: ( items ) => adopt( items[ 0 ] ),
			},
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'normalized-fields' ),
				icon: copy,
				isEligible: ( item ) => item.source !== 'rule',
				callback: ( items ) =>
					call(
						items[ 0 ],
						'duplicate',
						__(
							'Duplicated, inactive until you turn it on.',
							'normalized-fields'
						)
					),
			},
			{
				id: 'deactivate',
				label: __( 'Deactivate', 'normalized-fields' ),
				icon: unseen,
				isEligible: ( item ) => stored( item ) && item.active,
				callback: ( items ) =>
					call(
						items[ 0 ],
						'deactivate',
						__( 'Page deactivated.', 'normalized-fields' )
					),
			},
			{
				id: 'activate',
				label: __( 'Activate', 'normalized-fields' ),
				icon: seen,
				isEligible: ( item ) => stored( item ) && ! item.active,
				callback: ( items ) =>
					call(
						items[ 0 ],
						'activate',
						__( 'Page activated.', 'normalized-fields' )
					),
			},
			{
				id: 'delete',
				label: __( 'Delete', 'normalized-fields' ),
				icon: trash,
				isDestructive: true,
				isEligible: stored,
				modalHeader: __( 'Delete options page', 'normalized-fields' ),
				RenderModal: ( { items, closeModal } ) => (
					<DeleteModal
						items={ items }
						closeModal={ closeModal }
						onDeleted={ ( item ) => {
							notify(
								'success',
								sprintf(
									/* translators: %s: options page title. */
									__( 'Deleted “%s”.', 'normalized-fields' ),
									item.title
								)
							);
							reload();
						} }
					/>
				),
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);

	const fields = useMemo(
		() => [
			{
				id: 'title',
				type: 'text',
				label: __( 'Title', 'normalized-fields' ),
				enableHiding: false,
				enableGlobalSearch: true,
				render: ( { item } ) =>
					item.read_only ? (
						<span className="nf-collection-title">
							{ item.title }
						</span>
					) : (
						<button
							type="button"
							className="nf-link-button nf-collection-title"
							onClick={ () => setForm( { page: item } ) }
						>
							{ item.title }
						</button>
					),
			},
			{
				id: 'slug',
				type: 'text',
				label: __( 'Menu slug', 'normalized-fields' ),
				enableGlobalSearch: true,
				enableSorting: false,
				render: ( { item } ) => (
					<code className="nf-collection-key">{ item.slug }</code>
				),
			},
			{
				id: 'parent_label',
				type: 'text',
				label: __( 'Parent', 'normalized-fields' ),
				render: ( { item } ) =>
					item.parent_label || (
						<span className="nf-muted">
							{ __( 'Top level', 'normalized-fields' ) }
						</span>
					),
			},
			{
				id: 'capability',
				type: 'text',
				label: __( 'Capability', 'normalized-fields' ),
			},
			{
				id: 'source',
				type: 'text',
				label: __( 'Defined in', 'normalized-fields' ),
				elements: SOURCES,
				filterBy: { operators: [ 'isAny' ] },
				render: ( { item } ) => (
					<Badge tone="neutral">
						{
							(
								SOURCES.find(
									( o ) => o.value === item.source
								) ?? SOURCES[ 0 ]
							).label
						}
					</Badge>
				),
			},
			{
				id: 'status',
				type: 'text',
				label: __( 'Status', 'normalized-fields' ),
				elements: STATUSES,
				filterBy: { operators: [ 'isAny' ] },
				render: ( { item } ) => (
					<Badge
						tone={ item.status === 'active' ? 'success' : 'muted' }
					>
						{ item.status === 'active'
							? STATUSES[ 0 ].label
							: STATUSES[ 1 ].label }
					</Badge>
				),
			},
		],
		[]
	);

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( state.items, view, fields ),
		[ state.items, view, fields ]
	);

	if ( state.status === 'error' ) {
		return (
			<section className="nf-admin__panel">
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Try again', 'normalized-fields' ),
							onClick: reload,
						},
					] }
				>
					{ __(
						'The options pages could not be loaded.',
						'normalized-fields'
					) }
				</Notice>
			</section>
		);
	}

	return (
		<section className="nf-admin__panel">
			<div className="nf-list-bar">
				<Button
					variant="primary"
					onClick={ () => setForm( { page: null } ) }
				>
					{ __( 'Add options page', 'normalized-fields' ) }
				</Button>
			</div>
			<div className="nf-card">
				<DataViews
					data={ data }
					fields={ fields }
					actions={ actions }
					view={ view }
					onChangeView={ setView }
					defaultLayouts={ { table: {} } }
					paginationInfo={ paginationInfo }
					getItemId={ ( item ) => item.slug }
					isLoading={ state.status === 'loading' }
					searchLabel={ __(
						'Search options pages',
						'normalized-fields'
					) }
					empty={
						<div className="nf-empty">
							<p className="nf-empty__title">
								{ __(
									'No options pages yet',
									'normalized-fields'
								) }
							</p>
							<p className="nf-empty__text">
								{ __(
									'Add a page to keep site-wide values, then show a collection on it with an options page rule.',
									'normalized-fields'
								) }
							</p>
						</div>
					}
				/>
			</div>
			{ form && (
				<PageForm
					page={ form.page }
					pages={ state.items }
					parents={ state.parents }
					capabilities={ state.capabilities }
					onClose={ () => setForm( null ) }
					onSaved={ ( saved, editing ) => {
						setForm( null );
						notify(
							'success',
							editing
								? sprintf(
										/* translators: %s: options page title. */
										__(
											'Saved “%s”.',
											'normalized-fields'
										),
										saved.title
									)
								: sprintf(
										/* translators: %s: options page title. */
										__(
											'Added “%s”.',
											'normalized-fields'
										),
										saved.title
									)
						);
						reload();
					} }
				/>
			) }
		</section>
	);
}
