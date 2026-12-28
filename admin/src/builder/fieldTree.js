/**
 * Pure helpers for the collection builder's field tree.
 *
 * A tree is an array of ACF-format field objects; fields that hold fields keep them in `sub_fields`. Every helper
 * returns a new tree and never changes its input. A path is an array of indexes, e.g. `[2, 0]` is the first
 * sub-field of the third field.
 */

export const CONTAINER_TYPES = [ 'group', 'repeater' ];
export const MAX_DEPTH = 8;
export const MAX_FIELDS = 500;

/** Types that hold no value; ACF saves them without a name. */
export const NAMELESS_TYPES = [ 'message', 'tab', 'accordion' ];

// Names that differ only by case would share a meta key in MySQL, so they count as the same name.
const foldName = ( name ) => String( name ?? '' ).toLowerCase();

const KEY_PATTERN = /^field_[a-z0-9_]{1,60}$/;

/**
 * Lowercase snake_case name from a label.
 *
 * @param {string} label Field label.
 * @return {string} Name made of a-z, 0-9 and underscores, or an empty string.
 */
export function nameFromLabel( label ) {
	return String( label ?? '' )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' )
		.slice( 0, 60 )
		.replace( /_+$/, '' );
}

/**
 * Every key in a tree, through sub-fields.
 *
 * @param {Object[]} fields Tree.
 * @return {string[]} Keys.
 */
export function collectKeys( fields ) {
	return fields.flatMap( ( f ) => [
		f.key,
		...collectKeys( f.sub_fields ?? [] ),
	] );
}

/**
 * Number of fields in a tree, through sub-fields.
 *
 * @param {Object[]} fields Tree.
 * @return {number} Count.
 */
export function countFields( fields ) {
	return fields.reduce(
		( n, f ) => n + 1 + countFields( f.sub_fields ?? [] ),
		0
	);
}

/**
 * New field key that no field in the tree uses.
 *
 * @param {Object[]}           fields Tree.
 * @param {function(): number} random Random source in [0, 1), for tests.
 * @return {string} Key such as `field_k3j9x0a1b2c3d`.
 */
export function generateKey( fields, random = Math.random ) {
	const used = new Set( collectKeys( fields ) );
	let key;
	do {
		let id = '';
		while ( id.length < 13 ) {
			id += Math.floor( random() * 36 ).toString( 36 );
		}
		key = 'field_' + id;
	} while ( used.has( key ) );
	return key;
}

/**
 * Whether a name is the one the builder makes from the label (or its `field` fallback), with or without a
 * `_2`-style suffix: such names keep following the label, also on saved fields. A name typed by hand does not.
 *
 * @param {string} name  Field name.
 * @param {string} label Field label.
 * @return {boolean} True when the name follows the label.
 */
export function isAutoName( name, label ) {
	const n = String( name ?? '' );
	if ( n === '' ) {
		return true;
	}
	const base = nameFromLabel( label ) || 'field';
	return new RegExp( `^(${ base }|field)(_[0-9]+)?$` ).test( n );
}

/**
 * Keys of fields whose names were typed by hand (they do not follow the label), through sub-fields.
 *
 * @param {Object[]} fields Tree.
 * @return {string[]} Keys.
 */
export function manualNameKeys( fields = [] ) {
	const out = [];
	for ( const f of fields ) {
		if ( f?.key && ! isAutoName( f.name, f.label ) ) {
			out.push( f.key );
		}
		out.push( ...manualNameKeys( f?.sub_fields ?? [] ) );
	}
	return out;
}

/**
 * A name unique among the siblings: `price`, `price_2`, `price_3`.
 *
 * @param {string}   base     Wanted name.
 * @param {string[]} siblings Names already used at that level.
 * @return {string} Free name.
 */
export function uniqueName( base, siblings ) {
	const root = base || 'field';
	const used = new Set( siblings.map( foldName ) );
	if ( ! used.has( foldName( root ) ) ) {
		return root;
	}
	let n = 2;
	while ( used.has( foldName( `${ root }_${ n }` ) ) ) {
		n++;
	}
	return `${ root }_${ n }`;
}

