import { useId, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	canRunImport,
	definitionTiles,
	summaryText,
	summaryTiles,
} from './contentHelpers';
import { chosenKeys, downloadLabel, exportKeys } from './schemaHelpers';
import CollectionPicker, { useExportCollections } from './CollectionPicker';

const PATH = '/nfields/v1/admin/tools/content/import';

function Report( { report } ) {
	return (
		<div className="nfields-tools__report">
			<div className="nfields-stats nfields-tools__stats">
				{ [
					...definitionTiles( report ),
					...summaryTiles( report ),
				].map( ( tile ) => (
					<div className="nfields-stat" key={ tile.key }>
						<span className="nfields-stat__value">
							{ tile.value }
						</span>
						<span className="nfields-stat__label">
							{ tile.label }
						</span>
					</div>
				) ) }
			</div>
			<p>{ summaryText( report ) }</p>
			{ report.skipped_fields.length > 0 && (
				<div className="nfields-tools__block">
					<h3 className="nfields-tools__subtitle">
						{ __( 'Fields skipped', 'normalized-fields' ) }
					</h3>
					<p className="nfields-muted">
						{ __(
							'This site does not have these fields, or several fields here share the name.',
							'normalized-fields'
						) }
					</p>
					<ul className="nfields-tools__chips">
						{ report.skipped_fields.map( ( name ) => (
							<li key={ name }>
								<code>{ name }</code>
							</li>
						) ) }
					</ul>
				</div>
			) }
			{ report.unresolved.length > 0 && (
				<div className="nfields-tools__block">
					<h3 className="nfields-tools__subtitle">
						{ __(
							'References without a match',
							'normalized-fields'
						) }
					</h3>
					<p className="nfields-muted">
						{ __(
							'These values point to an image, file, post, user or term the package has no match for here. They are kept as they are.',
							'normalized-fields'
						) }
					</p>
					<ul className="nfields-tools__refs">
						{ report.unresolved.map( ( u, i ) => (
							<li key={ i }>
								{ sprintf(
									/* translators: 1: object type, 2: object ID, 3: field name, 4: ID in the package. */
									__(
										'%1$s %2$d, field %3$s: old ID %4$d',
										'normalized-fields'
									),
									u.type,
									u.id,
									u.field,
									u.old
								) }
							</li>
						) ) }
					</ul>
					{ report.unresolved_total > report.unresolved.length && (
						<p className="nfields-muted">
							{ __(
								'Only the first references are listed.',
								'normalized-fields'
							) }
						</p>
					) }
				</div>
			) }
		</div>
	);
}

/**
 * Import of a content package (values of posts, terms, users and comments exported from another site).
 */
