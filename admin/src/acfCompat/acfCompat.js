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
 * @return {{acf: Object, controller: {set: (list: Object[], current: Object, source?: string) => void, clear: (source?: string) => void}}} The `acf` object and its controller.
 */
export function createAcfCompat() {
	/**
	 * Each edit form on the page (a menu screen has one per menu and per item) is a source with its own fields and
	 * values, so forms don't replace each other's fields.
	 *
	 * @type {Map<string, {fields: Map<string, Object>, values: Map<string, unknown>}>}
	 */
	const sources = new Map();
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

	// A field object reads the state it was made from, so one passed to `remove` still has its last value.
	const field = ( state, key ) => {
		const data = state.fields.get( key );
		return {
			data,
			key: data.key,
			$el: null,
			get: ( name ) =>
				name === 'value' ? state.values.get( key ) : data[ name ],
			val: () => state.values.get( key ),
		};
	};
	const all = () =>
		[ ...sources.values() ].flatMap( ( state ) =>
			[ ...state.fields.keys() ].map( ( key ) => field( state, key ) )
		);

	const acf = {
		compat: 'nfields',
		getFields: ( args = {} ) =>
			all().filter(
				( f ) =>
					( ! args.type || f.get( 'type' ) === args.type ) &&
					( ! args.name || f.get( 'name' ) === args.name ) &&
					( ! args.key || f.get( 'key' ) === args.key )
			),
		getField: ( key ) => {
			const list = all();
			return (
				list.find( ( f ) => f.key === key ) ??
				list.find( ( f ) => f.get( 'name' ) === key ) ??
				false
			);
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
		 * Publish one form's fields and current values; fires `append` for new fields, `change` for changed values and
		 * `remove` for fields the form no longer has.
		 *
		 * @param {Object[]} list     Fields: `{ key, name, label, type }`.
		 * @param {Object}   current  Values by field key.
		 * @param {string}   [source] The form, e.g. `post:12`.
		 */
		set( list, current, source = '' ) {
			const before = sources.get( source ) ?? {
				fields: new Map(),
				values: new Map(),
			};
			const state = {
				fields: new Map( list.map( ( f ) => [ f.key, f ] ) ),
				values: new Map(
					list
						.filter( ( f ) => f.key in current )
						.map( ( f ) => [ f.key, current[ f.key ] ] )
				),
			};
			sources.set( source, state );
			for ( const key of before.fields.keys() ) {
				if ( ! state.fields.has( key ) ) {
					acf.doAction( 'remove', field( before, key ) );
				}
			}
			for ( const key of state.fields.keys() ) {
				if ( ! before.fields.has( key ) ) {
					acf.doAction( 'append', field( state, key ) );
				} else if (
					JSON.stringify( before.values.get( key ) ) !==
					JSON.stringify( state.values.get( key ) )
				) {
					const f = field( state, key );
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
		/**
		 * Forget a form's fields (the form was unmounted), or every form's when no source is given.
		 *
		 * @param {string} [source] The form, as passed to `set`.
		 */
		clear( source ) {
			const gone =
				undefined === source
					? [ ...sources.keys() ]
					: [ source ].filter( ( s ) => sources.has( s ) );
			for ( const s of gone ) {
				const state = sources.get( s );
				sources.delete( s );
				for ( const key of state.fields.keys() ) {
					acf.doAction( 'remove', field( state, key ) );
				}
			}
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
	if ( win.acf && win.acf.compat !== 'nfields' ) {
		return null;
	}
	if ( win.acf?.compat === 'nfields' ) {
		return win.nfieldsAcfCompat ?? null;
	}
	const { acf, controller } = createAcfCompat();
	win.acf = acf;
	win.nfieldsAcfCompat = controller;
	return controller;
}
