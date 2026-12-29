import { useEffect, useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { __, sprintf } from '@wordpress/i18n';
import { copy, pencil, plus, trash } from '@wordpress/icons';
import { notify } from '../toasts/store';
import { LockedNotice, definitionsLocked } from '../definitions/lock';
import { BASE, loadPages } from './loadPages';
import { NEW_PAGE } from './optionsPageHelpers';
import ListTitle from '../ListTitle';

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
	descriptionField: 'slug',
	fields: [ 'parent_label', 'capability', 'source', 'status' ],
	layout: { density: 'balanced' },
};

const DEFAULT_LAYOUTS = {
	table: { layout: DEFAULT_VIEW.layout },
	list: { fields: [ 'parent_label', 'status' ] },
};

// Narrow screens start in the list layout, as the collections do; the table needs room for its columns.
const initialView = () =>
	window.matchMedia?.( '(max-width: 1024px)' ).matches
		? { ...DEFAULT_VIEW, ...DEFAULT_LAYOUTS.list, type: 'list', layout: {} }
		: DEFAULT_VIEW;

function Badge( { tone, children } ) {
	return (
		<span className={ `nfields-badge nfields-badge--${ tone }` }>
			{ children }
		</span>
	);
}

function names( titles ) {
	return titles.map( ( t ) => `“${ t }”` ).join( ', ' );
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
		<div className="nfields-confirm">
			<p className="nfields-confirm__text">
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
				<p className="nfields-confirm__text">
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

function TitleLink( { item, onOpen } ) {
	if ( item.read_only ) {
		return <span className="nfields-collection-title">{ item.title }</span>;
	}
	return (
		<a
			className="nfields-collection-title"
			href={ `?page=nfields&tab=options-pages&options_page=${ encodeURIComponent(
				item.slug
			) }` }
			onClick={ ( event ) => {
				if (
					event.button === 0 &&
					! ( event.metaKey || event.ctrlKey || event.shiftKey )
				) {
					event.preventDefault();
					onOpen( item.slug );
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

export default function OptionsPagesScreen( { onOpen } ) {
	const locked = definitionsLocked();
	const [ state, setState ] = useState( { status: 'loading', items: [] } );
	const [ view, setView ] = useState( initialView );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let live = true;
		loadPages()
			.then( ( { items } ) => {
				if ( live ) {
					setState( { status: 'ready', items } );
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
				id: 'edit',
				label: __( 'Edit', 'normalized-fields' ),
				icon: pencil,
				isPrimary: true,
				isEligible: stored,
				callback: ( items ) => onOpen( items[ 0 ].slug ),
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
				isPrimary: true,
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
				id: 'delete',
				label: __( 'Delete', 'normalized-fields' ),
				icon: trash,
				isDestructive: true,
				isPrimary: true,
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
		[ onOpen ]
	);

	const fields = useMemo(
		() => [
			{
				id: 'title',
				type: 'text',
				label: __( 'Title', 'normalized-fields' ),
				enableHiding: false,
				enableGlobalSearch: true,
				render: ( { item } ) => (
					<TitleCell item={ item } onOpen={ onOpen } />
				),
			},
			{
				id: 'slug',
				type: 'text',
				label: __( 'Menu slug', 'normalized-fields' ),
				enableGlobalSearch: true,
				enableSorting: false,
				render: ( { item } ) => (
					<code className="nfields-collection-key">
						{ item.slug }
					</code>
				),
			},
			{
				id: 'parent_label',
				type: 'text',
				label: __( 'Parent', 'normalized-fields' ),
				render: ( { item } ) =>
					item.parent_label || (
						<span className="nfields-muted">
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
							SOURCES.find( ( s ) => s.value === item.source )
								?.label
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
		[ onOpen ]
	);

	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( state.items, view, fields ),
		[ state.items, view, fields ]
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

	const start = initialView();
	const modified = JSON.stringify( view ) !== JSON.stringify( start );

	return (
		<section className="nfields-admin__panel">
			<div className="nfields-list-bar">
				{ locked ? (
					<LockedNotice />
				) : (
					<>
						<Button
							variant="primary"
							onClick={ () => onOpen( NEW_PAGE ) }
						>
							{ __( 'Add options page', 'normalized-fields' ) }
						</Button>
					</>
				) }
			</div>
			<div className="nfields-card">
				<DataViews
					data={ data }
					fields={ fields }
					actions={
						locked
							? actions.filter( ( a ) => a.id === 'edit' )
							: actions
					}
					view={ view }
					onChangeView={ setView }
					defaultLayouts={ DEFAULT_LAYOUTS }
					paginationInfo={ paginationInfo }
					getItemId={ ( item ) => item.slug }
					isLoading={ state.status === 'loading' }
					searchLabel={ __(
						'Search options pages',
						'normalized-fields'
					) }
					onReset={ modified ? () => setView( start ) : false }
					empty={
						state.items.length > 0 ? (
							<div className="nfields-empty">
								<p className="nfields-empty__title">
									{ __(
										'No options pages match',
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
						) : (
							<div className="nfields-empty">
								<p className="nfields-empty__title">
									{ __(
										'No options pages yet',
										'normalized-fields'
									) }
								</p>
								<p className="nfields-empty__text">
									{ __(
										'Add a page to keep site-wide values, then show a collection on it with an options page rule.',
										'normalized-fields'
									) }
								</p>
							</div>
						)
					}
				/>
			</div>
		</section>
	);
}
