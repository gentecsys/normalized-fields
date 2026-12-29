import { rowLimitSummary } from './builder/rowLimitSummary';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { chevronDown, chevronUp, cog, Icon, plus } from '@wordpress/icons';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	CONTAINER_TYPES,
	MAX_DEPTH,
	addField,
	duplicateField,
	indentField,
	listAt,
	moveField,
	manualNameKeys,
	nameFollowingLabel,
	outdentField,
	pathToField,
	removeField,
	updateField,
	validateTree,
} from './builder/fieldTree';
import FieldSettings from './builder/FieldSettingsPanel';
import RestCard from './builder/RestCard';
import LocationRules from './builder/LocationRules';
import PresentationCard from './builder/PresentationCard';
import { cleanConditions } from './builder/conditionalHelpers';
import { cleanLocation, toGroups } from './builder/locationHelpers';
import { settingsForType, validateSettings } from './builder/fieldSettings';
import { followRenames } from './builder/seriesSortHelpers';
import { typeFamily } from './builder/typeFamilies';
import { notify } from './toasts/store';
import RefineWithAi from './ai/RefineWithAi';
import { clearPendingDraft, peekPendingDraft, toDraft } from './ai/aiHelpers';

const TYPE_OPTIONS = [
	[ 'text', __( 'Text', 'normalized-fields' ) ],
	[ 'textarea', __( 'Text area', 'normalized-fields' ) ],
	[ 'number', __( 'Number', 'normalized-fields' ) ],
	[ 'range', __( 'Range', 'normalized-fields' ) ],
	[ 'email', __( 'Email', 'normalized-fields' ) ],
	[ 'url', __( 'URL', 'normalized-fields' ) ],
	[ 'password', __( 'Password', 'normalized-fields' ) ],
	[ 'image', __( 'Image', 'normalized-fields' ) ],
	[ 'file', __( 'File', 'normalized-fields' ) ],
	[ 'wysiwyg', __( 'Rich text', 'normalized-fields' ) ],
	[ 'oembed', __( 'oEmbed', 'normalized-fields' ) ],
	[ 'gallery', __( 'Gallery', 'normalized-fields' ) ],
	[ 'select', __( 'Select', 'normalized-fields' ) ],
	[ 'checkbox', __( 'Checkbox', 'normalized-fields' ) ],
	[ 'radio', __( 'Radio', 'normalized-fields' ) ],
	[ 'button_group', __( 'Button group', 'normalized-fields' ) ],
	[ 'true_false', __( 'True / false', 'normalized-fields' ) ],
	[ 'link', __( 'Link', 'normalized-fields' ) ],
	[ 'post_object', __( 'Post object', 'normalized-fields' ) ],
	[ 'page_link', __( 'Page link', 'normalized-fields' ) ],
	[ 'relationship', __( 'Relationship', 'normalized-fields' ) ],
	[ 'taxonomy', __( 'Taxonomy', 'normalized-fields' ) ],
	[ 'user', __( 'User', 'normalized-fields' ) ],
	[ 'google_map', __( 'Google Map', 'normalized-fields' ) ],
	[ 'date_picker', __( 'Date picker', 'normalized-fields' ) ],
	[ 'date_time_picker', __( 'Date time picker', 'normalized-fields' ) ],
	[ 'time_picker', __( 'Time picker', 'normalized-fields' ) ],
	[ 'color_picker', __( 'Colour picker', 'normalized-fields' ) ],
	[ 'message', __( 'Message', 'normalized-fields' ) ],
	[ 'group', __( 'Group', 'normalized-fields' ) ],
	[ 'repeater', __( 'Series', 'normalized-fields' ) ],
].map( ( [ value, label ] ) => ( { value, label } ) );

