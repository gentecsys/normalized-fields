import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * A date and time from a Unix timestamp in seconds, or an empty string.
 *
 * @param {number} seconds Timestamp.
 * @return {string} Local date and time.
 */
export function whenSeconds( seconds ) {
	return seconds > 0 ? new Date( seconds * 1000 ).toLocaleString() : '';
}

/**
 * Job counts by state: running work, failed work and the rest.
 *
 * @param {Object[]} jobs Jobs from the route.
 * @return {{active:number,failed:number,done:number}} Counts.
 */
export function jobCounts( jobs ) {
	const list = Array.isArray( jobs ) ? jobs : [];
	return {
		active: list.filter( ( j ) =>
			[ 'queued', 'running', 'blocked' ].includes( j.status )
		).length,
		failed: list.filter( ( j ) => j.status === 'failed' ).length,
		done: list.filter( ( j ) => j.status === 'done' ).length,
	};
}

/**
 * The checks the screen shows, one per area. Tones: success, warning, error.
 *
 * @param {Object} health Answer of `nf/v1/admin/health`.
 * @return {{id:string,tone:string,label:string,title:string,text:string}[]} Checks.
 */
export function buildChecks( health ) {
	if ( ! health ) {
		return [];
	}
	const { schema = {}, cron = {}, cache = {}, slots = {} } = health;
	const counts = jobCounts( health.jobs );
	const checks = [];

	if ( schema.up_to_date ) {
		checks.push( {
			id: 'schema',
			tone: 'success',
			label: __( 'Up to date', 'normalized-fields' ),
			title: __( 'Database schema', 'normalized-fields' ),
			text: sprintf(
				/* translators: %d: schema version number. */
				__( 'Schema version %d is installed.', 'normalized-fields' ),
				schema.installed
			),
		} );
	} else {
		checks.push( {
			id: 'schema',
			tone: 'error',
			label: schema.failed
				? __( 'Upgrade failed', 'normalized-fields' )
				: __( 'Update needed', 'normalized-fields' ),
			title: __( 'Database schema', 'normalized-fields' ),
			text: sprintf(
				/* translators: 1: installed schema version, 2: version this release needs. */
				__(
					'Version %1$d is installed and this release needs %2$d. Until it is updated, Normalized Fields does not write. Run the update with the button in the admin notice or with `wp nf upgrade`.',
					'normalized-fields'
				),
				schema.installed,
				schema.current
			),
		} );
	}

	if ( schema.resync ) {
		checks.push( {
			id: 'resync',
			tone: 'warning',
			label: __( 'Re-sync pending', 'normalized-fields' ),
			title: __( 'Skipped saves', 'normalized-fields' ),
			text: schema.resync.all
				? __(
						'Some ACF saves were skipped while the schema was behind. They are copied again after the update.',
						'normalized-fields'
					)
				: sprintf(
						/* translators: %d: number of objects. */
						_n(
							'%d object had a save skipped while the schema was behind. It is copied again after the update.',
							'%d objects had a save skipped while the schema was behind. They are copied again after the update.',
							schema.resync.count,
							'normalized-fields'
						),
						schema.resync.count
					),
		} );
	}

	let jobTone = 'success';
	let jobLabel = __( 'Idle', 'normalized-fields' );
	let jobText = __( 'No background jobs are waiting.', 'normalized-fields' );
	if ( counts.failed > 0 ) {
		jobTone = 'error';
		jobLabel = __( 'Failed jobs', 'normalized-fields' );
		jobText = sprintf(
			/* translators: %d: number of jobs. */
			_n(
				'%d background job has failed. Its error is listed below.',
				'%d background jobs have failed. Their errors are listed below.',
				counts.failed,
				'normalized-fields'
			),
			counts.failed
		);
	} else if ( counts.active > 0 ) {
		jobTone = 'warning';
		jobLabel = __( 'Running', 'normalized-fields' );
		jobText = sprintf(
			/* translators: %d: number of jobs. */
			_n(
				'%d background job is running or waiting for cron.',
				'%d background jobs are running or waiting for cron.',
				counts.active,
				'normalized-fields'
			),
			counts.active
		);
	}
	checks.push( {
		id: 'jobs',
		tone: jobTone,
		label: jobLabel,
		title: __( 'Background jobs', 'normalized-fields' ),
		text: jobText,
	} );

	if ( cron.disabled ) {
		checks.push( {
			id: 'cron',
			tone: 'success',
			label: __( 'Real cron', 'normalized-fields' ),
			title: __( 'WP-Cron', 'normalized-fields' ),
			text: __(
				'WP-Cron is switched off for visitors. Make sure a system cron job runs it every minute or two.',
				'normalized-fields'
			),
		} );
	} else if ( cron.late ) {
		checks.push( {
			id: 'cron',
			tone: 'warning',
			label: __( 'Running late', 'normalized-fields' ),
			title: __( 'WP-Cron', 'normalized-fields' ),
			text: sprintf(
				/* translators: %s: date and time. */
				__(
					'A job was due at %s and has not run. WP-Cron fires only when the site has visitors; set up a real cron job.',
					'normalized-fields'
				),
				whenSeconds( cron.next )
			),
		} );
	} else {
		checks.push( {
			id: 'cron',
			tone: 'success',
			label: __( 'On time', 'normalized-fields' ),
			title: __( 'WP-Cron', 'normalized-fields' ),
			text: cron.next
				? sprintf(
						/* translators: %s: date and time. */
						__( 'The next job runs at %s.', 'normalized-fields' ),
						whenSeconds( cron.next )
					)
				: __( 'No job is scheduled.', 'normalized-fields' ),
		} );
	}

	checks.push(
		cache.counters
			? {
					id: 'cache',
					tone: 'success',
					label: __( 'Counting', 'normalized-fields' ),
					title: __( 'Visitor rate limits', 'normalized-fields' ),
					text: cache.object_cache
						? __(
								'Visitor requests are counted in the persistent object cache.',
								'normalized-fields'
							)
						: __(
								'Visitor requests are counted in APCu.',
								'normalized-fields'
							),
				}
			: {
					id: 'cache',
					tone: 'warning',
					label: __( 'Not counting', 'normalized-fields' ),
					title: __( 'Visitor rate limits', 'normalized-fields' ),
					text: __(
						'There is no persistent object cache and no APCu, so the per-visitor request budget counts nothing. Install Redis, Memcached or APCu.',
						'normalized-fields'
					),
				}
	);

	const empty =
		( slots.count?.size ?? 0 ) < 1 || ( slots.list?.size ?? 0 ) < 1;
	checks.push( {
		id: 'slots',
		tone: empty ? 'warning' : 'success',
		label: empty
			? __( 'Off', 'normalized-fields' )
			: __( 'Set', 'normalized-fields' ),
		title: __( 'Expensive query slots', 'normalized-fields' ),
		text: empty
			? __(
					'A slot count is zero, so public queries of that kind are always refused.',
					'normalized-fields'
				)
			: sprintf(
					/* translators: 1: number of count slots, 2: number of list slots, 3: slots one visitor may use for lists. */
					__(
						'%1$d slots for counts and %2$d for cold lists run at once. One visitor may hold %3$d list slots.',
						'normalized-fields'
					),
					slots.count.size,
					slots.list.size,
					slots.list.share ?? 0
				),
	} );

	return checks;
}
