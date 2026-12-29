/**
 * Pure helpers for the builder's per-type field settings (text, number, choice and boolean types).
 *
 * Settings are stored in ACF's format on the field object: `required` and `allow_null` as 0 or 1, `choices` as
 * an object of value => label.
 */

export const TEXT_TYPES = [ 'text', 'textarea', 'email', 'url', 'password' ];
export const NUMBER_TYPES = [ 'number', 'range' ];
export const CHOICE_TYPES = [ 'select', 'checkbox', 'radio', 'button_group' ];
export const BOOLEAN_TYPES = [ 'true_false' ];
export const POST_TYPES = [ 'post_object', 'page_link', 'relationship' ];
export const MEDIA_TYPES = [ 'image', 'file', 'gallery' ];
export const RELATION_TYPES = [ ...POST_TYPES, 'taxonomy', 'user' ];
export const DATE_TYPES = [ 'date_picker', 'date_time_picker', 'time_picker' ];
// Types handled by `OtherTypeSettings`: dates, rich text, colour, oEmbed, link, map, message, group and Series.
export const OTHER_TYPES = [
	...DATE_TYPES,
	'wysiwyg',
	'color_picker',
	'oembed',
	'link',
	'google_map',
	'message',
	'group',
	'repeater',
];

// ACF's default display and return formats for the date types (PHP date() syntax).
export const DATE_DEFAULTS = {
	date_picker: { display_format: 'd/m/Y', return_format: 'd/m/Y' },
	date_time_picker: {
		display_format: 'd/m/Y g:i a',
		return_format: 'd/m/Y g:i a',
	},
	time_picker: { display_format: 'g:i a', return_format: 'g:i a' },
};

const DATE_KINDS = {
	date_picker: 'date',
	date_time_picker: 'date_time',
	time_picker: 'time',
};

/**
 * The format a date, date-time or time picker uses while it has none of its own: the global setting, else ACF's
 * default. The server sends the global formats in `window.nfieldsAdmin.site.dateFormats`.
 *
 * @param {string} type    Field type.
 * @param {string} purpose `display` or `return`.
 * @return {string} PHP date format, or '' for a type that is not a date type.
 */
export function inheritedDateFormat( type, purpose ) {
	const kind = DATE_KINDS[ type ];
	if ( ! kind ) {
		return '';
	}
	const global =
		( typeof window !== 'undefined' &&
			window.nfieldsAdmin?.site?.dateFormats?.[ kind ]?.[ purpose ] ) ||
		'';
	return global || DATE_DEFAULTS[ type ][ `${ purpose }_format` ];
}

// Defaults ACF applies when a setting is absent; used when a field changes to one of these types.
const RETURN_DEFAULTS = {
	post_object: 'object',
	relationship: 'object',
	page_link: 'permalink',
	taxonomy: 'id',
	user: 'array',
	image: 'array',
	file: 'array',
	gallery: 'array',
	link: 'array',
	color_picker: 'string',
};

/**
 * Whether the settings panel has type-specific controls for a type.
 *
 * @param {string} type Field type.
 * @return {boolean} True for text, number, choice and boolean types.
 */
export function hasTypeSettings( type ) {
	return [
		...TEXT_TYPES,
		...NUMBER_TYPES,
		...CHOICE_TYPES,
		...BOOLEAN_TYPES,
		...RELATION_TYPES,
		...MEDIA_TYPES,
		...OTHER_TYPES,
	].includes( type );
}

/**
 * A setting as a list of strings: ACF stores post types, taxonomies and roles as arrays, but a single string or
 * an empty value can come from older JSON.
 *
 * @param {unknown} value Stored value.
 * @return {string[]} List of non-empty strings.
 */
export function toList( value ) {
	const list = Array.isArray( value ) ? value : [ value ];
	return list.filter( ( v ) => typeof v === 'string' && v !== '' );
}

/**
 * The return formats a relation or media type offers, as value => label key pairs for the panel.
 *
 * @param {string} type Field type.
 * @return {string[]} Return format values; empty when the type has none.
 */
export function returnFormats( type ) {
	switch ( type ) {
		case 'post_object':
		case 'relationship':
			return [ 'object', 'id' ];
		case 'page_link':
			return [ 'permalink', 'id' ];
		case 'taxonomy':
			return [ 'id', 'object' ];
		case 'user':
			return [ 'array', 'object', 'id' ];
		case 'image':
		case 'file':
		case 'gallery':
			return [ 'array', 'url', 'id' ];
		case 'link':
			return [ 'array', 'url' ];
		case 'color_picker':
			return [ 'string', 'array' ];
		default:
			return [];
	}
}

