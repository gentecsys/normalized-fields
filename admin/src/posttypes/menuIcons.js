/**
 * Dashicons offered by the post type menu icon picker, as `[ class, label ]`.
 */
export const MENU_ICONS = [
	[ 'dashicons-admin-post', 'Post' ],
	[ 'dashicons-admin-page', 'Page' ],
	[ 'dashicons-admin-media', 'Media' ],
	[ 'dashicons-admin-links', 'Links' ],
	[ 'dashicons-admin-comments', 'Comments' ],
	[ 'dashicons-admin-appearance', 'Appearance' ],
	[ 'dashicons-admin-plugins', 'Plugins' ],
	[ 'dashicons-admin-users', 'Users' ],
	[ 'dashicons-admin-tools', 'Tools' ],
	[ 'dashicons-admin-settings', 'Settings' ],
	[ 'dashicons-admin-site', 'Site' ],
	[ 'dashicons-admin-home', 'Home' ],
	[ 'dashicons-admin-generic', 'Generic' ],
	[ 'dashicons-admin-network', 'Key' ],
	[ 'dashicons-calendar', 'Calendar' ],
	[ 'dashicons-calendar-alt', 'Calendar alt' ],
	[ 'dashicons-megaphone', 'Megaphone' ],
	[ 'dashicons-store', 'Store' ],
	[ 'dashicons-cart', 'Cart' ],
	[ 'dashicons-products', 'Products' ],
	[ 'dashicons-money-alt', 'Money' ],
	[ 'dashicons-tickets-alt', 'Tickets' ],
	[ 'dashicons-businessperson', 'Person' ],
	[ 'dashicons-groups', 'Groups' ],
	[ 'dashicons-id', 'ID card' ],
	[ 'dashicons-awards', 'Award' ],
	[ 'dashicons-star-filled', 'Star' ],
	[ 'dashicons-heart', 'Heart' ],
	[ 'dashicons-location', 'Location' ],
	[ 'dashicons-location-alt', 'Location alt' ],
	[ 'dashicons-building', 'Building' ],
	[ 'dashicons-palmtree', 'Palm tree' ],
	[ 'dashicons-food', 'Food' ],
	[ 'dashicons-coffee', 'Coffee' ],
	[ 'dashicons-book', 'Book' ],
	[ 'dashicons-book-alt', 'Book alt' ],
	[ 'dashicons-welcome-learn-more', 'Learning' ],
	[ 'dashicons-portfolio', 'Portfolio' ],
	[ 'dashicons-clipboard', 'Clipboard' ],
	[ 'dashicons-media-document', 'Document' ],
	[ 'dashicons-media-video', 'Video' ],
	[ 'dashicons-media-audio', 'Audio' ],
	[ 'dashicons-camera', 'Camera' ],
	[ 'dashicons-format-gallery', 'Gallery' ],
	[ 'dashicons-format-image', 'Image' ],
	[ 'dashicons-microphone', 'Microphone' ],
	[ 'dashicons-playlist-video', 'Playlist' ],
	[ 'dashicons-testimonial', 'Testimonial' ],
	[ 'dashicons-email', 'Email' ],
	[ 'dashicons-phone', 'Phone' ],
	[ 'dashicons-share', 'Share' ],
	[ 'dashicons-rss', 'RSS' ],
	[ 'dashicons-tag', 'Tag' ],
	[ 'dashicons-category', 'Category' ],
	[ 'dashicons-archive', 'Archive' ],
	[ 'dashicons-database', 'Database' ],
	[ 'dashicons-chart-bar', 'Chart' ],
	[ 'dashicons-lightbulb', 'Idea' ],
	[ 'dashicons-hammer', 'Hammer' ],
	[ 'dashicons-shield', 'Shield' ],
	[ 'dashicons-flag', 'Flag' ],
	[ 'dashicons-pets', 'Pets' ],
	[ 'dashicons-superhero', 'Superhero' ],
	[ 'dashicons-universal-access-alt', 'Accessibility' ],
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
