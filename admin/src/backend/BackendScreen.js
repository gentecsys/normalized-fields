import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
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
	copyActive,
	copyBadge,
	copyBlocker,
	copyPercent,
	copyProgressText,
	copyStateText,
	cutoverSteps,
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
		<span className={ `nfields-badge nfields-badge--${ tone }` }>
			{ children }
		</span>
	);
}

function StatusCard( { status, onTest, testing, result } ) {
	const badge = backendBadge( status );
	const rows = settingRows( status.settings );
	return (
		<div className="nfields-card nfields-tools__panel">
			<div className="nfields-tools__head">
				<h2 className="nfields-settings__title">
					{ __( 'Active backend', 'normalized-fields' ) }
				</h2>
				<Badge tone={ badge.tone }>{ badge.label }</Badge>
			</div>
			{ status.error && (
				<p className="nfields-health__error" role="alert">
					{ status.error }
				</p>
			) }
			{ status.backend === 'pgsql' || status.configured ? (
				<table className="nfields-tools__table">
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
										<span className="nfields-muted">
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
			<p className="nfields-muted">{ status.fpm_note }</p>
			<div className="nfields-tools__row">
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
			<p className="nfields-muted">
				{ __(
					'The test makes one attempt. While NF has paused the connection after repeated failures, it fails fast until the next try.',
					'normalized-fields'
				) }
			</p>
			<div role="status" aria-live="polite">
				{ result && (
					<p
						className={
							result.ok ? undefined : 'nfields-health__error'
						}
					>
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
				path: '/nfields/v1/admin/backend/snippet',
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
		<div className="nfields-card nfields-tools__panel">
			<h2 className="nfields-settings__title">
				{ __( 'Change the backend', 'normalized-fields' ) }
			</h2>
			<p>
				{ __(
					'NF never writes wp-config.php. Pick a provider, check the values and copy the lines into wp-config.php yourself. Set the password in the server environment as NFIELDS_PGSQL_PASSWORD, never in this screen.',
					'normalized-fields'
				) }
			</p>
			<div className="nfields-tools__row">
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
				<div className="nfields-tools__row">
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
			<div className="nfields-tools__row">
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
				<div className="nfields-backend__snippet">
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
					<div className="nfields-tools__row">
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

const DIRECTIONS = [
	[ 'from-mysql', __( 'MySQL to PostgreSQL', 'normalized-fields' ) ],
	[ 'to-mysql', __( 'PostgreSQL to MySQL', 'normalized-fields' ) ],
];

function CopyRow( { direction, label, copy, blocker, busy, onStart } ) {
	const badge = copyBadge( copy );
	const percent = copyPercent( copy );
	const active = copyActive( copy );
	return (
		<li className="nfields-backend__copy">
			<div className="nfields-tools__head">
				<h3 className="nfields-settings__subtitle">{ label }</h3>
				<Badge tone={ badge.tone }>{ badge.label }</Badge>
			</div>
			{ ( active || copy?.status === 'done' ) && (
				<progress
					className="nfields-backend__progress"
					max="100"
					value={ percent }
					aria-label={ sprintf(
						/* translators: %s: direction, for example "MySQL to PostgreSQL". */
						__( 'Progress of the copy, %s', 'normalized-fields' ),
						label
					) }
				/>
			) }
			<p className={ copy?.error ? 'nfields-health__error' : undefined }>
				{ copyProgressText( copy ) }
			</p>
			{ copy?.list?.length > 0 && (
				<ul className="nfields-backend__list">
					{ copy.list.map( ( line ) => (
						<li key={ line }>
							<code>{ line }</code>
						</li>
					) ) }
				</ul>
			) }
			<div className="nfields-tools__row">
				<Button
					variant="secondary"
					__next40pxDefaultSize
					onClick={ () => onStart( direction ) }
					isBusy={ busy === direction }
					disabled={
						!! busy || active || blocker !== '' || !! copy?.ok
					}
					accessibleWhenDisabled
				>
					{ copy
						? __( 'Copy again', 'normalized-fields' )
						: __( 'Start the copy', 'normalized-fields' ) }
				</Button>
			</div>
			{ copy?.ok && (
				<>
					<h4 className="nfields-settings__subtitle">
						{ __( 'Cutover', 'normalized-fields' ) }
					</h4>
					<ol>
						{ cutoverSteps( direction ).map( ( step ) => (
							<li key={ step }>{ step }</li>
						) ) }
					</ol>
				</>
			) }
		</li>
	);
}

function CopyCard() {
	const [ ready, setReady ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const copies = ready?.copies;
	const polling =
		!! copies && Object.values( copies ).some( ( c ) => copyActive( c ) );

	const load = () =>
		apiFetch( { path: '/nfields/v1/admin/backend/copy' } )
			.then( ( out ) => {
				setReady( out );
				setFailed( false );
			} )
			.catch( () => setFailed( true ) );

	useEffect( () => {
		load();
	}, [] );

	useEffect( () => {
		if ( ! polling ) {
			return undefined;
		}
		const timer = window.setTimeout( load, 3000 );
		return () => window.clearTimeout( timer );
	}, [ polling, ready ] );

	const start = async ( direction ) => {
		setBusy( direction );
		try {
			await apiFetch( {
				path: '/nfields/v1/admin/backend/copy',
				method: 'POST',
				data: { direction },
			} );
			speak(
				__(
					'The copy is queued. It moves as often as WP-Cron runs.',
					'normalized-fields'
				)
			);
			await load();
		} catch ( error ) {
			notify(
				'error',
				error?.message ??
					__( 'The copy could not be started.', 'normalized-fields' )
			);
		}
		setBusy( '' );
	};

	if ( failed && ! ready ) {
		return (
			<div className="nfields-card nfields-tools__panel">
				<p className="nfields-health__error" role="alert">
					{ __(
						'The copy status could not be loaded.',
						'normalized-fields'
					) }
				</p>
			</div>
		);
	}
	if ( ! ready ) {
		return null;
	}
	const blocker = copyBlocker( ready );
	return (
		<div className="nfields-card nfields-tools__panel">
			<h2 className="nfields-settings__title">
				{ __( 'Copy the data', 'normalized-fields' ) }
			</h2>
			<p>
				{ __(
					'Copies every NF table of this site to the other database, then compares each row. The target must be empty and writes must stay paused until you have switched.',
					'normalized-fields'
				) }
				{ ready.multisite &&
					' ' +
						__(
							'On a network, run it once for each site.',
							'normalized-fields'
						) }
			</p>
			<p className="nfields-muted">
				{ __(
					'A copy needs an empty target. After a stopped copy, empty the target tables (or use a new database) before you start again.',
					'normalized-fields'
				) }
			</p>
			<p className="nfields-muted">
				{ __(
					'The copy runs on WP-Cron and moves only as often as cron fires. See docs/cron.md.',
					'normalized-fields'
				) }
			</p>
			{ blocker !== '' && (
				<p className="nfields-health__error" role="status">
					{ blocker }
				</p>
			) }
			<ul className="nfields-backend__copies">
				{ DIRECTIONS.map( ( [ direction, label ] ) => (
					<CopyRow
						key={ direction }
						direction={ direction }
						label={ label }
						copy={ ready.copies?.[ direction ] ?? null }
						blocker={ blocker }
						busy={ busy }
						onStart={ start }
					/>
				) ) }
			</ul>
		</div>
	);
}

export default function BackendScreen() {
	const [ data, setData ] = useState( null );
	const [ failed, setFailed ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ result, setResult ] = useState( null );

	useEffect( () => {
		apiFetch( { path: '/nfields/v1/admin/backend' } )
			.then( setData )
			.catch( () => setFailed( true ) );
	}, [] );

	const test = async () => {
		setTesting( true );
		try {
			setResult(
				await apiFetch( {
					path: '/nfields/v1/admin/backend/test',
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
			setData( await apiFetch( { path: '/nfields/v1/admin/backend' } ) );
		} catch {
			// Keep what is shown.
		}
		setTesting( false );
	};

	if ( failed ) {
		return (
			<section className="nfields-admin__panel">
				<div className="nfields-card nfields-empty" role="alert">
					<p className="nfields-empty__text">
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
			<section className="nfields-admin__panel" aria-busy="true">
				<div className="nfields-card nfields-empty">
					<Spinner />
					<p className="nfields-empty__text">
						{ __( 'Loading the backend…', 'normalized-fields' ) }
					</p>
				</div>
			</section>
		);
	}

	return (
		<section className="nfields-admin__panel nfields-tools">
			<StatusCard
				status={ data.status }
				onTest={ test }
				testing={ testing }
				result={ result }
			/>
			<SnippetCard providers={ data.providers } />
			<CopyCard />
		</section>
	);
}
