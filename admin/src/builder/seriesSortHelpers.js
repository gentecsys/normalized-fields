/**
 * Pure helpers for a Series field's default sorting, stored as the field's `nfields_sort` setting:
 * `{ mode, by, order, compare, empty }` (see the server's RowSortRule).
 */

// Sub-field types sorted by their own value.
export const TEXT_SORT_TYPES = [
	'text',
	'textarea',
	'email',
	'url',
	'select',
	'radio',
	'button_group',
];
export const NUMBER_SORT_TYPES = [ 'number', 'range' ];
export const DATE_SORT_TYPES = [ 'date_picker', 'date_time_picker' ];
// Sub-field types sorted by the linked post's publish date.
export const POST_SORT_TYPES = [ 'post_object', 'relationship' ];

export const MODES = [ 'manual', 'on_save', 'on_read' ];

/**
 * The sort keys a Series offers: its sub-fields that can be sorted, then registered sorters.
 *
 * @param {Array}  subFields Series sub-fields.
 * @param {Object} sorters   Registered sorters, name => label.
 * @return {Array<{value: string, kind: string, label: string}>} Keys; kind is text, number, date or custom.
 */
export function sortKeys( subFields = [], sorters = {} ) {
	const out = [];
	for ( const f of subFields ) {
		if ( ! f?.name ) {
			continue;
		}
		const label = f.label || f.name;
		if ( TEXT_SORT_TYPES.includes( f.type ) ) {
			out.push( { value: `sub_field:${ f.name }`, kind: 'text', label } );
		} else if ( NUMBER_SORT_TYPES.includes( f.type ) ) {
			out.push( {
				value: `sub_field:${ f.name }`,
				kind: 'number',
				label,
			} );
		} else if ( DATE_SORT_TYPES.includes( f.type ) ) {
			out.push( { value: `sub_field:${ f.name }`, kind: 'date', label } );
		} else if ( POST_SORT_TYPES.includes( f.type ) ) {
			out.push( {
				value: `post_date:${ f.name }`,
				kind: 'date',
				label,
				linked: true,
			} );
		}
	}
	for ( const [ name, label ] of Object.entries( sorters ?? {} ) ) {
		out.push( { value: `callback:${ name }`, kind: 'custom', label } );
	}
	return out;
}

/**
 * The field's sort setting with defaults filled in, or null when the Series keeps the editor's order.
 *
 * @param {Object} field Series field.
 * @return {{mode: string, by: string, order: string, compare: string, empty: string}|null} Setting.
 */
export function sortSetting( field ) {
	const s = field?.nfields_sort;
	if ( ! s || typeof s !== 'object' || ! s.by ) {
		return null;
	}
	return {
		mode: MODES.includes( s.mode ) ? s.mode : 'manual',
		by: String( s.by ),
		order: s.order === 'desc' ? 'desc' : 'asc',
		compare: [ 'locale', 'natural', 'binary' ].includes( s.compare )
			? s.compare
			: 'locale',
		empty: s.empty === 'first' ? 'first' : 'last',
	};
}

/**
 * The field change for a new sort setting: `{ nfields_sort }`, or `{ nfields_sort: undefined }` to keep the editor's order.
 *
 * @param {Object} field  Series field.
 * @param {Object} change Keys to change; `by: ''` clears the setting.
 * @return {Object} Partial field.
 */
export function applySort( field, change ) {
	const current = sortSetting( field ) ?? {
		mode: 'on_save',
		by: '',
		order: 'asc',
		compare: 'locale',
		empty: 'last',
	};
	const next = { ...current, ...change };
	if ( ! next.by ) {
		return { nfields_sort: undefined };
	}
	return { nfields_sort: next };
}

/**
 * Sort settings that point at a sub-field the Series no longer has (renamed or removed).
 *
 * @param {Object} field   Series field.
 * @param {Object} sorters Registered sorters, name => label.
 * @return {boolean} True when the key is missing.
 */
export function sortKeyMissing( field, sorters = {} ) {
	const s = sortSetting( field );
	if ( ! s ) {
		return false;
	}
	return ! sortKeys( field.sub_fields ?? [], sorters ).some(
		( k ) => k.value === s.by
	);
}

/**
 * Keep Series sort keys pointing at the same sub-fields when those are renamed: a `sub_field:<name>` or
 * `post_date:<name>` key follows the sub-field (matched by key) from the previous tree to its new name.
 *
 * @param {Object[]} prev Fields before the change.
 * @param {Object[]} next Fields after the change.
 * @return {Object[]} `next`, with sort keys updated where a sub-field was renamed (unchanged branches kept).
 */
export function followRenames( prev = [], next = [] ) {
	const before = new Map( ( prev ?? [] ).map( ( f ) => [ f?.key, f ] ) );
	let changed = false;
	const out = ( next ?? [] ).map( ( field ) => {
		const old = before.get( field?.key );
		let f = field;
		const subs = followRenames( old?.sub_fields, field?.sub_fields );
		if ( subs !== field?.sub_fields && field?.sub_fields ) {
			f = { ...f, sub_fields: subs };
		}
		const by = String( f?.nfields_sort?.by ?? '' );
		const m = by.match( /^(sub_field|post_date):(.+)$/ );
		if ( m && old ) {
			const was = ( old.sub_fields ?? [] ).find(
				( s ) => s.name === m[ 2 ]
			);
			const now = was
				? ( f.sub_fields ?? [] ).find( ( s ) => s.key === was.key )
				: null;
			if ( now && now.name && now.name !== m[ 2 ] ) {
				f = {
					...f,
					nfields_sort: {
						...f.nfields_sort,
						by: `${ m[ 1 ] }:${ now.name }`,
					},
				};
			}
		}
		if ( f !== field ) {
			changed = true;
		}
		return f;
	} );
	return changed ? out : next;
}
