/**
 * A small `window.acf` compatibility object for the editor: field values and change events, enough for content-analysis
 * integrations that read fields in the browser through ACF's JS API. Pure (no React, no DOM), tested with node:test.
 *
 * It covers `acf.getFields()`, `acf.getField()`, the field's `get()` and `val()`, and ACF's hook functions
 * (`addAction`, `doAction`, `removeAction`, `addFilter`, `applyFilters`, `removeFilter`). Anything else of ACF's API is
 * not provided.
 */

/**
 * Create the compatibility object and the controller the edit form drives it with.
 *
 * @return {{acf: Object, controller: {set: (list: Object[], current: Object) => void, clear: () => void}}} The `acf` object and its controller.
 */
export function createAcfCompat() {
	/** @type {Map<string, Object>} Field data by key, in form order. */
	let fields = new Map();
	/** @type {Map<string, Object>} Values by field key. */
	let values = new Map();
	let ready = false;
	/** @type {Object<string, Array<{callback: (...args: unknown[]) => unknown, priority: number}>>} */
	const actions = {};
	const filters = {};

	const add = ( store, name, callback, priority = 10 ) => {
		const list = store[ name ] ?? ( store[ name ] = [] );
		list.push( { callback, priority } );
		list.sort( ( a, b ) => a.priority - b.priority );
	};
	const remove = ( store, name, callback ) => {
		if ( ! store[ name ] ) {
			return;
		}
		store[ name ] = callback
			? store[ name ].filter( ( h ) => h.callback !== callback )
			: [];
	};

	const field = ( key ) => {
		const data = fields.get( key );
		if ( ! data ) {
			return null;
		}
		return {
			data,
			key: data.key,
			$el: null,
			get: ( name ) =>
				name === 'value' ? values.get( key ) : data[ name ],
			val: () => values.get( key ),
		};
	};

	const acf = {
		compat: 'nf',
		getFields: ( args = {} ) =>
			[ ...fields.keys() ]
				.map( field )
				.filter(
					( f ) =>
						( ! args.type || f.get( 'type' ) === args.type ) &&
						( ! args.name || f.get( 'name' ) === args.name ) &&
						( ! args.key || f.get( 'key' ) === args.key )
				),
		getField: ( key ) => {
			if ( fields.has( key ) ) {
				return field( key );
			}
			const byName = [ ...fields.values() ].find(
				( d ) => d.name === key
			);
			return byName ? field( byName.key ) : false;
		},
		addAction: ( name, callback, priority ) =>
			add( actions, name, callback, priority ),
		removeAction: ( name, callback ) => remove( actions, name, callback ),
		doAction: ( name, ...args ) => {
			for ( const { callback } of [ ...( actions[ name ] ?? [] ) ] ) {
				// A failing third-party handler must not stop the others or the edit form.
				try {
					callback( ...args );
				} catch ( e ) {
					// eslint-disable-next-line no-console
					console.error( e );
				}
			}
		},
		addFilter: ( name, callback, priority ) =>
			add( filters, name, callback, priority ),
		removeFilter: ( name, callback ) => remove( filters, name, callback ),
		applyFilters: ( name, value, ...args ) =>
			( filters[ name ] ?? [] ).reduce( ( v, { callback } ) => {
				try {
					return callback( v, ...args );
				} catch ( e ) {
					// eslint-disable-next-line no-console
					console.error( e );
					return v;
				}
			}, value ),
	};

	const controller = {
		/**
		 * Publish the form's fields and current values; fires `append` for new fields and `change` for changed values.
		 *
		 * @param {Object[]} list    Fields: `{ key, name, label, type }`.
		 * @param {Object}   current Values by field key.
		 */
		set( list, current ) {
			const before = values;
			const known = fields;
			fields = new Map( list.map( ( f ) => [ f.key, f ] ) );
			values = new Map(
				list
					.filter( ( f ) => f.key in current )
					.map( ( f ) => [ f.key, current[ f.key ] ] )
			);
			for ( const key of known.keys() ) {
				if ( ! fields.has( key ) ) {
					acf.doAction( 'remove', { key, ...known.get( key ) } );
				}
			}
			for ( const key of fields.keys() ) {
				if ( ! known.has( key ) ) {
					acf.doAction( 'append', field( key ) );
				} else if (
					JSON.stringify( before.get( key ) ) !==
					JSON.stringify( values.get( key ) )
				) {
					const f = field( key );
					acf.doAction( 'change', f );
					acf.doAction( 'change_field', f );
					acf.doAction( `change_field/key=${ key }`, f );
				}
			}
			if ( ! ready ) {
				ready = true;
				acf.doAction( 'ready' );
			}
		},
		/** Forget every field (the form was unmounted). */
		clear() {
			for ( const key of fields.keys() ) {
				acf.doAction( 'remove', field( key ) );
			}
			fields = new Map();
			values = new Map();
		},
	};

	return { acf, controller };
}

/**
 * Install the object as `window.acf` unless one is already there (ACF's own wins).
 *
 * @param {Object} win Window.
 * @return {Object|null} The controller, or null when ACF's object is in place.
 */
export function installAcfCompat( win ) {
	if ( win.acf && win.acf.compat !== 'nf' ) {
		return null;
	}
	if ( win.acf?.compat === 'nf' ) {
		return win.nfAcfCompat ?? null;
	}
	const { acf, controller } = createAcfCompat();
	win.acf = acf;
	win.nfAcfCompat = controller;
	return controller;
}
