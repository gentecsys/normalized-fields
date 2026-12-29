import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Modal, Notice } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

const RESTORED = 'nfields-options-restored';

const who = ( entry ) =>
	entry.user || __( 'Unknown user', 'normalized-fields' );

/**
 * The name of the page that was just put back, once: the page reloads after a restore.
 *
 * @param {string} id Options page ID.
 * @return {boolean} Whether this load follows a restore of the page.
 */
function justRestored( id ) {
	try {
		const hit = window.sessionStorage.getItem( RESTORED ) === id;
		window.sessionStorage.removeItem( RESTORED );
		return hit;
	} catch {
		return false;
	}
}

function Value( { text } ) {
	return (
		text || (
			<span className="nfields-history__empty">
				{ __( 'Empty', 'normalized-fields' ) }
			</span>
		)
	);
}

function RestoreModal( { entry, path, id, onClose } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const kept = entry.fields.filter( ( f ) => ! f.restorable );
	const restore = async () => {
		setBusy( true );
		setError( '' );
		try {
			await apiFetch( {
				path: `${ path }/${ entry.id }/restore`,
				method: 'POST',
			} );
			try {
				window.sessionStorage.setItem( RESTORED, id );
			} catch {}
			window.location.reload();
		} catch ( e ) {
			setBusy( false );
			const details = Object.values( e?.data?.errors ?? {} );
			setError(
				details.length
					? details.join( ' ' )
					: e?.message ||
							__(
								'The save could not be undone.',
								'normalized-fields'
							)
			);
		}
	};
	return (
		<Modal
			title={ __( 'Restore earlier values', 'normalized-fields' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<p>
				{ sprintf(
					/* translators: 1: user name, 2: date and time, 3: field labels. */
					__(
						'Put back the values from before the save by %1$s on %2$s? Fields: %3$s. Changes you have not saved on this page are lost.',
						'normalized-fields'
					),
					who( entry ),
					entry.date,
					entry.fields
						.filter( ( f ) => f.restorable )
						.map( ( f ) => f.label )
						.join( ', ' )
				) }
			</p>
			{ kept.length > 0 && (
				<p>
					{ sprintf(
						/* translators: %s: field labels. */
						__(
							'These keep their current value, because they left this page or hold a password: %s.',
							'normalized-fields'
						),
						kept.map( ( f ) => f.label ).join( ', ' )
					) }
				</p>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<div className="nfields-history__confirm">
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
					onClick={ restore }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Restore values', 'normalized-fields' ) }
				</Button>
			</div>
		</Modal>
	);
}

function Entry( { entry, onRestore } ) {
	const title = sprintf(
		/* translators: 1: user name, 2: date and time. */
		__( 'Save by %1$s on %2$s', 'normalized-fields' ),
		who( entry ),
		entry.date
	);
	return (
		<li className="nfields-history__entry">
			<div className="nfields-history__head">
				<p className="nfields-history__meta">
					<strong>{ who( entry ) }</strong>
					<time dateTime={ entry.created }>{ entry.date }</time>
					<span className="nfields-series__count">
						{ sprintf(
							/* translators: %d: number of fields. */
							_n(
								'%d field',
								'%d fields',
								entry.fields.length,
								'normalized-fields'
							),
							entry.fields.length
						) }
					</span>
				</p>
				{ entry.fields.some( ( f ) => f.restorable ) && (
					<Button
						variant="secondary"
						size="compact"
						onClick={ () => onRestore( entry ) }
						aria-label={ sprintf(
							/* translators: 1: user name, 2: date and time. */
							__(
								'Restore the values from before the save by %1$s on %2$s',
								'normalized-fields'
							),
							who( entry ),
							entry.date
						) }
					>
						{ __( 'Restore', 'normalized-fields' ) }
					</Button>
				) }
			</div>
			<table className="nfields-history__table">
				<caption className="screen-reader-text">{ title }</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Field', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Before', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'After', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ entry.fields.map( ( field ) => (
						<tr key={ field.key }>
							<th scope="row">{ field.label }</th>
							<td>
								<Value text={ field.old } />
							</td>
							<td>
								<Value text={ field.new } />
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</li>
	);
}

/**
 * The saves recorded for one options page, newest first, each with a Restore button.
 *
 * @param {Object} props    Props.
 * @param {string} props.id Options page ID (`option` for the default page).
 */
export default function OptionsHistory( { id } ) {
	const path = `/nfields/v1/admin/objects/options/${ id }/history`;
	const [ entries, setEntries ] = useState( null );
	const [ more, setMore ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const [ chosen, setChosen ] = useState( null );
	const [ restored ] = useState( () => justRestored( id ) );
	const noticeRef = useRef( null );

	const load = ( before ) =>
		apiFetch( { path: before ? `${ path }?before=${ before }` : path } );

	useEffect( () => {
		load( 0 )
			.then( ( response ) => {
				setEntries( response.entries );
				setMore( response.more );
			} )
			.catch( () => setFailed( true ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ path ] );

	useEffect( () => {
		if ( restored ) {
			noticeRef.current?.focus();
		}
	}, [ restored ] );

	const loadMore = async () => {
		setBusy( true );
		try {
			const response = await load( entries[ entries.length - 1 ].id );
			setEntries( [ ...entries, ...response.entries ] );
			setMore( response.more );
		} catch {
			setFailed( true );
		}
		setBusy( false );
	};

	return (
		<section
			className="nfields-options-card nfields-history"
			aria-labelledby="nfields-options-history-title"
		>
			<h2
				id="nfields-options-history-title"
				className="nfields-options-card__title"
			>
				{ __( 'History', 'normalized-fields' ) }
			</h2>
			{ restored && (
				<div ref={ noticeRef } tabIndex={ -1 }>
					<Notice status="success" isDismissible={ false }>
						{ __(
							'The earlier values are back. This is recorded as a new save, so you can undo it too.',
							'normalized-fields'
						) }
					</Notice>
				</div>
			) }
			{ entries === null && ! failed && (
				<p className="nfields-history__note">
					{ __( 'Loading…', 'normalized-fields' ) }
				</p>
			) }
			{ entries?.length === 0 && (
				<p className="nfields-history__note">
					{ __(
						'No changes recorded yet. The next save that changes a value appears here.',
						'normalized-fields'
					) }
				</p>
			) }
			{ entries?.length > 0 && (
				<ul className="nfields-history__list">
					{ entries.map( ( entry ) => (
						<Entry
							key={ entry.id }
							entry={ entry }
							onRestore={ setChosen }
						/>
					) ) }
				</ul>
			) }
			{ failed && (
				<p className="nfields-history__note" role="alert">
					{ __(
						'The history could not be loaded.',
						'normalized-fields'
					) }
				</p>
			) }
			{ more && ! failed && (
				<p className="nfields-history__note">
					<Button
						variant="tertiary"
						onClick={ loadMore }
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
					>
						{ __( 'Show older saves', 'normalized-fields' ) }
					</Button>
				</p>
			) }
			{ chosen && (
				<RestoreModal
					entry={ chosen }
					path={ path }
					id={ id }
					onClose={ () => setChosen( null ) }
				/>
			) }
		</section>
	);
}
