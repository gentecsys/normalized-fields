/**
 * Maps each builder field type to a colour family for the type badge. Tested with node:test.
 */

export const TYPE_FAMILIES = {
	text: [ 'text', 'textarea', 'wysiwyg', 'password' ],
	number: [ 'number', 'range' ],
	choice: [ 'select', 'checkbox', 'radio', 'button_group', 'true_false' ],
	date: [ 'date_picker', 'date_time_picker', 'time_picker' ],
	media: [ 'image', 'file', 'gallery', 'oembed' ],
	relation: [
		'post_object',
		'page_link',
		'relationship',
		'taxonomy',
		'user',
	],
	link: [ 'link', 'url', 'email' ],
	layout: [ 'group', 'repeater' ],
};

/**
 * Family name for a field type; anything unlisted (colour picker, map, message) is `other`.
 *
 * @param {string} type Field type key.
 * @return {string} Family name.
 */
export function typeFamily( type ) {
	for ( const [ family, types ] of Object.entries( TYPE_FAMILIES ) ) {
		if ( types.includes( type ) ) {
			return family;
		}
	}
	return 'other';
}
