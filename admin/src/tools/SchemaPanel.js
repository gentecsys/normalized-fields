import { useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	actionBadge,
	canImport,
	chosenKeys,
	downloadLabel,
	exportKeys,
	FORMATS,
	MODES,
	movesData,
	changeSummary,
	planFor,
	problemText,
	reasonText,
} from './schemaHelpers';
import CollectionPicker, { useExportCollections } from './CollectionPicker';

const PATH = '/nfields/v1/admin/tools/schema';

function download( { content, filename, mime } ) {
	const url = URL.createObjectURL( new Blob( [ content ], { type: mime } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	URL.revokeObjectURL( url );
}

function Problems( { items, label, role } ) {
	if ( items.length === 0 ) {
		return null;
	}
	return (
		<div role={ role }>
			<h4 className="nfields-tools__subtitle">{ label }</h4>
			<ul>
				{ items.map( ( item, i ) => (
					<li key={ i }>{ problemText( item ) }</li>
				) ) }
			</ul>
		</div>
	);
}

function ExportBox() {
	const [ format, setFormat ] = useState( 'nfields' );
	const [ busy, setBusy ] = useState( false );
	const [ unticked, setUnticked ] = useState( {} );
	const { collections } = useExportCollections();
	const keys = exportKeys( collections, unticked );
	const none =
		!! collections?.length &&
		chosenKeys( collections, unticked ).length === 0;
	const run = async () => {
		setBusy( true );
		try {
			const only = keys.length
				? `&collections=${ encodeURIComponent( keys.join( ',' ) ) }`
				: '';
			const file = await apiFetch( {
				path: `${ PATH }/export?format=${ format }${ only }`,
			} );
			download( file );
			notify(
				'success',
				sprintf(
					/* translators: %d: number of collections. */
					_n(
						'Exported %d collection.',
						'Exported %d collections.',
						file.count,
						'normalized-fields'
					),
					file.count
				)
			);
		} catch ( e ) {
			notify(
				'error',
				e?.message || __( 'The export failed.', 'normalized-fields' )
			);
		}
		setBusy( false );
	};
	return (
		<>
			<p className="nfields-muted">
				{ __(
					'A collections file holds structure only: the collections, their fields and settings. It holds no saved values. To move values to another site, use a content package (below).',
					'normalized-fields'
				) }
			</p>
			<CollectionPicker
				collections={ collections }
				unticked={ unticked }
				onChange={ setUnticked }
			/>
			<div className="nfields-tools__row">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Export format', 'normalized-fields' ) }
					value={ format }
					options={ FORMATS }
					onChange={ setFormat }
				/>
				<Button
					variant="secondary"
					__next40pxDefaultSize
					onClick={ run }
					isBusy={ busy }
					disabled={ busy || none }
					accessibleWhenDisabled
				>
					{ downloadLabel( 'collections', collections, unticked ) }
				</Button>
			</div>
		</>
	);
}

function Plan( { preview, unticked, onToggle, results } ) {
	const rows = results ?? preview.plan;
	const diffs = Object.fromEntries(
		( preview.diff?.collections ?? [] ).map( ( c ) => [ c.key, c ] )
	);
	return (
		<ul className="nfields-tools__cards">
			{ preview.collections
				.filter( ( item ) => ! results || planFor( rows, item.key ) )
				.map( ( item ) => {
					const row = planFor( rows, item.key );
					const [ tone, label ] = actionBadge( row?.action );
					const diff = diffs[ item.key ];
					return (
						<li
							key={ item.key }
							className="nfields-card nfields-tools__panel"
						>
							<div className="nfields-tools__head">
								{ results ? (
									<h4 className="nfields-tools__subtitle">
										{ item.title || item.key }
									</h4>
								) : (
									<CheckboxControl
										__nextHasNoMarginBottom
										label={ item.title || item.key }
										checked={ ! unticked[ item.key ] }
										onChange={ () => onToggle( item.key ) }
									/>
								) }
								<span
									className={ `nfields-badge nfields-badge--${ tone }` }
								>
									{ label }
								</span>
							</div>
							<p className="nfields-muted">
								<code>{ item.key }</code>
								{ changeSummary( diff ).map( ( part ) => (
									<span key={ part }>{ ' · ' + part }</span>
								) ) }
							</p>
							{ ( row?.reasons ?? [] ).length > 0 && (
								<ul>
									{ row.reasons.map( ( reason ) => (
										<li key={ reason }>
											{ reasonText( reason ) }
										</li>
									) ) }
								</ul>
							) }
						</li>
					);
				} ) }
		</ul>
	);
}

function ImportBox() {
	const labelId = useId();
	const nameId = useId();
	const input = useRef( null );
	const [ text, setText ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ mode, setMode ] = useState( 'update' );
	const [ preview, setPreview ] = useState( null );
	const [ results, setResults ] = useState( null );
	const [ unticked, setUnticked ] = useState( {} );
	const [ allowData, setAllowData ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const body = ( extra = {} ) => ( {
		method: 'POST',
		data: { json: text, mode, ...extra },
	} );
	const fail = ( e ) => {
		setError(
			e?.message || __( 'The request failed.', 'normalized-fields' )
		);
		setBusy( false );
	};
	const check = async ( json = text, chosenMode = mode ) => {
		setBusy( true );
		setError( '' );
		setResults( null );
		try {
			const next = await apiFetch( {
				path: `${ PATH }/preview`,
				method: 'POST',
				data: { json, mode: chosenMode },
			} );
			setPreview( next );
			setUnticked( {} );
			speak(
				next.errors.length
					? __( 'The file has problems.', 'normalized-fields' )
					: __( 'The file was checked.', 'normalized-fields' )
			);
		} catch ( e ) {
			setPreview( null );
			fail( e );
			return;
		}
		setBusy( false );
	};
	const pick = ( event ) => {
		const file = event.target.files?.[ 0 ];
		event.target.value = ''; // The same file can be chosen again after it is fixed.
		if ( ! file ) {
			return;
		}
		const reader = new window.FileReader();
		reader.onload = () => {
			const json = String( reader.result );
			setText( json );
			setName( file.name );
			check( json );
		};
		reader.onerror = () =>
			setError(
				__( 'The file could not be read.', 'normalized-fields' )
			);
		reader.readAsText( file );
	};
	const keys = chosenKeys( preview?.collections, unticked );
	const run = async () => {
		setBusy( true );
		setError( '' );
		try {
			const done = await apiFetch( {
				path: `${ PATH }/import`,
				...body( { collections: keys, allow_data_changes: allowData } ),
			} );
			setResults( done.results );
			notify(
				'success',
				sprintf(
					/* translators: %d: number of collections. */
					_n(
						'Wrote %d collection.',
						'Wrote %d collections.',
						done.written,
						'normalized-fields'
					),
					done.written
				)
			);
		} catch ( e ) {
			fail( e );
			return;
		}
		setBusy( false );
	};

	return (
		<div>
			<div className="nfields-tools__row">
				<div className="nfields-tools__file">
					<span id={ labelId } className="nfields-tools__label">
						{ __( 'Collections file', 'normalized-fields' ) }
					</span>
					<div className="nfields-tools__file-row">
						<Button
							variant="secondary"
							__next40pxDefaultSize
							aria-describedby={ `${ labelId } ${ nameId }` }
							onClick={ () => input.current?.click() }
						>
							{ name
								? __(
										'Choose another file',
										'normalized-fields'
									)
								: __(
										'Choose a JSON file',
										'normalized-fields'
									) }
						</Button>
						<span id={ nameId } className="nfields-muted">
							{ name ||
								__( 'No file chosen', 'normalized-fields' ) }
						</span>
					</div>
					<input
						ref={ input }
						type="file"
						className="screen-reader-text"
						tabIndex={ -1 }
						aria-hidden="true"
						accept=".json,application/json"
						onChange={ pick }
					/>
				</div>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Mode', 'normalized-fields' ) }
					value={ mode }
					options={ MODES }
					onChange={ ( value ) => {
						setMode( value );
						if ( text ) {
							check( text, value );
						}
					} }
				/>
			</div>
			{ busy && <Spinner /> }
			{ error && (
				<p className="nfields-muted" role="alert">
					{ error }
				</p>
			) }
			{ preview && (
				<div>
					<Problems
						role="alert"
						label={ __(
							'Problems in the file',
							'normalized-fields'
						) }
						items={ preview.errors }
					/>
					<Problems
						label={ __( 'Notes', 'normalized-fields' ) }
						items={ preview.warnings }
					/>
					<Plan
						preview={ preview }
						unticked={ unticked }
						results={ results }
						onToggle={ ( key ) =>
							setUnticked( ( u ) => ( {
								...u,
								[ key ]: ! u[ key ],
							} ) )
						}
					/>
					<div className="nfields-tools__actions">
						{ ! results && movesData( preview ) && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __(
									'Also apply type changes that move stored values. Values saved under the old type are removed.',
									'normalized-fields'
								) }
								checked={ allowData }
								onChange={ setAllowData }
							/>
						) }
						{ ! results && (
							<Button
								variant="primary"
								onClick={ run }
								disabled={
									busy || ! canImport( preview, keys )
								}
								accessibleWhenDisabled
							>
								{ sprintf(
									/* translators: %d: number of collections. */
									_n(
										'Import %d collection',
										'Import %d collections',
										keys.length,
										'normalized-fields'
									),
									keys.length
								) }
							</Button>
						) }
					</div>
				</div>
			) }
		</div>
	);
}

/**
 * Export and import of collections.
 *
 * @param {Object}  props
 * @param {boolean} props.canImportHere False when ACF holds the collections.
 */
export default function SchemaPanel( { canImportHere = true } ) {
	return (
		<section
			aria-labelledby="nfields-tools-schema"
			className="nfields-tools__schema"
		>
			<h2 id="nfields-tools-schema" className="nfields-settings__title">
				{ __( 'Import and export collections', 'normalized-fields' ) }
			</h2>
			<div className="nfields-card nfields-tools__panel">
				<h3 className="nfields-tools__subtitle">
					{ __( 'Export', 'normalized-fields' ) }
				</h3>
				<ExportBox />
			</div>
			<div className="nfields-card nfields-tools__panel">
				<h3 className="nfields-tools__subtitle">
					{ __( 'Import', 'normalized-fields' ) }
				</h3>
				{ canImportHere ? (
					<ImportBox />
				) : (
					<p className="nfields-muted">
						{ __(
							'ACF holds the collections on this site. Import works when ACF is not active.',
							'normalized-fields'
						) }
					</p>
				) }
			</div>
		</section>
	);
}
