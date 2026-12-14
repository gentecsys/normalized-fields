import {
	CheckboxControl,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ConditionalLogic from './ConditionalLogic';
import OtherTypeSettings from './OtherTypeSettings';
import RelationMediaSettings from './RelationMediaSettings';
import SeriesSorting from './SeriesSorting';
import {
	BOOLEAN_TYPES,
	MEDIA_TYPES,
	OTHER_TYPES,
	RELATION_TYPES,
	CHOICE_TYPES,
	NUMBER_TYPES,
	TEXT_TYPES,
	choicesToText,
	hasTypeSettings,
	isMultiple,
	repeatedChoices,
	textToChoices,
} from './fieldSettings';

const flag = ( value ) => ( value ? 1 : 0 );

// Choices editor: keeps the raw text while typing (a newline or a trailing colon must survive) and parses it on each change.
function ChoicesEditor( { choices, onChange } ) {
	const [ text, setText ] = useState( () => choicesToText( choices ) );
	const repeated = repeatedChoices( text );
	return (
		<>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Choices', 'normalized-fields' ) }
				help={ __(
					'One choice per line, as "value : label". With no label, the value is shown. A value cannot contain a colon.',
					'normalized-fields'
				) }
				rows={ 5 }
				value={ text }
				onChange={ ( v ) => {
					setText( v );
					onChange( textToChoices( v ) );
				} }
			/>
			{ repeated.length > 0 && (
				<p className="nf-field__problem">
					{ __(
						'A value is repeated; only its last label is kept.',
						'normalized-fields'
					) }
				</p>
			) }
		</>
	);
}

// Settings panel of one field: label, name and type stay in the row; this holds the rest.
export default function FieldSettings( { field, siblings, onChange } ) {
	const set = ( key ) => ( value ) => onChange( { [ key ]: value } );
	const text = ( key, label, extra = {} ) => (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			value={ field[ key ] ?? '' }
			onChange={ set( key ) }
			{ ...extra }
		/>
	);
	const isChoice = CHOICE_TYPES.includes( field.type );
	const isNumber = NUMBER_TYPES.includes( field.type );
	const isText = TEXT_TYPES.includes( field.type );
	const isBool = BOOLEAN_TYPES.includes( field.type );

	return (
		<div className="nf-field__settings">
			<section className="nf-settings__section">
				<h4 className="nf-settings__title">
					{ __( 'Field settings', 'normalized-fields' ) }
				</h4>
				<div className="nf-settings__grid">
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __( 'Required', 'normalized-fields' ) }
						checked={ Number( field.required ) === 1 }
						onChange={ ( v ) =>
							onChange( { required: flag( v ) } )
						}
					/>
					{ text(
						'instructions',
						__( 'Instructions', 'normalized-fields' ),
						{
							help: __(
								'Shown to editors under the field label.',
								'normalized-fields'
							),
							className: 'nf-settings__wide',
						}
					) }
					{ hasTypeSettings( field.type ) && (
						<>
							{ isText &&
								text(
									'default_value',
									__( 'Default value', 'normalized-fields' )
								) }
							{ isText &&
								field.type !== 'password' &&
								text(
									'placeholder',
									__( 'Placeholder', 'normalized-fields' )
								) }
							{ isText &&
								[ 'text', 'textarea' ].includes( field.type ) &&
								text(
									'maxlength',
									__(
										'Character limit',
										'normalized-fields'
									),
									{
										type: 'number',
										min: 0,
										help: __(
											'Leave empty for no limit.',
											'normalized-fields'
										),
									}
								) }
							{ field.type === 'textarea' &&
								text(
									'rows',
									__( 'Rows', 'normalized-fields' ),
									{
										type: 'number',
										min: 1,
									}
								) }
							{ isNumber && (
								<>
									{ text(
										'default_value',
										__(
											'Default value',
											'normalized-fields'
										),
										{
											type: 'number',
										}
									) }
									{ text(
										'min',
										__( 'Minimum', 'normalized-fields' ),
										{
											type: 'number',
										}
									) }
									{ text(
										'max',
										__( 'Maximum', 'normalized-fields' ),
										{
											type: 'number',
										}
									) }
									{ text(
										'step',
										__( 'Step', 'normalized-fields' ),
										{
											type: 'number',
											min: 0,
										}
									) }
									{ text(
										'prepend',
										__(
											'Text before the value',
											'normalized-fields'
										)
									) }
									{ text(
										'append',
										__(
											'Text after the value',
											'normalized-fields'
										)
									) }
								</>
							) }
							{ isChoice && (
								<>
									<ChoicesEditor
										key={ field.key }
										choices={ field.choices }
										onChange={ ( choices ) =>
											onChange( { choices } )
										}
									/>
									{ isMultiple( field ) ? (
										<TextareaControl
											__nextHasNoMarginBottom
											label={ __(
												'Default values',
												'normalized-fields'
											) }
											help={ __(
												'One value per line.',
												'normalized-fields'
											) }
											rows={ 3 }
											value={ field.default_value ?? '' }
											onChange={ set( 'default_value' ) }
										/>
									) : (
										text(
											'default_value',
											__(
												'Default value',
												'normalized-fields'
											)
										)
									) }
									{ [
										'select',
										'radio',
										'button_group',
									].includes( field.type ) && (
										<CheckboxControl
											__nextHasNoMarginBottom
											label={ __(
												'Allow an empty choice',
												'normalized-fields'
											) }
											checked={
												Number( field.allow_null ) === 1
											}
											onChange={ ( v ) =>
												onChange( {
													allow_null: flag( v ),
												} )
											}
										/>
									) }
									{ field.type === 'select' && (
										<CheckboxControl
											__nextHasNoMarginBottom
											label={ __(
												'Allow several choices',
												'normalized-fields'
											) }
											checked={
												Number( field.multiple ) === 1
											}
											onChange={ ( v ) =>
												onChange( {
													multiple: flag( v ),
												} )
											}
										/>
									) }
									{ [
										'checkbox',
										'radio',
										'button_group',
									].includes( field.type ) && (
										<SelectControl
											__nextHasNoMarginBottom
											__next40pxDefaultSize
											label={ __(
												'Layout',
												'normalized-fields'
											) }
											value={ field.layout ?? 'vertical' }
											options={ [
												{
													value: 'vertical',
													label: __(
														'Vertical',
														'normalized-fields'
													),
												},
												{
													value: 'horizontal',
													label: __(
														'Horizontal',
														'normalized-fields'
													),
												},
											] }
											onChange={ set( 'layout' ) }
										/>
									) }
									<SelectControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={ __(
											'Return format',
											'normalized-fields'
										) }
										value={ field.return_format ?? 'value' }
										options={ [
											{
												value: 'value',
												label: __(
													'Value',
													'normalized-fields'
												),
											},
											{
												value: 'label',
												label: __(
													'Label',
													'normalized-fields'
												),
											},
											{
												value: 'array',
												label: __(
													'Both (array)',
													'normalized-fields'
												),
											},
										] }
										onChange={ set( 'return_format' ) }
									/>
								</>
							) }
							{ ( RELATION_TYPES.includes( field.type ) ||
								MEDIA_TYPES.includes( field.type ) ) && (
								<RelationMediaSettings
									field={ field }
									onChange={ onChange }
								/>
							) }
							{ OTHER_TYPES.includes( field.type ) && (
								<OtherTypeSettings
									field={ field }
									onChange={ onChange }
								/>
							) }
							{ isBool && (
								<>
									{ text(
										'message',
										__(
											'Text next to the checkbox',
											'normalized-fields'
										)
									) }
									<CheckboxControl
										__nextHasNoMarginBottom
										label={ __(
											'On by default',
											'normalized-fields'
										) }
										checked={
											Number( field.default_value ) === 1
										}
										onChange={ ( v ) =>
											onChange( {
												default_value: flag( v ),
											} )
										}
									/>
									<CheckboxControl
										__nextHasNoMarginBottom
										label={ __(
											'Show as a switch',
											'normalized-fields'
										) }
										checked={ Number( field.ui ) === 1 }
										onChange={ ( v ) =>
											onChange( { ui: flag( v ) } )
										}
									/>
								</>
							) }
						</>
					) }
				</div>
			</section>
			{ field.type === 'repeater' && (
				<section className="nf-settings__section">
					<h4 className="nf-settings__title">
						{ __( 'Default sorting', 'normalized-fields' ) }
					</h4>
					<SeriesSorting field={ field } onChange={ onChange } />
				</section>
			) }
			<section className="nf-settings__section">
				<h4 className="nf-settings__title">
					{ __( 'Conditional logic', 'normalized-fields' ) }
				</h4>
				<ConditionalLogic
					field={ field }
					siblings={ siblings }
					onChange={ ( groups ) =>
						onChange( { conditional_logic: groups } )
					}
				/>
			</section>
		</div>
	);
}
