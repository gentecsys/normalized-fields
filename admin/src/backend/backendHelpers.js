import { __, sprintf } from '@wordpress/i18n';

const SOURCES = {
	constant: __( 'wp-config.php constant', 'normalized-fields' ),
	environment: __( 'Server environment', 'normalized-fields' ),
	url: __( 'NF_PGSQL_URL', 'normalized-fields' ),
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
