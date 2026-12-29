import { __, sprintf } from '@wordpress/i18n';

const SOURCES = {
	constant: __( 'wp-config.php constant', 'normalized-fields' ),
	environment: __( 'Server environment', 'normalized-fields' ),
	url: __( 'NFIELDS_PGSQL_URL', 'normalized-fields' ),
	default: __( 'Default', 'normalized-fields' ),
};

const ROWS = [
	[ 'host', __( 'Host', 'normalized-fields' ) ],
	[ 'port', __( 'Port', 'normalized-fields' ) ],
	[ 'dbname', __( 'Database', 'normalized-fields' ) ],
	[ 'user', __( 'User', 'normalized-fields' ) ],
	[ 'sslmode', __( 'SSL mode', 'normalized-fields' ) ],
	[ 'sslrootcert', __( 'CA certificate path', 'normalized-fields' ) ],
	[ 'persistent', __( 'Persistent connection', 'normalized-fields' ) ],
	[ 'password', __( 'Password', 'normalized-fields' ) ],
];

/**
 * Where a setting came from, in words.
 *
 * @param {string} source Source id from the route.
 * @return {string} Label.
 */
export function sourceLabel( source ) {
	return SOURCES[ source ] ?? SOURCES.default;
}

/**
 * Rows for the settings table. The password row never has a value: it only says where the setting comes from.
 *
 * @param {Object} settings `settings` of the status answer.
 * @return {{key:string,label:string,value:string,source:string}[]} Rows.
 */
export function settingRows( settings ) {
	const list = settings && typeof settings === 'object' ? settings : {};
	return ROWS.map( ( [ key, label ] ) => {
		const entry = list[ key ] ?? {};
		let value = '';
		if ( key === 'password' ) {
			value =
				entry.source && entry.source !== 'default'
					? __( 'Set (hidden)', 'normalized-fields' )
					: __( 'Not set', 'normalized-fields' );
		} else if ( entry.value !== null && entry.value !== undefined ) {
			value = String( entry.value );
		}
		return {
			key,
			label,
			value,
			source: sourceLabel( entry.source ),
		};
	} );
}

/**
 * Overall state of the backend as a badge.
 *
 * @param {Object} status `status` of the answer.
 * @return {{tone:string,label:string}} Badge.
 */
export function backendBadge( status ) {
	if ( status?.error ) {
		return {
			tone: 'error',
			label: __( 'Settings problem', 'normalized-fields' ),
		};
	}
	if ( status?.backend === 'pgsql' ) {
		return status.breaker?.open
			? {
					tone: 'error',
					label: __( 'Connection paused', 'normalized-fields' ),
				}
			: {
					tone: 'success',
					label: __( 'PostgreSQL', 'normalized-fields' ),
				};
	}
	return {
		tone: 'success',
		label: __( 'MySQL / MariaDB', 'normalized-fields' ),
	};
}

/**
 * Sentence on the connection breaker.
 *
 * @param {Object|null} breaker `breaker` of the status.
 * @return {string} Text, empty when there is no breaker.
 */
export function breakerText( breaker ) {
	if ( ! breaker ) {
		return '';
	}
	if ( breaker.open ) {
		return sprintf(
			/* translators: 1: failed attempts, 2: seconds until the next try. */
			__(
				'NF stopped trying the database after %1$d failures. The next try is in %2$d seconds.',
				'normalized-fields'
			),
			breaker.failures,
			breaker.retry_in
		);
	}
	return breaker.failures > 0
		? sprintf(
				/* translators: %d: failed attempts. */
				__(
					'Recent failed attempts: %d. NF still tries the database.',
					'normalized-fields'
				),
				breaker.failures
			)
		: __( 'No recent failures.', 'normalized-fields' );
}

/**
 * Sentence on where NF reads definitions from right now.
 *
 * @param {string} state `copy_state` of the status.
 * @return {string} Text.
 */
export function copyStateText( state ) {
	if ( state === 'snapshot' ) {
		return __(
			'The database did not answer, so NF is using its last saved copy of the definitions (read-only).',
			'normalized-fields'
		);
	}
	if ( state === 'none' ) {
		return __(
			'The database did not answer and there is no saved copy of the definitions yet.',
			'normalized-fields'
		);
	}
	return __( 'Definitions are read from the database.', 'normalized-fields' );
}

/**
 * Text for a connection test answer.
 *
 * @param {{ok:boolean,latency_ms:number|null,message:string}} result Test answer.
 * @return {string} Text.
 */
export function testText( result ) {
	if ( ! result ) {
		return '';
	}
	if ( result.ok && result.latency_ms !== null ) {
		return sprintf(
			/* translators: %s: milliseconds. */
			__( 'Connected in %s ms.', 'normalized-fields' ),
			result.latency_ms
		);
	}
	return result.message ?? '';
}

/**
 * Fields that override a preset in the snippet request: only those the user typed.
 *
 * @param {Object} form Form values.
 * @return {Object} Request body.
 */
