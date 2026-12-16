/**
 * Short description of each field type, shown at the top of a field's settings panel.
 * One translatable string per type. Tested with node:test.
 */
import { __ } from '@wordpress/i18n';

export const TYPE_DESCRIPTIONS = {
	text: __(
		'A single line of text. Editors type a short value; it is stored as text.',
		'normalized-fields'
	),
	textarea: __(
		'Several lines of plain text. Editors type a longer value; it is stored as text.',
		'normalized-fields'
	),
	number: __(
		'A number. Editors enter a value, optionally within a minimum and maximum; it is stored as a number.',
		'normalized-fields'
	),
	range: __(
		'A number picked with a slider between a minimum and a maximum; it is stored as a number.',
		'normalized-fields'
	),
	email: __(
		'An email address. Editors type an address that is checked before saving; it is stored as text.',
		'normalized-fields'
	),
	url: __(
		'A web address. Editors type a URL that is checked before saving; it is stored as text.',
		'normalized-fields'
	),
	password: __(
		'A masked text input. Editors type a value that is hidden on screen; it is stored as text.',
		'normalized-fields'
	),
	image: __(
		'One image from the media library; the image ID is stored.',
		'normalized-fields'
	),
	file: __(
		'One file from the media library; the file ID is stored.',
		'normalized-fields'
	),
	wysiwyg: __(
		'Formatted text written in a visual editor; the HTML is stored as long text.',
		'normalized-fields'
	),
	oembed: __(
		'A link to a video, tweet or other embeddable page that editors paste in; the URL is stored.',
		'normalized-fields'
	),
	gallery: __(
		'A set of images from the media library that editors can reorder; the image IDs are stored.',
		'normalized-fields'
	),
	select: __(
		'A drop-down list of choices; editors pick one, or several if allowed. The chosen values are stored.',
		'normalized-fields'
	),
	checkbox: __(
		'A list of checkboxes; editors tick any number of choices. The chosen values are stored.',
		'normalized-fields'
	),
	radio: __(
		'A list of radio buttons; editors pick exactly one choice. The chosen value is stored.',
		'normalized-fields'
	),
	button_group: __(
		'A row of buttons; editors pick one choice. The chosen value is stored.',
		'normalized-fields'
	),
	true_false: __(
		'A single on or off switch; it is stored as yes or no.',
		'normalized-fields'
	),
	link: __(
		'A link with a URL, a title and an option to open in a new tab; each part is stored.',
		'normalized-fields'
	),
	post_object: __(
		'One or more posts picked from a list; the post IDs are stored.',
		'normalized-fields'
	),
	page_link: __(
		'A link to one or more posts or pages, or to an archive; the post IDs or URLs are stored.',
		'normalized-fields'
	),
	relationship: __(
		'A two-column picker that links posts and lets editors reorder them; the post IDs are stored.',
		'normalized-fields'
	),
	taxonomy: __(
		'Terms from a taxonomy, picked as checkboxes, a list or a select; the term IDs are stored.',
		'normalized-fields'
	),
	user: __(
		'One or more users picked from a list; the user IDs are stored.',
		'normalized-fields'
	),
	google_map: __(
		'A place picked on a Google map; its address and coordinates are stored.',
		'normalized-fields'
	),
	date_picker: __(
		'A date chosen from a calendar; it is stored as a date.',
		'normalized-fields'
	),
	date_time_picker: __(
		'A date and a time chosen together; they are stored as one date and time.',
		'normalized-fields'
	),
	time_picker: __(
		'A time of day chosen from a picker; it is stored as a time.',
		'normalized-fields'
	),
	color_picker: __(
		'A colour chosen with a colour picker; it is stored as text, such as #1a2b3c.',
		'normalized-fields'
	),
	message: __(
		'A block of text shown to editors on the edit screen. It holds no value and stores nothing.',
		'normalized-fields'
	),
	group: __(
		'A set of sub-fields shown together, with one value for each sub-field. Editors fill them in once.',
		'normalized-fields'
	),
	repeater: __(
		'A list of rows, each with the same sub-fields; editors add, reorder and remove rows.',
		'normalized-fields'
	),
};

/**
 * @param {string} type Field type key.
 * @return {string} The description, or an empty string for an unknown type.
 */
export const typeDescription = ( type ) => TYPE_DESCRIPTIONS[ type ] ?? '';
