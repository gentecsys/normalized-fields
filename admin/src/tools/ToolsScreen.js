import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { Icon, info } from '@wordpress/icons';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import SwitchPanel from './SwitchPanel';
import {
	advance,
	collectionStatus,
	isActive,
	jobView,
	MAX_MISSES,
	portableTypes,
} from './toolsHelpers';

const POLL_MS = 3000;

/** The last job, so that a reload finds it again. */
const REMEMBER = 'nf-tools-job';

const BADGES = {
	ready: [ 'success', __( 'Ready to port', 'normalized-fields' ) ],
	unknown: [ 'warning', __( 'Unknown field types', 'normalized-fields' ) ],
	skipped: [ 'warning', __( 'Skipped', 'normalized-fields' ) ],
};

const ERRORS = {
	acf_unavailable: __(
		'ACF was switched off while the job ran.',
		'normalized-fields'
	),
	no_post_type: __( 'No post type was given.', 'normalized-fields' ),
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
		return job?.id && job.postType
			? { ...job, data: null, unchanged: 0, misses: 0 }
			: null;
	} catch {
		return null;
	}
}

function Stat( { value, label } ) {
	return (
		<div className="nf-stat">
			<span className="nf-stat__value">{ value ?? 0 }</span>
			<span className="nf-stat__label">{ label }</span>
		</div>
	);
}

