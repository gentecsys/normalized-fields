/**
 * Pure helpers of the `nfields/field` editor binding source. The source reads the edited post's `nfields` entity field, so a
 * bound block shows unsaved edits and `setValues` joins the post save.
 */

/** Field types whose value is one plain string or number, so a bound attribute can be written back. */
export const EDITABLE_TYPES = [
	'text',
	'textarea',
	'number',
	'range',
	'email',
	'url',
	'wysiwyg',
];

/**
 * Normalise the arguments of one binding.
 *
 * @param {Object} binding A binding entry: `{ source, args }`.
 * @return {{key: string, object: string, row: ?number, sub: string}} Arguments with defaults.
 */
export function bindingArgs( binding ) {
	const args = binding?.args ?? {};
	const row = Number.isInteger( args.row ) && args.row >= 0 ? args.row : null;
	return {
		key: typeof args.key === 'string' ? args.key : '',
		object: typeof args.object === 'string' ? args.object : 'current',
		row,
		sub: typeof args.sub === 'string' ? args.sub : '',
	};
}

/**
 * Turn a field value into what one block attribute takes.
 *
 * @param {unknown} value     Field value as the REST field returns it.
 * @param {string}  attribute Bound attribute name.
 * @return {string|undefined} Text, or undefined when the value does not fit (the block keeps its own text).
 */
export function attributeText( value, attribute ) {
	if ( value === null || value === undefined ) {
		return undefined;
	}
	if ( typeof value === 'string' ) {
		return value;
	}
	if ( typeof value === 'number' ) {
		return String( value );
	}
	if ( typeof value === 'boolean' ) {
		return value ? '1' : '';
	}
	if ( Array.isArray( value ) ) {
		return value.every(
			( v ) => typeof v === 'string' || typeof v === 'number'
		)
			? value.join( ', ' )
			: undefined;
	}
	if ( typeof value === 'object' ) {
		const picked =
			value[ attribute ] ??
			( attribute === 'text' ? value.title : undefined );
		return typeof picked === 'string' || typeof picked === 'number'
			? String( picked )
			: undefined;
	}
	return undefined;
}

/**
 * Read the value a binding points at.
 *
 * @param {Object} nfields   The `nfields` map of the edited object.
 * @param {Object} args      Result of bindingArgs().
 * @param {string} attribute Bound attribute name.
 * @return {string|undefined} Attribute text.
 */
export function readBinding( nfields, args, attribute ) {
	if (
		! nfields ||
		args.key === '' ||
		! Object.hasOwn( nfields, args.key )
	) {
		return undefined;
	}
	let value = nfields[ args.key ];
	if ( args.row !== null || args.sub !== '' ) {
		const row =
			Array.isArray( value ) && args.row !== null
				? value[ args.row ]
				: undefined;
		value = row && args.sub !== '' ? row[ args.sub ] : undefined;
	}
	return attributeText( value, attribute );
}

/**
 * Whether a binding can be written back from the editor.
 *
 * @param {Object}  args  Result of bindingArgs().
 * @param {?Object} field Exposed field description (`type`), or undefined when unknown.
 * @return {boolean} True for a plain field of the edited post, or one sub-field of a Series row.
 */
export function isEditable( args, field ) {
	if ( args.object !== 'current' || args.key === '' || ! field ) {
		return false;
	}
	if ( args.row !== null || args.sub !== '' ) {
		const sub = ( field.sub_fields ?? [] ).find(
			( f ) => f.name === args.sub
		);
		return (
			args.row !== null &&
			field.type === 'repeater' &&
			Boolean( sub ) &&
			EDITABLE_TYPES.includes( sub.type )
		);
	}
	return EDITABLE_TYPES.includes( field.type );
}

/**
 * The partial `nfields` map to put into the entity edit for one written value.
 *
 * @param {Object} nfields Current `nfields` map of the edited object.
 * @param {Object} args    Result of bindingArgs().
 * @param {string} value   New attribute text.
 * @return {Object} `{ [key]: value }`, with the Series rows copied when a sub-field is set.
 */
