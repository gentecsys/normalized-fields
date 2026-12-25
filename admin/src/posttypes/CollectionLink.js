import { SelectControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Choose to create a collection from a starter template or attach a stored one.
 *
 * @param {Object}                  props
 * @param {Object}                  props.value     `{ action, template, collection, title }`.
 * @param {(value: Object) => void} props.onChange  Receives the new value.
 * @param {Object[]}                props.templates `{ key, label }` list.
 * @param {Object[]}                props.choices   Stored collections, `{ key, title }`.
 * @param {boolean}                 props.withNone  Offer "No collection".
 */
export default function CollectionLink( {
	value,
	onChange,
	templates,
	choices,
	withNone = true,
} ) {
	const set = ( patch ) => onChange( { ...value, ...patch } );
	const actions = [
		...( withNone
			? [
					{
						value: 'none',
						label: __( 'No collection yet', 'normalized-fields' ),
					},
				]
			: [] ),
		{
			value: 'create',
			label: __( 'Create a collection', 'normalized-fields' ),
		},
		...( choices.length
			? [
					{
						value: 'attach',
						label: __(
							'Use an existing collection',
							'normalized-fields'
						),
					},
				]
			: [] ),
	];
	return (
		<>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Fields for these posts', 'normalized-fields' ) }
				value={ value.action }
				options={ actions }
				onChange={ ( action ) =>
					set( {
						action,
						template: value.template || templates[ 0 ]?.key || '',
						collection: value.collection || choices[ 0 ]?.key || '',
					} )
				}
			/>
			{ value.action === 'create' && (
				<>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Starter template', 'normalized-fields' ) }
						value={ value.template }
						options={ templates.map( ( t ) => ( {
							value: t.key,
							label: t.label,
						} ) ) }
						onChange={ ( template ) => set( { template } ) }
					/>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Collection title', 'normalized-fields' ) }
						help={ __(
							'Leave empty to name it after the post type.',
							'normalized-fields'
						) }
						value={ value.title || '' }
						onChange={ ( title ) => set( { title } ) }
					/>
				</>
			) }
			{ value.action === 'attach' && (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Collection', 'normalized-fields' ) }
					value={ value.collection }
					options={ choices.map( ( c ) => ( {
						value: c.key,
						label: c.title,
					} ) ) }
					onChange={ ( collection ) => set( { collection } ) }
				/>
			) }
		</>
	);
}
