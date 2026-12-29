import { useEffect, useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copy, pencil, trash, unseen } from '@wordpress/icons';
import { notify } from '../toasts/store';
import { LockedNotice, definitionsLocked } from '../definitions/lock';
import CollectionLink from './CollectionLink';
import {
	errorText,
	linkPayload,
	keyFromLabel,
	listItems,
	pluralFromSingular,
	runtimeState,
} from './postTypeHelpers';
import ListTitle from '../ListTitle';

const BASE = '/nfields/v1/admin/post-types';

const STATUSES = [
	{ value: 'active', label: __( 'Active', 'normalized-fields' ) },
	{ value: 'inactive', label: __( 'Inactive', 'normalized-fields' ) },
];

const SOURCES = [
	{ value: 'nfields', label: __( 'Normalized Fields', 'normalized-fields' ) },
	{ value: 'code', label: __( 'Registered in code', 'normalized-fields' ) },
];

const STATES = [
	{ value: 'nfields', label: __( 'Registered by NF', 'normalized-fields' ) },
	{ value: 'code', label: __( 'Overridden by code', 'normalized-fields' ) },
	{
		value: 'code-only',
		label: __( 'Registered in code', 'normalized-fields' ),
	},
	{ value: 'none', label: __( 'Not registered', 'normalized-fields' ) },
];

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 20,
	sort: { field: 'plural', direction: 'asc' },
	titleField: 'plural',
	descriptionField: 'key',
	fields: [ 'source', 'state', 'status', 'total' ],
	layout: { density: 'balanced' },
};

const DEFAULT_LAYOUTS = {
	table: { layout: DEFAULT_VIEW.layout },
	list: { fields: [ 'state', 'status' ] },
};

// Narrow screens start in the list layout, as the collections do.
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

function postCount( n ) {
	return sprintf(
		/* translators: %d: number of posts. */
		_n( '%d post', '%d posts', n, 'normalized-fields' ),
		n
	);
}