export function editedValue( nfields, args, value ) {
	if ( args.row === null ) {
		return { [ args.key ]: value };
	}
	const rows = Array.isArray( nfields?.[ args.key ] )
		? [ ...nfields[ args.key ] ]
		: [];
	rows[ args.row ] = { ...( rows[ args.row ] ?? {} ), [ args.sub ]: value };
	return { [ args.key ]: rows };
}

/**
 * Entries for the editor's field picker.
 *
 * @param {Object[]} fields Exposed fields: `{ name, label, type }`.
 * @return {{label: string, type: string, args: Object}[]} Picker entries.
 */
export function fieldsList( fields ) {
	return ( fields ?? [] )
		.filter( ( f ) => f && typeof f.name === 'string' && f.name !== '' )
		.map( ( f ) => ( {
			label: f.label || f.name,
			type: [ 'number', 'range' ].includes( f.type )
				? 'number'
				: 'string',
			args: { key: f.name, object: 'current' },
		} ) );
}

/** Data store holding the NF panel's unsaved values, so bound blocks show them before the post is saved. */
export const LIVE_STORE = 'nfields/bindings-live';

/**
 * The new text per attribute from one `setValues` call. WordPress passes it as `bindings[ attribute ].newValue`;
 * a separate `values` map is still read when given.
 *
 * @param {Object} bindings Bindings being written: `{ [attribute]: { args, newValue } }`.
 * @param {Object} values   Optional `{ [attribute]: value }`.
 * @return {Object} `{ [attribute]: string }`.
 */
export function newValues( bindings, values ) {
	const out = {};
	for ( const [ attribute, binding ] of Object.entries( bindings ?? {} ) ) {
		let value;
		if ( values && typeof values === 'object' && attribute in values ) {
			value = values[ attribute ];
		} else if (
			binding &&
			typeof binding === 'object' &&
			'newValue' in binding
		) {
			value = binding.newValue;
		} else {
			continue;
		}
		// Rich text arrives as an object whose string form is its HTML.
		out[ attribute ] =
			value === null || value === undefined ? '' : String( value );
	}
	return out;
}

/**
 * The panel values bound blocks can show: top-level fields of a type a binding writes, by field name.
 *
 * @param {Object[]} fields Panel fields: `{ key, name, type }`.
 * @param {Object}   values Panel values by field key.
 * @return {Object} `{ [name]: value }`.
 */
export function liveValues( fields, values ) {
	const out = {};
	for ( const field of fields ?? [] ) {
		if (
			field?.name &&
			EDITABLE_TYPES.includes( field.type ) &&
			field.key in ( values ?? {} )
		) {
			out[ field.name ] = values[ field.key ];
		}
	}
	return out;
}

/**
 * Values the panel takes over from bound blocks: the `nfields` entity edits that changed since the panel last looked.
 *
 * @param {Object[]} fields   Panel fields: `{ key, name, type }`.
 * @param {?Object}  edits    Current `nfields` entity edits, by field name.
 * @param {?Object}  previous The edits the panel saw last time.
 * @return {Object} `{ [field key]: value }`.
 */
export function fromBlockEdits( fields, edits, previous ) {
	const out = {};
	if ( ! edits || typeof edits !== 'object' ) {
		return out;
	}
	for ( const field of fields ?? [] ) {
		if (
			field?.name &&
			EDITABLE_TYPES.includes( field.type ) &&
			field.name in edits &&
			edits[ field.name ] !== previous?.[ field.name ]
		) {
			out[ field.key ] = edits[ field.name ];
		}
	}
	return out;
}

/**
 * Fields whose block edit is gone (undone, or written by a post save): in the edits the panel saw last time, not now.
 *
 * @param {Object[]} fields   Panel fields: `{ key, name, type }`.
 * @param {?Object}  edits    Current `nfields` entity edits, by field name.
 * @param {?Object}  previous The edits the panel saw last time.
 * @return {Object} `{ [field key]: value the edit had }`.
 */
export function goneBlockEdits( fields, edits, previous ) {
	const out = {};
	for ( const field of fields ?? [] ) {
		if (
			field?.name &&
			EDITABLE_TYPES.includes( field.type ) &&
			field.name in ( previous ?? {} ) &&
			! ( field.name in ( edits ?? {} ) )
		) {
			out[ field.key ] = previous[ field.name ];
		}
	}
	return out;
}
