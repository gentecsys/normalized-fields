/**
 * Builds the HTML that SEO content analysis reads from NF's fields. Pure, tested with node:test.
 */

const TEXT_TYPES = [ 'text', 'textarea' ];
const HTML_TYPES = [ 'wysiwyg' ];

const escapeHtml = ( text ) =>
	String( text )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );

/**
 * HTML for one field's value; Series rows and Group values are walked through their sub-fields.
 *
 * @param {Object}  field Field definition (`type`, `sub_fields`).
 * @param {unknown} value Current value.
 * @return {string} HTML, empty when the field has nothing to analyse.
 */
export function fieldHtml( field, value ) {
	if ( ! field || value === undefined || value === null ) {
		return '';
	}
	if ( TEXT_TYPES.includes( field.type ) ) {
		const text = String( value ).trim();
		return text ? `<p>${ escapeHtml( text ) }</p>` : '';
	}
	if ( HTML_TYPES.includes( field.type ) ) {
		return String( value ).trim();
	}
	const subs = Array.isArray( field.sub_fields ) ? field.sub_fields : [];
	if ( field.type === 'group' && typeof value === 'object' ) {
		return subs.map( ( s ) => fieldHtml( s, value[ s.key ] ) ).join( '' );
	}
	if ( field.type === 'repeater' && Array.isArray( value ) ) {
		return value
			.filter( ( row ) => row && typeof row === 'object' )
			.map( ( row ) =>
				subs.map( ( s ) => fieldHtml( s, row[ s.key ] ) ).join( '' )
			)
			.join( '' );
	}
	return '';
}

/**
 * Append every analysable field's HTML to the editor's own content.
 *
 * @param {string}   content Content the SEO plugin already has.
 * @param {Object[]} fields  Field objects from `window.acf.getFields()` (`get( 'type' )`, `get( 'sub_fields' )`, `val()`).
 * @return {string} Content with the fields added.
 */
export function withFieldContent( content, fields ) {
	const extra = fields
		.map( ( f ) =>
			fieldHtml(
				{ type: f.get( 'type' ), sub_fields: f.get( 'sub_fields' ) },
				f.val()
			)
		)
		.join( '' );
	return extra ? `${ content }${ extra }` : content;
}