function AddModal( { onClose, onCreated, templates, choices } ) {
	const [ link, setLink ] = useState( { action: 'none' } );
	const [ singular, setSingular ] = useState( '' );
	const [ plural, setPlural ] = useState( '' );
	const [ key, setKey ] = useState( '' );
	const [ touched, setTouched ] = useState( { plural: false, key: false } );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const changeSingular = ( value ) => {
		setSingular( value );
		if ( ! touched.plural ) {
			setPlural( pluralFromSingular( value ) );
		}
		if ( ! touched.key ) {
			setKey( keyFromLabel( value ) );
		}
	};

	const submit = async ( event ) => {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		try {
			const res = await apiFetch( {
				path: BASE,
				method: 'POST',
				data: {
					key,
					singular,
					plural,
					...( linkPayload( link )
						? { collection: linkPayload( link ) }
						: {} ),
				},
			} );
			onCreated( plural || singular, res?.collection_error || '' );
		} catch ( e ) {
			setBusy( false );
			setError(
				errorText(
					e,
					__(
						'The post type could not be added.',
						'normalized-fields'
					)
				)
			);
		}
	};

	return (
		<Modal
			title={ __( 'Add post type', 'normalized-fields' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<form onSubmit={ submit } className="nfields-post-type-form">
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Singular label', 'normalized-fields' ) }
					help={ __( 'For example: Event.', 'normalized-fields' ) }
					value={ singular }
					onChange={ changeSingular }
					required
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Plural label', 'normalized-fields' ) }
					help={ __( 'For example: Events.', 'normalized-fields' ) }
					value={ plural }
					onChange={ ( value ) => {
						setPlural( value );
						setTouched( ( t ) => ( { ...t, plural: true } ) );
					} }
					required
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Key', 'normalized-fields' ) }
					help={ __(
						'Lower case letters, digits, dashes and underscores, up to 20 characters. It is the name posts are stored under; changing it later moves the posts.',
						'normalized-fields'
					) }
					value={ key }
					onChange={ ( value ) => {
						setKey( value );
						setTouched( ( t ) => ( { ...t, key: true } ) );
					} }
					required
					maxLength={ 20 }
				/>
				<CollectionLink
					value={ link }
					onChange={ setLink }
					templates={ templates }
					choices={ choices }
				/>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<div className="nfields-confirm__actions">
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
						disabled={ busy || ! key || ! singular || ! plural }
						accessibleWhenDisabled
					>
						{ __( 'Add post type', 'normalized-fields' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

function DeleteModal( { items, closeModal, onDeleted, moveTo } ) {
	const item = items[ 0 ];
	const [ choice, setChoice ] = useState( 'keep' );
	const choices = moveTo.filter( ( t ) => t.key !== item.key );
	const [ target, setTarget ] = useState( choices[ 0 ]?.key || '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const remove = async () => {
		setBusy( true );
		try {
			const query = new URLSearchParams( { posts: choice } );
			if ( choice === 'move' ) {
				query.set( 'move_to', target );
			}
			const res = await apiFetch( {
				path: `${ BASE }/${ item.key }?${ query.toString() }`,
				method: 'DELETE',
			} );
			closeModal();
			onDeleted( item, choice, res );
		} catch ( e ) {
			setBusy( false );
			setError(
				errorText(
					e,
					__(
						'The post type could not be deleted.',
						'normalized-fields'
					)
				)
			);
		}
	};

	const options = [
		{
			value: 'keep',
			label: __( 'Keep the posts in the database', 'normalized-fields' ),
		},
		{
			value: 'move',
			label: __( 'Move the posts to another type', 'normalized-fields' ),
		},
		{
			value: 'trash',
			label: __( 'Move the posts to the trash', 'normalized-fields' ),
		},
	];

	return (
		<div className="nfields-confirm">
			<p className="nfields-confirm__text">
				{ sprintf(
					/* translators: 1: post type label, 2: post count. */
					__(
						'Delete “%1$s”? It has %2$s. Deleting the type never deletes posts by itself.',
						'normalized-fields'
					),
					item.plural,
					postCount( item.total )
				) }
			</p>
			{ item.total > 0 && (
				<RadioControl
					label={ __(
						'What happens to its posts',
						'normalized-fields'
					) }
					selected={ choice }
					options={ options }
					onChange={ setChoice }
				/>
			) }
			{ item.total > 0 && choice === 'move' && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Move to', 'normalized-fields' ) }
					value={ target }
					options={ choices.map( ( t ) => ( {
						value: t.key,
						label: t.label,
					} ) ) }
					onChange={ setTarget }
				/>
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
					disabled={
						busy ||
						( item.total > 0 && choice === 'move' && ! target )
					}
					accessibleWhenDisabled
				>
					{ __( 'Delete', 'normalized-fields' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * The type's label: a link to its editor for types stored in NF, plain text for types registered in code.
 *
 * @param {Object}                props        Props.
 * @param {Object}                props.item   List item.
 * @param {(key: string) => void} props.onOpen Opens the editor for a key.
 * @return {Element} Title.
 */
function TitleLink( { item, onOpen } ) {
	if ( item.source === 'code' ) {
		return (
			<span className="nfields-collection-title">{ item.plural }</span>
		);
	}
	return (
		<a
			className="nfields-collection-title"
			href={ `?page=nfields&tab=post-types&nfields_post_type=${ encodeURIComponent(
				item.key
			) }` }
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
			{ item.plural }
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

export default function PostTypesScreen( { onOpen } ) {
	const locked = definitionsLocked();
	const [ state, setState ] = useState( {
		status: 'loading',
		items: [],
		moveTo: [],
		templates: [],
		choices: [],
	} );
	const [ view, setView ] = useState( initialView );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ adding, setAdding ] = useState( false );

	useEffect( () => {
		let live = true;
		apiFetch( { path: BASE } )
			.then( ( res ) => {
				if ( live ) {
					setState( {
						status: 'ready',
						items: listItems( res ),
						moveTo: res.move_to || [],
						templates: res.templates || [],
						choices: res.collection_choices || [],
					} );
				}
			} )
			.catch( () => {
				if ( live ) {
					setState( {
						status: 'error',
						items: [],
						moveTo: [],
						templates: [],
						choices: [],
					} );
				}
			} );
		return () => {
			live = false;
		};
	}, [ attempt ] );

	const reload = () => setAttempt( ( a ) => a + 1 );
	const fail = ( e ) =>
		notify(
			'error',
			errorText(
				e,
				__( 'The post type could not be changed.', 'normalized-fields' )
			)
		);

	const toggle = async ( item ) => {
		try {
			await apiFetch( {
				path: `${ BASE }/${ item.key }`,
				method: 'PATCH',
				data: { active: ! item.active },
			} );
			notify(
				'success',
				item.active
					? __( 'Deactivated.', 'normalized-fields' )
					: __( 'Activated.', 'normalized-fields' )
			);
			reload();
		} catch ( e ) {
			fail( e );
		}
	};

	const duplicate = async ( item ) => {
		try {
			await apiFetch( {
				path: `${ BASE }/${ item.key }/duplicate`,
				method: 'POST',
			} );
			notify(
				'success',
				__(
					'Duplicated, inactive until you turn it on.',
					'normalized-fields'
				)
			);
			reload();
		} catch ( e ) {
			fail( e );
		}
	};

	const stored = ( item ) => item.source !== 'code';
	const actions = useMemo(
		() => [
			{
				id: 'edit',
				label: __( 'Edit', 'normalized-fields' ),
				icon: pencil,
				isPrimary: true,
				isEligible: stored,
				callback: ( items ) => onOpen( items[ 0 ].key ),
			},
			{
				id: 'toggle',
				label: ( items ) =>
					items[ 0 ]?.active
						? __( 'Deactivate', 'normalized-fields' )
						: __( 'Activate', 'normalized-fields' ),
				icon: unseen,
				isPrimary: true,
				isEligible: stored,
				callback: ( items ) => toggle( items[ 0 ] ),
			},
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'normalized-fields' ),
				icon: copy,
				isPrimary: true,
				isEligible: stored,
				callback: ( items ) => duplicate( items[ 0 ] ),
			},
			{
				id: 'delete',
				label: __( 'Delete', 'normalized-fields' ),
				icon: trash,
				isDestructive: true,
				isPrimary: true,
				isEligible: stored,
				modalHeader: __( 'Delete post type', 'normalized-fields' ),
				RenderModal: ( { items, closeModal } ) => (
					<DeleteModal
						items={ items }
						closeModal={ closeModal }
						moveTo={ state.moveTo }
						onDeleted={ ( item, choice, res ) => {
							notify(
								'success',
								sprintf(
									/* translators: %s: post type label. */
									__( 'Deleted “%s”.', 'normalized-fields' ),
									item.plural
								) +
									( choice === 'keep' || ! res?.job
										? ''
										: ' ' +
											__(
												'Its posts are being moved in the background.',
												'normalized-fields'
											) )
							);
							reload();
						} }
					/>
				),
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ state.moveTo, onOpen ]
	);

	const fields = useMemo(
		() => [
			{
				id: 'plural',
				type: 'text',
				label: __( 'Label', 'normalized-fields' ),
				enableHiding: false,
				enableGlobalSearch: true,
				render: ( { item } ) => (
					<TitleCell item={ item } onOpen={ onOpen } />
				),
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
				id: 'source',
				type: 'text',
				label: __( 'Defined in', 'normalized-fields' ),
				elements: SOURCES,
				filterBy: { operators: [ 'isAny' ] },
				render: ( { item } ) => (
					<Badge
						tone={ item.source === 'code' ? 'neutral' : 'nfields' }
					>
						{
							SOURCES.find( ( s ) => s.value === item.source )
								?.label
						}
					</Badge>
				),
			},
			{
				id: 'state',
				type: 'text',
				label: __( 'Registration', 'normalized-fields' ),
				elements: STATES,
				filterBy: { operators: [ 'isAny' ] },
				getValue: ( { item } ) => runtimeState( item ),
				render: ( { item } ) => {
					const value = runtimeState( item );
					const label = STATES.find(
						( s ) => s.value === value
					)?.label;
					const cause = item.runtime?.cause;
					return (
						<span>
							<Badge
								tone={
									value === 'nfields' || value === 'code-only'
										? 'success'
										: 'warning'
								}
							>
								{ label }
							</Badge>
							{ cause && (
								<span className="nfields-muted nfields-post-type-cause">
									{ cause }
								</span>
							) }
						</span>
					);
				},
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
			{
				id: 'total',
				type: 'integer',
				label: __( 'Posts', 'normalized-fields' ),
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
						'The post types could not be loaded.',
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
							onClick={ () => setAdding( true ) }
						>
							{ __( 'Add post type', 'normalized-fields' ) }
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
					getItemId={ ( item ) => item.key }
					isLoading={ state.status === 'loading' }
					searchLabel={ __(
						'Search post types',
						'normalized-fields'
					) }
					onReset={ modified ? () => setView( start ) : false }
					empty={
						state.items.length > 0 ? (
							<div className="nfields-empty">
								<p className="nfields-empty__title">
									{ __(
										'No post types match',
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
										'No post types yet',
										'normalized-fields'
									) }
								</p>
								<p className="nfields-empty__text">
									{ __(
										'Add a post type for content that is not a post or a page, such as events or team members.',
										'normalized-fields'
									) }
								</p>
							</div>
						)
					}
				/>
			</div>
			{ adding && (
				<AddModal
					onClose={ () => setAdding( false ) }
					templates={ state.templates }
					choices={ state.choices }
					onCreated={ ( label, linkError ) => {
						setAdding( false );
						if ( linkError ) {
							notify( 'error', linkError );
						}
						notify(
							'success',
							sprintf(
								/* translators: %s: post type label. */
								__(
									'Added “%s”. It appears in the admin menu after the next page load.',
									'normalized-fields'
								),
								label
							)
						);
						reload();
					} }
				/>
			) }
		</section>
	);
}
