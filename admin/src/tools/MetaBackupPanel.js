import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	isBackupList,
	reasonText,
	restoreText,
	takenText,
} from './metaBackupHelpers';

const PATH = '/nfields/v1/admin/tools/meta-backups';

function Skipped( { result } ) {
	return (
		<div className="nfields-tools__job nfields-tools__job--warning">
			<p className="nfields-tools__status">{ restoreText( result ) }</p>
			<ul>
				{ result.skipped.map( ( row, index ) => (
					<li key={ index }>
						<code>{ row.meta_key }</code>{ ' ' }
						{ sprintf(
							/* translators: 1: object ID, 2: why the row was skipped. */
							__( '(object %1$d): %2$s', 'normalized-fields' ),
							row.object_id,
							reasonText( row.reason )
						) }
					</li>
				) ) }
			</ul>
			{ result.skipped_total > result.skipped.length && (
				<p className="nfields-muted">
					{ sprintf(
						/* translators: 1: rows shown, 2: total. */
						__(
							'Showing the first %1$d of %2$d.',
							'normalized-fields'
						),
						result.skipped.length,
						result.skipped_total
					) }
				</p>
			) }
		</div>
	);
}

/**
 * The meta rows moved out of the core tables when a collection went standalone: restore or delete them.
 * Shows nothing while there is no backup.
 */
export default function MetaBackupPanel() {
	const [ list, setList ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const [ result, setResult ] = useState( null );

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( data ) =>
				isBackupList( data ) ? setList( data ) : setFailed( true )
			)
			.catch( () => setFailed( true ) );
	}, [] );

	const act = async ( action, collection ) => {
		setBusy( collection );
		try {
			const data = await apiFetch( {
				path: `${ PATH }/${ action }`,
				method: 'POST',
				data: { collection },
			} );
			if ( ! isBackupList( data?.backups ) ) {
				throw new Error( 'nfields_bad_list' );
			}
			setList( data.backups );
			const message =
				action === 'restore'
					? restoreText( data )
					: sprintf(
							/* translators: %d: number of meta rows. */
							_n(
								'Deleted %d backed-up row.',
								'Deleted %d backed-up rows.',
								data.deleted,
								'normalized-fields'
							),
							data.deleted
						);
			setResult(
				action === 'restore' && data.skipped_total ? data : null
			);
			notify( 'success', message );
			speak( message );
		} catch ( error ) {
			notify(
				'error',
				error?.message ||
					__(
						'The backup could not be changed.',
						'normalized-fields'
					)
			);
		} finally {
			setBusy( '' );
		}
	};

	const remove = ( collection, name ) => {
		if (
			// eslint-disable-next-line no-alert
			window.confirm(
				sprintf(
					/* translators: %s: collection title or key. */
					__(
						'Delete the backed-up meta rows of %s? This cannot be undone.',
						'normalized-fields'
					),
					name
				)
			)
		) {
			act( 'delete', collection );
		}
	};

	if ( list && list.length === 0 && ! result ) {
		return null;
	}

	let body;
	if ( failed ) {
		body = (
			<p className="nfields-muted" role="alert">
				{ __(
					'The backups could not be loaded. Reload the page to try again.',
					'normalized-fields'
				) }
			</p>
		);
	} else if ( ! list ) {
		body = <Spinner />;
	} else {
		body = (
			<>
				{ list.length > 0 && (
					<ul className="nfields-tools__cards">
						{ list.map( ( item ) => (
							<li
								key={ item.collection }
								className="nfields-card nfields-tools__card"
							>
								<div className="nfields-tools__head">
									<h3 className="nfields-tools__subtitle">
										{ item.title || (
											<code>{ item.collection }</code>
										) }
									</h3>
									{ item.title && (
										<code className="nfields-muted">
											{ item.collection }
										</code>
									) }
								</div>
								<p className="nfields-muted">
									{ sprintf(
										/* translators: %d: number of meta rows. */
										_n(
											'%d row',
											'%d rows',
											item.rows,
											'normalized-fields'
										),
										item.rows
									) }
									{ takenText( item ) &&
										' · ' + takenText( item ) }
								</p>
								<div className="nfields-tools__row">
									<Button
										aria-label={ sprintf(
											/* translators: %s: collection title or key. */
											__(
												'Restore %s',
												'normalized-fields'
											),
											item.title || item.collection
										) }
										variant="secondary"
										isBusy={ busy === item.collection }
										disabled={ busy !== '' }
										accessibleWhenDisabled
										onClick={ () =>
											act( 'restore', item.collection )
										}
									>
										{ __( 'Restore', 'normalized-fields' ) }
									</Button>
									<Button
										aria-label={ sprintf(
											/* translators: %s: collection title or key. */
											__(
												'Delete %s',
												'normalized-fields'
											),
											item.title || item.collection
										) }
										variant="tertiary"
										isDestructive
										disabled={ busy !== '' }
										accessibleWhenDisabled
										onClick={ () =>
											remove(
												item.collection,
												item.title || item.collection
											)
										}
									>
										{ __( 'Delete', 'normalized-fields' ) }
									</Button>
								</div>
							</li>
						) ) }
					</ul>
				) }
				{ result && <Skipped result={ result } /> }
			</>
		);
	}

	return (
		<section
			className="nfields-card nfields-tools__panel"
			aria-labelledby="nfields-tools-metabackup"
			aria-busy={ ! list && ! failed }
		>
			<h2
				id="nfields-tools-metabackup"
				className="nfields-settings__title"
			>
				{ __( 'Meta backups', 'normalized-fields' ) }
			</h2>
			<p className="nfields-muted">
				{ __(
					'When a collection goes standalone, its ACF values are taken out of the WordPress meta tables and kept here. Restore puts them back as they were, for when the collection goes back to ACF; while it is standalone, NF does not read them. A row is skipped when its key has a value again. Delete removes them for good.',
					'normalized-fields'
				) }
			</p>
			{ body }
		</section>
	);
}
