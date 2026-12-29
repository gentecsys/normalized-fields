import {
	CheckboxControl,
	FormTokenField,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import {
	MEDIA_TYPES,
	POST_TYPES,
	isMultiple,
	returnFormats,
	slugToken,
	toList,
	tokensToSlugs,
} from './fieldSettings';

const flag = ( value ) => ( value ? 1 : 0 );

const FORMAT_LABELS = {
	object: __( 'Post object', 'normalized-fields' ),
	id: __( 'ID', 'normalized-fields' ),
	permalink: __( 'URL', 'normalized-fields' ),
	array: __( 'Array', 'normalized-fields' ),
	url: __( 'URL', 'normalized-fields' ),
};

const USER_FORMAT_LABELS = {
	array: __( 'Array', 'normalized-fields' ),
	object: __( 'WP_User object', 'normalized-fields' ),
	id: __( 'ID', 'normalized-fields' ),
};

const TAXONOMY_FORMAT_LABELS = {
	id: __( 'Term ID', 'normalized-fields' ),
	object: __( 'Term object', 'normalized-fields' ),
};

export const site = () =>
	( typeof window !== 'undefined' && window.nfieldsAdmin?.site ) || {};

// Token field over a list of site choices (post types, roles). Tokens show labels; the stored value is the slug.
export function SlugTokens( { label, help, choices, value, onChange } ) {
	const stored = toList( value );
	return (
		<FormTokenField
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ label }
			value={ stored.map( ( v ) => slugToken( choices, v ) ) }
			suggestions={ choices.map( ( c ) =>
				slugToken( choices, c.value )
			) }
			onChange={ ( tokens ) =>
				onChange( tokensToSlugs( choices, stored, tokens ) )
			}
			__experimentalExpandOnFocus
			__experimentalShowHowTo={ false }
			tokenizeOnBlur
			help={ help }
		/>
	);
}

function FormatSelect( { field, labels, onChange } ) {
	const formats = returnFormats( field.type );
	return (
		<SelectControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ __( 'Return format', 'normalized-fields' ) }
			value={ field.return_format ?? formats[ 0 ] }
			options={ formats.map( ( value ) => ( {
				value,
				label: labels[ value ] ?? value,
			} ) ) }
			onChange={ ( v ) => onChange( { return_format: v } ) }
		/>
	);
}

// Whole-number (or decimal with `step: 'any'`) setting input.
function numberInput( field, onChange, key, label, extra = {} ) {
	return (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			type="number"
			min={ 0 }
			label={ label }
			value={ field[ key ] ?? '' }
			onChange={ ( v ) => onChange( { [ key ]: v } ) }
			{ ...extra }
		/>
	);
}

/**
 * Restrictions of an image, file or gallery field: pixel size (not for files), file size and file types.
 *
 * @param {Object}                    props          Props.
 * @param {Object}                    props.field    Field.
 * @param {(changes: Object) => void} props.onChange Receives the changed settings.
 */
export function MediaRestrictions( { field, onChange } ) {
	const number = ( key, label, extra = {} ) =>
		numberInput( field, onChange, key, label, extra );
	return (
		<div className="nfields-settings__grid">
			{ field.type !== 'file' && (
				<>
					{ number(
						'min_width',
						__( 'Minimum width (px)', 'normalized-fields' )
					) }
					{ number(
						'max_width',
						__( 'Maximum width (px)', 'normalized-fields' )
					) }
					{ number(
						'min_height',
						__( 'Minimum height (px)', 'normalized-fields' )
					) }
					{ number(
						'max_height',
						__( 'Maximum height (px)', 'normalized-fields' )
					) }
				</>
			) }
			{ number(
				'min_size',
				__( 'Minimum file size (MB)', 'normalized-fields' ),
				{
					step: 'any',
				}
			) }
			{ number(
				'max_size',
				__( 'Maximum file size (MB)', 'normalized-fields' ),
				{
					step: 'any',
				}
			) }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Allowed file types', 'normalized-fields' ) }
				help={ __(
					'Comma-separated extensions, such as "jpg, png". Leave empty to allow all.',
					'normalized-fields'
				) }
				value={ field.mime_types ?? '' }
				onChange={ ( v ) => onChange( { mime_types: v } ) }
			/>
		</div>
	);
}

/**
 * Type settings for relation (post object, page link, relationship, taxonomy, user) and media (image, file,
 * gallery) fields, in ACF's setting format.
 *
 * @param {Object}                    props          Props.
 * @param {Object}                    props.field    Field.
 * @param {(changes: Object) => void} props.onChange Receives the changed settings.
 */
