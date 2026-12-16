/**
 * Pure helpers for the media, relation, link and map controls (no React).
 *
 * Raw values follow ACF: an image or file is an attachment ID, a gallery a list of IDs, a relation an ID or a list
 * of IDs (post, user or term), a link `{ title, url, target }`, a map `{ address, lat, lng, zoom }` and a rich
 * text field an HTML string.
 */

import { __, sprintf } from '@wordpress/i18n';

export const MEDIA_TYPES = [ 'image', 'file', 'gallery' ];
export const RELATION_TYPES = [
	'post_object',
	'page_link',
	'relationship',
	'user',
	'taxonomy',
];

/**
 * Whether a relation or media field holds a list of IDs.
 *
 * @param {Object} field Field definition.
 * @return {boolean} True for a gallery, a relationship, or a multiple post object, page link, user or taxonomy.
 */
export function holdsList( field ) {
	return (
		field.type === 'gallery' ||
		field.type === 'relationship' ||
		( RELATION_TYPES.includes( field.type ) &&
			Number( field.multiple ) === 1 )
	);
}

/**
 * Positive integer IDs from any stored shape (an ID, a list, or a list of `{ID}` objects), without duplicates.
 *
 * @param {unknown} value Stored value.
 * @return {number[]} IDs in stored order.
 */
export function toIds( value ) {
	const list = Array.isArray( value ) ? value : [ value ];
	const out = [];
	for ( const item of list ) {
		const raw =
			item && typeof item === 'object' ? ( item.ID ?? item.id ) : item;
		const n = Number.parseInt( raw, 10 );
		if ( n > 0 && ! out.includes( n ) ) {
			out.push( n );
		}
	}
	return out;
}

/**
 * Value a media or relation control starts with.
 *
 * @param {Object}  field Field definition.
 * @param {unknown} value Stored value.
 * @return {number[]|number|string} A list of IDs, or one ID, or '' when empty.
 */
export function startIds( field, value ) {
	const ids = toIds( value );
	if ( holdsList( field ) ) {
		return ids;
	}
	return ids.length ? ids[ 0 ] : '';
}

/**
 * Value to store from a list of IDs.
 *
 * @param {Object}   field Field definition.
 * @param {number[]} ids   Selected IDs.
 * @return {number[]|number|string} List for list fields (cut to the maximum), else the first ID or ''.
 */
export function fromIds( field, ids ) {
	if ( holdsList( field ) ) {
		const max = Number( field.max ) || 0;
		return max > 0 ? ids.slice( 0, max ) : ids;
	}
	return ids.length ? ids[ 0 ] : '';
}

/**
 * Whether more IDs may be added.
 *
 * @param {Object}   field Field definition.
 * @param {number[]} ids   Selected IDs.
 * @return {boolean} False once the maximum is reached (a single-value field holds one).
 */
export function canAdd( field, ids ) {
	if ( ! holdsList( field ) ) {
		return ids.length < 1;
	}
	const max = Number( field.max ) || 0;
	return max === 0 || ids.length < max;
}

/**
 * Move one ID up or down.
 *
 * @param {number[]} ids   IDs.
 * @param {number}   index Position to move.
 * @param {number}   by    -1 for up, 1 for down.
 * @return {number[]} New list (the same one when the move is out of range).
 */
export function moveId( ids, index, by ) {
	const to = index + by;
	if ( to < 0 || to >= ids.length ) {
		return ids;
	}
	const next = [ ...ids ];
	[ next[ index ], next[ to ] ] = [ next[ to ], next[ index ] ];
	return next;
}

/**
 * Names (`post_type`, `taxonomy`, `role`) in a field setting, which ACF stores as a list or a single string.
 *
 * @param {unknown} setting Field setting.
 * @return {string[]} Non-empty names.
 */
export function names( setting ) {
	const list = Array.isArray( setting ) ? setting : [ setting ];
	return list
		.filter( ( name ) => name !== undefined && name !== null )
		.map( String )
		.filter( Boolean );
}

/**
 * REST path that searches the objects a relation field may pick.
 *
 * @param {Object} field Field definition.
 * @param {string} term  Search text.
 * @param {string} base  REST base of the taxonomy (taxonomy fields only; looked up from `/wp/v2/taxonomies`).
 * @return {string} Path with its query string.
 */
export function searchPath( field, term, base = '' ) {
	const q = `search=${ encodeURIComponent( term ) }&per_page=20`;
	if ( field.type === 'user' ) {
		return `/wp/v2/users?context=view&${ q }`;
	}
	if ( field.type === 'taxonomy' ) {
		return `/wp/v2/${ base || 'categories' }?${ q }`;
	}
	const types = names( field.post_type );
	const subtypes = types.length ? `&subtype=${ types.join( ',' ) }` : '';
	return `/wp/v2/search?type=post&${ q }${ subtypes }`;
}

/**
 * Option from a search result of any relation type.
 *
 * @param {Object} item REST item.
 * @return {{value: number, label: string}|null} Option, or null when it has no ID.
 */
export function toOption( item ) {
	const value = Number.parseInt( item?.id ?? item?.ID, 10 );
	if ( ! ( value > 0 ) ) {
		return null;
	}
	const label = item.title ?? item.name ?? item.label ?? `#${ value }`;
	return {
		value,
		label: String(
			typeof label === 'object' ? ( label.rendered ?? '' ) : label
		),
	};
}

/**
 * A link value with every part present.
 *
 * @param {unknown} value Stored value.
 * @return {{url: string, title: string, target: string, type: string, post_id: number}} Link; `type` is `internal` for a link to a post, else `external`.
 */
