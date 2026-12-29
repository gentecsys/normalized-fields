import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	AREAS,
	STATUS,
	byArea,
	pluginStatus,
	pluginText,
} from './integrationHelpers';

const PATH = '/nfields/v1/admin/tools/integrations';

/**
 * Whether an answer has the scanner report's shape (anything else is shown as a load error, never rendered).
 *
 * @param {Object|undefined} data Answer.
 * @return {boolean} Whether it is a report.
 */
const isReport = ( data ) =>
	Array.isArray( data?.plugins ) &&
	typeof data?.suggested === 'object' &&
	data.suggested !== null;

function Plugin( { plugin } ) {
	const [ tone, label ] = STATUS[ pluginStatus( plugin ) ];
	return (
		<li className="nfields-card nfields-integrations__card">
			<div className="nfields-tools__head">
				<h4 className="nfields-tools__subtitle">{ plugin.label }</h4>
				<span className={ `nfields-badge nfields-badge--${ tone }` }>
					{ label }
				</span>
			</div>
			<p className="nfields-muted">{ pluginText( plugin ) }</p>
		</li>
	);
}

function Suggestions( { suggested, busy, onApprove } ) {
	const enable = suggested.adapters_enable ?? [];
	const mirror = suggested.mirror_fields ?? [];
	if ( enable.length === 0 && mirror.length === 0 ) {
		return null;
	}
	return (
		<div className="nfields-tools__row nfields-integrations__suggest">
			{ enable.length > 0 && (
				<>
					<p>
						{ sprintf(
							/* translators: %d: number of adapters. */
							_n(
								'%d adapter for an active plugin is switched off.',
								'%d adapters for active plugins are switched off.',
								enable.length,
								'normalized-fields'
							),
							enable.length
						) }
					</p>
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={ busy }
						onClick={ onApprove }
					>
						{ enable.length === 1
							? __( 'Switch it on', 'normalized-fields' )
							: __( 'Switch them on', 'normalized-fields' ) }
					</Button>
				</>
			) }
			{ mirror.length > 0 && (
				<p className="nfields-muted">
					{ sprintf(
						/* translators: %d: number of fields. */
						_n(
							'%d field is read with raw SQL by code on this site and has no decision yet. Decide it under "Switch to NF": copying it to the meta table keeps that code working.',
							'%d fields are read with raw SQL by code on this site and have no decision yet. Decide them under "Switch to NF": copying them to the meta table keeps that code working.',
							mirror.length,
							'normalized-fields'
						),
						mirror.length
					) }
				</p>
			) }
		</div>
	);
}

export default function IntegrationsPanel() {
	const [ report, setReport ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( data ) =>
				isReport( data ) ? setReport( data ) : setFailed( true )
			)
			.catch( () => setFailed( true ) );
	}, [] );

	const approve = async () => {
		setBusy( true );
		try {
			const next = await apiFetch( { path: PATH, method: 'POST' } );
			if ( ! isReport( next ) ) {
				throw new Error( 'nfields_bad_report' );
			}
			setReport( next );
			const message = __( 'The adapters are on.', 'normalized-fields' );
			notify( 'success', message );
			speak( message );
		} catch {
			notify(
				'error',
				__(
					'The adapters could not be switched on.',
					'normalized-fields'
				)
			);
		} finally {
			setBusy( false );
		}
	};

	let body;
	if ( failed ) {
		body = (
			<p className="nfields-muted" role="alert">
				{ __(
					'The plugin check could not be loaded. Reload the page to try again.',
					'normalized-fields'
				) }
			</p>
		);
	} else if ( ! report ) {
		body = <Spinner />;
	} else if ( report.plugins.length === 0 ) {
		body = (
			<p className="nfields-muted">
				{ __(
					'None of the plugins NF has compatibility support for is active on this site.',
					'normalized-fields'
				) }
			</p>
		);
	} else {
		body = (
			<>
				<Suggestions
					suggested={ report.suggested }
					busy={ busy }
					onApprove={ approve }
				/>
				{ byArea( report.plugins ).map( ( [ area, plugins ] ) => (
					<section
						key={ area }
						className="nfields-integrations__group"
						aria-label={ AREAS[ area ] ?? area }
					>
						<h3 className="nfields-tools__subtitle">
							{ AREAS[ area ] ?? area }
						</h3>
						<ul className="nfields-tools__cards">
							{ plugins.map( ( plugin ) => (
								<Plugin key={ plugin.key } plugin={ plugin } />
							) ) }
						</ul>
					</section>
				) ) }
			</>
		);
	}

	return (
		<section
			className="nfields-card nfields-tools__panel"
			aria-labelledby="nfields-tools-integrations"
			aria-busy={ ! report && ! failed }
		>
			<h2
				id="nfields-tools-integrations"
				className="nfields-settings__title"
			>
				{ __( 'Other plugins on this site', 'normalized-fields' ) }
			</h2>
			<p className="nfields-muted">
				{ __(
					'Active plugins NF knows about, and how each one gets field values from NF.',
					'normalized-fields'
				) }
			</p>
			{ body }
		</section>
	);
}