export default function RelationMediaSettings( { field, onChange } ) {
	const { postTypes = [], taxonomies = [], roles = [] } = site();
	const number = ( key, label, extra = {} ) =>
		numberInput( field, onChange, key, label, extra );
	const nullable = (
		<CheckboxControl
			__nextHasNoMarginBottom
			label={ __( 'Allow an empty value', 'normalized-fields' ) }
			checked={ Number( field.allow_null ) === 1 }
			onChange={ ( v ) => onChange( { allow_null: flag( v ) } ) }
		/>
	);
	const multiple = (
		<CheckboxControl
			__nextHasNoMarginBottom
			label={ __( 'Allow several values', 'normalized-fields' ) }
			checked={ Number( field.multiple ) === 1 }
			onChange={ ( v ) => onChange( { multiple: flag( v ) } ) }
		/>
	);

	if ( POST_TYPES.includes( field.type ) ) {
		return (
			<>
				<SlugTokens
					label={ __( 'Post types', 'normalized-fields' ) }
					help={ __(
						'Leave empty to allow every post type.',
						'normalized-fields'
					) }
					choices={ postTypes }
					value={ field.post_type }
					onChange={ ( v ) => onChange( { post_type: v } ) }
				/>
				{ field.type !== 'relationship' && nullable }
				{ field.type !== 'relationship' && multiple }
				<FormatSelect
					field={ field }
					labels={ FORMAT_LABELS }
					onChange={ onChange }
				/>
				{ field.type === 'page_link' && (
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Allow archive URLs',
							'normalized-fields'
						) }
						checked={ Number( field.allow_archives ) === 1 }
						onChange={ ( v ) =>
							onChange( { allow_archives: flag( v ) } )
						}
					/>
				) }
				{ field.type === 'relationship' && (
					<>
						{ number(
							'min',
							__( 'Minimum', 'normalized-fields' )
						) }
						{ number(
							'max',
							__( 'Maximum', 'normalized-fields' )
						) }
					</>
				) }
			</>
		);
	}

	if ( field.type === 'taxonomy' ) {
		return (
			<>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Taxonomy', 'normalized-fields' ) }
					value={ field.taxonomy ?? '' }
					options={ [
						{
							value: '',
							label: __(
								'Choose a taxonomy',
								'normalized-fields'
							),
						},
						...taxonomies,
					] }
					onChange={ ( taxonomy ) => onChange( { taxonomy } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Appearance', 'normalized-fields' ) }
					value={ field.field_type ?? 'checkbox' }
					options={ [
						{
							value: 'checkbox',
							label: __( 'Checkboxes', 'normalized-fields' ),
						},
						{
							value: 'multi_select',
							label: __( 'Multi select', 'normalized-fields' ),
						},
						{
							value: 'radio',
							label: __( 'Radio buttons', 'normalized-fields' ),
						},
						{
							value: 'select',
							label: __( 'Select', 'normalized-fields' ),
						},
					] }
					onChange={ ( v ) => onChange( { field_type: v } ) }
				/>
				{ ! isMultiple( field ) && nullable }
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Allow adding new terms',
						'normalized-fields'
					) }
					checked={ Number( field.add_term ) === 1 }
					onChange={ ( v ) => onChange( { add_term: flag( v ) } ) }
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Save the terms on the post',
						'normalized-fields'
					) }
					checked={ Number( field.save_terms ) === 1 }
					onChange={ ( v ) => onChange( { save_terms: flag( v ) } ) }
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Load the terms from the post',
						'normalized-fields'
					) }
					checked={ Number( field.load_terms ) === 1 }
					onChange={ ( v ) => onChange( { load_terms: flag( v ) } ) }
				/>
				<FormatSelect
					field={ field }
					labels={ TAXONOMY_FORMAT_LABELS }
					onChange={ onChange }
				/>
			</>
		);
	}

	if ( field.type === 'user' ) {
		return (
			<>
				<SlugTokens
					label={ __( 'Roles', 'normalized-fields' ) }
					help={ __(
						'Leave empty to allow every role.',
						'normalized-fields'
					) }
					choices={ roles }
					value={ field.role }
					onChange={ ( role ) => onChange( { role } ) }
				/>
				{ nullable }
				{ multiple }
				<FormatSelect
					field={ field }
					labels={ USER_FORMAT_LABELS }
					onChange={ onChange }
				/>
			</>
		);
	}

	if ( MEDIA_TYPES.includes( field.type ) ) {
		return (
			<>
				<FormatSelect
					field={ field }
					labels={ FORMAT_LABELS }
					onChange={ onChange }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Library', 'normalized-fields' ) }
					value={ field.library ?? 'all' }
					options={ [
						{
							value: 'all',
							label: __( 'All media', 'normalized-fields' ),
						},
						{
							value: 'uploadedTo',
							label: __(
								'Only files uploaded to the post',
								'normalized-fields'
							),
						},
					] }
					onChange={ ( library ) => onChange( { library } ) }
				/>
				{ field.type === 'gallery' && (
					<>
						{ number(
							'min',
							__( 'Minimum', 'normalized-fields' )
						) }
						{ number(
							'max',
							__( 'Maximum', 'normalized-fields' )
						) }
					</>
				) }
			</>
		);
	}
	return null;
}
