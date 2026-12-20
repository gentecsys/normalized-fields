/**
 * Pure helpers for the Tools screen.
 */

/** Polls without progress before a job counts as stalled. */
export const STALL_POLLS = 5;

/** Failed status requests in a row before the screen stops asking. */
export const MAX_MISSES = 5;

/**
 * What a job poll means for the screen.
 *
 * A job is failed when `error` is set, also with status `done`.
 *
 * @param {Object} job       Answer of `GET /admin/tools/jobs/{id}`.
 * @param {number} unchanged Polls in a row without progress.
 * @param {number} misses    Status requests in a row that failed.
 * @return {{phase:string,objects:number,counts:Object,unsupported:number,values:number,mismatches:number,list:Array,error:string}} View of the job.
 */
export function jobView( job, unchanged = 0, misses = 0 ) {
	const state = job?.state ?? {};
	const error = String( job?.error ?? '' );
	const view = {
		objects: Number( state.objects ) || 0,
		counts: state.counts ?? {},
		unsupported: Number( state.unsupported ) || 0,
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
	const place = ( { state } ) =>
		[ state?.kind, state?.after, state?.objects ].join();
	return {
		...job,
		data,
		misses: 0,
		unchanged:
			job.data && place( data ) === place( job.data )
				? job.unchanged + 1
				: 0,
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
 * The field groups that can be ported, as select options. Groups that share a title also show their key.
 *
 * @param {Array<Object>} collections Entries of `collections`.
 * @return {Array<{value:string,label:string}>} Options.
 */
export function groupOptions( collections ) {
	const groups = collections.filter(
		( item ) => collectionStatus( item ) !== 'skipped'
	);
	const title = ( item ) => item.title || item.key;
	return groups.map( ( item ) => ( {
		value: item.key,
		label: groups.some(
			( other ) => other !== item && title( other ) === title( item )
		)
			? `${ title( item ) } (${ item.key })`
			: title( item ),
	} ) );
}

const EDIT = {
	post: 'post.php?action=edit&post=',
	term: 'term.php?tag_ID=',
	user: 'user-edit.php?user_id=',
	comment: 'comment.php?action=editcomment&c=',
};

/**
 * Kind, ID and edit link of an object a verify lists.
 *
 * @param {number|string} object ACF object ID: 12, `term_5`, `user_3`, `comment_7` or an options page.
 * @return {{kind:string,id:string,href:string}} Parts; no link for an options page.
 */
export function objectLink( object ) {
	const [ , kind = 'post', id ] =
		/^(?:(term|user|comment)_)?(\d+)$/.exec( String( object ) ) ?? [];
	return id
		? { kind, id, href: EDIT[ kind ] + id }
		: { kind: 'option', id: String( object ), href: '' };
}
