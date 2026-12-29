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
 * Sentence on where collections, post types, taxonomies and options pages are stored.
 *
 * @param {{table?:string[],options?:string[]}} definitions Answer's `definitions`.
 * @return {string} Empty, or a sentence that starts with a space.
 */
function definitionsNote( definitions ) {
	const options = definitions.options || [];
	if ( options.length > 0 ) {
		return (
			' ' +
			sprintf(
				/* translators: %s: comma-separated option names. */
				__(
					'Some definitions are still stored in these options and not yet in the NF table: %s.',
					'normalized-fields'
				),
				options.join( ', ' )
			)
		);
	}
	if ( ( definitions.table || [] ).length > 0 ) {
		return (
			' ' +
			__(
				'Collections, post types, taxonomies and options pages are stored in the NF definitions table.',
				'normalized-fields'
			)
		);
	}
	return '';
}

/**
 * The checks the screen shows, one per area. Tones: success, warning, error, neutral.
 *
 * @param {Object} health Answer of `nfields/v1/admin/health`.
 * @return {{id:string,tone:string,label:string,title:string,text:string,command?:string}[]} Checks.
 */
export function buildChecks( health ) {
	if ( ! health ) {
		return [];
	}
	const {
		schema = {},
		cron = {},
		cache = {},
		limits = {},
		slots = [],
		mirror = {},
		reconcile = {},
		definitions = {},
	} = health;
	const counts = jobCounts( health.jobs );
	const checks = [];

	if ( schema.up_to_date ) {
		checks.push( {
			id: 'schema',
			tone: 'success',
			label: __( 'Up to date', 'normalized-fields' ),
			title: __( 'Database schema', 'normalized-fields' ),
			text:
				sprintf(
					/* translators: %d: schema version number. */
					__(
						'Schema version %d is installed.',
						'normalized-fields'
					),
					schema.installed
				) + definitionsNote( definitions ),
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
					'Version %1$d is installed and this release needs %2$d. Until it is updated, Normalized Fields does not save values. Use the button in the notice at the top, or run:',
					'normalized-fields'
				),
				schema.installed,
				schema.current
			),
			command: 'wp nfields upgrade',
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
				'%d background job has failed. Its error is listed below. Start the job again once the cause is fixed.',
				'%d background jobs have failed. Their errors are listed below. Start them again once the cause is fixed.',
				counts.failed,
				'normalized-fields'
			),
			counts.failed
		);
	} else if ( counts.active > 0 ) {
		jobTone = 'neutral';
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

	const cronCheck = {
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
	};
	if ( cron.late ) {
		cronCheck.tone = 'warning';
		cronCheck.label = __( 'Running late', 'normalized-fields' );
		cronCheck.text = cron.disabled
			? sprintf(
					/* translators: %s: date and time. */
					__(
						'A job was due at %s and has not run. WP-Cron is switched off (DISABLE_WP_CRON) and no system cron job seems to run it.',
						'normalized-fields'
					),
					whenSeconds( cron.next )
				)
			: sprintf(
					/* translators: %s: date and time. */
					__(
						'A job was due at %s and has not run. WP-Cron fires only when the site has visitors; a system cron job is more reliable.',
						'normalized-fields'
					),
					whenSeconds( cron.next )
				);
	} else if ( cron.disabled ) {
		cronCheck.tone = 'neutral';
		cronCheck.label = __( 'System cron', 'normalized-fields' );
		cronCheck.text = __(
			'WP-Cron is switched off for visitors (DISABLE_WP_CRON), so a system cron job has to run it every minute or two. Nothing is overdue.',
			'normalized-fields'
		);
	}
	checks.push( cronCheck );

	checks.push( limitsCheck( cache, limits ), slotsCheck( slots ) );
	if ( mirror.fields && mirror.fields.length > 0 ) {
		checks.push( mirrorCheck( mirror ) );
	}
	if ( reconcile.enabled ) {
		checks.push( reconcileCheck( reconcile ) );
	}
	return checks;
}

/**
 * Whether expensive visitor requests are held back.
 *
 * @param {Object} cache  Cache part of the answer.
 * @param {Object} limits Expensive queries that may run at once, by kind.
 * @return {Object} Check.
 */
