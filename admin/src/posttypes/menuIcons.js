import { __ } from '@wordpress/i18n';

/**
 * Dashicons offered by the post type menu icon picker, as `[ class, label ]`.
 * The labels are the buttons' accessible names, so they are translated.
 */
export const MENU_ICONS = [
	[ 'dashicons-admin-post', __( 'Post', 'normalized-fields' ) ],
	[ 'dashicons-admin-page', __( 'Page', 'normalized-fields' ) ],
	[ 'dashicons-admin-media', __( 'Media', 'normalized-fields' ) ],
	[ 'dashicons-admin-links', __( 'Links', 'normalized-fields' ) ],
	[ 'dashicons-admin-comments', __( 'Comments', 'normalized-fields' ) ],
	[ 'dashicons-admin-appearance', __( 'Appearance', 'normalized-fields' ) ],
	[ 'dashicons-admin-plugins', __( 'Plugins', 'normalized-fields' ) ],
	[ 'dashicons-admin-users', __( 'Users', 'normalized-fields' ) ],
	[ 'dashicons-admin-tools', __( 'Tools', 'normalized-fields' ) ],
	[ 'dashicons-admin-settings', __( 'Settings', 'normalized-fields' ) ],
	[ 'dashicons-admin-site', __( 'Site', 'normalized-fields' ) ],
	[ 'dashicons-admin-home', __( 'Home', 'normalized-fields' ) ],
	[ 'dashicons-admin-generic', __( 'Generic', 'normalized-fields' ) ],
	[ 'dashicons-admin-network', __( 'Key', 'normalized-fields' ) ],
	[ 'dashicons-calendar', __( 'Calendar', 'normalized-fields' ) ],
	[ 'dashicons-calendar-alt', __( 'Calendar alt', 'normalized-fields' ) ],
	[ 'dashicons-megaphone', __( 'Megaphone', 'normalized-fields' ) ],
	[ 'dashicons-store', __( 'Store', 'normalized-fields' ) ],
	[ 'dashicons-cart', __( 'Cart', 'normalized-fields' ) ],
	[ 'dashicons-products', __( 'Products', 'normalized-fields' ) ],
	[ 'dashicons-money-alt', __( 'Money', 'normalized-fields' ) ],
	[ 'dashicons-tickets-alt', __( 'Tickets', 'normalized-fields' ) ],
	[ 'dashicons-businessperson', __( 'Person', 'normalized-fields' ) ],
	[ 'dashicons-groups', __( 'Groups', 'normalized-fields' ) ],
	[ 'dashicons-id', __( 'ID card', 'normalized-fields' ) ],
	[ 'dashicons-awards', __( 'Award', 'normalized-fields' ) ],
	[ 'dashicons-star-filled', __( 'Star', 'normalized-fields' ) ],
	[ 'dashicons-heart', __( 'Heart', 'normalized-fields' ) ],
	[ 'dashicons-location', __( 'Location', 'normalized-fields' ) ],
	[ 'dashicons-location-alt', __( 'Location alt', 'normalized-fields' ) ],
	[ 'dashicons-building', __( 'Building', 'normalized-fields' ) ],
	[ 'dashicons-palmtree', __( 'Palm tree', 'normalized-fields' ) ],
	[ 'dashicons-food', __( 'Food', 'normalized-fields' ) ],
	[ 'dashicons-coffee', __( 'Coffee', 'normalized-fields' ) ],
	[ 'dashicons-book', __( 'Book', 'normalized-fields' ) ],
	[ 'dashicons-book-alt', __( 'Book alt', 'normalized-fields' ) ],
	[ 'dashicons-welcome-learn-more', __( 'Learning', 'normalized-fields' ) ],
	[ 'dashicons-portfolio', __( 'Portfolio', 'normalized-fields' ) ],
	[ 'dashicons-clipboard', __( 'Clipboard', 'normalized-fields' ) ],
	[ 'dashicons-media-document', __( 'Document', 'normalized-fields' ) ],
	[ 'dashicons-media-video', __( 'Video', 'normalized-fields' ) ],
	[ 'dashicons-media-audio', __( 'Audio', 'normalized-fields' ) ],
	[ 'dashicons-camera', __( 'Camera', 'normalized-fields' ) ],
	[ 'dashicons-format-gallery', __( 'Gallery', 'normalized-fields' ) ],
	[ 'dashicons-format-image', __( 'Image', 'normalized-fields' ) ],
	[ 'dashicons-microphone', __( 'Microphone', 'normalized-fields' ) ],
	[ 'dashicons-playlist-video', __( 'Playlist', 'normalized-fields' ) ],
	[ 'dashicons-testimonial', __( 'Testimonial', 'normalized-fields' ) ],
	[ 'dashicons-email', __( 'Email', 'normalized-fields' ) ],
	[ 'dashicons-phone', __( 'Phone', 'normalized-fields' ) ],
	[ 'dashicons-share', __( 'Share', 'normalized-fields' ) ],
	[ 'dashicons-rss', __( 'RSS', 'normalized-fields' ) ],
	[ 'dashicons-tag', __( 'Tag', 'normalized-fields' ) ],
	[ 'dashicons-category', __( 'Category', 'normalized-fields' ) ],
	[ 'dashicons-archive', __( 'Archive', 'normalized-fields' ) ],
	[ 'dashicons-database', __( 'Database', 'normalized-fields' ) ],
	[ 'dashicons-chart-bar', __( 'Chart', 'normalized-fields' ) ],
	[ 'dashicons-lightbulb', __( 'Idea', 'normalized-fields' ) ],
	[ 'dashicons-hammer', __( 'Hammer', 'normalized-fields' ) ],
	[ 'dashicons-shield', __( 'Shield', 'normalized-fields' ) ],
	[ 'dashicons-flag', __( 'Flag', 'normalized-fields' ) ],
	[ 'dashicons-pets', __( 'Pets', 'normalized-fields' ) ],
	[ 'dashicons-superhero', __( 'Superhero', 'normalized-fields' ) ],
	[
		'dashicons-universal-access-alt',
		__( 'Accessibility', 'normalized-fields' ),
	],
];

/**
 * Icons whose class or label contains the search text.
 *
 * @param {string} search Text typed by the user.
 * @return {Array<[string, string]>} Matching icons.
 */
export function filterIcons( search ) {
	const needle = String( search || '' )
		.trim()
		.toLowerCase();
	if ( ! needle ) {
		return MENU_ICONS;
	}
	return MENU_ICONS.filter(
		( [ icon, label ] ) =>
			icon.includes( needle ) || label.toLowerCase().includes( needle )
	);
}

/**
 * Whether a value is a class from the picker's list.
 *
 * @param {string} value Stored menu icon.
 * @return {boolean} True for a listed Dashicons class.
 */
export function isListedIcon( value ) {
	return MENU_ICONS.some( ( [ icon ] ) => icon === value );
}

/**
 * Whether a value is a base64 SVG data URI, the only image form the server keeps.
 *
 * @param {string} value Stored menu icon.
 * @return {boolean} True for `data:image/svg+xml;base64,...`.
 */
export function isSvgDataUri( value ) {
	return /^data:image\/svg\+xml;base64,[A-Za-z0-9+/=]+$/.test(
		String( value || '' )
	);
}
