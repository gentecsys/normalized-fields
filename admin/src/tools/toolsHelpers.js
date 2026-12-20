/**
 * Pure helpers for the Tools screen.
 */

/** Polls with no change in `state.posts` before a job counts as stalled. */
export const STALL_POLLS = 5;

/** Failed status requests in a row before the screen stops asking. */
export const MAX_MISSES = 5;

/**
 * What a job poll means for the screen.
 *
 * A job is failed when `error` is set, also with status `done`.
 *
 * @param {Object} job       Answer of `GET /admin/tools/jobs/{id}`.
 * @param {number} unchanged Polls in a row where `state.posts` did not move.
 * @param {number} misses    Status requests in a row that failed.
 * @return {{phase:string,posts:number,values:number,mismatches:number,list:Array,error:string}} View of the job.
 */
export function jobView( job, unchanged = 0, misses = 0 ) {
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
	if ( job?.status === 'failed' || ( job?.status === 'done' && error ) ) {
		view.phase = 'failed';
	} else if ( job?.status === 'done' ) {
		view.phase = 'done';
	} else if ( misses >= MAX_MISSES ) {
		view.phase = 'lost';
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
 * The job after one more status answer.
 *
 * @param {Object} job  Job on the screen: data, unchanged, misses.
 * @param {Object} data New answer.
 * @return {Object} Job.
 */
export function advance( job, data ) {
	const posts = ( d ) => Number( d?.state?.posts ) || 0;
	return {
		...job,
		data,
		misses: 0,
		unchanged: posts( data ) === posts( job.data ) ? job.unchanged + 1 : 0,
	};
}

/**
 * Whether a scanned collection can be ported: `skipped`, `unknown` (types NF does not know) or `ready`.
 *
 * @param {Object} collection Entry of `collections`.
 * @return {string} Status.
 */
export function collectionStatus( collection ) {
	if ( collection?.status === 'skipped' ) {
		return 'skipped';
	}
	return ( collection?.unknown ?? [] ).length > 0 ? 'unknown' : 'ready';
}

/**
 * Post types to offer: not those ACF keeps its own definitions in.
 *
 * @param {Array<{value:string}>} types Post types of the site.
 * @return {Array<{value:string}>} Post types.
 */
export function portableTypes( types ) {
	return types.filter( ( type ) => ! type.value.startsWith( 'acf-' ) );
}