/**
 * Whether a type keeps several values (checkbox, or a select with `multiple`).
 *
 * @param {Object} field Field.
 * @return {boolean} True when the field stores a list.
 */
export function isMultiple( field ) {
	if ( [ 'post_object', 'page_link', 'user' ].includes( field.type ) ) {
		return Number( field.multiple ) === 1;
	}
	if ( field.type === 'relationship' || field.type === 'gallery' ) {
		return true;
	}
	if ( field.type === 'taxonomy' ) {
		return [ 'checkbox', 'multi_select' ].includes( field.field_type );
	}
	return (
		field.type === 'checkbox' ||
		( field.type === 'select' && Number( field.multiple ) === 1 )
	);
}

/**
 * Choices as one line each: `value : label`, or just `value` when the label is the same.
 *
 * @param {Object} choices Choices, value => label.
 * @return {string} Text for the choices editor.
 */
export function choicesToText( choices ) {
	if ( ! choices || typeof choices !== 'object' ) {
		return '';
	}
	return Object.entries( choices )
		.map( ( [ value, label ] ) =>
			String( label ) === value ? value : `${ value } : ${ label }`
		)
		.join( '\n' );
}

/**
 * Parse the choices editor text. A line is `value : label` or `value` (the label is then the value). Blank lines
 * are skipped; a repeated value keeps its last label.
 *
 * @param {string} text Editor text.
 * @return {Object} Choices, value => label.
 */
export function textToChoices( text ) {
	const choices = {};
	String( text ?? '' )
		.split( /\r?\n/ )
		.forEach( ( line ) => {
			const at = line.indexOf( ':' );
			const value = ( at < 0 ? line : line.slice( 0, at ) ).trim();
			if ( value === '' || value === '__proto__' ) {
				return;
			}
			const label = at < 0 ? '' : line.slice( at + 1 ).trim();
			choices[ value ] = label === '' ? value : label;
		} );
	return choices;
}

/**
 * Choice values that appear on more than one line of the editor text.
 *
 * @param {string} text Editor text.
 * @return {string[]} Repeated values.
 */
export function repeatedChoices( text ) {
	const seen = new Set();
	const repeated = new Set();
	String( text ?? '' )
		.split( /\r?\n/ )
		.forEach( ( line ) => {
			const at = line.indexOf( ':' );
			const value = ( at < 0 ? line : line.slice( 0, at ) ).trim();
			if ( value === '' ) {
				return;
			}
			if ( seen.has( value ) ) {
				repeated.add( value );
			}
			seen.add( value );
		} );
	return [ ...repeated ];
}

/**
 * Settings to apply when a field changes type: choice types get an empty choices object, a select keeps
 * `multiple` only on select; the rest are left as they are (ACF ignores unused settings).
 *
 * @param {Object} field   Field before the change.
 * @param {string} newType New type.
 * @return {Object} Changes to merge into the field.
 */
export function settingsForType( field, newType ) {
	const changes = {};
	if ( CHOICE_TYPES.includes( newType ) && ! field.choices ) {
		changes.choices = {};
	}
	if (
		! [ 'select', 'post_object', 'page_link', 'user' ].includes(
			newType
		) &&
		field.multiple
	) {
		changes.multiple = 0;
	}
	if ( newType === 'taxonomy' ) {
		if ( ! field.taxonomy ) {
			changes.taxonomy = 'category';
		}
		if ( ! field.field_type ) {
			changes.field_type = 'checkbox';
		}
	}
	// Date types store no format of their own: they inherit the global format until the field overrides it.
	if ( newType === 'repeater' && ! field.layout ) {
		changes.layout = 'table';
	}
	if ( newType === 'group' && ! field.layout ) {
		changes.layout = 'block';
	}
	// A return format that the new type does not offer is replaced by that type's default.
	const formats = returnFormats( newType );
	if ( formats.length > 0 && ! formats.includes( field.return_format ) ) {
		changes.return_format = RETURN_DEFAULTS[ newType ];
	}
	return changes;
}

/**
 * Whether a setting is empty or a number within -limit..limit (a map centre coordinate).
 *
 * @param {unknown} value Stored value.
 * @param {number}  limit Largest absolute value.
 * @return {boolean} True when empty or in range.
 */