const PROBLEMS = {
	type: __( 'needs a type', 'normalized-fields' ),
	key: __( 'has an invalid or repeated key', 'normalized-fields' ),
	name: __( 'needs a name', 'normalized-fields' ),
	label: __( 'needs a label', 'normalized-fields' ),
	min_max: __(
		'has a minimum above its maximum (see its settings)',
		'normalized-fields'
	),
	size_min_max: __(
		'has a minimum file size above its maximum (see its settings)',
		'normalized-fields'
	),
	width_min_max: __(
		'has a minimum width above its maximum (see its settings)',
		'normalized-fields'
	),
	height_min_max: __(
		'has a minimum height above its maximum (see its settings)',
		'normalized-fields'
	),
	map_center: __(
		'has a map centre outside the latitude or longitude range (see its settings)',
		'normalized-fields'
	),
	taxonomy_empty: __(
		'needs a taxonomy (see its settings)',
		'normalized-fields'
	),
	choices_empty: __(
		'needs at least one choice (see its settings)',
		'normalized-fields'
	),
	name_duplicate: __(
		'has the same name as another field at its level',
		'normalized-fields'
	),
};

const NOT_EDITABLE = __(
	'Collections cannot be created or edited here while another field plugin is active.',
	'normalized-fields'
);

const blank = () => ( {
	key: '',
	title: '',
	active: true,
	fields: [],
	location: [],
} );

const pathId = ( path ) => path.join( '-' );

