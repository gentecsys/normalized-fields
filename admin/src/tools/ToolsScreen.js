import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { Icon, info } from '@wordpress/icons';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	collectionBadge,
	errorText,
	isActive,
	jobView,
	listIsCut,
	mismatchPaths,
	shouldGiveUp,
} from './toolsHelpers';

const POLL_MS = 3000;

const BADGE_LABELS = {
	'Skipped: flexible content': __(
		'Skipped: flexible content',
		'normalized-fields'
	),
	'Unknown field types': __( 'Unknown field types', 'normalized-fields' ),
	'Ready to port': __( 'Ready to port', 'normalized-fields' ),
};

const ERRORS = {
	'ACF or Secure Custom Fields was switched off while the job ran.': __(
		'ACF or Secure Custom Fields was switched off while the job ran.',
		'normalized-fields'
	),
	'It failed.': __( 'It failed.', 'normalized-fields' ),
	'No post type was given.': __(
		'No post type was given.',
		'normalized-fields'
	),
};

const translateError = ( code ) => errorText( code, ( t ) => ERRORS[ t ] ?? t );

function Stat( { value, label } ) {
	return (
		<div className="nf-stat">
			<span className="nf-stat__value">{ value }</span>
			<span className="nf-stat__label">{ label }</span>
		</div>
	);
}

function ScanReport( { report } ) {
	const totals = report.totals ?? {};
	const collections = report.collections ?? [];
	const offtype = report.offtype ?? [];
	return (
		<section aria-labelledby="nf-tools-scan">
			<h2 id="nf-tools-scan" className="nf-tools__heading">
				{ __( 'What a port would copy', 'normalized-fields' ) }
			</h2>
			<div className="nf-stats">
				<Stat
					value={ totals.collections ?? 0 }
					label={ __( 'Collections', 'normalized-fields' ) }
				/>
				<Stat
					value={ totals.portable ?? 0 }
					label={ __( 'Ready to port', 'normalized-fields' ) }
				/>
				<Stat
					value={ totals.skipped ?? 0 }
					label={ __( 'Skipped', 'normalized-fields' ) }
				/>
				<Stat
					value={ totals.fields ?? 0 }
					label={ __( 'Fields', 'normalized-fields' ) }
				/>
			</div>
			{ collections.length === 0 ? (
				<div className="nf-card nf-empty">
					<p className="nf-empty__text">
						{ __(
							'ACF has no field groups to port.',
							'normalized-fields'
						) }
					</p>
				</div>
			) : (
				<ul className="nf-tools__cards">
					{ collections.map( ( c ) => {
						const badge = collectionBadge( c );
						return (
							<li
								key={ c.key }
								className="nf-card nf-tools__card"
							>
								<div className="nf-tools__card-head">
									<h3 className="nf-tools__card-title">
										{ c.title || c.key }
									</h3>
									<span
										className={ `nf-badge nf-badge--${ badge.tone }` }
									>
										{ BADGE_LABELS[ badge.label ] }
									</span>
								</div>
								<p className="nf-tools__meta">
									{ sprintf(
										/* translators: 1: field count, 2: Series count, 3: nesting depth */
										__(
											'%1$d fields, %2$d Series, depth %3$d',
											'normalized-fields'
										),
										c.fields ?? 0,
										c.series ?? 0,
										c.depth ?? 0
									) }
								</p>
								{ ( c.unknown ?? [] ).length > 0 && (
									<p className="nf-tools__meta">
										{ __(
											'Unknown types:',
											'normalized-fields'
										) }{ ' ' }
										<code>{ c.unknown.join( ', ' ) }</code>
									</p>
								) }
							</li>
						);
					} ) }
				</ul>
			) }
			{ offtype.length > 0 && (
				<div className="nf-card nf-tools__offtype">
					<h3 className="nf-tools__card-title">
						{ __(
							'Scalar fields holding arrays',
							'normalized-fields'
						) }
					</h3>
					<p className="nf-tools__meta">
						{ __(
							'These fields have stored values of another shape than their type. Check them after the port.',
							'normalized-fields'
						) }
					</p>
					<ul className="nf-tools__plain">
						{ offtype.map( ( o ) => (
							<li key={ o.name }>
								<code>{ o.name }</code> ({ o.type }):{ ' ' }
								{ o.capped ? `${ o.arrays }+` : o.arrays }
							</li>
						) ) }
					</ul>
				</div>
			) }
		</section>
	);
}

