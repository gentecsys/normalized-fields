import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { Icon, info } from '@wordpress/icons';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import { JOB_ERRORS } from './jobErrors';
import SwitchPanel from './SwitchPanel';
import SchemaPanel from './SchemaPanel';
import ContentPanel from './ContentPanel';
import DefinitionsPanel from './DefinitionsPanel';
import IntegrationsPanel from './IntegrationsPanel';
import MetaBackupPanel from './MetaBackupPanel';
import AiBulkPanel from './AiBulkPanel';
import {
	advance,
	collectionStatus,
	groupOptions,
	isActive,
	jobView,
	MAX_MISSES,
	objectLink,
} from './toolsHelpers';

const POLL_MS = 3000;

/** Every field group at once. */
const ALL = 'all';

/** The last job, so that a reload finds it again. */
const REMEMBER = 'nfields-tools-job';

const BADGES = {
	ready: [ 'success', __( 'Ready to port', 'normalized-fields' ) ],
	unknown: [ 'warning', __( 'Unknown field types', 'normalized-fields' ) ],
	skipped: [ 'warning', __( 'Skipped', 'normalized-fields' ) ],
};

function remember( job ) {
	try {
		if ( job ) {
			window.localStorage.setItem( REMEMBER, JSON.stringify( job ) );
		} else {
			window.localStorage.removeItem( REMEMBER );
		}
	} catch {}
}

function remembered() {
	try {
		const job = JSON.parse( window.localStorage.getItem( REMEMBER ) );
		return job?.id && job.group
			? { ...job, data: null, unchanged: 0, misses: 0 }
			: null;
	} catch {
		return null;
	}
}

function Stat( { value, label } ) {
	return (
		<div className="nfields-stat">
			<span className="nfields-stat__value">{ value ?? 0 }</span>
			<span className="nfields-stat__label">{ label }</span>
		</div>
	);
}

function Collection( { item } ) {
	const status = collectionStatus( item );
	const [ tone, label ] = BADGES[ status ];
	return (
		<li className="nfields-card nfields-tools__card">
			<div className="nfields-tools__head">
				<h3 className="nfields-tools__subtitle">
					{ item.title || item.key }
				</h3>
				<span className={ `nfields-badge nfields-badge--${ tone }` }>
					{ label }
				</span>
			</div>
			<p className="nfields-muted">
				{ sprintf(
					/* translators: %d: number of fields. */
					_n(
						'%d field',
						'%d fields',
						item.fields,
						'normalized-fields'
					),
					item.fields
				) }
				{ item.series > 0 &&
					' · ' +
						sprintf(
							/* translators: %d: number of Series (repeaters). */
							__( '%d Series', 'normalized-fields' ),
							item.series
						) }
			</p>
			{ status === 'skipped' && (
				<p className="nfields-muted">
					{ __(
						'Holds flexible content, which Normalized Fields does not support. ACF keeps the whole collection:',
						'normalized-fields'
					) }{ ' ' }
					<code>{ ( item.flexible ?? [] ).join( ', ' ) }</code>
				</p>
			) }
			{ status === 'unknown' && (
				<p className="nfields-muted">
					{ __(
						'Check the values of these types after the port:',
						'normalized-fields'
					) }{ ' ' }
					<code>{ item.unknown.join( ', ' ) }</code>
				</p>
			) }
		</li>
	);
}

function OffType( { items } ) {
	return (
		<section
			className="nfields-card nfields-tools__panel"
			aria-labelledby="nfields-tools-offtype"
		>
			<h2 id="nfields-tools-offtype" className="nfields-settings__title">
				{ __(
					'Values that do not fit their field type',
					'normalized-fields'
				) }
			</h2>
			<p className="nfields-muted">
				{ __(
					'These fields hold lists where their type has a single value. The values are kept, but queries cannot filter by them.',
					'normalized-fields'
				) }
			</p>
			<table className="nfields-tools__table">
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Field', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Type', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Values', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( item ) => (
						<tr key={ item.name }>
							<th scope="row">
								<code>{ item.name }</code>
							</th>
							<td>{ item.type }</td>
							<td>
								{ item.capped
									? `${ item.arrays }+`
									: item.arrays }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</section>
	);
}

const OBJECTS = {
	/* translators: %s: ID. */
	post: __( 'Post %s', 'normalized-fields' ),
	/* translators: %s: ID. */
	term: __( 'Term %s', 'normalized-fields' ),
	/* translators: %s: ID. */
	user: __( 'User %s', 'normalized-fields' ),
	/* translators: %s: ID. */
	comment: __( 'Comment %s', 'normalized-fields' ),
	/* translators: %s: ID of the options page. */
	option: __( 'Options page (%s)', 'normalized-fields' ),
};