function Collection( { item } ) {
	const status = collectionStatus( item );
	const [ tone, label ] = BADGES[ status ];
	return (
		<li className="nf-card nf-tools__card">
			<div className="nf-tools__head">
				<h3 className="nf-tools__subtitle">
					{ item.title || item.key }
				</h3>
				<span className={ `nf-badge nf-badge--${ tone }` }>
					{ label }
				</span>
			</div>
			<p className="nf-muted">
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
				<p className="nf-muted">
					{ __(
						'Holds flexible content, which Normalized Fields does not support. ACF keeps the whole collection:',
						'normalized-fields'
					) }{ ' ' }
					<code>{ ( item.flexible ?? [] ).join( ', ' ) }</code>
				</p>
			) }
			{ status === 'unknown' && (
				<p className="nf-muted">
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
			className="nf-card nf-tools__panel"
			aria-labelledby="nf-tools-offtype"
		>
			<h2 id="nf-tools-offtype" className="nf-settings__title">
				{ __(
					'Values that do not fit their field type',
					'normalized-fields'
				) }
			</h2>
			<p className="nf-muted">
				{ __(
					'These fields hold lists where their type has a single value. The values are kept, but queries cannot filter by them.',
					'normalized-fields'
				) }
			</p>
			<table className="nf-tools__table">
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

function Mismatches( { view } ) {
	return (
		<>
			<table className="nf-tools__table">
				<caption className="screen-reader-text">
					{ __( 'Values that differ', 'normalized-fields' ) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Post', 'normalized-fields' ) }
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
								<a
									href={ `post.php?post=${ item.object }&action=edit` }
								>
									{ `#${ item.object }` }
								</a>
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
				<p className="nf-muted">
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
	const posts = sprintf(
		/* translators: %d: number of posts. */
		_n( '%d post', '%d posts', view.posts, 'normalized-fields' ),
		view.posts
	);
	if ( view.phase === 'failed' ) {
		return sprintf(
			/* translators: 1: number of posts ("3 posts"), 2: the error. */
			__( 'Stopped after %1$s. %2$s', 'normalized-fields' ),
			posts,
			ERRORS[ view.error ] ?? view.error
		);
	}
	if ( view.phase !== 'done' ) {
		return action === 'port'
			? sprintf(
					/* translators: %s: number of posts ("3 posts"). */
					__( 'Porting: %s so far.', 'normalized-fields' ),
					posts
				)
			: sprintf(
					/* translators: %s: number of posts ("3 posts"). */
					__( 'Verifying: %s so far.', 'normalized-fields' ),
					posts
				);
	}
	if ( action === 'port' ) {
		return sprintf(
			/* translators: 1: number of posts ("3 posts"), 2: number of values. */
			_n(
				'Ported %1$s, %2$d value. Verify it next.',
				'Ported %1$s, %2$d values. Verify them next.',
				view.values,
				'normalized-fields'
			),
			posts,
			view.values
		);
	}
	return view.mismatches === 0
		? sprintf(
				/* translators: %s: number of posts ("3 posts"). */
				__(
					'Verified %s: every value is the same as in ACF.',
					'normalized-fields'
				),
				posts
			)
		: sprintf(
				/* translators: 1: number of posts ("3 posts"), 2: number of values. */
				_n(
					'Verified %1$s: %2$d value differs from ACF. Port the post type again, then verify.',
					'Verified %1$s: %2$d values differ from ACF. Port the post type again, then verify.',
					view.mismatches,
					'normalized-fields'
				),
				posts,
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

function JobPanel( { job, view, typeLabel } ) {
	const { action, postType } = job;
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
		<div className={ `nf-tools__job nf-tools__job--${ jobTone( view ) }` }>
			<h3 className="nf-tools__subtitle">
				{ action === 'port'
					? sprintf(
							/* translators: %s: post type. */
							__( 'Port: %s', 'normalized-fields' ),
							typeLabel
						)
					: sprintf(
							/* translators: %s: post type. */
							__( 'Verify: %s', 'normalized-fields' ),
							typeLabel
						) }
			</h3>
			<p className="nf-tools__status">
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
						{ `wp nf port ${
							action === 'port' ? 'run' : 'verify'
						} --post-type=${ postType }` }
					</code>
				</p>
			) }
			{ view.list.length > 0 && ! isActive( phase ) && (
				<Mismatches view={ view } />
			) }
		</div>
	);
}

function PortWizard() {
	const types = portableTypes( window.nfAdmin?.site?.postTypes ?? [] );
	const [ job, setJob ] = useState( remembered );
	const [ postType, setPostType ] = useState(
		job?.postType ?? types[ 0 ]?.value ?? ''
	);
	const [ starting, setStarting ] = useState( false );
	const view = job && jobView( job.data, job.unchanged, job.misses );
	const active = Boolean( view ) && isActive( view.phase );
	const blocked = ! postType || active || starting;
	const verifyNext =
		job?.action === 'port' &&
		job.postType === postType &&
		view.phase === 'done';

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
				apiFetch( { path: `/nf/v1/admin/tools/jobs/${ job.id }` } )
					.then( ( data ) =>
						update( ( prev ) => advance( prev, data ) )
					)
					.catch( ( error ) => {
						if ( error?.code === 'nf_job_not_found' ) {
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
				path: '/nf/v1/admin/tools/port',
				method: 'POST',
				data: { action, post_type: postType },
			} );
			remember( { id, action, postType } );
			setJob( {
				id,
				action,
				postType,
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
			aria-labelledby="nf-tools-port"
			className="nf-card nf-tools__panel"
		>
			<h2 id="nf-tools-port" className="nf-settings__title">
				{ __( 'Port and verify', 'normalized-fields' ) }
			</h2>
			<p className="nf-muted">
				{ __(
					'Port copies the values of one post type from ACF into Normalized Fields; ACF keeps its own. Verify then compares every value. Both run in the background and can be repeated.',
					'normalized-fields'
				) }
			</p>
			<div className="nf-tools__row">
				<SelectControl
					label={ __( 'Post type', 'normalized-fields' ) }
					value={ postType }
					options={ types.map( ( type ) => ( {
						value: type.value,
						label: `${ type.label } (${ type.value })`,
					} ) ) }
					onChange={ setPostType }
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
					typeLabel={
						types.find( ( type ) => type.value === job.postType )
							?.label ?? job.postType
					}
				/>
			) }
		</section>
	);
}

export default function ToolsScreen() {
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		apiFetch( { path: '/nf/v1/admin/tools/scan' } )
			.then( setReport )
			.catch( ( e ) => setError( e?.code || 'failed' ) );
	}, [] );

	if ( error === 'nf_acf_inactive' ) {
		return (
			<section className="nf-admin__panel">
				<div className="nf-card nf-empty">
					<Icon
						className="nf-empty__icon"
						icon={ info }
						size={ 32 }
					/>
					<h2 className="nf-empty__title">
						{ __( 'ACF is not active', 'normalized-fields' ) }
					</h2>
					<p className="nf-empty__text">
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
			<section className="nf-admin__panel">
				<div className="nf-card nf-empty" role="alert">
					<p className="nf-empty__text">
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
			<section className="nf-admin__panel" aria-busy="true">
				<div className="nf-card nf-empty">
					<Spinner />
					<p className="nf-empty__text">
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
		<section className="nf-admin__panel nf-tools">
			<div className="nf-stats">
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
			{ totals.portable > 0 && <PortWizard /> }
			{ offtype.length > 0 && <OffType items={ offtype } /> }
			<SwitchPanel />
			<section aria-labelledby="nf-tools-scan">
				<h2 id="nf-tools-scan" className="nf-settings__title">
					{ __( 'What ACF has', 'normalized-fields' ) }
				</h2>
				{ collections.length === 0 ? (
					<p className="nf-muted">
						{ __(
							'ACF has no field groups.',
							'normalized-fields'
						) }
					</p>
				) : (
					<ul className="nf-tools__cards">
						{ collections.map( ( item ) => (
							<Collection key={ item.key } item={ item } />
						) ) }
					</ul>
				) }
			</section>
		</section>
	);
}