function Mismatches( { view } ) {
	if ( view.mismatches === 0 ) {
		return null;
	}
	return (
		<div className="nf-tools__mismatches">
			<table className="nf-tools__table">
				<caption>
					{ sprintf(
						/* translators: %d: number of posts that differ */
						_n(
							'%d post differs from ACF',
							'%d posts differ from ACF',
							view.mismatches,
							'normalized-fields'
						),
						view.mismatches
					) }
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
							{ __( 'Differing paths', 'normalized-fields' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ view.list.map( ( m, i ) => (
						<tr key={ `${ m.object }-${ m.field }-${ i }` }>
							<td>{ String( m.object ) }</td>
							<td>
								<code>{ m.field }</code>
							</td>
							<td>
								<code>{ mismatchPaths( m ) }</code>
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
			{ listIsCut( view.mismatches, view.list.length ) && (
				<p className="nf-tools__meta">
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
		</div>
	);
}

function JobPanel( { action, view } ) {
	const verifying = action === 'verify';
	let status;
	if ( view.phase === 'failed' ) {
		status = sprintf(
			/* translators: %s: the error */
			__( 'The job stopped: %s', 'normalized-fields' ),
			translateError( view.error ) ||
				__( 'it failed.', 'normalized-fields' )
		);
	} else if ( view.phase === 'done' ) {
		status = verifying
			? sprintf(
					/* translators: 1: posts checked, 2: posts that differ */
					__(
						'Verified %1$d posts, %2$d differ.',
						'normalized-fields'
					),
					view.posts,
					view.mismatches
				)
			: sprintf(
					/* translators: 1: posts ported, 2: values copied */
					__(
						'Ported %1$d posts, %2$d values.',
						'normalized-fields'
					),
					view.posts,
					view.values
				);
	} else {
		status = sprintf(
			/* translators: %d: posts handled so far */
			__( '%d posts handled so far.', 'normalized-fields' ),
			view.posts
		);
	}
	return (
		<div className="nf-tools__job" role="status">
			<p className="nf-tools__job-text">
				{ isActive( view.phase ) && <Spinner /> } { status }
			</p>
			{ view.phase === 'stalled' && (
				<p className="nf-tools__meta">
					{ __(
						'The job has not moved for a while. Jobs run on WP-Cron, which only fires when the site gets visits. To run it now, use `wp nf port run` on the command line.',
						'normalized-fields'
					) }
				</p>
			) }
			{ verifying && view.phase === 'done' && (
				<Mismatches view={ view } />
			) }
			{ verifying && view.phase === 'failed' && (
				<Mismatches view={ view } />
			) }
		</div>
	);
}

function PortWizard() {
	const choices = window.nfAdmin?.site?.postTypes ?? [];
	const [ postType, setPostType ] = useState( choices[ 0 ]?.value ?? '' );
	const [ job, setJob ] = useState( null ); // { id, action, data, unchanged }
	const [ starting, setStarting ] = useState( false );
	const timer = useRef( 0 );
	const live = job?.id ?? '';

	const view = job ? jobView( job.data, job.unchanged ) : null;
	const active = view ? isActive( view.phase ) : false;

	useEffect( () => {
		if ( ! live || ! active ) {
			return undefined;
		}
		let stopped = false;
		let failures = 0;
		const poll = async () => {
			try {
				const data = await apiFetch( {
					path: `/nf/v1/admin/tools/jobs/${ live }`,
				} );
				if ( stopped ) {
					return;
				}
				failures = 0;
				setJob( ( prev ) => {
					if ( ! prev || prev.id !== live ) {
						return prev;
					}
					const before = Number( prev.data?.state?.posts ) || 0;
					const after = Number( data?.state?.posts ) || 0;
					return {
						...prev,
						data,
						unchanged:
							after === before && data?.status !== 'done'
								? prev.unchanged + 1
								: 0,
					};
				} );
			} catch ( error ) {
				failures++;
				if (
					! stopped &&
					shouldGiveUp( failures, error?.data?.status )
				) {
					stopped = true;
					// Stop for good: one message, controls come back.
					setJob( ( prev ) =>
						prev && prev.id === live
							? {
									...prev,
									data: {
										...( prev.data ?? {} ),
										error:
											error?.message ||
											__(
												'Could not read the job.',
												'normalized-fields'
											),
									},
								}
							: prev
					);
				}
			}
			if ( ! stopped ) {
				timer.current = window.setTimeout( poll, POLL_MS );
			}
		};
		timer.current = window.setTimeout( poll, POLL_MS );
		return () => {
			stopped = true;
			window.clearTimeout( timer.current );
		};
	}, [ live, active ] );

	const finished = view?.phase;
	useEffect( () => {
		if ( finished === 'done' ) {
			speak( __( 'The job is finished.', 'normalized-fields' ) );
		} else if ( finished === 'failed' ) {
			speak( __( 'The job failed.', 'normalized-fields' ), 'assertive' );
		}
	}, [ finished ] );

	const start = useCallback(
		async ( action ) => {
			setStarting( true );
			try {
				const { id } = await apiFetch( {
					path: '/nf/v1/admin/tools/port',
					method: 'POST',
					data: { action, post_type: postType },
				} );
				setJob( { id, action, data: null, unchanged: 0 } );
			} catch ( error ) {
				notify(
					'error',
					error?.message ||
						__(
							'The job could not be started.',
							'normalized-fields'
						)
				);
			}
			setStarting( false );
		},
		[ postType ]
	);

	return (
		<section
			aria-labelledby="nf-tools-port"
			className="nf-card nf-tools__wizard"
		>
			<h2 id="nf-tools-port" className="nf-tools__heading">
				{ __( 'Port and verify', 'normalized-fields' ) }
			</h2>
			<p className="nf-tools__meta">
				{ __(
					'Port copies the values of one post type from ACF into Normalized Fields. Verify then compares every value with what ACF returns.',
					'normalized-fields'
				) }
			</p>
			<div className="nf-tools__row">
				<SelectControl
					label={ __( 'Post type', 'normalized-fields' ) }
					value={ postType }
					options={ choices.map( ( c ) => ( {
						value: c.value,
						label: `${ c.label } (${ c.value })`,
					} ) ) }
					onChange={ setPostType }
					disabled={ active }
					__nextHasNoMarginBottom
				/>
				<Button
					variant="primary"
					onClick={ () => start( 'port' ) }
					disabled={ ! postType || active || starting }
					accessibleWhenDisabled
				>
					{ __( 'Port', 'normalized-fields' ) }
				</Button>
				<Button
					variant="secondary"
					onClick={ () => start( 'verify' ) }
					disabled={ ! postType || active || starting }
					accessibleWhenDisabled
				>
					{ __( 'Verify', 'normalized-fields' ) }
				</Button>
			</div>
			{ view && <JobPanel action={ job.action } view={ view } /> }
		</section>
	);
}

export default function ToolsScreen() {
	const [ report, setReport ] = useState( null );
	const [ state, setState ] = useState( 'loading' ); // loading, ready, no-acf, failed

	useEffect( () => {
		apiFetch( { path: '/nf/v1/admin/tools/scan' } )
			.then( ( response ) => {
				setReport( response );
				setState( 'ready' );
			} )
			.catch( ( error ) =>
				setState(
					error?.code === 'nf_acf_inactive' ? 'no-acf' : 'failed'
				)
			);
	}, [] );

	if ( state === 'loading' ) {
		return (
			<section className="nf-admin__panel" aria-busy="true">
				<Spinner />
			</section>
		);
	}

	if ( state === 'no-acf' ) {
		return (
			<section className="nf-admin__panel">
				<div className="nf-card nf-empty">
					<Icon
						className="nf-empty__icon"
						icon={ info }
						size={ 32 }
					/>
					<h2 className="nf-empty__title">
						{ __( 'Nothing to port from', 'normalized-fields' ) }
					</h2>
					<p className="nf-empty__text">
						{ __(
							'Porting reads from ACF or Secure Custom Fields, and neither is active. Activate one of them to scan and port your field groups.',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	if ( state === 'failed' ) {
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

	return (
		<section className="nf-admin__panel nf-tools">
			<ScanReport report={ report } />
			<PortWizard />
		</section>
	);
}
