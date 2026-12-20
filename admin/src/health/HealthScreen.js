import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Spinner } from '@wordpress/components';
import { buildChecks, whenSeconds } from './healthHelpers';

const BADGE_TONES = {
	success: 'success',
	warning: 'warning',
	error: 'error',
};

const JOB_STATUS = {
	queued: __( 'Queued', 'normalized-fields' ),
	running: __( 'Running', 'normalized-fields' ),
	blocked: __( 'Waiting for the update', 'normalized-fields' ),
	done: __( 'Done', 'normalized-fields' ),
	failed: __( 'Failed', 'normalized-fields' ),
};

function Jobs( { jobs } ) {
	return (
		<div className="nf-card nf-tools__panel">
			<h2 id="nf-health-jobs" className="nf-settings__title">
				{ __( 'Recent background jobs', 'normalized-fields' ) }
			</h2>
			{ jobs.length === 0 ? (
				<p className="nf-muted">
					{ __( 'No job has run yet.', 'normalized-fields' ) }
				</p>
			) : (
				<table className="nf-health__jobs">
					<caption className="screen-reader-text">
						{ __( 'Recent background jobs', 'normalized-fields' ) }
					</caption>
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
									<code>{ job.id }</code>
									{ job.error && (
										<span className="nf-health__error">
											{ sprintf(
												/* translators: %s: error message. */
												__(
													'Error: %s',
													'normalized-fields'
												),
												job.error
											) }
										</span>
									) }
								</th>
								<td>
									{ JOB_STATUS[ job.status ] ?? job.status }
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

	useEffect( () => {
		apiFetch( { path: '/nf/v1/admin/health' } )
			.then( setHealth )
			.catch( () => setFailed( true ) );
	}, [] );

	if ( failed ) {
		return (
			<section className="nf-admin__panel">
				<div className="nf-card nf-empty" role="alert">
					<p className="nf-empty__text">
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
			<section className="nf-admin__panel" aria-busy="true">
				<div className="nf-card nf-empty">
					<Spinner />
					<p className="nf-empty__text">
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
		<section className="nf-admin__panel nf-tools">
			<ul className="nf-tools__cards nf-health__checks">
				{ buildChecks( health ).map( ( check ) => (
					<li key={ check.id } className="nf-card nf-tools__card">
						<div className="nf-tools__head">
							<h2 className="nf-tools__subtitle">
								{ check.title }
							</h2>
							<span
								className={ `nf-badge nf-badge--${
									BADGE_TONES[ check.tone ]
								}` }
							>
								{ check.label }
							</span>
						</div>
						<p>{ check.text }</p>
					</li>
				) ) }
			</ul>
			<Jobs jobs={ health.jobs ?? [] } />
		</section>
	);
}
