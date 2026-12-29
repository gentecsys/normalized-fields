/**
 * Pure helpers of the Query Loop inspector. The block saves the settings as `query.nfields`, in the grammar of
 * `nfields/v1/query`: `where[field][op]=value`, `orderby` and `order`.
 */

/** Comparison operators the inspector offers (grammar of `where`). */
export const OPERATORS = [ 'eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'like' ];

/** Core sorts offered next to the sortable NF fields. */
export const CORE_SORTS = [ 'date', 'modified', 'title', 'menu_order' ];

/**
 * A new, empty filter condition.
 *
 * @param {string} field Field name, if known.
 * @return {{field: string, op: string, value: string}} Condition.
 */
export function newCondition( field = '' ) {
	return { field, op: 'eq', value: '' };
}

/**
 * Turn the inspector's conditions and sort into the `nfields` attribute. Incomplete conditions (no field or no value)
 * are skipped, and an empty result is `undefined` so the attribute is not saved at all.
 *
 * @param {Array}  conditions Conditions: `{ field, op, value }`.
 * @param {string} orderby    Sort field, or empty for the block's own sort.
 * @param {string} order      `asc` or `desc`.
 * @return {?Object} The `nfields` attribute, or undefined.
 */
export function buildNf( conditions, orderby = '', order = 'asc' ) {
	const where = {};
	for ( const c of conditions ?? [] ) {
		const value = String( c?.value ?? '' ).trim();
		if ( ! c?.field || value === '' ) {
			continue;
		}
		const op = OPERATORS.includes( c.op ) ? c.op : 'eq';
		let saved = value;
		if ( op === 'like' ) {
			// "Starts with": the grammar takes a prefix ending in one `%` and no other `%`.
			const stem = value.replaceAll( '%', '' );
			if ( stem === '' ) {
				continue;
			}
			saved = `${ stem }%`;
		}
		where[ c.field ] = { ...( where[ c.field ] ?? {} ), [ op ]: saved };
	}
	const nfields = {};
	if ( Object.keys( where ).length ) {
		nfields.where = where;
	}
	if ( orderby ) {
		nfields.orderby = orderby;
		nfields.order = order === 'desc' ? 'desc' : 'asc';
	}
	return Object.keys( nfields ).length ? nfields : undefined;
}

/**
 * Read the `nfields` attribute back into inspector state.
 *
 * @param {?Object} nfields The saved attribute.
 * @return {{conditions: Array, orderby: string, order: string}} State.
 */
export function parseNf( nfields ) {
	const conditions = [];
	const where =
		nfields && typeof nfields.where === 'object' && nfields.where
			? nfields.where
			: {};
	for ( const [ field, ops ] of Object.entries( where ) ) {
		for ( const [ op, value ] of Object.entries( ops ?? {} ) ) {
			const text = String( value );
			conditions.push( {
				field,
				op,
				value: op === 'like' ? text.replace( /%$/, '' ) : text,
			} );
		}
	}
	return {
		conditions,
		orderby: typeof nfields?.orderby === 'string' ? nfields.orderby : '',
		order: nfields?.order === 'desc' ? 'desc' : 'asc',
	};
}

/**
 * The post type entry of the data the server hands the editor.
 *
 * @param {Array}  postTypes `window.nfieldsQueryLoop.postTypes`.
 * @param {string} name      Post type name.
 * @return {?Object} Entry or null.
 */
export function typeEntry( postTypes, name ) {
	return ( postTypes ?? [] ).find( ( t ) => t.name === name ) ?? null;
}

/**
 * One `core/query` variation for a post type.
 *
 * @param {Object} type Entry: `{ name, label }`.
 * @return {Object} Variation settings (without the translated strings).
 */
export function variationFor( type ) {
	return {
		name: `nfields-query-${ type.name }`,
		namespace: `nfields/query-${ type.name }`,
		query: {
			perPage: 3,
			pages: 0,
			offset: 0,
			postType: type.name,
			order: 'desc',
			orderBy: 'date',
			author: '',
			search: '',
			exclude: [],
			sticky: '',
			inherit: false,
			nfields: {},
		},
	};
}

/**
 * The `query` attribute without its NF settings: they name fields of one post type, so a switch of post type drops
 * them (they would otherwise empty the loop and, without filterable fields, leave no panel to remove them).
 *
 * @param {Object} query The block's `query` attribute.
 * @return {Object} The query without `nfields`.
 */
export function withoutNf( query ) {
	const { nfields, ...rest } = query ?? {};
	return rest;
}
