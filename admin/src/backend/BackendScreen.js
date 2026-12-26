import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	backendBadge,
	breakerText,
	copyStateText,
	settingRows,
	snippetBody,
	testText,
} from './backendHelpers';

const FIELDS = [
	[ 'host', __( 'Host', 'normalized-fields' ) ],
	[ 'port', __( 'Port', 'normalized-fields' ) ],
	[ 'dbname', __( 'Database', 'normalized-fields' ) ],
	[ 'user', __( 'User', 'normalized-fields' ) ],
	[
		'sslrootcert',
		__( 'CA certificate path (optional)', 'normalized-fields' ),
	],
];

/**
 * Form values for a provider preset.
 *
 * @param {string} id      Provider id.
 * @param {Object} presets Presets from the route.
 * @return {Object} Form values.
 */
function formFor( id, presets ) {
	const p = presets[ id ] ?? {};
	return {
		provider: id,
		host: p.host ?? '',
		port: p.port ? String( p.port ) : '',
		dbname: p.dbname ?? '',
		user: p.user ?? '',
		sslrootcert: p.sslrootcert ?? '',
	};
}

function Badge( { tone, children } ) {
	return (
		<span className={ `nf-badge nf-badge--${ tone }` }>{ children }</span>
	);
}

function StatusCard( { status, onTest, testing, result } ) {
	const badge = backendBadge( status );
	const rows = settingRows( status.settings );
	return (
		<div className="nf-card nf-tools__panel">
			<div className="nf-tools__head">
				<h2 className="nf-settings__title">
					{ __( 'Active backend', 'normalized-fields' ) }
				</h2>
				<Badge tone={ badge.tone }>{ badge.label }</Badge>
			</div>
			{ status.error && (
				<p className="nf-health__error" role="alert">
					{ status.error }
				</p>
			) }
			{ status.backend === 'pgsql' || status.configured ? (
				<table className="nf-tools__table">
					<caption className="screen-reader-text">
						{ __(
							'PostgreSQL connection settings',
							'normalized-fields'
						) }
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Setting', 'normalized-fields' ) }
							</th>
							<th scope="col">
								{ __( 'Value', 'normalized-fields' ) }
							</th>
							<th scope="col">
								{ __( 'Comes from', 'normalized-fields' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( row ) => (
							<tr key={ row.key }>
								<th scope="row">{ row.label }</th>
								<td>
									{ row.value === '' ? (
										<span className="nf-muted">
											{ __(
												'Not set',
												'normalized-fields'
											) }
										</span>
									) : (
										<code>{ row.value }</code>
									) }
								</td>
								<td>{ row.source }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) : (
				<p>
					{ __(
						'NF keeps its tables in the WordPress database. No connection settings are needed.',
						'normalized-fields'
					) }
				</p>
			) }
			{ breakerText( status.breaker ) && (
				<p>{ breakerText( status.breaker ) }</p>
			) }
			<p>{ copyStateText( status.copy_state ) }</p>
			<p className="nf-muted">{ status.fpm_note }</p>
			<div className="nf-tools__row">
				<Button
					variant="secondary"
					__next40pxDefaultSize
					onClick={ onTest }
					isBusy={ testing }
					disabled={ testing }
					accessibleWhenDisabled
				>
					{ __( 'Test connection', 'normalized-fields' ) }
				</Button>
			</div>
			<p className="nf-muted">
				{ __(
					'The test makes one attempt. While NF has paused the connection after repeated failures, it fails fast until the next try.',
					'normalized-fields'
				) }
			</p>
			<div role="status" aria-live="polite">
				{ result && (
					<p className={ result.ok ? undefined : 'nf-health__error' }>
						{ testText( result ) }
					</p>
				) }
			</div>
		</div>
	);
}

function SnippetCard( { providers } ) {
	const ids = Object.keys( providers );
	const [ form, setForm ] = useState( () =>
		formFor( ids.includes( 'mysql' ) ? 'mysql' : ids[ 0 ], providers )
	);
	const [ snippet, setSnippet ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const preset = providers[ form.provider ] ?? {};

	const pick = ( id ) => {
		setForm( formFor( id, providers ) );
		setSnippet( '' );
	};

	const generate = async () => {
		setBusy( true );
		try {
			const out = await apiFetch( {
				path: '/nf/v1/admin/backend/snippet',
				method: 'POST',
				data: snippetBody( form ),
			} );
			setSnippet( out.snippet );
			speak( __( 'The snippet is ready.', 'normalized-fields' ) );
		} catch ( error ) {
			setSnippet( '' );
			notify(
				'error',
				error?.message ??
					__( 'The snippet could not be made.', 'normalized-fields' )
			);
		}
		setBusy( false );
	};

	const copy = () =>
		(
			window.navigator.clipboard?.writeText( snippet ) ??
			Promise.reject( new Error( 'no clipboard' ) )
		)
			.then( () =>
				notify( 'success', __( 'Copied.', 'normalized-fields' ) )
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

	return (
		<div className="nf-card nf-tools__panel">
			<h2 className="nf-settings__title">
				{ __( 'Change the backend', 'normalized-fields' ) }
			</h2>
			<p>
				{ __(
					'NF never writes wp-config.php. Pick a provider, check the values and copy the lines into wp-config.php yourself. Set the password in the server environment as NF_PGSQL_PASSWORD, never in this screen.',
					'normalized-fields'
				) }
			</p>
			<div className="nf-tools__row">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Provider', 'normalized-fields' ) }
					value={ form.provider }
					options={ ids.map( ( id ) => ( {
						value: id,
						label: providers[ id ].label,
					} ) ) }
					onChange={ pick }
					help={ preset.hint }
				/>
			</div>
			{ preset.pgsql && (
				<div className="nf-tools__row">
					{ FIELDS.map( ( [ key, label ] ) => (
						<TextControl
							key={ key }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ label }
							value={ form[ key ] }
							onChange={ ( v ) =>
								setForm( ( f ) => ( { ...f, [ key ]: v } ) )
							}
						/>
					) ) }
				</div>
			) }
			<div className="nf-tools__row">
				<Button
					variant="primary"
					__next40pxDefaultSize
					onClick={ generate }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Make the snippet', 'normalized-fields' ) }
				</Button>
			</div>
			{ snippet && (
				<div className="nf-backend__snippet">
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __(
							'Lines for wp-config.php',
							'normalized-fields'
						) }
						value={ snippet }
						readOnly
						rows={ 10 }
					/>
					<div className="nf-tools__row">
						<Button
							variant="secondary"
							__next40pxDefaultSize
							onClick={ copy }
						>
							{ __( 'Copy', 'normalized-fields' ) }
						</Button>
					</div>
				</div>
			) }
		</div>
	);
}

export default function BackendScreen() {
	const [ data, setData ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ result, setResult ] = useState( null );

	useEffect( () => {
		apiFetch( { path: '/nf/v1/admin/backend' } )
			.then( setData )
			.catch( () => setFailed( true ) );
	}, [] );

	const test = async () => {
		setTesting( true );
		try {
			setResult(
				await apiFetch( {
					path: '/nf/v1/admin/backend/test',
					method: 'POST',
				} )
			);
		} catch {
			setResult( {
				ok: false,
				latency_ms: null,
				message: __(
					'The test could not be run.',
					'normalized-fields'
				),
			} );
		}
		// Reload: the test moves the breaker. A failed reload keeps the old status.
		try {
			setData( await apiFetch( { path: '/nf/v1/admin/backend' } ) );
		} catch {
			// Keep what is shown.
		}
		setTesting( false );
	};

	if ( failed ) {
		return (
			<section className="nf-admin__panel">
				<div className="nf-card nf-empty" role="alert">
					<p className="nf-empty__text">
						{ __(
							'The backend settings could not be loaded. On a network, only a network admin can see them.',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	if ( ! data ) {
		return (
			<section className="nf-admin__panel" aria-busy="true">
				<div className="nf-card nf-empty">
					<Spinner />
					<p className="nf-empty__text">
						{ __( 'Loading the backend…', 'normalized-fields' ) }
					</p>
				</div>
			</section>
		);
	}

	return (
		<section className="nf-admin__panel nf-tools">
			<StatusCard
				status={ data.status }
				onTest={ test }
				testing={ testing }
				result={ result }
			/>
			<SnippetCard providers={ data.providers } />
		</section>
	);
}