export function isCoordinate( value, limit ) {
	if ( value === '' || value === null || value === undefined ) {
		return true;
	}
	const n = Number( value );
	return Number.isFinite( n ) && Math.abs( n ) <= limit;
}

/**
 * The sub-fields of a Series a "collapsed" setting can point to, as select options (ACF stores the sub-field key).
 *
 * @param {Object} field Series field.
 * @return {{value: string, label: string}[]} Options, led by "none".
 */
export function collapsedChoices( field ) {
	return ( field.sub_fields ?? [] )
		.filter( ( f ) => f.key )
		.map( ( f ) => ( {
			value: f.key,
			label: f.label || f.name || f.key,
		} ) );
}

/**
 * Validate a field's type settings.
 *
 * @param {Object} field Field.
 * @return {string[]} Problem codes: `min_max` (min above max), `size_min_max` (media size limits reversed), `width_min_max` and `height_min_max` (pixel limits reversed), `map_center` (a map centre outside the latitude or longitude range), `taxonomy_empty` (a taxonomy field with no taxonomy), `choices_empty` (a choice type with no choices).
 */
export function validateSettings( field ) {
	const problems = [];
	if ( NUMBER_TYPES.includes( field.type ) ) {
		const min =
			field.min === '' || field.min === null || field.min === undefined
				? NaN
				: Number( field.min );
		const max =
			field.max === '' || field.max === null || field.max === undefined
				? NaN
				: Number( field.max );
		if ( ! Number.isNaN( min ) && ! Number.isNaN( max ) && min > max ) {
			problems.push( 'min_max' );
		}
	}
	if ( field.type === 'google_map' ) {
		const lat = field.center_lat;
		const lng = field.center_lng;
		if ( ! isCoordinate( lat, 90 ) || ! isCoordinate( lng, 180 ) ) {
			problems.push( 'map_center' );
		}
	}
	if ( [ 'relationship', 'gallery', 'repeater' ].includes( field.type ) ) {
		const min = Number( field.min );
		const max = Number( field.max );
		if ( min > 0 && max > 0 && min > max ) {
			problems.push( 'min_max' );
		}
	}
	if ( MEDIA_TYPES.includes( field.type ) ) {
		const min = Number( field.min_size );
		const max = Number( field.max_size );
		if ( min > 0 && max > 0 && min > max ) {
			problems.push( 'size_min_max' );
		}
		for ( const dim of [ 'width', 'height' ] ) {
			const lo = Number( field[ `min_${ dim }` ] );
			const hi = Number( field[ `max_${ dim }` ] );
			if ( lo > 0 && hi > 0 && lo > hi ) {
				problems.push( `${ dim }_min_max` );
			}
		}
	}
	if ( field.type === 'taxonomy' && ! field.taxonomy ) {
		problems.push( 'taxonomy_empty' );
	}
	if (
		CHOICE_TYPES.includes( field.type ) &&
		Object.keys( field.choices ?? {} ).length === 0
	) {
		problems.push( 'choices_empty' );
	}
	return problems;
}

/**
 * Token text for a slug in the post type and role fields: "Label (slug)", so two items with the same label stay
 * apart. A slug the site does not know shows as itself.
 *
 * @param {Object[]} choices Site choices, `{ value, label }`.
 * @param {string}   slug    Stored slug.
 * @return {string} Token text.
 */
export function slugToken( choices, slug ) {
	const found = choices.find( ( c ) => c.value === slug );
	return found ? `${ found.label } (${ slug })` : slug;
}

/**
 * Stored slugs after the tokens of the field changed. Tokens that match a site choice (by token text) or a slug
 * already stored are kept, so a slug the site no longer knows (an imported field) survives other edits; any other
 * typed text is dropped.
 *
 * @param {Object[]} choices Site choices, `{ value, label }`.
 * @param {string[]} stored  Slugs stored before the change.
 * @param {string[]} tokens  Tokens after the change.
 * @return {string[]} New slugs.
 */
export function tokensToSlugs( choices, stored, tokens ) {
	const byToken = new Map(
		choices.map( ( c ) => [ slugToken( choices, c.value ), c.value ] )
	);
	const known = new Set( stored );
	return tokens
		.map( ( t ) => byToken.get( t ) ?? ( known.has( t ) ? t : '' ) )
		.filter( ( t, i, all ) => t !== '' && all.indexOf( t ) === i );
}