export default function ContentPanel() {
	const exportUrl =
		( typeof window !== 'undefined' &&
			window.nfieldsAdmin?.contentExportUrl ) ||
		'';
	const [ unticked, setUnticked ] = useState( {} );
	const { collections } = useExportCollections();
	const keys = exportKeys( collections, unticked );
	const exportAll =
		( typeof window !== 'undefined' &&
			window.nfieldsAdmin?.contentExportAll ) !== false;
	// Without the right to export everything, the download needs a chosen subset.
	const needsSubset = ! exportAll && keys.length === 0;
	const none =
		needsSubset ||
		( !! collections?.length &&
			chosenKeys( collections, unticked ).length === 0 );
	const href = keys.length
		? `${ exportUrl }&collections=${ encodeURIComponent( keys.join( ',' ) ) }`
		: exportUrl;
	const labelId = useId();
	const nameId = useId();
	const input = useRef( null );
	const [ file, setFile ] = useState( null );
	const [ report, setReport ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const canFull =
		( typeof window !== 'undefined' && window.nfieldsAdmin?.contentFull ) ||
		false;
	const [ full, setFull ] = useState( false );

	const send = async ( chosen, dryRun, withDefinitions = full ) => {
		setBusy( true );
		setError( '' );
		const data = new window.FormData();
		data.append( 'file', chosen );
		data.append( 'dry_run', dryRun ? '1' : '0' );
		if ( canFull && withDefinitions ) {
			data.append( 'definitions', '1' );
		}
		try {
			const next = await apiFetch( {
				path: PATH,
				method: 'POST',
				body: data,
			} );
			setReport( next );
			if ( dryRun ) {
				speak( summaryText( next ) );
			} else {
				notify( 'success', summaryText( next ) );
			}
		} catch ( e ) {
			setReport( null );
			setError(
				e?.message || __( 'The request failed.', 'normalized-fields' )
			);
		}
		setBusy( false );
	};
	const pick = ( event ) => {
		const chosen = event.target.files?.[ 0 ];
		event.target.value = '';
		if ( ! chosen ) {
			return;
		}
		setFile( chosen );
		setReport( null );
		send( chosen, true );
	};

	return (
		<section aria-labelledby="nfields-tools-content">
			<h2 id="nfields-tools-content" className="nfields-settings__title">
				{ __(
					'Import and export content packages',
					'normalized-fields'
				) }
			</h2>
			{ exportUrl && (
				<div className="nfields-card nfields-tools__panel">
					<h3 className="nfields-tools__subtitle">
						{ __( 'Export', 'normalized-fields' ) }
					</h3>
					<p className="nfields-muted">
						{ __(
							'A content package holds the saved field values of posts, terms, users, comments and options pages, with what identifies each of them on the other site (GUID, slug or login), plus the collections those values belong to. To copy only the structure (collections, fields and settings), use Import and export collections above. On very large sites, wp nfields content export is faster.',
							'normalized-fields'
						) }
					</p>
					<CollectionPicker
						collections={ collections }
						unticked={ unticked }
						onChange={ setUnticked }
					/>
					{ needsSubset && (
						<p className="nfields-muted">
							{ __(
								'Only a network administrator can export everything. Untick at least one collection to enable the download.',
								'normalized-fields'
							) }
						</p>
					) }
					<div className="nfields-tools__row">
						{ none ? (
							<Button
								variant="secondary"
								__next40pxDefaultSize
								disabled
								accessibleWhenDisabled
							>
								{ downloadLabel(
									'content',
									collections,
									unticked
								) }
							</Button>
						) : (
							<Button
								variant="secondary"
								__next40pxDefaultSize
								href={ href }
							>
								{ downloadLabel(
									'content',
									collections,
									unticked
								) }
							</Button>
						) }
					</div>
				</div>
			) }
			<div className="nfields-card nfields-tools__panel">
				<h3 className="nfields-tools__subtitle">
					{ __( 'Import', 'normalized-fields' ) }
				</h3>
				<p className="nfields-muted">
					{ __(
						'A content package is the zip file that Normalized Fields exports on the other site (Export on its Tools screen, or wp nfields content export). It holds that site’s saved field values, not its posts. It is not a collections file (structure only) and not the XML file from Tools › Export.',
						'normalized-fields'
					) }
				</p>
				<p className="nfields-muted">
					{ __(
						'Import the posts, terms and users first (for example with the WordPress importer). The values are then matched to them and stored here. Without the full-file option nothing is created or deleted, and choosing a file only checks it.',
						'normalized-fields'
					) }
				</p>
				{ canFull && (
					<div className="nfields-tools__full">
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Full file: also create or update the collections, post types, taxonomies and options pages',
								'normalized-fields'
							) }
							help={ __(
								'The file’s own collections and definitions are applied first, then the values. If any of them is refused, nothing is written. Choosing a file only checks it.',
								'normalized-fields'
							) }
							checked={ full }
							disabled={ busy }
							onChange={ ( on ) => {
								setFull( on );
								setReport( null );
								if ( file ) {
									send( file, true, on );
								}
							} }
						/>
					</div>
				) }
				<div className="nfields-tools__row">
					<div className="nfields-tools__file">
						<span id={ labelId } className="nfields-tools__label">
							{ __(
								'Content package from Normalized Fields (.zip)',
								'normalized-fields'
							) }
						</span>
						<div className="nfields-tools__file-row">
							<Button
								variant="secondary"
								__next40pxDefaultSize
								aria-describedby={ `${ labelId } ${ nameId }` }
								onClick={ () => input.current?.click() }
								disabled={ busy }
								accessibleWhenDisabled
							>
								{ file
									? __(
											'Choose another file',
											'normalized-fields'
										)
									: __(
											'Choose a content package',
											'normalized-fields'
										) }
							</Button>
							<span id={ nameId } className="nfields-muted">
								{ file?.name ||
									__(
										'No file chosen',
										'normalized-fields'
									) }
							</span>
							{ busy && <Spinner /> }
						</div>
						<input
							ref={ input }
							type="file"
							className="screen-reader-text"
							tabIndex={ -1 }
							aria-hidden="true"
							accept=".zip,application/zip"
							onChange={ pick }
						/>
					</div>
				</div>
				{ error && (
					<p className="nfields-muted" role="alert">
						{ error }
					</p>
				) }
				{ report && <Report report={ report } /> }
				{ canRunImport( report ) && (
					<div className="nfields-tools__actions">
						<Button
							variant="primary"
							__next40pxDefaultSize
							onClick={ () => send( file, false ) }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ canFull && full
								? __( 'Import everything', 'normalized-fields' )
								: __(
										'Import the values',
										'normalized-fields'
									) }
						</Button>
					</div>
				) }
			</div>
		</section>
	);
}