/**
 * Name for a field that follows its label, unique among its siblings (the field itself is ignored).
 *
 * @param {Object[]} fields Tree.
 * @param {number[]} path   Path of the field.
 * @param {string}   label  New label.
 * @return {string} Name.
 */
export function nameFollowingLabel( fields, path, label ) {
	const list = listAt( fields, path.slice( 0, -1 ) ) ?? [];
	const self = path[ path.length - 1 ];
	return uniqueName(
		nameFromLabel( label ),
		list.filter( ( f, i ) => i !== self ).map( ( f ) => f.name )
	);
}

/**
 * The list at a path (`[]` is the root list).
 *
 * @param {Object[]} fields Tree.
 * @param {number[]} path   Path to a field that holds fields, or `[]`.
 * @return {Object[]|null} Sub-field list, or null when the path does not exist.
 */
export function listAt( fields, path ) {
	let list = fields;
	for ( const index of path ) {
		const field = list[ index ];
		if ( ! field ) {
			return null;
		}
		list = field.sub_fields ?? [];
	}
	return list;
}

/**
 * Apply a change to the list at a path and return the new tree.
 *
 * @param {Object[]}                     fields Tree.
 * @param {number[]}                     path   Path of the parent field, or `[]` for the root.
 * @param {(list: Object[]) => Object[]} change Gets a copy of the list and returns the new list.
 * @return {Object[]} New tree.
 */
function updateList( fields, path, change ) {
	if ( path.length === 0 ) {
		return change( [ ...fields ] );
	}
	const [ head, ...rest ] = path;
	return fields.map( ( f, i ) => {
		if ( i !== head ) {
			return f;
		}
		const subs = updateList( f.sub_fields ?? [], rest, change );
		return { ...f, sub_fields: subs };
	} );
}

/**
 * Tree depth of a path's list: the root list is depth 1.
 *
 * @param {number[]} parentPath Path of the parent.
 * @return {number} Depth.
 */
const depthOf = ( parentPath ) => parentPath.length + 1;

/**
 * Height of a field: 1 for a field without sub-fields.
 *
 * @param {Object} field Field.
 * @return {number} Levels.
 */
const heightOf = ( field ) =>
	1 + Math.max( 0, ...( field.sub_fields ?? [] ).map( heightOf ) );

/**
 * Add a new field at the end of a list (or at an index).
 *
 * @param {Object[]}           fields Tree.
 * @param {Object}             props  Field settings: `type`, `label` and optional `name`.
 * @param {number[]}           parent Path of the parent field; `[]` for the root.
 * @param {number}             at     Index to insert at; defaults to the end.
 * @param {function(): number} random Random source, for tests.
 * @return {{fields: Object[], path: number[]}|null} New tree and the new field's path; null when refused.
 */
export function addField( fields, props, parent = [], at = undefined, random ) {
	const list = listAt( fields, parent );
	if (
		! list ||
		depthOf( parent ) > MAX_DEPTH ||
		countFields( fields ) >= MAX_FIELDS
	) {
		return null;
	}
	if ( parent.length ) {
		const holder = pathToField( fields, parent );
		if ( ! CONTAINER_TYPES.includes( holder.type ) ) {
			return null;
		}
	}
	const index = Math.max( 0, Math.min( at ?? list.length, list.length ) );
	const label = props.label ?? '';
	const field = {
		...props,
		key: generateKey( fields, random ),
		label,
		name: uniqueName(
			props.name ?? nameFromLabel( label ),
			list.map( ( f ) => f.name )
		),
	};
	if ( CONTAINER_TYPES.includes( field.type ) && ! field.sub_fields ) {
		field.sub_fields = [];
	}
	const next = updateList( fields, parent, ( copy ) => {
		copy.splice( index, 0, field );
		return copy;
	} );
	return { fields: next, path: [ ...parent, index ] };
}

/**
 * The field at a path.
 *
 * @param {Object[]} fields Tree.
 * @param {number[]} path   Path.
 * @return {Object|null} Field, or null.
 */
export function pathToField( fields, path ) {
	if ( path.length === 0 ) {
		return null;
	}
	const list = listAt( fields, path.slice( 0, -1 ) );
	return list?.[ path[ path.length - 1 ] ] ?? null;
}

