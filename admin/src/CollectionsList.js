import {
	createContext,
	useContext,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { notify } from './toasts/store';
import CreateWithAi from './ai/CreateWithAi';
import { clearPendingDraft } from './ai/aiHelpers';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowRight, copy, pencil, trash } from '@wordpress/icons';
import ListTitle from './ListTitle';

const SOURCES = [
	{ value: 'database', label: __( 'Database', 'normalized-fields' ) },
	{ value: 'json', label: __( 'JSON file', 'normalized-fields' ) },
	{ value: 'php', label: __( 'PHP code', 'normalized-fields' ) },
	{ value: 'acf', label: __( 'ACF', 'normalized-fields' ) },
	{ value: 'code', label: __( 'Registered', 'normalized-fields' ) },
];

const OWNERS = [
	{ value: 'nfields', label: __( 'Normalized Fields', 'normalized-fields' ) },
	{ value: 'acf', label: __( 'ACF', 'normalized-fields' ) },
];

const STATUSES = [
	{ value: 'active', label: __( 'Active', 'normalized-fields' ) },
	{ value: 'inactive', label: __( 'Inactive', 'normalized-fields' ) },
];

const RULE_PARAMS = {
	post_type: __( 'Post type', 'normalized-fields' ),
	post: __( 'Post', 'normalized-fields' ),
	post_template: __( 'Template', 'normalized-fields' ),
	page_template: __( 'Template', 'normalized-fields' ),
	post_status: __( 'Post status', 'normalized-fields' ),
	post_format: __( 'Post format', 'normalized-fields' ),
	post_category: __( 'Category', 'normalized-fields' ),
	post_taxonomy: __( 'Term', 'normalized-fields' ),
	page: __( 'Page', 'normalized-fields' ),
	page_type: __( 'Page type', 'normalized-fields' ),
	page_parent: __( 'Parent page', 'normalized-fields' ),
	current_user: __( 'Current user', 'normalized-fields' ),
	current_user_role: __( 'Current user role', 'normalized-fields' ),
	user_form: __( 'User form', 'normalized-fields' ),
	user_role: __( 'User role', 'normalized-fields' ),
	taxonomy: __( 'Taxonomy', 'normalized-fields' ),
	attachment: __( 'Attachment', 'normalized-fields' ),
	comment: __( 'Comment', 'normalized-fields' ),
	widget: __( 'Widget', 'normalized-fields' ),
	nav_menu: __( 'Menu', 'normalized-fields' ),
	nav_menu_item: __( 'Menu item', 'normalized-fields' ),
	block: __( 'Block', 'normalized-fields' ),
	options_page: __( 'Options page', 'normalized-fields' ),
};

const labelOf = ( list, value ) =>
	list.find( ( item ) => item.value === value )?.label ?? value;

/**
 * A location rule's value as people know it: a menu's name instead of its id. Other values are shown as stored.
 *
 * @param {string} param Rule name.
 * @param {string} value Rule value.
 * @return {string} Readable value.
 */
const ruleValue = ( param, value ) => {
	if ( value === 'all' ) {
		return __( 'All', 'normalized-fields' );
	}
	return param === 'nav_menu' || param === 'nav_menu_item'
		? labelOf( window.nfieldsAdmin?.site?.menus ?? [], value )
		: value;
};

/**
 * Turn one summary such as `post_type == page && post_status != draft` into
 * readable text: `Post type: page + Post status is not draft`.
 *
 * @param {string} summary Location summary from the REST route.
 * @return {string} Readable text.
 */
const readableRule = ( summary ) =>
	summary
		.split( ' && ' )
		.map( ( rule ) => {
			const [ param, operator, ...rest ] = rule.split( ' ' );
			const value = ruleValue( param, rest.join( ' ' ) );
			const label =
				RULE_PARAMS[ param ] ?? ( param || '' ).replace( /_/g, ' ' );
			return operator === '!='
				? sprintf(
						/* translators: 1: location rule name, 2: value */
						__( '%1$s is not %2$s', 'normalized-fields' ),
						label,
						value
					)
				: sprintf(
						/* translators: 1: location rule name, 2: value */
						__( '%1$s: %2$s', 'normalized-fields' ),
						label,
						value
					);
		} )
		.join( ' + ' );

