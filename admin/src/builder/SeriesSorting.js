import { SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import {
	applySort,
	sortKeyMissing,
	sortKeys,
	sortSetting,
} from './seriesSortHelpers';

const sorters = () =>
	( typeof window !== 'undefined' && window.nfieldsAdmin?.site?.sorters ) ||
	{};

// Order labels that read naturally for each kind of key.
const ORDER_LABELS = {
	text: [
		__( 'A to Z', 'normalized-fields' ),
		__( 'Z to A', 'normalized-fields' ),
	],
	number: [
		__( 'Lowest first', 'normalized-fields' ),
		__( 'Highest first', 'normalized-fields' ),
	],
	date: [
		__( 'Oldest first', 'normalized-fields' ),
		__( 'Newest first', 'normalized-fields' ),
	],
	custom: [
		__( 'Ascending', 'normalized-fields' ),
		__( 'Descending', 'normalized-fields' ),
	],
};

/**
 * Default sorting of a Series' rows (the field's `nfields_sort` setting).
 *
 * @param {Object}                    props          Props.
 * @param {Object}                    props.field    Series field.
 * @param {(changes: Object) => void} props.onChange Receives a partial field.
 */
export default function SeriesSorting( { field, onChange } ) {
	const registered = sorters();
	const keys = sortKeys( field.sub_fields ?? [], registered );
	const setting = sortSetting( field );
	const missing = sortKeyMissing( field, registered );
	const key = keys.find( ( k ) => k.value === setting?.by );
	const kind = key?.kind ?? 'custom';
	const set = ( change ) => onChange( applySort( field, change ) );

	const byOptions = [
		{
			value: '',
			label: __(
				'No sorting: keep the editor’s order',
				'normalized-fields'
			),
		},
		...keys.map( ( k ) => ( {
			value: k.value,
			label: k.linked
				? sprintf(
						/* translators: %s: sub-field label. */
						__(
							'%s (publish date of the linked post)',
							'normalized-fields'
						),
						k.label
					)
				: k.label,
		} ) ),
		...( missing
			? [
					{
						value: setting.by,
						label: sprintf(
							/* translators: %s: stored sort key. */
							__( '%s (missing)', 'normalized-fields' ),
							setting.by
						),
					},
				]
			: [] ),
	];

	return (
		<div className="nfields-settings__grid">
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Sort rows by', 'normalized-fields' ) }
				help={
					keys.length === 0
						? __(
								'Add a text, number, date or linked post sub-field to sort by it.',
								'normalized-fields'
							)
						: undefined
				}
				value={ setting?.by ?? '' }
				options={ byOptions }
				onChange={ ( by ) => set( { by } ) }
			/>
			{ setting && (
				<>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Order', 'normalized-fields' ) }
						value={ setting.order }
						options={ [
							{ value: 'asc', label: ORDER_LABELS[ kind ][ 0 ] },
							{ value: 'desc', label: ORDER_LABELS[ kind ][ 1 ] },
						] }
						onChange={ ( order ) => set( { order } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'When to sort', 'normalized-fields' ) }
						value={ setting.mode }
						options={ [
							{
								value: 'on_save',
								label: __(
									'Every time the post is saved',
									'normalized-fields'
								),
							},
							{
								value: 'on_read',
								label: __(
									'When shown (stored order untouched)',
									'normalized-fields'
								),
							},
							{
								value: 'manual',
								label: __(
									'Only when an editor clicks Sort',
									'normalized-fields'
								),
							},
						] }
						onChange={ ( mode ) => set( { mode } ) }
					/>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Empty values', 'normalized-fields' ) }
						value={ setting.empty }
						options={ [
							{
								value: 'last',
								label: __( 'Last', 'normalized-fields' ),
							},
							{
								value: 'first',
								label: __( 'First', 'normalized-fields' ),
							},
						] }
						onChange={ ( empty ) => set( { empty } ) }
					/>
					{ kind === 'text' && (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Compare text', 'normalized-fields' ) }
							value={ setting.compare }
							options={ [
								{
									value: 'locale',
									label: __(
										'By the site language (accents in place)',
										'normalized-fields'
									),
								},
								{
									value: 'natural',
									label: __(
										'Natural (item 2 before item 10)',
										'normalized-fields'
									),
								},
								{
									value: 'binary',
									label: __(
										'Exact, character by character',
										'normalized-fields'
									),
								},
							] }
							onChange={ ( compare ) => set( { compare } ) }
						/>
					) }
				</>
			) }
			{ missing && (
				<p
					className="nfields-field__problem nfields-settings__wide"
					role="note"
				>
					{ __(
						'The sub-field this Series sorts by is gone. Pick another key or no sorting.',
						'normalized-fields'
					) }
				</p>
			) }
		</div>
	);
}
