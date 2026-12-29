import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import { JOB_ERRORS } from '../tools/jobErrors';
import { buildChecks, whenSeconds } from './healthHelpers';

const JOB_NAMES = {
	pivot_rebuild: __( 'Fill query columns', 'normalized-fields' ),
	count_recompute: __( 'Refresh counts', 'normalized-fields' ),
	count_cache_cleanup: __( 'Clean up old counts', 'normalized-fields' ),
	mirror_drift: __( 'Check postmeta mirror', 'normalized-fields' ),
	field_purge: __( 'Delete values of removed fields', 'normalized-fields' ),
	port_group: __( 'Port from ACF', 'normalized-fields' ),
	port_posts: __( 'Port from ACF', 'normalized-fields' ),
	port_objects: __( 'Port from ACF', 'normalized-fields' ),
	verify_group: __( 'Compare with ACF', 'normalized-fields' ),
	port_verify: __( 'Compare with ACF', 'normalized-fields' ),
	post_type_posts: __( 'Move or trash post type posts', 'normalized-fields' ),
};

const JOB_STATUS = {
	queued: [ 'neutral', __( 'In progress', 'normalized-fields' ) ],
	done: [ 'success', __( 'Done', 'normalized-fields' ) ],
	failed: [ 'error', __( 'Failed', 'normalized-fields' ) ],
};

function Badge( { tone, children } ) {
	return (
		<span className={ `nfields-badge nfields-badge--${ tone }` }>
			{ children }
		</span>
	);
}

function Jobs( { jobs, busy, onRefresh } ) {
	return (
		<div className="nfields-card nfields-tools__panel">
			<div className="nfields-tools__head">
				<h2 className="nfields-settings__title">
					{ __( 'Recent background jobs', 'normalized-fields' ) }
				</h2>
				<Button
					variant="secondary"
					onClick={ onRefresh }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ __( 'Refresh', 'normalized-fields' ) }
				</Button>
			</div>
			{ jobs.length === 0 ? (
				<p className="nfields-muted">
					{ __( 'No job has run yet.', 'normalized-fields' ) }
				</p>
			) : (
				<table className="nfields-tools__table nfields-health__jobs">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Job', 'normalized-fields' ) }
							</th>
							<th scope="col">
								{ __( 'State', 'normalized-fields' ) }
							</th>
							<th scope="col">
								{ __( 'Steps', 'normalized-fields' ) }
							</th>
							<th scope="col">
								{ __( 'Last update', 'normalized-fields' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ jobs.map( ( job ) => (
							<tr key={ job.id }>
								<th scope="row">
									{ JOB_NAMES[ job.key ] ?? job.key }
									{ job.about && (
										<>
											{ ' ' }
											<code>{ job.about }</code>
										</>
									) }
									{ job.error && (
										<span className="nfields-health__error">
											{ sprintf(
												/* translators: %s: error message. */
												__(
													'Error: %s',
													'normalized-fields'
												),
												JOB_ERRORS[ job.error ] ??
													job.error
											) }
										</span>
									) }
								</th>
								<td>
									<Badge
										tone={
											JOB_STATUS[ job.status ]?.[ 0 ] ??
											'neutral'
										}
									>
										{ JOB_STATUS[ job.status ]?.[ 1 ] ??
											job.status }
									</Badge>
								</td>
								<td>{ job.steps }</td>
								<td>{ whenSeconds( job.updated ) }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</div>
	);
}

export default function HealthScreen() {
	const [ health, setHealth ] = useState( null );
	const [ failed, setFailed ] = useState( false );

	const [ busy, setBusy ] = useState( false );

	const load = () => apiFetch( { path: '/nfields/v1/admin/health' } );

	useEffect( () => {
		load()
			.then( setHealth )
			.catch( () => setFailed( true ) );
	}, [] );

	const refresh = async () => {
		setBusy( true );
		try {
			setHealth( await load() );
			speak(
				__( 'The health report is up to date.', 'normalized-fields' )
			);
		} catch {
			notify(
				'error',
				__(
					'The health report could not be loaded.',
					'normalized-fields'
				)
			);
		}
		setBusy( false );
	};

	if ( failed ) {
		return (
			<section className="nfields-admin__panel">
				<div className="nfields-card nfields-empty" role="alert">
					<p className="nfields-empty__text">
						{ __(
							'The health report could not be loaded. Reload the page to try again.',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	if ( ! health ) {
		return (
			<section className="nfields-admin__panel" aria-busy="true">
				<div className="nfields-card nfields-empty">
					<Spinner />
					<p className="nfields-empty__text">
						{ __(
							'Loading the health report…',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}

	return (
		<section className="nfields-admin__panel nfields-tools">
			<ul className="nfields-tools__cards nfields-health__checks">
				{ buildChecks( health ).map( ( check ) => (
					<li
						key={ check.id }
						className="nfields-card nfields-tools__card"
					>
						<div className="nfields-tools__head">
							<h2 className="nfields-tools__subtitle">
								{ check.title }
							</h2>
							<Badge tone={ check.tone }>{ check.label }</Badge>
						</div>
						<p>
							{ check.text }
							{ check.command && (
								<>
									{ ' ' }
									<code>{ check.command }</code>
								</>
							) }
						</p>
					</li>
				) ) }
			</ul>
			<Jobs
				jobs={ health.jobs ?? [] }
				busy={ busy }
				onRefresh={ refresh }
			/>
		</section>
	);
}
