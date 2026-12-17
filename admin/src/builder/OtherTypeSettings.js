import {
	CheckboxControl,
	SelectControl,
	TextControl,
	ToggleControl,
	TextareaControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { SlugTokens, site } from './RelationMediaSettings';
import {
	DATE_TYPES,
	collapsedChoices,
	inheritedDateFormat,
	returnFormats,
} from './fieldSettings';

const flag = ( value ) => ( value ? 1 : 0 );

const LAYOUTS = {
	group: [
		[ 'block', __( 'Block', 'normalized-fields' ) ],
		[ 'table', __( 'Table', 'normalized-fields' ) ],
		[ 'row', __( 'Row', 'normalized-fields' ) ],
	],
	repeater: [
		[ 'table', __( 'Table', 'normalized-fields' ) ],
		[ 'block', __( 'Block', 'normalized-fields' ) ],
		[ 'row', __( 'Row', 'normalized-fields' ) ],
	],
};

const toOptions = ( pairs ) =>
	pairs.map( ( [ value, label ] ) => ( { value, label } ) );

/**
 * Type settings for date, time, rich text, colour, oEmbed, link, Google Map, message, group and Series fields,
 * in ACF's setting format. Sub-fields of a group or Series stay in the field tree.
 *
 * @param {Object}                    props          Props.
 * @param {Object}                    props.field    Field.
 * @param {(changes: Object) => void} props.onChange Receives the changed settings.
 */
export default function OtherTypeSettings( { field, onChange } ) {
	const { type } = field;
	const text = ( key, label, extra = {} ) => (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			value={ field[ key ] ?? '' }
			onChange={ ( v ) => onChange( { [ key ]: v } ) }
			{ ...extra }
		/>
	);
	const number = ( key, label, extra = {} ) =>
		text( key, label, { type: 'number', ...extra } );
	// `fallback` is ACF's value when the setting is absent (the Add Media button is on by default).
	const check = ( key, label, fallback = 0 ) => (
		<CheckboxControl
			__nextHasNoMarginBottom
			label={ label }
			checked={ Number( field[ key ] ?? fallback ) === 1 }
			onChange={ ( v ) => onChange( { [ key ]: flag( v ) } ) }
		/>
	);
	const select = ( key, label, pairs, fallback ) => (
		<SelectControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			value={ field[ key ] ?? fallback }
			options={ toOptions( pairs ) }
			onChange={ ( v ) => onChange( { [ key ]: v } ) }
		/>
	);

	if ( DATE_TYPES.includes( type ) ) {
		const help = __(
			'PHP date format, such as "d/m/Y".',
			'normalized-fields'
		);
		// A field with no format of its own inherits the global one (Settings screen).
		const format = ( key, purpose, label ) => {
			const inherited = inheritedDateFormat( type, purpose );
			const inheriting = ! field[ key ];
			return (
				<>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ sprintf(
							/* translators: 1: field label such as "Display format", 2: the global format, such as "d/m/Y". */
							__(
								'%1$s: use global format (%2$s)',
								'normalized-fields'
							),
							label,
							inherited
						) }
						checked={ inheriting }
						onChange={ ( on ) =>
							onChange( { [ key ]: on ? '' : inherited } )
						}
					/>
					{ ! inheriting &&
						text( key, label, {
							help,
						} ) }
				</>
			);
		};
		return (
			<>
				{ format(
					'display_format',
					'display',
					__( 'Display format', 'normalized-fields' )
				) }
				{ format(
					'return_format',
					'return',
					__( 'Return format', 'normalized-fields' )
				) }
				{ type !== 'time_picker' &&
					select(
						'first_day',
						__( 'Week starts on', 'normalized-fields' ),
						[
							[ '1', __( 'Monday', 'normalized-fields' ) ],
							[ '0', __( 'Sunday', 'normalized-fields' ) ],
							[ '6', __( 'Saturday', 'normalized-fields' ) ],
						],
						'1'
					) }
			</>
		);
	}

	switch ( type ) {
		case 'wysiwyg':
			return (
				<>
					{ select(
						'tabs',
						__( 'Tabs', 'normalized-fields' ),
						[
							[
								'all',
								__( 'Visual and text', 'normalized-fields' ),
							],
							[
								'visual',
								__( 'Visual only', 'normalized-fields' ),
							],
							[ 'text', __( 'Text only', 'normalized-fields' ) ],
						],
						'all'
					) }
					{ select(
						'toolbar',
						__( 'Toolbar', 'normalized-fields' ),
						[
							[ 'full', __( 'Full', 'normalized-fields' ) ],
							[ 'basic', __( 'Basic', 'normalized-fields' ) ],
						],
						'full'
					) }
					{ check(
						'media_upload',
						__( 'Show the Add Media button', 'normalized-fields' ),
						1
					) }
					{ check(
						'delay',
						__(
							'Load the editor only when clicked',
							'normalized-fields'
						)
					) }
				</>
			);
		case 'color_picker':
			return (
				<>
					{ check(
						'enable_opacity',
						__( 'Allow an opacity value', 'normalized-fields' )
					) }
					{ select(
						'return_format',
						__( 'Return format', 'normalized-fields' ),
						returnFormats( type ).map( ( v ) => [
							v,
							v === 'string'
								? __(
										'Hex or rgba string',
										'normalized-fields'
									)
								: __( 'Array', 'normalized-fields' ),
						] ),
						'string'
					) }
				</>
			);
		case 'oembed':
			return (
				<>
					{ number(
						'width',
						__( 'Width (px)', 'normalized-fields' ),
						{
							min: 0,
						}
					) }
					{ number(
						'height',
						__( 'Height (px)', 'normalized-fields' ),
						{ min: 0 }
					) }
				</>
			);
		case 'link':
			return (
				<>
					{ select(
						'link_to',
						__( 'Link to', 'normalized-fields' ),
						[
							[
								'both',
								__(
									'Internal or external (editor chooses)',
									'normalized-fields'
								),
							],
							[
								'internal',
								__(
									'Internal only (a page or post)',
									'normalized-fields'
								),
							],
							[
								'external',
								__(
									'External only (a URL)',
									'normalized-fields'
								),
							],
						],
						'both'
					) }
					{ ( field.link_to ?? 'both' ) !== 'external' && (
						<SlugTokens
							label={ __( 'Post types', 'normalized-fields' ) }
							help={ __(
								'Post types an internal link can point to. Leave empty to allow every post type.',
								'normalized-fields'
							) }
							choices={ site().postTypes ?? [] }
							value={ field.post_type }
							onChange={ ( v ) => onChange( { post_type: v } ) }
						/>
					) }
					{ select(
						'return_format',
						__( 'Return format', 'normalized-fields' ),
						[
							[
								'array',
								__( 'Link array', 'normalized-fields' ),
							],
							[ 'url', __( 'URL', 'normalized-fields' ) ],
						],
						'array'
					) }
				</>
			);
		case 'google_map':
			return (
				<>
					{ number(
						'center_lat',
						__( 'Centre latitude', 'normalized-fields' ),
						{ min: -90, max: 90, step: 'any' }
					) }
					{ number(
						'center_lng',
						__( 'Centre longitude', 'normalized-fields' ),
						{ min: -180, max: 180, step: 'any' }
					) }
					{ number( 'zoom', __( 'Zoom', 'normalized-fields' ), {
						min: 0,
						max: 21,
					} ) }
					{ number(
						'height',
						__( 'Height (px)', 'normalized-fields' ),
						{ min: 0 }
					) }
				</>
			);
		case 'message':
			return (
				<>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Message', 'normalized-fields' ) }
						rows={ 4 }
						value={ field.message ?? '' }
						onChange={ ( v ) => onChange( { message: v } ) }
					/>
					{ select(
						'new_lines',
						__( 'New lines', 'normalized-fields' ),
						[
							[
								'wpautop',
								__( 'Add paragraphs', 'normalized-fields' ),
							],
							[
								'br',
								__( 'Add line breaks', 'normalized-fields' ),
							],
							[ '', __( 'No formatting', 'normalized-fields' ) ],
						],
						'wpautop'
					) }
					{ check(
						'esc_html',
						__( 'Show HTML as text', 'normalized-fields' )
					) }
				</>
			);
		case 'group':
			return select(
				'layout',
				__( 'Layout', 'normalized-fields' ),
				LAYOUTS.group,
				'block'
			);
		case 'repeater': {
			const collapsed = collapsedChoices( field );
			return (
				<>
					{ number(
						'min',
						__( 'Minimum rows on a post', 'normalized-fields' ),
						{
							min: 0,
							help: __(
								'Fewest rows an editor must keep on a post. It does not limit sub-fields here.',
								'normalized-fields'
							),
						}
					) }
					{ number(
						'max',
						__( 'Maximum rows on a post', 'normalized-fields' ),
						{
							min: 0,
							help: __(
								'Most rows an editor can add on a post; it does not limit sub-fields here. Leave empty or 0 for no limit.',
								'normalized-fields'
							),
						}
					) }
					{ select(
						'layout',
						__( 'Layout', 'normalized-fields' ),
						LAYOUTS.repeater,
						'table'
					) }
					{ text(
						'button_label',
						__( 'Add row button label', 'normalized-fields' )
					) }
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __(
							'Collapsed row title',
							'normalized-fields'
						) }
						help={ __(
							'The sub-field shown when a row is collapsed.',
							'normalized-fields'
						) }
						value={ field.collapsed ?? '' }
						options={ [
							{
								value: '',
								label: __(
									'Not collapsible',
									'normalized-fields'
								),
							},
							...collapsed,
						] }
						onChange={ ( v ) => onChange( { collapsed: v } ) }
					/>
				</>
			);
		}
		default:
			return null;
	}
}