function Badge( { tone, children } ) {
	return (
		<span className={ `nfields-badge nfields-badge--${ tone }` }>
			{ children }
		</span>
	);
}

function Preview( { item } ) {
	const initials = item.title
		.split( /\s+/ )
		.filter( Boolean )
		.slice( 0, 2 )
		.map( ( word ) => word[ 0 ] )
		.join( '' )
		.toUpperCase();
	return (
		<span
			className={ `nfields-preview nfields-preview--${
				item.owner === 'acf' ? 'acf' : 'nfields'
			}` }
			aria-hidden="true"
		>
			<span className="nfields-preview__initials">{ initials }</span>
		</span>
	);
}

const OpenContext = createContext( () => {} );

function TitleLink( { item } ) {
	const onOpen = useContext( OpenContext );
	if ( item.source !== 'database' || item.owner !== 'nfields' ) {
		return <span className="nfields-collection-title">{ item.title }</span>;
	}
	return (
		<a
			className="nfields-collection-title"
			href={ `?page=nfields&collection=${ encodeURIComponent( item.key ) }` }
			onClick={ ( event ) => {
				if (
					event.button === 0 &&
					! ( event.metaKey || event.ctrlKey || event.shiftKey )
				) {
					event.preventDefault();
					onOpen( item.key );
				}
			} }
		>
			{ item.title }
		</a>
	);
}

function TitleCell( props ) {
	return (
		<ListTitle>
			<TitleLink { ...props } />
		</ListTitle>
	);
}

const FIELDS = [
	{
		id: 'preview',
		type: 'media',
		label: __( 'Preview', 'normalized-fields' ),
		enableHiding: false,
		enableSorting: false,
		filterBy: false,
		render: Preview,
	},
	{
		id: 'title',
		type: 'text',
		label: __( 'Title', 'normalized-fields' ),
		enableHiding: false,
		enableGlobalSearch: true,
		render: ( { item } ) => <TitleCell item={ item } />,
	},
	{
		id: 'key',
		type: 'text',
		label: __( 'Key', 'normalized-fields' ),
		enableGlobalSearch: true,
		enableSorting: false,
		render: ( { item } ) => (
			<code className="nfields-collection-key">{ item.key }</code>
		),
	},
	{
		id: 'field_count',
		type: 'integer',
		label: __( 'Fields', 'normalized-fields' ),
		filterBy: false,
		render: ( { item } ) =>
			sprintf(
				/* translators: %d: number of fields */
				_n(
					'%d field',
					'%d fields',
					item.field_count,
					'normalized-fields'
				),
				item.field_count
			),
	},
	{
		id: 'location',
		type: 'text',
		label: __( 'Shown on', 'normalized-fields' ),
		enableSorting: false,
		enableGlobalSearch: true,
		filterBy: false,
		getValue: ( { item } ) =>
			item.location.map( readableRule ).join( '; ' ),
		render: ( { item } ) =>
			item.location.length ? (
				<span className="nfields-chips">
					{ item.location.map( ( rule ) => (
						<span
							className="nfields-chip"
							key={ rule }
							title={ rule }
						>
							{ readableRule( rule ) }
						</span>
					) ) }
				</span>
			) : (
				<span className="nfields-muted">
					{ __( 'Nowhere yet', 'normalized-fields' ) }
				</span>
			),
	},
	{
		id: 'source',
		type: 'text',
		label: __( 'Defined in', 'normalized-fields' ),
		elements: SOURCES,
		filterBy: { operators: [ 'isAny' ] },
		render: ( { item } ) => (
			<Badge tone="neutral">{ labelOf( SOURCES, item.source ) }</Badge>
		),
	},
	{
		id: 'owner',
		type: 'text',
		label: __( 'Values held by', 'normalized-fields' ),
		elements: OWNERS,
		filterBy: { operators: [ 'isAny' ] },
		render: ( { item } ) => (
			<Badge tone={ item.owner === 'acf' ? 'acf' : 'nfields' }>
				{ labelOf( OWNERS, item.owner ) }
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
			<Badge tone={ item.status === 'active' ? 'success' : 'muted' }>
				{ labelOf( STATUSES, item.status ) }
			</Badge>
		),
	},
];

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 20,
	sort: { field: 'title', direction: 'asc' },
	titleField: 'title',
	descriptionField: 'key',
	mediaField: 'preview',
	showMedia: false,
	fields: [ 'field_count', 'location', 'source', 'owner', 'status' ],
	layout: {
		density: 'balanced',
		// Numbers sit at the end of their column by default, far from the title.
		styles: { field_count: { align: 'start' } },
	},
};