function ObjectName( { object } ) {
	const { kind, id, href } = objectLink( object );
	// eslint-disable-next-line @wordpress/valid-sprintf -- The strings are in OBJECTS, with their comments.
	const name = sprintf( OBJECTS[ kind ], id );
	return href ? <a href={ href }>{ name }</a> : name;
}

/**
 * Objects by kind as text: "40 posts, 3 users".
 *
 * @param {Object} counts Number of objects by kind.
 * @return {string} Text.
 */
function countsText( counts ) {
	const label = {
		/* translators: %d: number of posts. */
		post: ( n ) => _n( '%d post', '%d posts', n, 'normalized-fields' ),
		/* translators: %d: number of terms. */
		term: ( n ) => _n( '%d term', '%d terms', n, 'normalized-fields' ),
		/* translators: %d: number of users. */
		user: ( n ) => _n( '%d user', '%d users', n, 'normalized-fields' ),
		comment: ( n ) =>
			/* translators: %d: number of comments. */
			_n( '%d comment', '%d comments', n, 'normalized-fields' ),
		option: ( n ) =>
			/* translators: %d: number of options pages. */
			_n( '%d options page', '%d options pages', n, 'normalized-fields' ),
	};
	const parts = Object.keys( label )
		.filter( ( kind ) => counts[ kind ] > 0 )
		.map( ( kind ) =>
			sprintf( label[ kind ]( counts[ kind ] ), counts[ kind ] )
		);
	return parts.join( ', ' ) || sprintf( label.post( 0 ), 0 );
}