export function snippetBody( form ) {
	const body = { provider: form.provider };
	[ 'host', 'port', 'dbname', 'user', 'sslrootcert' ].forEach( ( key ) => {
		const value = String( form[ key ] ?? '' ).trim();
		if ( value !== '' ) {
			body[ key ] = value;
		}
	} );
	return body;
}

/**
 * Words for the state of a copy.
 *
 * @param {Object|null} copy Description from the copy route, or null when none ran.
 * @return {{tone:string,label:string}} Badge.
 */
export function copyBadge( copy ) {
	if ( ! copy ) {
		return { tone: 'neutral', label: __( 'Not run', 'normalized-fields' ) };
	}
	if ( copy.ok ) {
		return {
			tone: 'success',
			label: __( 'Copied and verified', 'normalized-fields' ),
		};
	}
	if ( copy.status === 'done' || copy.status === 'failed' ) {
		return { tone: 'error', label: __( 'Stopped', 'normalized-fields' ) };
	}
	return { tone: 'info', label: __( 'Running', 'normalized-fields' ) };
}

/**
 * One line of progress for a copy.
 *
 * @param {Object|null} copy Description from the copy route.
 * @return {string} Text.
 */
export function copyProgressText( copy ) {
	if ( ! copy ) {
		return __( 'No copy has run on this site.', 'normalized-fields' );
	}
	if ( copy.error ) {
		return copy.error;
	}
	if ( copy.ok ) {
		return sprintf(
			/* translators: %d: number of rows. */
			__(
				'Copied %d rows and compared every one: zero mismatches.',
				'normalized-fields'
			),
			copy.rows
		);
	}
	if ( copy.status === 'done' ) {
		return sprintf(
			/* translators: %d: number of differences. */
			__( 'The comparison found %d differences.', 'normalized-fields' ),
			copy.mismatches
		);
	}
	const step =
		copy.phase === 'verify'
			? __( 'Comparing', 'normalized-fields' )
			: __( 'Copying', 'normalized-fields' );
	return sprintf(
		/* translators: 1: Copying or Comparing, 2: tables done, 3: number of tables, 4: rows copied so far. */
		__(
			'%1$s: table %2$d of %3$d, %4$d rows copied so far.',
			'normalized-fields'
		),
		step,
		Math.min( copy.table + 1, copy.tables ),
		copy.tables,
		copy.rows
	);
}

/**
 * Percent done across both phases (copy, then compare), 0 to 100.
 *
 * @param {Object|null} copy Description from the copy route.
 * @return {number} Percent.
 */
export function copyPercent( copy ) {
	if ( ! copy || ! copy.tables ) {
		return 0;
	}
	if ( copy.status === 'done' ) {
		return 100;
	}
	const base = copy.phase === 'verify' ? copy.tables : 0;
	return Math.min(
		99,
		Math.floor( ( ( base + copy.table ) / ( copy.tables * 2 ) ) * 100 )
	);
}

/**
 * Whether the screen should keep asking for progress.
 *
 * @param {Object|null} copy Description from the copy route.
 * @return {boolean} True while the job is queued or running.
 */
export function copyActive( copy ) {
	return !! copy && ( copy.status === 'queued' || copy.status === 'running' );
}

/**
 * Why a copy cannot start now, or an empty string.
 *
 * @param {Object} ready Readiness from the copy route.
 * @return {string} Reason.
 */
export function copyBlocker( ready ) {
	if ( ! ready.configured ) {
		return __(
			'PostgreSQL is not configured. Add the connection lines to wp-config.php first (see Change the backend).',
			'normalized-fields'
		);
	}
	if ( ! ready.paused ) {
		return __(
			'Writes are not paused. Stop traffic at the web server, then define NFIELDS_WRITES_PAUSED as true in wp-config.php. Maintenance mode also blocks this screen and WP-Cron, so use WP-CLI (wp nfields backend copy) with it.',
			'normalized-fields'
		);
	}
	if ( ready.outbox > 0 ) {
		return __(
			'The outbox still holds queued writes. Replay them first with wp nfields outbox replay.',
			'normalized-fields'
		);
	}
	return '';
}

/**
 * Steps after a verified copy.
 *
 * @param {string} direction from-mysql or to-mysql.
 * @return {string[]} Steps.
 */
export function cutoverSteps( direction ) {
	if ( direction === 'to-mysql' ) {
		return [
			__(
				'Keep writes paused. Remove the NFIELDS_PGSQL_* lines from wp-config.php so NF reads MySQL again.',
				'normalized-fields'
			),
			__(
				'Open Health and check that every NF table has its rows.',
				'normalized-fields'
			),
			__( 'Turn the pause off.', 'normalized-fields' ),
		];
	}
	return [
		__(
			'Keep writes paused. Make sure the NFIELDS_PGSQL_* lines you copied from the snippet stay in wp-config.php.',
			'normalized-fields'
		),
		__(
			'Open Health and check that the active backend is PostgreSQL and every NF table has its rows.',
			'normalized-fields'
		),
		__(
			'Turn the pause off. Keep the MySQL tables until you are happy; they are no longer written.',
			'normalized-fields'
		),
	];
}
