import { useEffect, useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	KINDS,
	bundleItems,
	canApply,
	choicesFrom,
	codeStatusLabel,
	sourceLabel,
	selectionFrom,
	statusLabel,
	textUrl,
} from './definitionsHelpers';

const BASE = '/nf/v1/admin/definitions';

const post = ( path, data ) =>
	apiFetch( { path: BASE + path, method: 'POST', data } );

function download( text, name, type ) {
	const url = textUrl( text, type );
	const a = document.createElement( 'a' );
	a.href = url;
	a.download = name;
	a.click();
	window.URL.revokeObjectURL( url );
}

// Tick items by kind.
function ItemPicker( { items, ticked, onChange, legend } ) {
	return (
		<fieldset className="nf-tools__block">
			<legend className="nf-tools__subtitle">{ legend }</legend>
			{ KINDS.map( ( { kind, label } ) => {
				const own = items.filter( ( i ) => i.kind === kind );
				return own.length ? (
					<div key={ kind }>
						<p className="nf-muted">{ label }</p>
						{ own.map( ( item ) => (
							<CheckboxControl
								key={ item.id }
								__nextHasNoMarginBottom
								label={ `${ item.label } (${ item.key })` }
								checked={ !! ticked[ item.id ] }
								onChange={ ( on ) =>
									onChange( { ...ticked, [ item.id ]: on } )
								}
							/>
						) ) }
					</div>
				) : null;
			} ) }
		</fieldset>
	);
}

const chosen = ( ticked ) =>
	Object.keys( ticked ).filter( ( id ) => ticked[ id ] );

// Export as JSON or PHP, move to code, and the items already in code.
function ExportSection( { items, codeItems, reload } ) {
	const [ ticked, setTicked ] = useState( {} );
	const [ domain, setDomain ] = useState( '' );
	const [ code, setCode ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ confirm, setConfirm ] = useState( false );
	const ids = chosen( ticked );
	const body = () => ( {
		selection: selectionFrom( ids ),
		...( domain ? { text_domain: domain } : {} ),
	} );
	const run = async ( fn ) => {
		setBusy( true );
		try {
			await fn();
		} catch ( e ) {
			notify(
				'error',
				e?.message || __( 'The request failed.', 'normalized-fields' )
			);
		}
		setBusy( false );
	};
	const domainId = useId();
	const none = ids.length === 0;
	return (
		<div className="nf-tools__block">
			<h3 className="nf-tools__subtitle">
				{ __( 'Export', 'normalized-fields' ) }
			</h3>
			<ItemPicker
				legend={ __( 'Choose what to export', 'normalized-fields' ) }
				items={ items }
				ticked={ ticked }
				onChange={ setTicked }
			/>
			<TextControl
				id={ domainId }
				__nextHasNoMarginBottom
				label={ __(
					'Text domain for the PHP file (default: your theme)',
					'normalized-fields'
				) }
				value={ domain }
				onChange={ setDomain }
			/>
			<div className="nf-tools__actions">
				<Button
					variant="secondary"
					disabled={ none || busy }
					onClick={ () =>
						run( async () => {
							const bundle = await post( '/export', body() );
							download(
								JSON.stringify( bundle, null, 2 ),
								'nf-definitions.json',
								'application/json'
							);
						} )
					}
				>
					{ __( 'Download JSON', 'normalized-fields' ) }
				</Button>
				<Button
					variant="secondary"
					disabled={ none || busy }
					onClick={ () =>
						run( async () => {
							const r = await post( '/export/php', body() );
							setCode( r.code );
							speak(
								__( 'PHP code is ready.', 'normalized-fields' )
							);
						} )
					}
				>
					{ __( 'Show PHP code', 'normalized-fields' ) }
				</Button>
				<Button
					variant="secondary"
					disabled={ none || busy }
					onClick={ () => setConfirm( true ) }
				>
					{ __( 'Move to code', 'normalized-fields' ) }
				</Button>
			</div>
			{ confirm && (
				<div
					className="nf-tools__block"
					role="group"
					aria-label={ __(
						'Confirm move to code',
						'normalized-fields'
					) }
				>
					<p>
						{ __(
							'NF stops registering these items and marks them Registered in code. Add the PHP file to your theme first, or NF registers them again when it cannot find the code.',
							'normalized-fields'
						) }
					</p>
					<div className="nf-tools__actions">
						<Button
							variant="primary"
							disabled={ busy }
							onClick={ () =>
								run( async () => {
									const r = await post(
										'/move-to-code',
										body()
									);
									setCode( r.code );
									setConfirm( false );
									notify(
										'success',
										__(
											'Moved to code. Save the PHP code below in your theme.',
											'normalized-fields'
										)
									);
									reload();
								} )
							}
						>
							{ __(
								'Move and show PHP code',
								'normalized-fields'
							) }
						</Button>
						<Button
							variant="tertiary"
							onClick={ () => setConfirm( false ) }
						>
							{ __( 'Cancel', 'normalized-fields' ) }
						</Button>
					</div>
				</div>
			) }
			{ code && (
				<div>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'PHP code', 'normalized-fields' ) }
						help={ __(
							'Save as inc/nf-registrations.php in your theme and require it from functions.php.',
							'normalized-fields'
						) }
						value={ code }
						readOnly
						rows={ 12 }
					/>
					<div className="nf-tools__actions">
						<Button
							variant="secondary"
							onClick={ () => {
								window.navigator.clipboard
									?.writeText( code )
									.then( () =>
										notify(
											'success',
											__( 'Copied.', 'normalized-fields' )
										)
									)
									.catch( () =>
										notify(
											'error',
											__(
												'Could not copy. Select the code and copy it yourself.',
												'normalized-fields'
											)
										)
									);
							} }
						>
							{ __( 'Copy', 'normalized-fields' ) }
						</Button>
						<Button
							variant="secondary"
							onClick={ () =>
								download(
									code,
									'nf-registrations.php',
									'text/x-php'
								)
							}
						>
							{ __( 'Download', 'normalized-fields' ) }
						</Button>
					</div>
				</div>
			) }
			{ codeItems.length > 0 && (
				<div className="nf-tools__block">
					<h4 className="nf-tools__subtitle">
						{ __( 'Registered in code', 'normalized-fields' ) }
					</h4>
					<ul className="nf-tools__refs">
						{ codeItems.map( ( c ) => (
							<li key={ `${ c.kind }:${ c.key }` }>
								<code>{ c.key }</code>{ ' ' }
								{ codeStatusLabel( c.status ) }
								{ c.changed?.length > 0 &&
									' ' +
										sprintf(
											/* translators: %s: changed settings. */
											__(
												'(stored copy differs: %s)',
												'normalized-fields'
											),
											c.changed.join( ', ' )
										) }{ ' ' }
								<Button
									variant="link"
									onClick={ () =>
										run( async () => {
											await post( '/take-back', {
												selection: {
													[ c.kind ]: [ c.key ],
												},
											} );
											notify(
												'success',
												__(
													'NF registers it again.',
													'normalized-fields'
												)
											);
											reload();
										} )
									}
								>
									{ __( 'Take back', 'normalized-fields' ) }
								</Button>
							</li>
						) ) }
					</ul>
				</div>
			) }
		</div>
	);
}

