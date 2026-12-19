import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { canRestore, summarize } from './historyHelpers';

/**
 * The saves recorded for one options page, newest first, each with a Restore button.
 *
 * @param {Object} props    Props.
 * @param {string} props.id Options page ID (`option` for the default page).
 */
export default function OptionsHistory( { id } ) {
	const path = `/nf/v1/admin/objects/options/${ id }/history`;
	const [ entries, setEntries ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ confirm, setConfirm ] = useState( 0 );
	const [ message, setMessage ] = useState( '' );

	useEffect( () => {
		apiFetch( { path } )
			.then( ( response ) => setEntries( response.entries ) )
			.catch( () => setFailed( true ) );
	}, [ path ] );

	const restore = async ( entry ) => {
		try {
			await apiFetch( {
				path: `${ path }/${ entry.id }/restore`,
				method: 'POST',
			} );
			window.location.reload();
		} catch ( error ) {
			setConfirm( 0 );
			setMessage(
				error?.message ||
					__( 'The save could not be restored.', 'normalized-fields' )
			);
		}
	};

	let body;
	if ( failed ) {
		body = (
			<p role="alert">
				{ __(
					'The history could not be loaded.',
					'normalized-fields'
				) }
			</p>
		);
	} else if ( null === entries ) {
		body = <p>{ __( 'Loading…', 'normalized-fields' ) }</p>;
	} else if ( 0 === entries.length ) {
		body = (
			<p>{ __( 'No saves are recorded yet.', 'normalized-fields' ) }</p>
		);
	} else {
		body = (
			<ul className="nf-history__list">
				{ entries.map( ( entry ) => (
					<li key={ entry.id } className="nf-history__entry">
						<p className="nf-history__meta">
							<strong>
								{ entry.user ||
									__( 'Unknown user', 'normalized-fields' ) }
							</strong>{ ' ' }
							<time dateTime={ entry.created }>
								{ new Date( entry.created ).toLocaleString() }
							</time>
						</p>
						<ul>
							{ entry.fields.map( ( field ) => (
								<li key={ field.key }>
									<strong>{ field.label }</strong>:{ ' ' }
									<del>{ summarize( field.old ) }</del>{ ' ' }
									<ins>{ summarize( field.new ) }</ins>
								</li>
							) ) }
						</ul>
						{ canRestore( entry ) &&
							( confirm === entry.id ? (
								<p>
									<button
										type="button"
										className="button button-primary"
										onClick={ () => restore( entry ) }
									>
										{ __(
											'Confirm restore',
											'normalized-fields'
										) }
									</button>{ ' ' }
									<button
										type="button"
										className="button"
										onClick={ () => setConfirm( 0 ) }
									>
										{ __( 'Cancel', 'normalized-fields' ) }
									</button>
								</p>
							) : (
								<button
									type="button"
									className="button"
									onClick={ () => setConfirm( entry.id ) }
								>
									{ __( 'Restore', 'normalized-fields' ) }
									<span className="screen-reader-text">
										{ ' ' +
											sprintf(
												/* translators: 1: user name, 2: date and time. */
												__(
													'the values before the save by %1$s on %2$s',
													'normalized-fields'
												),
												entry.user,
												new Date(
													entry.created
												).toLocaleString()
											) }
									</span>
								</button>
							) ) }
					</li>
				) ) }
			</ul>
		);
	}

	return (
		<div className="nf-options-card">
			<h2 className="nf-options-card__title">
				{ __( 'History', 'normalized-fields' ) }
			</h2>
			<div role="status">{ message }</div>
			{ body }
		</div>
	);
}