function limitsCheck( cache, limits ) {
	const check = {
		id: 'limits',
		title: __( 'Visitor limits', 'normalized-fields' ),
	};
	if ( ! limits.count || ! limits.list ) {
		return {
			...check,
			tone: 'warning',
			label: __( 'Queries refused', 'normalized-fields' ),
			text: __(
				'A filter (nfields/rest/cold_slots) allows no expensive queries at all, so visitors get an error for them.',
				'normalized-fields'
			),
		};
	}
	if ( ! cache.counters ) {
		return {
			...check,
			tone: 'warning',
			label: __( 'Partly active', 'normalized-fields' ),
			text: sprintf(
				/* translators: %d: number of queries. */
				__(
					'Only %d expensive queries run at once, but requests per visitor cannot be counted. For that, the site needs a persistent object cache (Redis or Memcached) or APCu.',
					'normalized-fields'
				),
				limits.count + limits.list
			),
		};
	}
	return {
		...check,
		tone: 'success',
		label: __( 'Active', 'normalized-fields' ),
		text: cache.object_cache
			? __(
					'Requests per visitor are counted in the object cache.',
					'normalized-fields'
				)
			: __(
					'Requests per visitor are counted in APCu.',
					'normalized-fields'
				),
	};
}

/**
 * Whether the fields that can be filtered by have a fast query column.
 *
 * @param {Object[]} slots Entry per post type.
 * @return {Object} Check.
 */
function slotsCheck( slots ) {
	const check = {
		id: 'slots',
		title: __( 'Fast query columns', 'normalized-fields' ),
	};
	const fields = ( part ) =>
		slots
			.filter( ( type ) => type[ part ].length > 0 )
			.map(
				( type ) => `${ type.label }: ${ type[ part ].join( ', ' ) }`
			)
			.join( '; ' );
	const sum = ( part ) =>
		slots.reduce( ( total, type ) => total + type[ part ], 0 );

	if ( fields( 'missing' ) ) {
		return {
			...check,
			tone: 'warning',
			label: __( 'Not assigned', 'normalized-fields' ),
			text: sprintf(
				/* translators: %s: fields by post type ("Products: price, size; Pages: hero"). */
				__(
					'These fields have no column yet, so filtering by them is slower (%s). To assign them, run:',
					'normalized-fields'
				),
				fields( 'missing' )
			),
			command: 'wp nfields pivot sync',
		};
	}
	if ( sum( 'filled' ) > 0 ) {
		return {
			...check,
			tone: 'neutral',
			label: __( 'Being filled', 'normalized-fields' ),
			text: __(
				'A background job is filling new columns. Until it is done, queries read the slower way.',
				'normalized-fields'
			),
		};
	}
	if ( fields( 'full' ) ) {
		return {
			...check,
			tone: 'warning',
			label: __( 'All in use', 'normalized-fields' ),
			text: sprintf(
				/* translators: %s: fields by post type ("Products: price, size; Pages: hero"). */
				__(
					'No column is left for these fields (%s). Filtering by them works, but is slower.',
					'normalized-fields'
				),
				fields( 'full' )
			),
		};
	}
	if ( sum( 'used' ) === 0 ) {
		return {
			...check,
			tone: 'neutral',
			label: __( 'None needed', 'normalized-fields' ),
			text: __(
				'No post type has fields that use one.',
				'normalized-fields'
			),
		};
	}
	return {
		...check,
		tone: 'success',
		label: __( 'Assigned', 'normalized-fields' ),
		text: sprintf(
			/* translators: %d: number of fields. */
			_n(
				'%d field has a column of its own, so filtering and sorting by it is fast.',
				'%d fields have a column of their own, so filtering and sorting by them is fast.',
				sum( 'used' ),
				'normalized-fields'
			),
			sum( 'used' )
		),
	};
}

/**
 * Mirrored fields with their row counts, and the last drift check.
 *
 * @param {Object} mirror Mirror part of the answer: `fields` ({ key, name, rows }) and `last` (or null).
 * @return {Object} Check.
 */
