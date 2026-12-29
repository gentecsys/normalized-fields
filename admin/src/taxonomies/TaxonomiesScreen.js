import { useEffect, useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	TextControl,
} from '@wordpress/components';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copy, pencil, trash, unseen } from '@wordpress/icons';
import { notify } from '../toasts/store';
import { LockedNotice, definitionsLocked } from '../definitions/lock';
import { pluralFromSingular } from '../posttypes/postTypeHelpers';
import {
	MAX_KEY,
	errorText,
	keyFromLabel,
	listItems,
	runtimeState,
	toggleType,
} from './taxonomyHelpers';
import ListTitle from '../ListTitle';

const BASE = '/nfields/v1/admin/taxonomies';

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
	fields: [ 'source', 'types', 'state', 'status', 'total' ],
	layout: { density: 'balanced' },
};

const DEFAULT_LAYOUTS = {
	table: { layout: DEFAULT_VIEW.layout },
	list: { fields: [ 'state', 'status' ] },
};

// Narrow screens start in the list layout, as the other lists do.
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

function termCount( n ) {
	return sprintf(
		/* translators: %d: number of terms. */
		_n( '%d term', '%d terms', n, 'normalized-fields' ),
		n
	);
}

// The post types a taxonomy attaches to, as a checklist; shared by the add form.
export function TypeChoices( { choices, value, onChange, invalid } ) {
	return (
		<fieldset
			className="nfields-post-type-supports"
			aria-invalid={ invalid ? 'true' : undefined }
		>
			<legend>{ __( 'Post types', 'normalized-fields' ) }</legend>
			{ choices.map( ( c ) => (
				<CheckboxControl
					key={ c.key }
					__nextHasNoMarginBottom
					label={ c.label }
					checked={ value.includes( c.key ) }
					onChange={ ( on ) =>
						onChange( toggleType( value, c.key, on ) )
					}
				/>
			) ) }
		</fieldset>
	);
}

function AddModal( { onClose, onCreated, choices } ) {
	const [ singular, setSingular ] = useState( '' );
	const [ plural, setPlural ] = useState( '' );
	const [ key, setKey ] = useState( '' );
	const [ types, setTypes ] = useState( [ 'post' ] );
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
			await apiFetch( {
				path: BASE,
				method: 'POST',
				data: { key, singular, plural, object_types: types },
			} );
			onCreated( plural || singular );
		} catch ( e ) {
			setBusy( false );
			setError(
				errorText(
					e,
					__(
						'The taxonomy could not be added.',
						'normalized-fields'
					)
				)
			);
		}
	};

	return (
		<Modal
			title={ __( 'Add taxonomy', 'normalized-fields' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<form onSubmit={ submit } className="nfields-post-type-form">
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Singular label', 'normalized-fields' ) }
					help={ __( 'For example: Genre.', 'normalized-fields' ) }
					value={ singular }
					onChange={ changeSingular }
					required
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Plural label', 'normalized-fields' ) }
					help={ __( 'For example: Genres.', 'normalized-fields' ) }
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
						'Lower case letters, digits, dashes and underscores, up to 32 characters. It is the name terms are stored under.',
						'normalized-fields'
					) }
					value={ key }
					onChange={ ( value ) => {
						setKey( value );
						setTouched( ( t ) => ( { ...t, key: true } ) );
					} }
					required
					maxLength={ MAX_KEY }
				/>
				<TypeChoices
					choices={ choices }
					value={ types }
					onChange={ setTypes }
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
						disabled={
							busy ||
							! key ||
							! singular ||
							! plural ||
							! types.length
						}
						accessibleWhenDisabled
					>
						{ __( 'Add taxonomy', 'normalized-fields' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

function DeleteModal( { items, closeModal, onDeleted } ) {
	const item = items[ 0 ];
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const remove = async () => {
		setBusy( true );
		try {
			const res = await apiFetch( {
				path: `${ BASE }/${ item.key }`,
				method: 'DELETE',
			} );
			closeModal();
			onDeleted( item, res );
		} catch ( e ) {
			setBusy( false );
			setError(
				errorText(
					e,
					__(
						'The taxonomy could not be deleted.',
						'normalized-fields'
					)
				)
			);
		}
	};

	return (
		<div className="nfields-confirm">
			<p className="nfields-confirm__text">
				{ sprintf(
					/* translators: 1: taxonomy label, 2: term count. */
					__(
						'Delete “%1$s”? It has %2$s. Deleting the taxonomy never deletes its terms; they stay in the database.',
						'normalized-fields'
					),
					item.plural,
					termCount( item.total )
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
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ remove }
				>
					{ __( 'Delete taxonomy', 'normalized-fields' ) }
				</Button>
			</div>
		</div>
	);
}

function TitleLink( { item, onOpen } ) {
	if ( item.source === 'code' ) {
		return (
			<span className="nfields-collection-title">{ item.plural }</span>
		);
	}
	return (
		<a
			className="nfields-collection-title"
			href={ `?page=nfields&tab=taxonomies&nfields_taxonomy=${ encodeURIComponent(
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

export default function TaxonomiesScreen( { onOpen } ) {
	const locked = definitionsLocked();
	const [ state, setState ] = useState( {
		status: 'loading',
		items: [],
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
						choices: res.object_choices || [],
					} );
				}
			} )
			.catch( () => {
				if ( live ) {
					setState( { status: 'error', items: [], choices: [] } );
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
				__( 'The taxonomy could not be changed.', 'normalized-fields' )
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
				modalHeader: __( 'Delete taxonomy', 'normalized-fields' ),
				RenderModal: ( { items, closeModal } ) => (
					<DeleteModal
						items={ items }
						closeModal={ closeModal }
						onDeleted={ ( item ) => {
							notify(
								'success',
								sprintf(
									/* translators: %s: taxonomy label. */
									__( 'Deleted “%s”.', 'normalized-fields' ),
									item.plural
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

	const typeLabel = ( key ) =>
		state.choices.find( ( c ) => c.key === key )?.label || key;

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
				id: 'types',
				type: 'text',
				label: __( 'Post types', 'normalized-fields' ),
				enableSorting: false,
				getValue: ( { item } ) =>
					( item.object_types || [] ).map( typeLabel ).join( ', ' ),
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
					return (
						<Badge
							tone={
								value === 'nfields' || value === 'code-only'
									? 'success'
									: 'warning'
							}
						>
							{ STATES.find( ( s ) => s.value === value )?.label }
						</Badge>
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
				label: __( 'Terms', 'normalized-fields' ),
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ onOpen, state.choices ]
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
						'The taxonomies could not be loaded.',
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
							{ __( 'Add taxonomy', 'normalized-fields' ) }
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
						'Search taxonomies',
						'normalized-fields'
					) }
					onReset={ modified ? () => setView( start ) : false }
					empty={
						state.items.length > 0 ? (
							<div className="nfields-empty">
								<p className="nfields-empty__title">
									{ __(
										'No taxonomies match',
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
										'No taxonomies yet',
										'normalized-fields'
									) }
								</p>
								<p className="nfields-empty__text">
									{ __(
										'Add a taxonomy to group posts, such as genres or topics.',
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
					choices={ state.choices }
					onCreated={ ( label ) => {
						setAdding( false );
						notify(
							'success',
							sprintf(
								/* translators: %s: taxonomy label. */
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