export function linkValue( value ) {
	const v = value && typeof value === 'object' ? value : {};
	const postId = Number.parseInt( v.post_id, 10 );
	const internal = v.type === 'internal' && postId > 0;
	return {
		...v,
		url: String( v.url ?? '' ),
		title: String( v.title ?? '' ),
		target: v.target === '_blank' ? '_blank' : '',
		type: internal ? 'internal' : 'external',
		post_id: internal ? postId : 0,
	};
}

/**
 * Which kinds of link a Link field takes, from its "Link to" setting.
 *
 * @param {Object} field Field definition.
 * @return {string[]} `internal`, `external`, or both.
 */
export function linkKinds( field ) {
	const to = field?.link_to;
	if ( to === 'internal' || to === 'external' ) {
		return [ to ];
	}
	return [ 'internal', 'external' ];
}

/**
 * The kind a link shows: the saved one when the field allows it, else the first allowed kind.
 *
 * @param {Object}  field  Field definition.
 * @param {unknown} link   Link value.
 * @param {string}  [pick] Kind the editor picked.
 * @return {string} `internal` or `external`.
 */
export function linkKind( field, link, pick = '' ) {
	const kinds = linkKinds( field );
	const wanted = pick || linkValue( link ).type;
	return kinds.includes( wanted ) ? wanted : kinds[ 0 ];
}

/**
 * Link value after the editor switches kind: the other kind's parts are cleared, text and tab setting stay.
 *
 * @param {unknown} link Link value.
 * @param {string}  kind `internal` or `external`.
 * @return {Object} Link.
 */
export function switchLinkKind( link, kind ) {
	const v = linkValue( link );
	return {
		...v,
		url: '',
		post_id: 0,
		type: kind === 'internal' ? 'internal' : 'external',
	};
}

/**
 * A map value with every part present.
 *
 * @param {unknown} value Stored value.
 * @return {{address: string, lat: string, lng: string, zoom: string}} Map.
 */
export function mapValue( value ) {
	const v = value && typeof value === 'object' ? value : {};
	return {
		...v,
		address: String( v.address ?? '' ),
		lat: String( v.lat ?? '' ),
		lng: String( v.lng ?? '' ),
		zoom: String( v.zoom ?? '' ),
	};
}

/**
 * Whether a link or map value is empty, so it is stored as ''.
 *
 * @param {Object} value Link or map value.
 * @return {boolean} True when the main parts are blank.
 */
export function isBlank( value ) {
	return ! (
		value.url ||
		value.post_id > 0 ||
		value.address ||
		value.lat ||
		value.lng
	);
}

/**
 * First limit a media-library attachment breaks, in the same words as the server's check.
 *
 * @param {Object} field Field definition (`min_width`, `max_width`, `min_height`, `max_height`, `min_size`, `max_size` in MB, `mime_types`).
 * @param {Object} file  Attachment as the media frame returns it (`filename`, `filesizeInBytes`, `width`, `height`).
 * @return {string} Error message, or an empty string when the file is within the limits.
 */
export function mediaLimitError( field, file ) {
	const name = String( file?.filename || `#${ file?.id ?? '' }` );
	const types = String( field.mime_types ?? '' )
		.split( ',' )
		.map( ( t ) => t.trim().replace( /^\./, '' ).toLowerCase() )
		.filter( Boolean );
	const ext = name.includes( '.' )
		? name.split( '.' ).pop().toLowerCase()
		: '';
	if ( types.length && ! types.includes( ext ) ) {
		return sprintf(
			/* translators: 1: file name, 2: allowed file types. */
			__(
				'%1$s is not an allowed file type (%2$s).',
				'normalized-fields'
			),
			name,
			types.join( ', ' )
		);
	}
	const bytes = Number( file?.filesizeInBytes ) || 0;
	const minSize = Number( field.min_size ) || 0;
	const maxSize = Number( field.max_size ) || 0;
	if ( minSize > 0 && bytes < minSize * 1048576 ) {
		return sprintf(
			/* translators: 1: file name, 2: minimum size in MB. */
			__(
				'%1$s is smaller than the minimum file size of %2$s MB.',
				'normalized-fields'
			),
			name,
			String( minSize )
		);
	}
	if ( maxSize > 0 && bytes > maxSize * 1048576 ) {
		return sprintf(
			/* translators: 1: file name, 2: maximum size in MB. */
			__(
				'%1$s is larger than the maximum file size of %2$s MB.',
				'normalized-fields'
			),
			name,
			String( maxSize )
		);
	}
	if ( field.type === 'file' ) {
		return '';
	}
	const width = Number( file?.width ) || 0;
	const height = Number( file?.height ) || 0;
	const rules = [
		[
			'min_width',
			width,
			true,
			/* translators: 1: file name, 2: minimum width in px. */
			__(
				'%1$s is narrower than the minimum width of %2$d px.',
				'normalized-fields'
			),
		],
		[
			'max_width',
			width,
			false,
			/* translators: 1: file name, 2: maximum width in px. */
			__(
				'%1$s is wider than the maximum width of %2$d px.',
				'normalized-fields'
			),
		],
		[
			'min_height',
			height,
			true,
			/* translators: 1: file name, 2: minimum height in px. */
			__(
				'%1$s is shorter than the minimum height of %2$d px.',
				'normalized-fields'
			),
		],
		[
			'max_height',
			height,
			false,
			/* translators: 1: file name, 2: maximum height in px. */
			__(
				'%1$s is taller than the maximum height of %2$d px.',
				'normalized-fields'
			),
		],
	];
	for ( const [ key, actual, isMin, text ] of rules ) {
		const limit = Math.trunc( Number( field[ key ] ) ) || 0;
		if (
			limit > 0 &&
			actual > 0 &&
			( isMin ? actual < limit : actual > limit )
		) {
			return sprintf( text, name, limit );
		}
	}
	return '';
}