function mirrorCheck( mirror ) {
	const { fields, last } = mirror;
	const list = fields
		.map( ( field ) =>
			sprintf(
				/* translators: 1: meta key, 2: number of copies. */
				_n(
					'%1$s (%2$d copy)',
					'%1$s (%2$d copies)',
					field.rows,
					'normalized-fields'
				),
				field.name,
				field.rows
			)
		)
		.join( ', ' );
	const check = {
		id: 'mirror',
		title: __( 'Postmeta mirror', 'normalized-fields' ),
		tone: 'neutral',
		label: __( 'On', 'normalized-fields' ),
		text: sprintf(
			/* translators: %s: list of meta keys with copy counts. */
			__(
				'These fields are copied to the WordPress meta table: %s.',
				'normalized-fields'
			),
			list
		),
	};
	if ( ! last ) {
		return {
			...check,
			text: `${ check.text } ${ __( 'The daily drift check has not run yet.', 'normalized-fields' ) }`,
		};
	}
	const when = whenSeconds( last.time );
	const unfixed = Math.max( 0, last.drifted - ( last.fix ? last.fixed : 0 ) );
	if ( unfixed > 0 ) {
		return {
			...check,
			tone: 'warning',
			label: __( 'Drift found', 'normalized-fields' ),
			text: `${ check.text } ${ sprintf(
				/* translators: 1: number of copies, 2: date and time. */
				_n(
					'%1$d copy differs from NF (checked %2$s). To rewrite it from NF, run:',
					'%1$d copies differ from NF (checked %2$s). To rewrite them from NF, run:',
					unfixed,
					'normalized-fields'
				),
				unfixed,
				when
			) }`,
			command: 'wp nfields job run mirror_drift --args=\'{"fix":true}\'',
		};
	}
	const matched = sprintf(
		/* translators: 1: number of copies checked, 2: date and time. */
		_n(
			'Last check: %1$d copy checked (%2$s).',
			'Last check: %1$d copies checked (%2$s).',
			last.checked,
			'normalized-fields'
		),
		last.checked,
		when
	);
	const rewritten =
		last.fixed > 0
			? ` ${ sprintf(
					/* translators: %d: number of copies. */
					_n(
						'%d copy that differed was rewritten from NF.',
						'%d copies that differed were rewritten from NF.',
						last.fixed,
						'normalized-fields'
					),
					last.fixed
				) }`
			: ` ${ __( 'All match NF.', 'normalized-fields' ) }`;
	return {
		...check,
		tone: 'success',
		label: __( 'In step', 'normalized-fields' ),
		text: `${ check.text } ${ matched }${ rewritten }`,
	};
}

/**
 * Values on PostgreSQL left behind by deleted objects, and writes still waiting in the outbox.
 *
 * @param {Object} reconcile `waiting` (outbox entries) and `last` (result of the last run, or null).
 * @return {Object} Check.
 */
function reconcileCheck( reconcile ) {
	const { waiting = 0, last } = reconcile;
	const check = {
		id: 'reconcile',
		title: __( 'PostgreSQL consistency', 'normalized-fields' ),
		tone: 'neutral',
		label: __( 'On', 'normalized-fields' ),
		text: '',
	};
	const queued =
		waiting > 0
			? sprintf(
					/* translators: %d: number of saved changes waiting to reach PostgreSQL. */
					_n(
						'%d saved change is waiting to reach PostgreSQL.',
						'%d saved changes are waiting to reach PostgreSQL.',
						waiting,
						'normalized-fields'
					),
					waiting
				)
			: '';
	if ( ! last ) {
		return {
			...check,
			text: [
				__(
					'The daily check for values left behind by deleted objects has not run yet.',
					'normalized-fields'
				),
				queued,
			]
				.filter( Boolean )
				.join( ' ' ),
		};
	}
	const when = whenSeconds( last.time );
	const left = last.fix ? last.failed : last.orphans;
	if ( left > 0 ) {
		return {
			...check,
			tone: 'warning',
			label: __( 'Drift found', 'normalized-fields' ),
			text: [
				sprintf(
					/* translators: 1: number of objects, 2: date and time. */
					_n(
						'%1$d deleted object still has values in PostgreSQL (checked %2$s). To remove them, run:',
						'%1$d deleted objects still have values in PostgreSQL (checked %2$s). To remove them, run:',
						left,
						'normalized-fields'
					),
					left,
					when
				),
				queued,
			]
				.filter( Boolean )
				.join( ' ' ),
			command: 'wp nfields job run pgsql_reconcile',
		};
	}
	return {
		...check,
		tone: 'success',
		label: __( 'In step', 'normalized-fields' ),
		text: [
			sprintf(
				/* translators: 1: number of objects checked, 2: date and time. */
				_n(
					'Last check: %1$d object checked (%2$s), no drift.',
					'Last check: %1$d objects checked (%2$s), no drift.',
					last.checked,
					'normalized-fields'
				),
				last.checked,
				when
			),
			queued,
		]
			.filter( Boolean )
			.join( ' ' ),
	};
}
