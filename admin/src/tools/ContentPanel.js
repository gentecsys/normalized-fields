import { useId, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import { canRunImport, matchRows } from './contentHelpers';

const PATH = '/nf/v1/admin/tools/content/import';

function Report( { report } ) {
	const rows = matchRows( report );
	return (
		<div>
			<table className="widefat striped">
				<caption className="screen-reader-text">
					{ __(
						'Objects in the package found on this site',
						'normalized-fields'
					) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Type', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Found here', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Not found', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => (
						<tr key={ row.type }>
							<th scope="row">{ row.label }</th>
							<td>{ row.matched }</td>
							<td>{ row.unmatched }</td>
						</tr>
					) ) }
				</tbody>
			</table>
			<p>
				{ sprintf(
					/* translators: 1: number of values, 2: number of references without a match. */
					report.dry_run
						? __(
								'%1$d values would be written. %2$d references have no match.',
								'normalized-fields'
						  )
						: __(
								'%1$d values written. %2$d references have no match.',
								'normalized-fields'
						  ),
					report.written,
					report.unresolved_total
				) }
			</p>
			{ report.skipped_fields.length > 0 && (
				<div role="status">
					<h4 className="nf-tools__subtitle">
						{ __( 'Fields skipped', 'normalized-fields' ) }
					</h4>
					<p className="nf-muted">
						{ __(
							'This site does not have these fields, or several fields here share the name.',
							'normalized-fields'
						) }
					</p>
					<ul>
						{ report.skipped_fields.map( ( name ) => (
							<li key={ name }>
								<code>{ name }</code>
							</li>
						) ) }
					</ul>
				</div>
			) }
			{ report.unresolved.length > 0 && (
				<div>
					<h4 className="nf-tools__subtitle">
						{ __( 'References without a match', 'normalized-fields' ) }
					</h4>
					<ul>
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
						<p className="nf-muted">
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
	const labelId = useId();
	const nameId = useId();
	const input = useRef( null );
	const [ file, setFile ] = useState( null );
	const [ report, setReport ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const send = async ( chosen, dryRun ) => {
		setBusy( true );
		setError( '' );
		const data = new window.FormData();
		data.append( 'file', chosen );
		data.append( 'dry_run', dryRun ? '1' : '0' );
		try {
			const next = await apiFetch( { path: PATH, method: 'POST', body: data } );
			setReport( next );
			if ( dryRun ) {
				speak( __( 'The package was checked.', 'normalized-fields' ) );
			} else {
				notify(
					'success',
					sprintf(
						/* translators: %d: number of values. */
						__( 'Imported %d values.', 'normalized-fields' ),
						next.written
					)
				);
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
		<section aria-labelledby="nf-tools-content">
			<h2 id="nf-tools-content" className="nf-settings__title">
				{ __( 'Import a content package', 'normalized-fields' ) }
			</h2>
			<div className="nf-card nf-tools__panel">
				<p className="nf-muted">
					{ __(
						'A package holds the field values of another site. Import the posts, terms and users first (for example with the WordPress importer); values are then matched to them and stored here. Nothing is created or deleted, and the first step only checks.',
						'normalized-fields'
					) }
				</p>
				<span id={ labelId } className="nf-tools__label">
					{ __( 'Package file', 'normalized-fields' ) }
				</span>
				<div className="nf-tools__file-row">
					<Button
						variant="secondary"
						__next40pxDefaultSize
						aria-describedby={ `${ labelId } ${ nameId }` }
						onClick={ () => input.current?.click() }
					>
						{ file
							? __( 'Choose another file', 'normalized-fields' )
							: __( 'Choose a zip file', 'normalized-fields' ) }
					</Button>
					<span id={ nameId } className="nf-muted">
						{ file?.name ||
							__( 'No file chosen', 'normalized-fields' ) }
					</span>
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
				{ busy && <Spinner /> }
				{ error && (
					<p className="nf-muted" role="alert">
						{ error }
					</p>
				) }
				{ report && <Report report={ report } /> }
				{ canRunImport( report ) && (
					<div className="nf-tools__actions">
						<Button
							variant="primary"
							onClick={ () => send( file, false ) }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ __( 'Import the values', 'normalized-fields' ) }
						</Button>
					</div>
				) }
			</div>
		</section>
	);
}