// Preview table with a choice per item, then write.
function PreviewTable( { rows, picked, setPicked } ) {
	return (
		<table className="widefat nf-tools__table">
			<caption className="screen-reader-text">
				{ __( 'What the import would do', 'normalized-fields' ) }
			</caption>
			<thead>
				<tr>
					<th scope="col">{ __( 'Item', 'normalized-fields' ) }</th>
					<th scope="col">{ __( 'Status', 'normalized-fields' ) }</th>
					<th scope="col">
						{ __( 'What to do', 'normalized-fields' ) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ rows.map( ( row ) => {
					const id = `${ row.kind }:${ row.key }`;
					const pick = picked[ id ] || {};
					const options =
						row.status === 'new'
							? [
									{
										value: '',
										label: __(
											'Import',
											'normalized-fields'
										),
									},
									{
										value: 'skip',
										label: __(
											'Skip',
											'normalized-fields'
										),
									},
									{
										value: 'new_key',
										label: __(
											'Import with a new key',
											'normalized-fields'
										),
									},
								]
							: [
									{
										value: '',
										label: __(
											'Skip',
											'normalized-fields'
										),
									},
									{
										value: 'replace',
										label: __(
											'Replace',
											'normalized-fields'
										),
									},
									{
										value: 'new_key',
										label: __(
											'Import with a new key',
											'normalized-fields'
										),
									},
								];
					return (
						<tr key={ id }>
							<th scope="row">
								<code>{ row.key }</code>
								{ row.source && (
									<span className="nf-muted">
										{ ' ' }
										{ row.source }
									</span>
								) }
							</th>
							<td>
								{ statusLabel( row.status ) }
								{ row.changes?.length > 0 && (
									<span className="nf-muted">
										{ ' ' + row.changes.join( ', ' ) }
									</span>
								) }
								{ row.errors?.length > 0 && (
									<ul>
										{ row.errors.map( ( e, i ) => (
											<li key={ i }>{ e }</li>
										) ) }
									</ul>
								) }
								{ row.notes?.length > 0 && (
									<ul className="nf-muted">
										{ row.notes.map( ( n, i ) => (
											<li key={ i }>{ n }</li>
										) ) }
									</ul>
								) }
							</td>
							<td>
								<SelectControl
									__nextHasNoMarginBottom
									label={ sprintf(
										/* translators: %s: item key. */
										__(
											'Action for %s',
											'normalized-fields'
										),
										row.key
									) }
									hideLabelFromVision
									value={ pick.action || '' }
									options={ options }
									onChange={ ( action ) =>
										setPicked( {
											...picked,
											[ id ]: { ...pick, action },
										} )
									}
								/>
								{ pick.action === 'new_key' && (
									<TextControl
										__nextHasNoMarginBottom
										label={ sprintf(
											/* translators: %s: item key. */
											__(
												'New key for %s',
												'normalized-fields'
											),
											row.key
										) }
										value={ pick.key || '' }
										onChange={ ( key ) =>
											setPicked( {
												...picked,
												[ id ]: { ...pick, key },
											} )
										}
									/>
								) }
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}

// Preview and apply a bundle; `build` gives the preview and apply requests.
function ImportFlow( { preview, apply, ready, onDone, applyLabel } ) {
	const [ rows, setRows ] = useState( null );
	const [ picked, setPicked ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ errors, setErrors ] = useState( null );
	const run = async () => {
		setBusy( true );
		setErrors( null );
		try {
			const r = await preview();
			setRows( r.items );
			setPicked( {} );
			speak(
				sprintf(
					/* translators: %d: number of items. */
					__( 'Preview ready: %d items.', 'normalized-fields' ),
					r.items.length
				)
			);
		} catch ( e ) {
			setRows( null );
			setErrors( {
				_: [
					e?.message ||
						__( 'The request failed.', 'normalized-fields' ),
				],
			} );
		}
		setBusy( false );
	};
	const write = async () => {
		setBusy( true );
		try {
			const r = await apply( choicesFrom( picked ) );
			notify(
				'success',
				sprintf(
					/* translators: %d: number of items written. */
					__( '%d saved.', 'normalized-fields' ),
					r.saved.length
				)
			);
			setRows( null );
			onDone();
		} catch ( e ) {
			setErrors(
				e?.data?.errors ||
					e?.errors || {
						_: [
							e?.message ||
								__(
									'The request failed.',
									'normalized-fields'
								),
						],
					}
			);
		}
		setBusy( false );
	};
	return (
		<div>
			<Button
				variant="secondary"
				disabled={ ! ready || busy }
				onClick={ run }
			>
				{ __( 'Preview', 'normalized-fields' ) }
			</Button>
			{ busy && <Spinner /> }
			{ errors && (
				<div role="alert" className="nf-tools__error">
					<ul>
						{ Object.entries( errors ).map( ( [ id, list ] ) =>
							[]
								.concat( list )
								.map( ( m, i ) => (
									<li key={ id + i }>
										{ id === '_' ? m : `${ id }: ${ m }` }
									</li>
								) )
						) }
					</ul>
				</div>
			) }
			{ rows && rows.length === 0 && (
				<p className="nf-muted">
					{ __( 'Nothing to import.', 'normalized-fields' ) }
				</p>
			) }
			{ rows && rows.length > 0 && (
				<>
					<PreviewTable
						rows={ rows }
						picked={ picked }
						setPicked={ setPicked }
					/>
					<Button
						variant="primary"
						disabled={ busy || ! canApply( rows, picked ) }
						onClick={ write }
					>
						{ applyLabel }
					</Button>
				</>
			) }
		</div>
	);
}

// Import a JSON file.
function ImportSection( { reload } ) {
	const [ bundle, setBundle ] = useState( null );
	const [ name, setName ] = useState( '' );
	const [ version, setVersion ] = useState( 0 );
	const [ bad, setBad ] = useState( false );
	const pick = async ( event ) => {
		const file = event.target.files?.[ 0 ];
		setBad( false );
		setBundle( null );
		setVersion( ( v ) => v + 1 );
		if ( ! file ) {
			return;
		}
		setName( file.name );
		try {
			setBundle( JSON.parse( await file.text() ) );
		} catch {
			setBad( true );
		}
	};
	const fileId = useId();
	return (
		<div className="nf-tools__block">
			<h3 className="nf-tools__subtitle">
				{ __( 'Import from a JSON file', 'normalized-fields' ) }
			</h3>
			<label htmlFor={ fileId }>
				{ __( 'Choose a file', 'normalized-fields' ) }
			</label>{ ' ' }
			<input
				id={ fileId }
				type="file"
				accept="application/json,.json"
				onChange={ pick }
			/>
			{ bad && (
				<p role="alert" className="nf-tools__error">
					{ sprintf(
						/* translators: %s: file name. */
						__( '%s is not a JSON file.', 'normalized-fields' ),
						name
					) }
				</p>
			) }
			<ImportFlow
				key={ version }
				ready={ !! bundle }
				preview={ () => post( '/import/preview', { bundle } ) }
				apply={ ( choices ) => post( '/import', { bundle, choices } ) }
				onDone={ reload }
				applyLabel={ __( 'Import', 'normalized-fields' ) }
			/>
		</div>
	);
}

// Take over registrations made by ACF, CPT UI or code.
function TakeOverSection( { reload } ) {
	const [ items, setItems ] = useState( null );
	const [ ticked, setTicked ] = useState( {} );
	useEffect( () => {
		apiFetch( { path: BASE + '/take-over' } )
			.then( ( r ) => setItems( r.items ) )
			.catch( () => setItems( [] ) );
	}, [] );
	if ( ! items || items.length === 0 ) {
		return null;
	}
	const ids = chosen( ticked );
	const flat = items.map( ( i ) => ( {
		id: `${ i.kind }:${ i.key }`,
		kind: i.kind,
		key: i.key,
		label: `${ i.label } - ${ sourceLabel( i.source ) }`,
	} ) );
	const selection = selectionFrom( ids );
	return (
		<div className="nf-tools__block">
			<h3 className="nf-tools__subtitle">
				{ __(
					'Take over existing registrations',
					'normalized-fields'
				) }
			</h3>
			<p className="nf-muted">
				{ __(
					'NF copies the settings. Then delete or deactivate the original in ACF, CPT UI or your theme code, or it keeps registering the type too.',
					'normalized-fields'
				) }
			</p>
			<ItemPicker
				legend={ __(
					'Choose what NF takes over',
					'normalized-fields'
				) }
				items={ flat }
				ticked={ ticked }
				onChange={ setTicked }
			/>
			<ImportFlow
				key={ ids.join( ',' ) }
				ready={ ids.length > 0 }
				preview={ () => post( '/take-over/preview', { selection } ) }
				apply={ ( choices ) =>
					post( '/take-over', { selection, choices } )
				}
				onDone={ () => {
					reload();
					setTicked( {} );
				} }
				applyLabel={ __( 'Take over', 'normalized-fields' ) }
			/>
		</div>
	);
}

/**
 * Export and import of post types, taxonomies and options pages: JSON, PHP for a theme, move to code, take over.
 */
export default function DefinitionsPanel() {
	const [ items, setItems ] = useState( null );
	const [ codeItems, setCodeItems ] = useState( [] );
	const [ failed, setFailed ] = useState( false );
	const [ n, setN ] = useState( 0 );
	useEffect( () => {
		Promise.all( [
			post( '/export', {} ),
			apiFetch( { path: BASE + '/code' } ),
		] )
			.then( ( [ bundle, code ] ) => {
				setItems( bundleItems( bundle ) );
				setCodeItems( code.items );
			} )
			.catch( () => setFailed( true ) );
	}, [ n ] );
	const titleId = useId();
	return (
		<section
			className="nf-card nf-tools__panel"
			aria-labelledby={ titleId }
			id="nf-tools-definitions"
		>
			<h2 id={ titleId } className="nf-settings__title">
				{ __(
					'Post types, taxonomies and options pages',
					'normalized-fields'
				) }
			</h2>
			<p className="nf-muted">
				{ __(
					'Move registrations between sites, or into your theme as PHP.',
					'normalized-fields'
				) }
			</p>
			{ failed && (
				<p role="alert" className="nf-tools__error">
					{ __(
						'Could not load the registrations.',
						'normalized-fields'
					) }
				</p>
			) }
			{ ! items && ! failed && <Spinner /> }
			{ items && (
				<>
					<ExportSection
						items={ items }
						codeItems={ codeItems }
						reload={ () => setN( n + 1 ) }
					/>
					<ImportSection reload={ () => setN( n + 1 ) } />
					<TakeOverSection reload={ () => setN( n + 1 ) } />
				</>
			) }
		</section>
	);
}