const DEFAULT_LAYOUTS = {
	table: {
		showMedia: false,
		layout: DEFAULT_VIEW.layout,
	},
	grid: {
		showMedia: true,
		fields: [ 'field_count', 'location', 'source', 'owner', 'status' ],
		layout: {
			badgeFields: [ 'owner', 'status' ],
			density: 'balanced',
			aspectRatio: '16/9',
		},
	},
	list: {
		showMedia: false,
		fields: [ 'field_count', 'owner', 'status' ],
	},
};

// Narrow screens start in the list layout; the table needs room for its columns.
const initialView = () =>
	typeof window !== 'undefined' &&
	window.matchMedia &&
	window.matchMedia( '(max-width: 1024px)' ).matches
		? { ...DEFAULT_VIEW, ...DEFAULT_LAYOUTS.list, type: 'list', layout: {} }
		: DEFAULT_VIEW;

function Stat( { value, label } ) {
	return (
		<div className="nfields-stat">
			<span className="nfields-stat__value">{ value }</span>
			<span className="nfields-stat__label">{ label }</span>
		</div>
	);
}

function Summary( { items } ) {
	const fields = items.reduce( ( sum, c ) => sum + c.field_count, 0 );
	const byAcf = items.filter( ( c ) => c.owner === 'acf' ).length;
	const inactive = items.filter( ( c ) => c.status !== 'active' ).length;
	return (
		<div className="nfields-stats">
			<Stat
				value={ items.length }
				label={
					1 === items.length
						? __( 'Collection', 'normalized-fields' )
						: __( 'Collections', 'normalized-fields' )
				}
			/>
			<Stat
				value={ fields }
				label={
					1 === fields
						? __( 'Field', 'normalized-fields' )
						: __( 'Fields', 'normalized-fields' )
				}
			/>
			<Stat
				value={ items.length - byAcf }
				label={ __(
					'Values held by Normalized Fields',
					'normalized-fields'
				) }
			/>
			{ byAcf > 0 ? (
				<Stat
					value={ byAcf }
					label={ __( 'Values held by ACF', 'normalized-fields' ) }
				/>
			) : (
				<Stat
					value={ inactive }
					label={ __( 'Inactive', 'normalized-fields' ) }
				/>
			) }
		</div>
	);
}

// Only collections stored in the database and held by NF can be edited here.
const canEdit = ( item ) =>
	Boolean( window.nfieldsAdmin?.collectionsEditable ) &&
	item.source === 'database' &&
	item.owner === 'nfields';

// Groups ACF keeps in the database, read-only while ACF is off, can be moved into NF.
const canAdopt = ( item ) =>
	Boolean( window.nfieldsAdmin?.collectionsEditable ) &&
	item.source === 'acf' &&
	item.owner === 'nfields';