// One field row and, for Group and Series, its sub-fields.
function FieldRow( { field, path, siblings, depth, ctx } ) {
	const index = path[ path.length - 1 ];
	const id = pathId( path );
	const isContainer = CONTAINER_TYPES.includes( field.type );
	const label = field.label || __( '(no label)', 'normalized-fields' );
	const problems = [
		...ctx.problemsAt( path ),
		...validateSettings( field ),
	];
	const typeLabel =
		TYPE_OPTIONS.find( ( t ) => t.value === field.type )?.label ??
		field.type;
	const [ open, setOpen ] = useState( false );
	const panelId = `nfields-settings-${ id }`;
	const settingsIssues = validateSettings( field ).length > 0;
	return (
		<li className="nfields-field" data-path={ id }>
			<div
				className="nfields-field__row"
				role="group"
				aria-label={ label }
			>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					className="nfields-field__label"
					label={ __( 'Label', 'normalized-fields' ) }
					value={ field.label ?? '' }
					onChange={ ( value ) => ctx.onLabel( path, value ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					className="nfields-field__name"
					label={ __( 'Name', 'normalized-fields' ) }
					value={ field.name ?? '' }
					onChange={ ( value ) => {
						ctx.manualNames.add( field.key );
						ctx.change(
							updateField( ctx.fields, path, { name: value } )
						);
					} }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					className="nfields-field__type"
					label={ __( 'Type', 'normalized-fields' ) }
					value={ field.type }
					options={ TYPE_OPTIONS }
					onChange={ ( value ) => ctx.onType( path, value ) }
				/>
				<Button
					variant="secondary"
					__next40pxDefaultSize
					className="nfields-field__settings-toggle"
					aria-expanded={ open }
					aria-controls={ panelId }
					onClick={ () => setOpen( ! open ) }
				>
					<Icon icon={ cog } size={ 18 } />
					{ __( 'Settings', 'normalized-fields' ) }
					<span className="screen-reader-text">
						{ sprintf(
							/* translators: %s: field label. */
							__( 'for %s', 'normalized-fields' ),
							label
						) }
					</span>
					{ settingsIssues && (
						<span
							className="nfields-field__dot"
							aria-hidden="true"
						/>
					) }
					<Icon icon={ open ? chevronUp : chevronDown } size={ 18 } />
				</Button>
				<div
					className="nfields-field__actions"
					role="group"
					aria-label={ sprintf(
						/* translators: %s: field label. */
						__( 'Actions for %s', 'normalized-fields' ),
						label
					) }
				>
					<Button
						size="small"
						icon="arrow-up-alt2"
						label={ sprintf(
							/* translators: %s: field label. */
							__( 'Move %s up', 'normalized-fields' ),
							label
						) }
						disabled={ index === 0 }
						accessibleWhenDisabled
						onClick={ () => ctx.move( path, -1 ) }
					/>
					<Button
						size="small"
						icon="arrow-down-alt2"
						label={ sprintf(
							/* translators: %s: field label. */
							__( 'Move %s down', 'normalized-fields' ),
							label
						) }
						disabled={ index === siblings - 1 }
						accessibleWhenDisabled
						onClick={ () => ctx.move( path, 1 ) }
					/>
					<Button
						size="small"
						icon="arrow-right-alt2"
						label={ sprintf(
							/* translators: %s: field label. */
							__(
								'Nest %s into the field above',
								'normalized-fields'
							),
							label
						) }
						onClick={ () => ctx.indent( path ) }
					/>
					<Button
						size="small"
						icon="arrow-left-alt2"
						label={ sprintf(
							/* translators: %s: field label. */
							__(
								'Move %s out of its parent',
								'normalized-fields'
							),
							label
						) }
						disabled={ depth === 0 }
						accessibleWhenDisabled
						onClick={ () => ctx.outdent( path ) }
					/>
					<Button
						size="small"
						icon="admin-page"
						label={ sprintf(
							/* translators: %s: field label. */
							__( 'Duplicate %s', 'normalized-fields' ),
							label
						) }
						onClick={ () => ctx.duplicate( path ) }
					/>
					<Button
						size="small"
						icon="trash"
						isDestructive
						label={ sprintf(
							/* translators: %s: field label. */
							__( 'Delete %s', 'normalized-fields' ),
							label
						) }
						onClick={ () => ctx.remove( path ) }
					/>
				</div>
			</div>
			<p className="nfields-field__meta">
				<span
					className={ `nfields-type-badge nfields-type-badge--${ typeFamily(
						field.type
					) }` }
				>
					{ typeLabel }
				</span>
				<code className="nfields-collection-key">{ field.key }</code>
				{ field.type === 'repeater' && (
					<span className="nfields-field__rows">
						{ rowLimitSummary( field ) }
					</span>
				) }
			</p>
			{ problems.map( ( code ) => (
				<p key={ code } className="nfields-field__problem" role="note">
					{ sprintf(
						/* translators: 1: field label, 2: problem. */
						__( '%1$s %2$s.', 'normalized-fields' ),
						label,
						PROBLEMS[ code ] ?? code
					) }
				</p>
			) ) }
			{ open && (
				<div className="nfields-field__panel" id={ panelId }>
					<FieldSettings
						field={ field }
						siblings={
							listAt( ctx.fields, path.slice( 0, -1 ) ) ?? []
						}
						onChange={ ( changes ) =>
							ctx.change(
								updateField( ctx.fields, path, changes )
							)
						}
					/>
				</div>
			) }
			{ isContainer && (
				<div className="nfields-field__children">
					<FieldList
						fields={ field.sub_fields ?? [] }
						parent={ path }
						depth={ depth + 1 }
						ctx={ ctx }
					/>
				</div>
			) }
		</li>
	);
}

// Small, right-aligned button that adds a field (or a sub-field) at the end of a list.
function AddButton( { ctx, parent, head = false } ) {
	const button = (
		<Button
			variant="secondary"
			size="compact"
			icon={ plus }
			className="nfields-fields__add"
			onClick={ () => ctx.add( parent ) }
		>
			{ parent.length === 0
				? __( 'Add field', 'normalized-fields' )
				: __( 'Add sub-field', 'normalized-fields' ) }
		</Button>
	);
	return head ? (
		button
	) : (
		<div className="nfields-fields__addrow">{ button }</div>
	);
}

function FieldList( { fields, parent, depth, ctx } ) {
	const canNest = depth <= MAX_DEPTH;
	return (
		<>
			{ fields.length > 0 && (
				<ol className="nfields-fields">
					{ fields.map( ( f, i ) => (
						<FieldRow
							key={ f.key }
							field={ f }
							path={ [ ...parent, i ] }
							siblings={ fields.length }
							depth={ depth }
							ctx={ ctx }
						/>
					) ) }
				</ol>
			) }
			{ canNest && ( fields.length > 0 || parent.length > 0 ) && (
				<AddButton ctx={ ctx } parent={ parent } />
			) }
		</>
	);
}

// Collection builder: `collection` is a key or `new`; `onBack`, `onSaved( key )`
// and `onDirty( boolean )` connect it to the screen router.
export default function CollectionBuilder( {
	collection,
	onBack,
	onSaved,
	onDirty,
} ) {
	const isNew = collection === 'new';
	const [ state, setState ] = useState( {
		status: isNew ? 'ready' : 'loading',
		saved: blank(),
	} );
	const [ draft, setDraft ] = useState( blank );
	// A collection from "Create with AI" waiting to open as an unsaved new one.
	const [ seed ] = useState( () => ( isNew ? peekPendingDraft() : null ) );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	// Fields whose type change would remove saved values, waiting for the editor's confirmation.
	const [ typeChanges, setTypeChanges ] = useState( null );
	// The server marks fields that only lose the later items of a list (multiple turned off).
	const onlyMultipleOff =
		( typeChanges ?? [] ).length > 0 &&
		typeChanges.every( ( f ) => f.flag );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ announcement, setAnnouncement ] = useState( '' );
	const focusPath = useRef( null );
	// Keys of fields whose name was typed by hand or came from the server: those stop following the label.
	const manualNames = useRef( new Set() );
	const speak = setAnnouncement;

	useEffect( () => {
		if ( isNew ) {
			setState( { status: 'ready', saved: blank() } );
			if ( seed ) {
				const fromAi = toDraft( seed.collection );
				manualNames.current = new Set(
					manualNameKeys( fromAi.fields )
				);
				setDraft( fromAi );
				clearPendingDraft();
			} else {
				setDraft( blank() );
			}
			return undefined;
		}
		let live = true;
		setState( { status: 'loading', saved: blank() } );
		apiFetch( {
			path: `/nfields/v1/admin/collections/${ encodeURIComponent( collection ) }`,
		} )
			.then( ( res ) => {
				if ( live ) {
					manualNames.current = new Set(
						manualNameKeys( res.fields )
					);
					setState( { status: 'ready', saved: res } );
					setDraft( res );
				}
			} )
			.catch( ( err ) => {
				if ( live ) {
					setState( {
						status: 'error',
						saved: blank(),
						message:
							err?.code === 'nfields_collection_not_found'
								? __(
										'This collection is not stored in the database, so it cannot be edited here.',
										'normalized-fields'
									)
								: __(
										'The collection could not be loaded.',
										'normalized-fields'
									),
					} );
				}
			} );
		return () => {
			live = false;
		};
	}, [ collection, isNew, attempt, seed ] );

	const dirty = useMemo(
		() => JSON.stringify( draft ) !== JSON.stringify( state.saved ),
		[ draft, state.saved ]
	);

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
		if ( focusPath.current ) {
			const row = document.querySelector(
				`[data-path="${ focusPath.current }"] input`
			);
			focusPath.current = null;
			row?.focus();
		}
	}, [ draft.fields ] );

	const problems = useMemo( () => validateTree( draft.fields ), [ draft ] );

	// Sort keys follow renamed sub-fields, so a Series keeps sorting by the same column.
	const setFields = ( fields ) =>
		setDraft( ( d ) => ( {
			...d,
			fields: followRenames( d.fields, fields ),
		} ) );

	const ctx = {
		fields: draft.fields,
		manualNames: manualNames.current,
		change: setFields,
		problemsAt: ( path ) =>
			problems
				.filter( ( p ) => pathId( p.path ) === pathId( path ) )
				.map( ( p ) => p.code ),
		onLabel: ( path, value ) => {
			const field = pathToField( draft.fields, path );
			const follows = ! manualNames.current.has( field.key );
			setFields(
				updateField( draft.fields, path, {
					label: value,
					...( follows
						? {
								name: nameFollowingLabel(
									draft.fields,
									path,
									value
								),
							}
						: {} ),
				} )
			);
		},
		onType: ( path, type ) => {
			const field = pathToField( draft.fields, path );
			if (
				! CONTAINER_TYPES.includes( type ) &&
				( field.sub_fields ?? [] ).length > 0
			) {
				setError(
					__(
						'Delete or move the sub-fields first: only Group and Series can hold fields.',
						'normalized-fields'
					)
				);
				return;
			}
			setError( '' );
			setFields(
				updateField( draft.fields, path, {
					type,
					...settingsForType( field, type ),
					...( CONTAINER_TYPES.includes( type ) && ! field.sub_fields
						? { sub_fields: [] }
						: {} ),
				} )
			);
		},
		add: ( parent ) => {
			const out = addField(
				draft.fields,
				{ type: 'text', label: '' },
				parent
			);
			if ( ! out ) {
				setError(
					__(
						'No more fields can be added here.',
						'normalized-fields'
					)
				);
				return;
			}
			setError( '' );
			focusPath.current = pathId( out.path );
			setFields( out.fields );
			speak( __( 'Field added.', 'normalized-fields' ) );
		},
		move: ( path, direction ) => {
			const out = moveField( draft.fields, path, direction );
			focusPath.current = pathId( out.path );
			setFields( out.fields );
			speak(
				direction < 0
					? __( 'Field moved up.', 'normalized-fields' )
					: __( 'Field moved down.', 'normalized-fields' )
			);
		},
		indent: ( path ) => {
			const out = indentField( draft.fields, path );
			if ( ! out ) {
				setError(
					__(
						'A field can be nested only into a Group or Series just above it.',
						'normalized-fields'
					)
				);
				return;
			}
			setError( '' );
			focusPath.current = pathId( out.path );
			setFields( out.fields );
			speak( __( 'Field nested.', 'normalized-fields' ) );
		},
		outdent: ( path ) => {
			const out = outdentField( draft.fields, path );
			if ( ! out ) {
				return;
			}
			setError( '' );
			focusPath.current = pathId( out.path );
			setFields( out.fields );
			speak( __( 'Field moved out.', 'normalized-fields' ) );
		},
		duplicate: ( path ) => {
			const out = duplicateField( draft.fields, path );
			if ( ! out ) {
				return;
			}
			focusPath.current = pathId( out.path );
			setFields( out.fields );
			speak( __( 'Field duplicated.', 'normalized-fields' ) );
		},
		remove: ( path ) => {
			const field = pathToField( draft.fields, path );
			const count = 1 + countSubs( field );
			if (
				count > 1 &&
				// eslint-disable-next-line no-alert
				! window.confirm(
					sprintf(
						/* translators: %d: number of fields. */
						__(
							'Delete this field and its sub-fields (%d fields)?',
							'normalized-fields'
						),
						count
					)
				)
			) {
				return;
			}
			setFields( removeField( draft.fields, path ) );
			speak( __( 'Field deleted.', 'normalized-fields' ) );
		},
	};

	const save = async ( confirmTypeChange = false ) => {
		setError( '' );
		setTypeChanges( null );
		if ( draft.title.trim() === '' ) {
			setError(
				__( 'A collection needs a title.', 'normalized-fields' )
			);
			return;
		}
		if ( problems.length > 0 || settingsProblems( draft.fields ) ) {
			setError(
				__(
					'Fix the problems marked on the fields before saving.',
					'normalized-fields'
				)
			);
			return;
		}
		setSaving( true );
		try {
			const body = {
				...draft,
				fields: cleanConditions( draft.fields ),
				location: cleanLocation( toGroups( draft.location ) ),
			};
			if ( isNew ) {
				delete body.key;
			}
			const base = isNew
				? '/nfields/v1/admin/collections'
				: `/nfields/v1/admin/collections/${ encodeURIComponent( collection ) }`;
			const res = await apiFetch( {
				path: confirmTypeChange
					? `${ base }?confirm_type_change=1`
					: base,
				method: isNew ? 'POST' : 'PUT',
				data: body,
			} );
			setState( { status: 'ready', saved: res } );
			setDraft( res );
			notify(
				'success',
				confirmTypeChange
					? __(
							'Collection saved. Field type changes applied.',
							'normalized-fields'
						)
					: __( 'Collection saved.', 'normalized-fields' )
			);
			if ( isNew ) {
				onDirty( false );
				onSaved( res.key );
			}
		} catch ( err ) {
			if ( err?.code === 'nfields_field_type_change' ) {
				setTypeChanges( err?.data?.fields ?? [] );
				setSaving( false );
				return;
			}
			notify(
				'error',
				err?.code === 'rest_no_route'
					? NOT_EDITABLE
					: ( String( err?.code ?? '' ).startsWith( 'nfields_' ) &&
							err?.message ) ||
							__(
								'The collection could not be saved.',
								'normalized-fields'
							)
			);
		}
		setSaving( false );
	};

	if ( ! window.nfieldsAdmin?.collectionsEditable ) {
		return (
			<section className="nfields-admin__panel">
				<Button variant="tertiary" onClick={ onBack }>
					{ __( '← Collections', 'normalized-fields' ) }
				</Button>
			</section>
		);
	}
	if ( state.status === 'loading' ) {
		return (
			<section className="nfields-admin__panel">
				<p className="nfields-muted">
					{ __( 'Loading the collection…', 'normalized-fields' ) }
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
								'Back to collections',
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

	const saveButton = (
		<Button
			variant="primary"
			onClick={ () => save() }
			isBusy={ saving }
			disabled={ saving || ( ! dirty && ! isNew ) }
			accessibleWhenDisabled
		>
			{ __( 'Save collection', 'normalized-fields' ) }
		</Button>
	);

	return (
		<section className="nfields-admin__panel nfields-builder">
			<div className="nfields-builder__bar">
				<Button variant="tertiary" onClick={ onBack }>
					{ __( '← Collections', 'normalized-fields' ) }
				</Button>
				<h2 className="nfields-builder__heading">
					{ isNew
						? __( 'New collection', 'normalized-fields' )
						: __( 'Edit collection', 'normalized-fields' ) }
				</h2>
				<span className="nfields-builder__status" role="status">
					{ dirty
						? __( 'Unsaved changes', 'normalized-fields' )
						: __( 'All changes saved', 'normalized-fields' ) }
				</span>
				{ saveButton }
			</div>
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					onRemove={ () => setError( '' ) }
				>
					{ error }
				</Notice>
			) }
			<p className="screen-reader-text" role="status" aria-live="polite">
				{ announcement }
			</p>
			{ seed && (
				<p className="nfields-ai__banner" role="note">
					{ __(
						'This collection was made by AI and is not saved. Check every field, edit what you need, then save.',
						'normalized-fields'
					) }
				</p>
			) }
			<div className="nfields-builder__layout">
				<div className="nfields-builder__main">
					<div className="nfields-card nfields-builder__card">
						<TextControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Collection title',
								'normalized-fields'
							) }
							value={ draft.title }
							required
							onChange={ ( title ) =>
								setDraft( { ...draft, title } )
							}
						/>
						{ ! isNew && (
							<p className="nfields-muted">
								{ __( 'Key:', 'normalized-fields' ) }{ ' ' }
								<code className="nfields-collection-key">
									{ draft.key }
								</code>
							</p>
						) }
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Active', 'normalized-fields' ) }
							checked={ draft.active !== false }
							onChange={ ( active ) =>
								setDraft( { ...draft, active } )
							}
						/>
					</div>
					<div className="nfields-card nfields-builder__card">
						<div className="nfields-builder__cardhead">
							<h3 className="nfields-builder__subheading">
								{ __( 'Fields', 'normalized-fields' ) }
							</h3>
							<AddButton ctx={ ctx } parent={ [] } head />
						</div>
						{ draft.fields.length === 0 && (
							<p className="nfields-muted">
								{ __(
									'No fields yet. Add the first one.',
									'normalized-fields'
								) }
							</p>
						) }
						<FieldList
							fields={ draft.fields }
							parent={ [] }
							depth={ 0 }
							ctx={ ctx }
						/>
					</div>
				</div>
				<aside
					className="nfields-builder__side"
					aria-label={ __(
						'Collection settings',
						'normalized-fields'
					) }
				>
					{ window.nfieldsAdmin?.ai && (
						<RefineWithAi
							getDraft={ () => ( {
								...draft,
								fields: cleanConditions( draft.fields ),
								location: cleanLocation(
									toGroups( draft.location )
								),
							} ) }
							onResult={ ( result ) => {
								const next = toDraft(
									result.collection,
									! isNew
								);
								manualNames.current = new Set(
									manualNameKeys( next.fields )
								);
								setDraft( next );
							} }
							speak={ speak }
						/>
					) }
					<div className="nfields-card nfields-builder__card">
						<h3 className="nfields-builder__subheading">
							{ __( 'Location', 'normalized-fields' ) }
						</h3>
						<LocationRules
							groups={ toGroups( draft.location ) }
							onChange={ ( location ) =>
								setDraft( { ...draft, location } )
							}
						/>
					</div>
					<div className="nfields-card nfields-builder__card">
						<h3 className="nfields-builder__subheading">
							{ __( 'Presentation', 'normalized-fields' ) }
						</h3>
						<PresentationCard
							collection={ draft }
							onChange={ ( changes ) =>
								setDraft( { ...draft, ...changes } )
							}
						/>
					</div>
					<div className="nfields-card nfields-builder__card">
						<h3 className="nfields-builder__subheading">
							{ __( 'REST and AI', 'normalized-fields' ) }
						</h3>
						<RestCard
							fields={ draft.fields }
							onChange={ ( path, changes ) =>
								ctx.change(
									updateField( draft.fields, path, changes )
								)
							}
						/>
					</div>
				</aside>
			</div>
			{ typeChanges && (
				<Modal
					title={
						onlyMultipleOff
							? __(
									'Keep only the first value?',
									'normalized-fields'
								)
							: __( 'Change field types?', 'normalized-fields' )
					}
					onRequestClose={ () => setTypeChanges( null ) }
					size="medium"
				>
					<div className="nfields-confirm">
						<p className="nfields-confirm__text">
							{ onlyMultipleOff
								? __(
										'These fields now hold a single value. When you save, the first value of each list is kept and the others are removed. This cannot be undone.',
										'normalized-fields'
									)
								: __(
										'Changing a field’s type removes the values saved for it when you save. This cannot be undone.',
										'normalized-fields'
									) }
						</p>
						<ul className="nfields-confirm__list">
							{ typeChanges.map( ( f ) => (
								<li key={ f.key }>
									<strong>{ f.label }</strong>
									{ ': ' }
									{ f.flag
										? sprintf(
												/* translators: %d: number of values after the first of each list. */
												_n(
													'%d value after the first is removed',
													'%d values after the first are removed',
													f.values,
													'normalized-fields'
												),
												f.values
											)
										: sprintf(
												/* translators: %d: number of saved values. */
												_n(
													'%d saved value',
													'%d saved values',
													f.values,
													'normalized-fields'
												),
												f.values
											) }
								</li>
							) ) }
						</ul>
						<div className="nfields-confirm__actions">
							<Button
								variant="tertiary"
								onClick={ () => setTypeChanges( null ) }
							>
								{ __( 'Cancel', 'normalized-fields' ) }
							</Button>
							<Button
								variant="primary"
								isDestructive
								onClick={ () => save( true ) }
							>
								{ onlyMultipleOff
									? __(
											'Keep the first and save',
											'normalized-fields'
										)
									: __(
											'Remove the values and save',
											'normalized-fields'
										) }
							</Button>
						</div>
					</div>
				</Modal>
			) }
			<div className="nfields-builder__footer">
				<span className="nfields-builder__status">
					{ dirty
						? __( 'Unsaved changes', 'normalized-fields' )
						: __( 'All changes saved', 'normalized-fields' ) }
				</span>
				{ saveButton }
			</div>
		</section>
	);
}

function settingsProblems( fields ) {
	return fields.some(
		( f ) =>
			validateSettings( f ).length > 0 ||
			settingsProblems( f.sub_fields ?? [] )
	);
}

function countSubs( field ) {
	return ( field.sub_fields ?? [] ).reduce(
		( n, f ) => n + 1 + countSubs( f ),
		0
	);
}
