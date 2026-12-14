import { ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { applyRestProfile, restProfile } from './restProfileHelpers';

/**
 * REST profile of one field: whether it appears in REST responses and whether it may be used in filters,
 * sorts and facets. Filtering needs the field to be exposed first.
 *
 * @param {Object}                    props          Props.
 * @param {Object}                    props.field    Field object.
 * @param {string}                    props.id       Unique id prefix for the controls.
 * @param {(changes: Object) => void} props.onChange Receives a partial field.
 */
export default function RestProfile( { field, id, onChange } ) {
	const { exposed, filterable } = restProfile( field );
	return (
		<>
			<ToggleControl
				__nextHasNoMarginBottom
				id={ `${ id }-show-in-rest` }
				label={ __( 'Show in REST', 'normalized-fields' ) }
				help={ __(
					'Include this field in REST responses. Off by default.',
					'normalized-fields'
				) }
				checked={ exposed }
				onChange={ ( v ) =>
					onChange( applyRestProfile( field, { exposed: v } ) )
				}
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				id={ `${ id }-rest-filterable` }
				label={ __( 'Filterable in REST', 'normalized-fields' ) }
				help={
					exposed
						? __(
								'Allow filters, sorting and facets on this field.',
								'normalized-fields'
							)
						: __(
								'Turn on “Show in REST” first.',
								'normalized-fields'
							)
				}
				checked={ filterable }
				disabled={ ! exposed }
				onChange={ ( v ) =>
					onChange( applyRestProfile( field, { filterable: v } ) )
				}
			/>
		</>
	);
}
