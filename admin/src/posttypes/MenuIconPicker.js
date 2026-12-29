import { useState } from '@wordpress/element';
import { TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { filterIcons, isSvgDataUri } from './menuIcons';

/**
 * Searchable Dashicons picker for the menu icon. A value that is not in the
 * list (a custom class, an image URL) stays as it is until another icon is picked.
 *
 * @param {Object}                  props
 * @param {string}                  props.value    Stored menu icon.
 * @param {(value: string) => void} props.onChange Receives the chosen class.
 */
export default function MenuIconPicker( { value, onChange } ) {
	const [ search, setSearch ] = useState( '' );
	const icons = filterIcons( search );
	// What WordPress shows: an unknown or empty value falls back to the post pin.
	const shown = /^dashicons-[a-z0-9-]+$/.test( value || '' )
		? value
		: 'dashicons-admin-post';

	return (
		<fieldset className="nfields-icon-picker">
			<legend className="nfields-icon-picker__legend">
				{ __( 'Menu icon', 'normalized-fields' ) }
			</legend>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Search icons', 'normalized-fields' ) }
				value={ search }
				onChange={ setSearch }
			/>
			<div className="nfields-icon-picker__current" aria-live="polite">
				<span
					className="nfields-icon-picker__preview"
					aria-hidden="true"
				>
					{ isSvgDataUri( value ) ? (
						<img src={ value } alt="" />
					) : (
						<span className={ `dashicons ${ shown }` } />
					) }
				</span>
				<span className="nfields-icon-picker__current-text">
					{ isSvgDataUri( value )
						? __( 'Current icon: custom SVG', 'normalized-fields' )
						: sprintf(
								/* translators: %s: current menu icon class */
								__( 'Current icon: %s', 'normalized-fields' ),
								shown
							) }
				</span>
			</div>
			{ icons.length === 0 ? (
				<p className="nfields-icon-picker__empty">
					{ __( 'No icons match.', 'normalized-fields' ) }
				</p>
			) : (
				<ul className="nfields-icon-picker__list">
					{ icons.map( ( [ icon, label ] ) => (
						<li key={ icon }>
							<button
								type="button"
								className="nfields-icon-picker__icon"
								aria-pressed={ value === icon }
								aria-label={ label }
								title={ label }
								onClick={ () => onChange( icon ) }
							>
								<span
									className={ `dashicons ${ icon }` }
									aria-hidden="true"
								/>
							</button>
						</li>
					) ) }
				</ul>
			) }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Custom icon', 'normalized-fields' ) }
				help={ __(
					'A Dashicons class or a base64 SVG data URI.',
					'normalized-fields'
				) }
				value={ value }
				onChange={ onChange }
			/>
		</fieldset>
	);
}
