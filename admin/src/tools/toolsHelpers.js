/**
 * Pure helpers for the Tools screen.
 */

/** Polls with no change in `state.posts` before a job counts as stalled. */
export const STALL_POLLS = 10;

/** Failed polls in a row before polling stops. */
export const MAX_POLL_FAILURES = 3;

/**
 * Whether to stop polling after a failed request.
 *
 * @param {number} failures Failed polls in a row, this one included.
 * @param {number} status   HTTP status of the failure, if any.
 * @return {boolean} True when polling should stop.
 */
export function shouldGiveUp( failures, status = 0 ) {
	return ( status >= 400 && status < 500 ) || failures >= MAX_POLL_FAILURES;
}

/**
 * What a job poll means for the screen.
 *
 * A job is failed when `error` is set, also with status `done`.
 *
 * @param {Object} job       Answer of `GET /admin/tools/jobs/{id}`.
 * @param {number} unchanged Polls in a row where `state.posts` did not move.
 * @return {{phase:string,posts:number,values:number,mismatches:number,list:Array,error:string}} View of the job.
 */
export function jobView( job, unchanged = 0 ) {
	const state = job?.state ?? {};
	const error = String( job?.error ?? '' );
	const view = {
		posts: Number( state.posts ) || 0,
		values: Number( state.values ) || 0,
		mismatches: Number( state.mismatches ) || 0,
		list: Array.isArray( state.list ) ? state.list : [],
		error,
		phase: 'running',
	};
	if ( error !== '' || job?.status === 'failed' ) {
		view.phase = 'failed';
	} else if ( job?.status === 'done' || state.done === true ) {
		view.phase = 'done';
	} else if ( unchanged >= STALL_POLLS ) {
		view.phase = 'stalled';
	}
	return view;
}

/**
 * Whether polling should go on.
 *
 * @param {string} phase Phase from `jobView()`.
 * @return {boolean} True while the job can still move.
 */
export function isActive( phase ) {
	return phase === 'running' || phase === 'stalled';
}

/**
 * A readable text for a job's error code.
 *
 * @param {string}                code  Error from the job.
 * @param {(text:string)=>string} trans Translator.
 * @return {string} Text.
 */
export function errorText( code, trans = ( text ) => text ) {
	const known = {
		acf_unavailable: trans(
			'ACF or Secure Custom Fields was switched off while the job ran.'
		),
		no_post_type: trans( 'No post type was given.' ),
	};
	return known[ code ] ?? trans( 'It failed.' );
}

/**
 * The paths of a mismatch as one line.
 *
 * @param {{paths?:string[]}} mismatch Entry of `state.list`.
 * @return {string} Paths joined with commas.
 */
export function mismatchPaths( mismatch ) {
	return Array.isArray( mismatch?.paths ) ? mismatch.paths.join( ', ' ) : '';
}

/**
 * Whether a mismatch list is cut short (the job keeps at most 100).
 *
 * @param {number} total Full count.
 * @param {number} shown Entries held.
 * @return {boolean} True when entries are missing.
 */
export function listIsCut( total, shown ) {
	return total > shown;
}

/**
 * Status of a scanned collection as a badge.
 *
 * @param {Object} collection Entry of `collections`.
 * @return {{tone:string,label:string}} Badge.
 */
export function collectionBadge( collection ) {
	if ( collection?.status === 'skipped' ) {
		return { tone: 'warning', label: 'Skipped: flexible content' };
	}
	if ( ( collection?.unknown ?? [] ).length > 0 ) {
		return { tone: 'warning', label: 'Unknown field types' };
	}
	return { tone: 'success', label: 'Ready to port' };
}
