import { useState } from '@wordpress/element';
import { TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { filterIcons, isListedIcon } from './menuIcons';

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
	const custom = value && ! isListedIcon( value );

	return (
		<fieldset className="nf-icon-picker">
			<legend className="nf-icon-picker__legend">
				{ __( 'Menu icon', 'normalized-fields' ) }
			</legend>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Search icons', 'normalized-fields' ) }
				value={ search }
				onChange={ setSearch }
			/>
			<p className="nf-icon-picker__current" aria-live="polite">
				{ custom
					? sprintf(
							/* translators: %s: current menu icon value */
							__( 'Current icon: %s', 'normalized-fields' ),
							value
						)
					: sprintf(
							/* translators: %s: current menu icon class */
							__( 'Current icon: %s', 'normalized-fields' ),
							value || 'dashicons-admin-post'
						) }
			</p>
			{ icons.length === 0 ? (
				<p className="nf-icon-picker__empty">
					{ __( 'No icons match.', 'normalized-fields' ) }
				</p>
			) : (
				<ul className="nf-icon-picker__list">
					{ icons.map( ( [ icon, label ] ) => (
						<li key={ icon }>
							<button
								type="button"
								className="nf-icon-picker__icon"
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
		</fieldset>
	);
}