/**
 * Replace settings of the field at a path. Changing the key is refused: saved values hang off it.
 *
 * @param {Object[]} fields  Tree.
 * @param {number[]} path    Path.
 * @param {Object}   changes Settings to merge.
 * @return {Object[]} New tree (the same tree when the path does not exist).
 */
export function updateField( fields, path, changes ) {
	if ( ! pathToField( fields, path ) ) {
		return fields;
	}
	const { key, ...allowed } = changes;
	return updateList( fields, path.slice( 0, -1 ), ( copy ) => {
		const i = path[ path.length - 1 ];
		copy[ i ] = { ...copy[ i ], ...allowed };
		return copy;
	} );
}

/**
 * Delete the field at a path, with its sub-fields.
 *
 * @param {Object[]} fields Tree.
 * @param {number[]} path   Path.
 * @return {Object[]} New tree.
 */
export function removeField( fields, path ) {
	if ( ! pathToField( fields, path ) ) {
		return fields;
	}
	return updateList( fields, path.slice( 0, -1 ), ( copy ) => {
		copy.splice( path[ path.length - 1 ], 1 );
		return copy;
	} );
}

/**
 * Give a field (and its sub-fields) new keys.
 *
 * @param {Object}             field  Field.
 * @param {Object[]}           tree   Whole tree, so new keys stay unique.
 * @param {function(): number} random Random source, for tests.
 * @param {string[]}           taken  Keys handed out in this run.
 * @param {Map}                map    Old key to new key, filled in.
 * @return {Object} Copy with new keys.
 */
function rekey( field, tree, random, taken, map ) {
	let key;
	do {
		key = generateKey( tree, random );
	} while ( taken.includes( key ) );
	taken.push( key );
	if ( field.key ) {
		map.set( field.key, key );
	}
	const copy = { ...field, key };
	if ( field.sub_fields ) {
		copy.sub_fields = field.sub_fields.map( ( f ) =>
			rekey( f, tree, random, taken, map )
		);
	}
	return copy;
}

/**
 * Point the settings of a copied field that name fields by key (conditional logic, clone, a Series' collapsed title)
 * at the copies. Keys of fields outside the copy stay.
 *
 * @param {Object} field Copied field.
 * @param {Map}    map   Old key to new key.
 * @return {Object} Field with its references changed.
 */
function remapReferences( field, map ) {
	const to = ( key ) => map.get( key ) ?? key;
	const next = { ...field };
	if ( Array.isArray( field.conditional_logic ) ) {
		next.conditional_logic = field.conditional_logic.map( ( group ) =>
			Array.isArray( group )
				? group.map( ( rule ) =>
						rule?.field
							? { ...rule, field: to( rule.field ) }
							: rule
					)
				: group
		);
	}
	if ( Array.isArray( field.clone ) ) {
		next.clone = field.clone.map( to );
	}
	if ( field.collapsed ) {
		next.collapsed = to( field.collapsed );
	}
	if ( Array.isArray( field.sub_fields ) ) {
		next.sub_fields = field.sub_fields.map( ( f ) =>
			remapReferences( f, map )
		);
	}
	return next;
}

/**
 * Duplicate the field at a path right after itself, with new keys and a unique name.
 *
 * @param {Object[]}           fields Tree.
 * @param {number[]}           path   Path.
 * @param {function(): number} random Random source, for tests.
 * @return {{fields: Object[], path: number[]}|null} New tree and the copy's path; null when refused.
 */
export function duplicateField( fields, path, random ) {
	const source = pathToField( fields, path );
	if (
		! source ||
		countFields( fields ) + countFields( [ source ] ) > MAX_FIELDS
	) {
		return null;
	}
	const parent = path.slice( 0, -1 );
	const list = listAt( fields, parent );
	const map = new Map();
	const copy = remapReferences(
		rekey( source, fields, random, [], map ),
		map
	);
	copy.name = uniqueName(
		source.name,
		list.map( ( f ) => f.name )
	);
	if ( copy.label ) {
		copy.label = `${ source.label } (copy)`;
	}
	const index = path[ path.length - 1 ] + 1;
	const next = updateList( fields, parent, ( items ) => {
		items.splice( index, 0, copy );
		return items;
	} );
	return { fields: next, path: [ ...parent, index ] };
}