function Mismatches( { view } ) {
	return (
		<>
			<table className="nfields-tools__table">
				<caption className="screen-reader-text">
					{ __( 'Values that differ', 'normalized-fields' ) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Found on', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Field', 'normalized-fields' ) }
						</th>
						<th scope="col">
							{ __( 'Where it differs', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ view.list.map( ( item ) => (
						<tr key={ `${ item.object }-${ item.field }` }>
							<td>
								<ObjectName object={ item.object } />
							</td>
							<td>
								<code>{ item.field }</code>
							</td>
							<td>
								<code>
									{ ( item.paths ?? [] ).join( ', ' ) }
								</code>
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
			{ view.mismatches > view.list.length && (
				<p className="nfields-muted">
					{ sprintf(
						/* translators: 1: entries shown, 2: total */
						__(
							'Showing the first %1$d of %2$d.',
							'normalized-fields'
						),
						view.list.length,
						view.mismatches
					) }
				</p>
			) }
		</>
	);
}

/**
 * The state of a job as one sentence.
 *
 * @param {string} action `port` or `verify`.
 * @param {Object} view   View from `jobView()`.
 * @return {string} Text.
 */
function statusText( action, view ) {
	if ( view.phase === 'lost' ) {
		return __(
			'The status could not be read. The job goes on; reload the page to look again.',
			'normalized-fields'
		);
	}
	const found = countsText( view.counts );
	if ( view.phase === 'failed' ) {
		return sprintf(
			/* translators: 1: what was done ("3 posts, 1 user"), 2: the error. */
			__( 'Stopped after %1$s. %2$s', 'normalized-fields' ),
			found,
			JOB_ERRORS[ view.error ] ?? view.error
		);
	}
	if ( view.phase !== 'done' ) {
		return action === 'port'
			? sprintf(
					/* translators: %s: what was done ("3 posts, 1 user"). */
					__( 'Porting: %s so far.', 'normalized-fields' ),
					found
				)
			: sprintf(
					/* translators: %s: what was done ("3 posts, 1 user"). */
					__( 'Verifying: %s so far.', 'normalized-fields' ),
					found
				);
	}
	if ( view.objects === 0 ) {
		return __(
			'ACF holds no values for this, so there is nothing to port.',
			'normalized-fields'
		);
	}
	if ( action === 'port' ) {
		return sprintf(
			/* translators: 1: number of values, 2: where they are ("3 posts, 1 user"). */
			_n(
				'Ported %1$d value from %2$s. Verify it next.',
				'Ported %1$d values from %2$s. Verify them next.',
				view.values,
				'normalized-fields'
			),
			view.values,
			found
		);
	}
	return view.mismatches === 0
		? sprintf(
				/* translators: %s: what was compared ("3 posts, 1 user"). */
				__(
					'Verified %s: every value is the same as in ACF.',
					'normalized-fields'
				),
				found
			)
		: sprintf(
				/* translators: 1: what was compared ("3 posts, 1 user"), 2: number of values. */
				_n(
					'Verified %1$s: %2$d value differs from ACF. Port again, then verify.',
					'Verified %1$s: %2$d values differ from ACF. Port again, then verify.',
					view.mismatches,
					'normalized-fields'
				),
				found,
				view.mismatches
			);
}

function jobTone( view ) {
	if ( view.phase === 'failed' ) {
		return 'error';
	}
	if ( view.phase === 'done' ) {
		return view.mismatches > 0 ? 'warning' : 'success';
	}
	return 'info';
}

function JobPanel( { job, view, label } ) {
	const { action, group } = job;
	const text = statusText( action, view );
	const { phase } = view;

	// The end and a stall are announced; the count so far is not, it changes every few seconds.
	useEffect( () => {
		if ( phase !== 'running' ) {
			speak( text, phase === 'failed' ? 'assertive' : 'polite' );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ phase ] );

	return (
		<div
			className={ `nfields-tools__job nfields-tools__job--${ jobTone( view ) }` }
		>
			<h3 className="nfields-tools__subtitle">
				{ action === 'port'
					? sprintf(
							/* translators: %s: field group. */
							__( 'Port: %s', 'normalized-fields' ),
							label
						)
					: sprintf(
							/* translators: %s: field group. */
							__( 'Verify: %s', 'normalized-fields' ),
							label
						) }
			</h3>
			<p className="nfields-tools__status">
				{ isActive( phase ) && <Spinner /> }
				{ text }
			</p>
			{ phase === 'stalled' && (
				<p>
					{ __(
						'The job has not moved for a while. It runs on WP-Cron, which needs visits to the site. You can also run it on the command line:',
						'normalized-fields'
					) }{ ' ' }
					<code>
						{ `wp nfields port ${
							action === 'port' ? 'run' : 'verify'
						} --group=${ group }` }
					</code>
				</p>
			) }
			{ view.unsupported > 0 && ! isActive( phase ) && (
				<p>
					{ sprintf(
						/* translators: %d: number of options pages. */
						_n(
							'%d options page was left out: it stores its values under an ID of its own, which Normalized Fields does not support.',
							'%d options pages were left out: they store their values under IDs of their own, which Normalized Fields does not support.',
							view.unsupported,
							'normalized-fields'
						),
						view.unsupported
					) }
				</p>
			) }
			{ view.list.length > 0 && ! isActive( phase ) && (
				<Mismatches view={ view } />
			) }
		</div>
	);
}

function PortWizard( { collections } ) {
	const groups = [
		{
			value: ALL,
			label: __( 'All field groups', 'normalized-fields' ),
		},
		...groupOptions( collections ),
	];
	const labelOf = ( key ) =>
		groups.find( ( { value } ) => value === key )?.label;
	const [ job, setJob ] = useState( remembered );
	const [ group, setGroup ] = useState(
		labelOf( job?.group ) ? job.group : ALL
	);
	const [ starting, setStarting ] = useState( false );
	const view = job && jobView( job.data, job.unchanged, job.misses );
	const active = Boolean( view ) && isActive( view.phase );
	const blocked = active || starting;
	const verifyNext =
		job?.action === 'port' &&
		job.group === group &&
		view.phase === 'done' &&
		view.objects > 0;

	// Ask again after every answer, until the job has ended.
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		let stopped = false;
		const update = ( change ) => {
			if ( ! stopped ) {
				setJob( change );
			}
		};
		const timer = window.setTimeout(
			() =>
				apiFetch( { path: `/nfields/v1/admin/tools/jobs/${ job.id }` } )
					.then( ( data ) =>
						update( ( prev ) => advance( prev, data ) )
					)
					.catch( ( error ) => {
						if ( error?.code === 'nfields_job_not_found' ) {
							remember( null );
							update( null );
						} else {
							update( ( prev ) => ( {
								...prev,
								misses: Math.min( prev.misses + 1, MAX_MISSES ),
							} ) );
						}
					} ),
			job.data || job.misses ? POLL_MS : 0
		);
		return () => {
			stopped = true;
			window.clearTimeout( timer );
		};
	}, [ job, active ] );

	const start = async ( action ) => {
		setStarting( true );
		try {
			const { id } = await apiFetch( {
				path: '/nfields/v1/admin/tools/port',
				method: 'POST',
				data: { action, group },
			} );
			remember( { id, action, group } );
			setJob( {
				id,
				action,
				group,
				data: null,
				unchanged: 0,
				misses: 0,
			} );
			speak(
				action === 'port'
					? __( 'The port has started.', 'normalized-fields' )
					: __( 'The verify has started.', 'normalized-fields' )
			);
		} catch ( error ) {
			notify(
				'error',
				error?.message ||
					__( 'The job could not be started.', 'normalized-fields' )
			);
		}
		setStarting( false );
	};

	return (
		<section
			aria-labelledby="nfields-tools-port"
			className="nfields-card nfields-tools__panel"
		>
			<h2 id="nfields-tools-port" className="nfields-settings__title">
				{ __( 'Port ACF field groups', 'normalized-fields' ) }
			</h2>
			<p className="nfields-muted">
				{ __(
					'Port copies the values of a field group from ACF into Normalized Fields, wherever the group has values: posts, terms, users, comments and options pages. Only the field values are copied; the content itself does not change, and ACF keeps its own values. Verify then compares them. Both run in the background and can be repeated.',
					'normalized-fields'
				) }
			</p>
			<div className="nfields-tools__row">
				<SelectControl
					label={ __( 'ACF field group', 'normalized-fields' ) }
					value={ group }
					options={ groups }
					onChange={ setGroup }
					disabled={ active }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<Button
					variant={ verifyNext ? 'secondary' : 'primary' }
					onClick={ () => start( 'port' ) }
					disabled={ blocked }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ __( 'Port', 'normalized-fields' ) }
				</Button>
				<Button
					variant={ verifyNext ? 'primary' : 'secondary' }
					onClick={ () => start( 'verify' ) }
					disabled={ blocked }
					accessibleWhenDisabled
					__next40pxDefaultSize
				>
					{ __( 'Verify', 'normalized-fields' ) }
				</Button>
			</div>
			{ view && (
				<JobPanel
					key={ job.id }
					job={ job }
					view={ view }
					label={ labelOf( job.group ) ?? job.group }
				/>
			) }
		</section>
	);
}

export default function ToolsScreen() {
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		apiFetch( { path: '/nfields/v1/admin/tools/scan' } )
			.then( setReport )
			.catch( ( e ) => setError( e?.code || 'failed' ) );
	}, [] );

	if ( error === 'nfields_acf_inactive' ) {
		return (
			<section className="nfields-admin__panel nfields-tools">
				<SchemaPanel />
				<DefinitionsPanel />
				<ContentPanel />
				<IntegrationsPanel />
				<MetaBackupPanel />
				<AiBulkPanel />
				<div className="nfields-card nfields-empty">
					<Icon
						className="nfields-empty__icon"
						icon={ info }
						size={ 32 }
					/>
					<h2 className="nfields-empty__title">
						{ __( 'ACF is not active', 'normalized-fields' ) }
					</h2>
					<p className="nfields-empty__text">
						{ __(
							'These tools copy values from ACF or Secure Custom Fields into Normalized Fields. If this site has such values, activate that plugin first. Otherwise there is nothing to do here.',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	if ( error ) {
		return (
			<section className="nfields-admin__panel">
				<div className="nfields-card nfields-empty" role="alert">
					<p className="nfields-empty__text">
						{ __(
							'The scan could not be loaded. Reload the page to try again.',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	if ( ! report ) {
		return (
			<section className="nfields-admin__panel" aria-busy="true">
				<div className="nfields-card nfields-empty">
					<Spinner />
					<p className="nfields-empty__text">
						{ __(
							'Scanning the ACF field groups…',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	const { totals, collections, offtype } = report;
	return (
		<section className="nfields-admin__panel nfields-tools">
			<div className="nfields-stats">
				<Stat
					value={ totals.collections }
					label={ __( 'ACF field groups', 'normalized-fields' ) }
				/>
				<Stat
					value={ totals.portable }
					label={ __( 'Can be ported', 'normalized-fields' ) }
				/>
				<Stat
					value={ totals.skipped }
					label={ __( 'Skipped', 'normalized-fields' ) }
				/>
				<Stat
					value={ totals.fields }
					label={ __( 'Fields', 'normalized-fields' ) }
				/>
			</div>
			{ totals.portable > 0 && (
				<PortWizard collections={ collections } />
			) }
			{ offtype.length > 0 && <OffType items={ offtype } /> }
			<SwitchPanel />
			<MetaBackupPanel />
			<IntegrationsPanel />
			<SchemaPanel canImportHere={ false } />
			<DefinitionsPanel />
			<section aria-labelledby="nfields-tools-scan">
				<h2 id="nfields-tools-scan" className="nfields-settings__title">
					{ __( 'What ACF has', 'normalized-fields' ) }
				</h2>
				{ collections.length === 0 ? (
					<p className="nfields-muted">
						{ __(
							'ACF has no field groups.',
							'normalized-fields'
						) }
					</p>
				) : (
					<ul className="nfields-tools__cards">
						{ collections.map( ( item ) => (
							<Collection key={ item.key } item={ item } />
						) ) }
					</ul>
				) }
			</section>
		</section>
	);
}
