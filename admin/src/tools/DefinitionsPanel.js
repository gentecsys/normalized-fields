import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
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

const BASE = '/nfields/v1/admin/definitions';

// Badge tones per status.
const PREVIEW_TONES = {
	new: 'success',
	identical: 'muted',
	changed: 'warning',
	invalid: 'warning',
};
const CODE_TONES = { confirmed: 'success', missing: 'warning' };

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

const kindLabel = ( kind ) =>
	KINDS.find( ( k ) => k.kind === kind )?.label ?? kind;

// Tick items, in a grid like the collections picker.
function ItemPicker( { items, ticked, onChange, legend } ) {
	const n = items.filter( ( i ) => ticked[ i.id ] ).length;
	return (
		<fieldset className="nfields-tools__pick">
			<legend className="nfields-tools__label">{ legend }</legend>
			<div className="nfields-tools__pick-head">
				<span className="nfields-muted">
					{ sprintf(
						/* translators: 1: items ticked, 2: items offered. */
						_n(
							'%1$d of %2$d item',
							'%1$d of %2$d items',
							items.length,
							'normalized-fields'
						),
						n,
						items.length
					) }
				</span>
				<Button
					variant="link"
					onClick={ () =>
						onChange(
							Object.fromEntries(
								items.map( ( i ) => [ i.id, true ] )
							)
						)
					}
					disabled={ n === items.length }
					accessibleWhenDisabled
				>
					{ __( 'Select all', 'normalized-fields' ) }
				</Button>
				<Button
					variant="link"
					onClick={ () => onChange( {} ) }
					disabled={ n === 0 }
					accessibleWhenDisabled
				>
					{ __( 'Select none', 'normalized-fields' ) }
				</Button>
			</div>
			<ul className="nfields-tools__pick-list">
				{ items.map( ( item ) => (
					<li key={ item.id }>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ item.label }
							help={ [
								kindLabel( item.kind ),
								item.key,
								item.note,
							]
								.filter( Boolean )
								.join( ' · ' ) }
							checked={ !! ticked[ item.id ] }
							onChange={ ( on ) =>
								onChange( { ...ticked, [ item.id ]: on } )
							}
						/>
					</li>
				) ) }
			</ul>
		</fieldset>
	);
}

// A failed request or a bad file, shown in the panel.
function ErrorBox( { children } ) {
	return (
		<div
			role="alert"
			className="nfields-tools__job nfields-tools__job--error"
		>
			{ children }
		</div>
	);
}

const chosen = ( ticked ) =>
	Object.keys( ticked ).filter( ( id ) => ticked[ id ] );