/**
 * Move a field one place up or down inside its list.
 *
 * @param {Object[]} fields    Tree.
 * @param {number[]} path      Path.
 * @param {-1|1}     direction -1 for up, 1 for down.
 * @return {{fields: Object[], path: number[]}} New tree and the field's new path; unchanged at either end.
 */
export function moveField( fields, path, direction ) {
	const parent = path.slice( 0, -1 );
	const list = listAt( fields, parent );
	const from = path[ path.length - 1 ];
	const to = from + direction;
	if ( ! list || ! list[ from ] || to < 0 || to >= list.length ) {
		return { fields, path };
	}
	const next = updateList( fields, parent, ( copy ) => {
		[ copy[ from ], copy[ to ] ] = [ copy[ to ], copy[ from ] ];
		return copy;
	} );
	return { fields: next, path: [ ...parent, to ] };
}

/**
 * Nest a field into the container just above it (indent), as that container's last sub-field.
 *
 * @param {Object[]} fields Tree.
 * @param {number[]} path   Path.
 * @return {{fields: Object[], path: number[]}|null} New tree and new path; null when there is no container above or the depth limit is reached.
 */
export function indentField( fields, path ) {
	const index = path[ path.length - 1 ];
	const parent = path.slice( 0, -1 );
	const field = pathToField( fields, path );
	const above =
		index > 0 ? pathToField( fields, [ ...parent, index - 1 ] ) : null;
	if (
		! field ||
		! above ||
		! CONTAINER_TYPES.includes( above.type ) ||
		depthOf( parent ) + heightOf( field ) > MAX_DEPTH
	) {
		return null;
	}
	const target = [ ...parent, index - 1 ];
	const names = ( above.sub_fields ?? [] ).map( ( f ) => f.name );
	const moved = { ...field, name: uniqueName( field.name, names ) };
	const without = removeField( fields, path );
	const next = updateList( without, target, ( copy ) => {
		copy.push( moved );
		return copy;
	} );
	return {
		fields: next,
		path: [ ...target, ( above.sub_fields ?? [] ).length ],
	};
}

/**
 * Move a nested field out of its container, to just after that container (outdent).
 *
 * @param {Object[]} fields Tree.
 * @param {number[]} path   Path.
 * @return {{fields: Object[], path: number[]}|null} New tree and new path; null for a top-level field.
 */
export function outdentField( fields, path ) {
	if ( path.length < 2 ) {
		return null;
	}
	const field = pathToField( fields, path );
	if ( ! field ) {
		return null;
	}
	const holder = path.slice( 0, -1 );
	const grand = holder.slice( 0, -1 );
	const names = listAt( fields, grand ).map( ( f ) => f.name );
	const moved = { ...field, name: uniqueName( field.name, names ) };
	const without = removeField( fields, path );
	const index = holder[ holder.length - 1 ] + 1;
	const next = updateList( without, grand, ( copy ) => {
		copy.splice( index, 0, moved );
		return copy;
	} );
	return { fields: next, path: [ ...grand, index ] };
}

/**
 * Problems that would make the server refuse the tree, so the screen can show them before saving.
 *
 * @param {Object[]} fields Tree.
 * @return {{path: number[], code: string}[]} One entry per problem; empty when the tree is fine.
 */
export function validateTree( fields ) {
	const problems = [];
	const seen = new Set();
	const walk = ( list, base ) => {
		const names = new Set();
		list.forEach( ( f, i ) => {
			const path = [ ...base, i ];
			if ( ! f.type ) {
				problems.push( { path, code: 'type' } );
			}
			if ( ! String( f.label ?? '' ).trim() ) {
				problems.push( { path, code: 'label' } );
			}
			if ( ! KEY_PATTERN.test( f.key ?? '' ) || seen.has( f.key ) ) {
				problems.push( { path, code: 'key' } );
			}
			seen.add( f.key );
			if ( ! f.name ) {
				if ( ! NAMELESS_TYPES.includes( f.type ) ) {
					problems.push( { path, code: 'name' } );
				}
			} else if ( names.has( foldName( f.name ) ) ) {
				problems.push( { path, code: 'name_duplicate' } );
			} else {
				names.add( foldName( f.name ) );
			}
			walk( f.sub_fields ?? [], path );
		} );
	};
	walk( fields, [] );
	return problems;
}