function AdoptModal( { items, closeModal, onAdopted } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const item = items[ 0 ];
	const move = async () => {
		setBusy( true );
		setError( '' );
		try {
			await apiFetch( {
				path: `/nfields/v1/admin/collections/${ encodeURIComponent(
					item.key
				) }/adopt`,
				method: 'POST',
			} );
			closeModal();
			onAdopted( item );
		} catch ( e ) {
			setBusy( false );
			setError(
				e?.message ||
					__(
						'The collection could not be moved.',
						'normalized-fields'
					)
			);
		}
	};
	return (
		<div className="nfields-confirm">
			<p className="nfields-confirm__text">
				{ sprintf(
					/* translators: %s: collection title. */
					__(
						'Move “%s” to Normalized Fields? You can then edit it here. Saved values stay attached. The ACF field group goes to the trash, so ACF can restore it.',
						'normalized-fields'
					),
					item.title
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="nfields-confirm__actions">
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
					onClick={ move }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Move to NF', 'normalized-fields' ) }
				</Button>
			</div>
		</div>
	);
}

function DeleteModal( { items, closeModal, onDeleted } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const item = items[ 0 ];
	const remove = async () => {
		setBusy( true );
		setError( '' );
		try {
			await apiFetch( {
				path: `/nfields/v1/admin/collections/${ encodeURIComponent(
					item.key
				) }`,
				method: 'DELETE',
			} );
			closeModal();
			onDeleted( item );
		} catch ( e ) {
			setBusy( false );
			setError(
				e?.message ||
					__(
						'The collection could not be deleted.',
						'normalized-fields'
					)
			);
		}
	};
	return (
		<div className="nfields-confirm">
			<p className="nfields-confirm__text">
				{ sprintf(
					/* translators: %s: collection title. */
					__(
						'Delete “%s”? Its fields leave every edit screen. Values already saved stay in the database and come back if you add the fields again with the same keys.',
						'normalized-fields'
					),
					item.title
				) }
			</p>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="nfields-confirm__actions">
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

function EmptyState() {
	return (
		<div className="nfields-empty">
			<p className="nfields-empty__title">
				{ __( 'No collections yet', 'normalized-fields' ) }
			</p>
			<p className="nfields-empty__text">
				{ __(
					'Collections registered in code, JSON or ACF appear here.',
					'normalized-fields'
				) }
			</p>
		</div>
	);
}

export default function CollectionsList( { onOpen } ) {
	// A generated collection nobody opened must not show up in a later "Add collection".
	useEffect( () => clearPendingDraft(), [] );
	const [ state, setState ] = useState( { status: 'loading', items: [] } );
	const [ view, setView ] = useState( initialView );
	const [ attempt, setAttempt ] = useState( 0 );
	const actions = useMemo(
		() => [
			{
				id: 'edit',
				label: __( 'Edit', 'normalized-fields' ),
				icon: pencil,
				isPrimary: true,
				isEligible: canEdit,
				callback: ( items ) => onOpen( items[ 0 ].key ),
			},
			{
				id: 'adopt',
				label: __( 'Move to NF', 'normalized-fields' ),
				icon: arrowRight,
				isPrimary: true,
				isEligible: canAdopt,
				modalHeader: __(
					'Move to Normalized Fields',
					'normalized-fields'
				),
				RenderModal: ( { items, closeModal } ) => (
					<AdoptModal
						items={ items }
						closeModal={ closeModal }
						onAdopted={ ( item ) => {
							notify(
								'success',
								sprintf(
									/* translators: %s: collection title. */
									__(
										'“%s” now lives in Normalized Fields.',
										'normalized-fields'
									),
									item.title
								)
							);
							setAttempt( ( a ) => a + 1 );
						} }
					/>
				),
			},
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'normalized-fields' ),
				icon: copy,
				isPrimary: true,
				isEligible: canEdit,
				callback: async ( items ) => {
					try {
						const res = await apiFetch( {
							path: `/nfields/v1/admin/collections/${ encodeURIComponent(
								items[ 0 ].key
							) }/duplicate`,
							method: 'POST',
						} );
						notify(
							'success',
							sprintf(
								/* translators: %s: new collection title. */
								__(
									'Duplicated as “%s”, inactive until you turn it on.',
									'normalized-fields'
								),
								res?.collection?.title ?? res?.title ?? ''
							)
						);
						setAttempt( ( a ) => a + 1 );
					} catch ( e ) {
						notify(
							'error',
							e?.message ||
								__(
									'The collection could not be duplicated.',
									'normalized-fields'
								)
						);
					}
				},
			},
			{
				id: 'delete',
				label: __( 'Delete', 'normalized-fields' ),
				icon: trash,
				isDestructive: true,
				isPrimary: true,
				isEligible: canEdit,
				modalHeader: __( 'Delete collection', 'normalized-fields' ),
				RenderModal: ( { items, closeModal } ) => (
					<DeleteModal
						items={ items }
						closeModal={ closeModal }
						onDeleted={ ( item ) => {
							notify(
								'success',
								sprintf(
									/* translators: %s: collection title. */
									__( 'Deleted “%s”.', 'normalized-fields' ),
									item.title
								)
							);
							setState( ( s ) => ( {
								...s,
								items: s.items.filter(
									( i ) => i.key !== item.key
								),
							} ) );
						} }
					/>
				),
			},
		],
		[ onOpen ]
	);

	useEffect( () => {
		let live = true;
		setState( { status: 'loading', items: [] } );
		apiFetch( { path: '/nfields/v1/admin/collections' } )
			.then( ( res ) => {
				if ( live ) {
					setState( {
						status: 'ready',
						items: res.collections.map( ( c ) => ( {
							...c,
							status: c.active ? 'active' : 'inactive',
						} ) ),
					} );
				}
			} )
			.catch( () => {
				if ( live ) {
					setState( { status: 'error', items: [] } );
				}
			} );
		return () => {
			live = false;
		};
	}, [ attempt ] );

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( state.items, view, FIELDS ),
		[ state.items, view ]
	);

	if ( state.status === 'error' ) {
		return (
			<section className="nfields-admin__panel">
				<Notice
					status="error"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Try again', 'normalized-fields' ),
							onClick: () => setAttempt( attempt + 1 ),
						},
					] }
				>
					{ __(
						'The collections could not be loaded.',
						'normalized-fields'
					) }
				</Notice>
			</section>
		);
	}

	const editable = Boolean( window.nfieldsAdmin?.collectionsEditable );
	// The bar under the nav that says why (see App.js).
	const noteId = window.nfieldsAdmin?.bridge
		? 'nfields-notice-bridge'
		: 'nfields-notice-collections-read-only';
	const start = initialView();
	const modified = JSON.stringify( view ) !== JSON.stringify( start );

	return (
		<OpenContext.Provider value={ onOpen }>
			<section className="nfields-admin__panel">
				<div className="nfields-list-bar">
					<Button
						variant="primary"
						onClick={ () => onOpen( 'new' ) }
						disabled={ ! editable }
						accessibleWhenDisabled
						aria-describedby={ editable ? undefined : noteId }
					>
						{ __( 'Add collection', 'normalized-fields' ) }
					</Button>
				</div>
				{ editable && window.nfieldsAdmin?.ai && (
					<CreateWithAi onOpen={ onOpen } />
				) }
				{ state.status === 'ready' && state.items.length > 0 && (
					<Summary items={ state.items } />
				) }
				<div className="nfields-card">
					<DataViews
						data={ data }
						fields={ FIELDS }
						actions={ actions }
						view={ view }
						onChangeView={ setView }
						defaultLayouts={ DEFAULT_LAYOUTS }
						paginationInfo={ paginationInfo }
						getItemId={ ( item ) => item.key }
						isLoading={ state.status === 'loading' }
						searchLabel={ __(
							'Search collections',
							'normalized-fields'
						) }
						empty={
							state.items.length === 0 ? (
								<EmptyState />
							) : (
								<div className="nfields-empty">
									<p className="nfields-empty__title">
										{ __(
											'No collections match',
											'normalized-fields'
										) }
									</p>
									<Button
										variant="secondary"
										onClick={ () => setView( start ) }
									>
										{ __(
											'Clear search and filters',
											'normalized-fields'
										) }
									</Button>
								</div>
							)
						}
						onReset={ modified ? () => setView( start ) : false }
					/>
				</div>
			</section>
		</OpenContext.Provider>
	);
}