// Items NF no longer registers because theme or plugin code does.
function CodeItems( { items, busy, takeBack } ) {
	if ( items.length === 0 ) {
		return null;
	}
	return (
		<div className="nfields-card nfields-tools__panel">
			<h3 className="nfields-tools__subtitle">
				{ __( 'Registered in code', 'normalized-fields' ) }
			</h3>
			<p className="nfields-muted">
				{ __(
					'Your theme or plugin code registers these, not NF. Take one back to manage it here again.',
					'normalized-fields'
				) }
			</p>
			<ul className="nfields-tools__cards">
				{ items.map( ( c ) => (
					<li
						key={ `${ c.kind }:${ c.key }` }
						className="nfields-card nfields-tools__card"
					>
						<div className="nfields-tools__head">
							<h4 className="nfields-tools__subtitle">
								<code>{ c.key }</code>
							</h4>
							<span
								className={ `nfields-badge nfields-badge--${
									CODE_TONES[ c.status ] ?? 'neutral'
								}` }
							>
								{ codeStatusLabel( c.status ) }
							</span>
						</div>
						<p className="nfields-muted">{ kindLabel( c.kind ) }</p>
						{ c.changed?.length > 0 && (
							<p className="nfields-muted">
								{ sprintf(
									/* translators: %s: changed settings. */
									__(
										'The code differs from the copy NF kept: %s',
										'normalized-fields'
									),
									c.changed.join( ', ' )
								) }
							</p>
						) }
						<p>
							<Button
								variant="link"
								disabled={ busy }
								accessibleWhenDisabled
								aria-label={ sprintf(
									/* translators: %s: item key. */
									__( 'Take back %s', 'normalized-fields' ),
									c.key
								) }
								onClick={ () => takeBack( c ) }
							>
								{ __( 'Take back', 'normalized-fields' ) }
							</Button>
						</p>
					</li>
				) ) }
			</ul>
		</div>
	);
}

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
		<>
			<div className="nfields-card nfields-tools__panel">
				<h3 className="nfields-tools__subtitle">
					{ __( 'Export', 'normalized-fields' ) }
				</h3>
				<p className="nfields-muted">
					{ __(
						'A JSON file copies these registrations to another site. PHP code lets your theme register them instead of NF.',
						'normalized-fields'
					) }
				</p>
				<ItemPicker
					legend={ __( 'Registrations', 'normalized-fields' ) }
					items={ items }
					ticked={ ticked }
					onChange={ setTicked }
				/>
				<div className="nfields-tools__row">
					<TextControl
						id={ domainId }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'Text domain for the PHP file (default: your theme)',
							'normalized-fields'
						) }
						value={ domain }
						onChange={ setDomain }
					/>
				</div>
				<div className="nfields-tools__row">
					<Button
						variant="secondary"
						__next40pxDefaultSize
						disabled={ none || busy }
						accessibleWhenDisabled
						onClick={ () =>
							run( async () => {
								const bundle = await post( '/export', body() );
								download(
									JSON.stringify( bundle, null, 2 ),
									'nfields-definitions.json',
									'application/json'
								);
							} )
						}
					>
						{ __( 'Download JSON', 'normalized-fields' ) }
					</Button>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						disabled={ none || busy }
						accessibleWhenDisabled
						onClick={ () =>
							run( async () => {
								const r = await post( '/export/php', body() );
								setCode( r.code );
								speak(
									__(
										'PHP code is ready.',
										'normalized-fields'
									)
								);
							} )
						}
					>
						{ __( 'Show PHP code', 'normalized-fields' ) }
					</Button>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						disabled={ none || busy }
						accessibleWhenDisabled
						onClick={ () => setConfirm( true ) }
					>
						{ __( 'Move to code', 'normalized-fields' ) }
					</Button>
					{ busy && <Spinner /> }
				</div>
				{ confirm && (
					<div
						className="nfields-tools__job nfields-tools__job--warning"
						role="group"
						aria-label={ __(
							'Confirm move to code',
							'normalized-fields'
						) }
					>
						<p>
							{ __(
								'NF stops registering these items and marks them Registered in code. Add the PHP code to your theme first, or NF registers them again when it cannot find the code.',
								'normalized-fields'
							) }
						</p>
						<div className="nfields-tools__row">
							<Button
								variant="primary"
								__next40pxDefaultSize
								disabled={ busy }
								accessibleWhenDisabled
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
								__next40pxDefaultSize
								onClick={ () => setConfirm( false ) }
							>
								{ __( 'Cancel', 'normalized-fields' ) }
							</Button>
						</div>
					</div>
				) }
				{ code && (
					<div className="nfields-tools__block">
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __( 'PHP code', 'normalized-fields' ) }
							help={ __(
								'Save as inc/nfields-registrations.php in your theme and require it from functions.php.',
								'normalized-fields'
							) }
							value={ code }
							readOnly
							rows={ 12 }
						/>
						<div className="nfields-tools__row">
							<Button
								variant="secondary"
								__next40pxDefaultSize
								onClick={ () => {
									window.navigator.clipboard
										?.writeText( code )
										.then( () =>
											notify(
												'success',
												__(
													'Copied.',
													'normalized-fields'
												)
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
								__next40pxDefaultSize
								onClick={ () =>
									download(
										code,
										'nfields-registrations.php',
										'text/x-php'
									)
								}
							>
								{ __( 'Download', 'normalized-fields' ) }
							</Button>
						</div>
					</div>
				) }
			</div>
			<CodeItems
				items={ codeItems }
				busy={ busy }
				takeBack={ ( c ) =>
					run( async () => {
						await post( '/take-back', {
							selection: { [ c.kind ]: [ c.key ] },
						} );
						notify(
							'success',
							__( 'NF registers it again.', 'normalized-fields' )
						);
						reload();
					} )
				}
			/>
		</>
	);
}

// Preview table with a choice per item, then write.
function PreviewTable( { rows, picked, setPicked } ) {
	return (
		<table className="nfields-tools__table">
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
								<span className="nfields-muted">
									{ ' ' }
									{ kindLabel( row.kind ) }
									{ row.source && ` · ${ row.source }` }
								</span>
							</th>
							<td>
								<span
									className={ `nfields-badge nfields-badge--${
										PREVIEW_TONES[ row.status ] ?? 'neutral'
									}` }
								>
									{ statusLabel( row.status ) }
								</span>
								{ row.changes?.length > 0 && (
									<p className="nfields-muted">
										{ row.changes.join( ', ' ) }
									</p>
								) }
								{ row.errors?.length > 0 && (
									<ul className="nfields-tools__refs">
										{ row.errors.map( ( e, i ) => (
											<li key={ i }>{ e }</li>
										) ) }
									</ul>
								) }
								{ row.notes?.length > 0 && (
									<ul className="nfields-tools__refs nfields-muted">
										{ row.notes.map( ( n, i ) => (
											<li key={ i }>{ n }</li>
										) ) }
									</ul>
								) }
							</td>
							<td>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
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
										__next40pxDefaultSize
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

// Preview and apply a bundle; `preview` and `apply` make the requests.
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
			<div className="nfields-tools__row">
				<Button
					variant="secondary"
					__next40pxDefaultSize
					disabled={ ! ready || busy }
					accessibleWhenDisabled
					onClick={ run }
				>
					{ __( 'Preview', 'normalized-fields' ) }
				</Button>
				{ busy && <Spinner /> }
			</div>
			{ errors && (
				<ErrorBox>
					<ul className="nfields-tools__refs">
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
				</ErrorBox>
			) }
			{ rows && rows.length === 0 && (
				<p className="nfields-muted">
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
					<div className="nfields-tools__row">
						<Button
							variant="primary"
							__next40pxDefaultSize
							disabled={ busy || ! canApply( rows, picked ) }
							accessibleWhenDisabled
							onClick={ write }
						>
							{ applyLabel }
						</Button>
					</div>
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
	const labelId = useId();
	const nameId = useId();
	const input = useRef( null );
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
	return (
		<div className="nfields-card nfields-tools__panel">
			<h3 className="nfields-tools__subtitle">
				{ __( 'Import', 'normalized-fields' ) }
			</h3>
			<p className="nfields-muted">
				{ __(
					'Use a JSON file exported from this panel on another site. The preview shows what would change; nothing is saved until you import.',
					'normalized-fields'
				) }
			</p>
			<div className="nfields-tools__row">
				<div className="nfields-tools__file">
					<span id={ labelId } className="nfields-tools__label">
						{ __( 'Registrations file', 'normalized-fields' ) }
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
						accept="application/json,.json"
						onChange={ pick }
					/>
				</div>
			</div>
			{ bad && (
				<ErrorBox>
					<p>
						{ sprintf(
							/* translators: %s: file name. */
							__( '%s is not a JSON file.', 'normalized-fields' ),
							name
						) }
					</p>
				</ErrorBox>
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
		label: i.label,
		note: sourceLabel( i.source ),
	} ) );
	const selection = selectionFrom( ids );
	return (
		<div className="nfields-card nfields-tools__panel">
			<h3 className="nfields-tools__subtitle">
				{ __(
					'Take over existing registrations',
					'normalized-fields'
				) }
			</h3>
			<p className="nfields-muted">
				{ __(
					'Post types and taxonomies that ACF, Custom Post Type UI or theme code registers. NF copies their settings and registers them from then on.',
					'normalized-fields'
				) }
			</p>
			<div className="nfields-tools__job nfields-tools__job--warning">
				<p>
					{ __(
						'After the take-over, delete or deactivate the original in ACF, CPT UI or your theme code. Until you do, both register the same type.',
						'normalized-fields'
					) }
				</p>
			</div>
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
	const reload = () => setN( ( v ) => v + 1 );
	const titleId = useId();
	return (
		<section aria-labelledby={ titleId } id="nfields-tools-definitions">
			<h2 id={ titleId } className="nfields-settings__title">
				{ __(
					'Post types, taxonomies and options pages',
					'normalized-fields'
				) }
			</h2>
			{ failed && (
				<ErrorBox>
					<p>
						{ __(
							'Could not load the registrations.',
							'normalized-fields'
						) }
					</p>
				</ErrorBox>
			) }
			{ ! items && ! failed && <Spinner /> }
			{ items && (
				<>
					<ExportSection
						items={ items }
						codeItems={ codeItems }
						reload={ reload }
					/>
					<ImportSection reload={ reload } />
					<TakeOverSection reload={ reload } />
				</>
			) }
		</section>
	);
}
