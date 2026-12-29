import { __, sprintf } from '@wordpress/i18n';
import {
	CheckboxControl,
	RadioControl,
	RangeControl,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import FieldText from './FieldText';
import {
	LAYOUT_TYPES,
	choiceOptions,
	errorFor,
	dateTimeToInput,
	dateToInput,
	initialValue,
	inputToDate,
	inputToDateTime,
	inputToTime,
	isLocked,
	isMultiple,
	isSupported,
	timeToInput,
} from './formHelpers';
import { displayText } from './dateDisplay';
import { typeFamily } from '../builder/typeFamilies';
import { isContainer } from './seriesHelpers';
import { GroupControl, SeriesControl } from './ContainerControl';
import {
	LinkControl,
	MapControl,
	MediaControl,
	RelationControl,
	RichTextControl,
} from './RichControls';

const INPUT_TYPES = {
	text: 'text',
	email: 'email',
	url: 'url',
	password: 'password',
	number: 'number',
};

/**
 * A field that holds no value: a Message with its text, or the heading of a Tab or Accordion section.
 *
 * @param {Object} props       Props.
 * @param {Object} props.field Field definition.
 * @return {?Element} The text or heading; null for an unnamed section end.
 */
function LayoutField( { field } ) {
	if ( field.type !== 'message' ) {
		return field.label && ! Number( field.endpoint ) ? (
			<h3 className="nfields-edit-field__section">{ field.label }</h3>
		) : null;
	}
	return (
		<div
			className={ `nfields-edit-field nfields-edit-field--message nfields-type--${ typeFamily(
				field.type
			) }` }
		>
			{ field.label && (
				<span className="nfields-edit-field__label">
					{ field.label }
				</span>
			) }
			<div
				className="nfields-edit-field__message"
				dangerouslySetInnerHTML={ { __html: field.message_html ?? '' } }
			/>
		</div>
	);
}

/**
 * One field control. Unsupported types render a read-only note and are never sent back on save.
 *
 * @param {Object}                   props          Props.
 * @param {Object}                   props.field    ACF-format field definition.
 * @param {unknown}                  props.value    Current raw value.
 * @param {boolean}                  props.filled   Whether the AI filled this field and the editor has not changed it since.
 * @param {(value: unknown) => void} props.onChange Called with the new raw value.
 * @param {string}                   props.error    Validation message for this field; read from `errors` when omitted.
 * @param {Object}                   props.errors   Validation messages by path (Series and Groups pass them down).
 * @param {string}                   props.path     This field's path in `errors` (`field_s.0.field_a`).
 * @param {string}                   props.idBase   Prefix that makes element ids unique on the page.
 * @return {Element} The control.
 */
export default function FieldControl( {
	field,
	value,
	onChange,
	error: ownError,
	errors = {},
	path,
	idBase,
	filled = false,
} ) {
	const at = path ?? field.key;
	if ( isContainer( field ) ) {
		const Container = field.type === 'group' ? GroupControl : SeriesControl;
		return (
			<div
				className={ `nfields-edit-field nfields-edit-field--container nfields-type--${ typeFamily(
					field.type
				) }` }
			>
				<Container
					field={ field }
					value={ value }
					onChange={ onChange }
					errors={ errors }
					path={ at }
					idBase={ idBase }
				/>
			</div>
		);
	}
	if ( LAYOUT_TYPES.includes( field.type ) ) {
		return <LayoutField field={ field } />;
	}
	const error = ownError ?? errorFor( errors, at );
	const label = field.required
		? `${ field.label } ${ __( '(required)', 'normalized-fields' ) }`
		: field.label;
	const current = initialValue( field, value );
	const shown = displayText( field, current );
	const shownAs = shown
		? sprintf(
				/* translators: %s: the date or time in the field's display format. */
				__( 'Shown as %s', 'normalized-fields' ),
				shown
			)
		: '';
	const help =
		field.instructions || shownAs ? (
			<>
				<FieldText text={ field.instructions } />
				{ field.instructions && shownAs ? ' ' : '' }
				{ shownAs }
			</>
		) : undefined;
	const id = `${ idBase }-${ at.replace( /\./g, '-' ) }`;
	const errorId = `${ id }-error`;
	const describedBy = error ? errorId : undefined;
	let control;

	if ( ! isSupported( field.type ) ) {
		return (
			<div
				className={ `nfields-edit-field nfields-edit-field--readonly nfields-type--${ typeFamily(
					field.type
				) }` }
			>
				<span className="nfields-edit-field__label">
					{ field.label }
				</span>
				<p className="description">
					{ __(
						'This field type cannot be edited here yet; its value is kept as it is.',
						'normalized-fields'
					) }
				</p>
			</div>
		);
	}

	const common = {
		__nextHasNoMarginBottom: true,
		label,
		help,
	};

	const rich = {
		field,
		value: current,
		onChange,
		label,
		help,
		id,
		describedBy,
	};
	switch ( field.type ) {
		case 'image':
		case 'file':
		case 'gallery':
			control = <MediaControl { ...rich } />;
			break;
		case 'post_object':
		case 'page_link':
		case 'relationship':
		case 'user':
		case 'taxonomy':
			control = <RelationControl { ...rich } />;
			break;
		case 'link':
			control = <LinkControl { ...rich } />;
			break;
		case 'google_map':
			control = <MapControl { ...rich } />;
			break;
		case 'wysiwyg':
			control = <RichTextControl { ...rich } />;
			break;
		case 'textarea':
			control = (
				// No `id`: TextareaControl labels its own generated id, and a passed id would replace it on the
				// textarea, leaving the label pointing at nothing.
				<TextareaControl
					{ ...common }
					value={ String( current ) }
					rows={ Number( field.rows ) || 4 }
					onChange={ onChange }
					aria-describedby={ describedBy }
				/>
			);
			break;
		case 'select': {
			const options = choiceOptions( field );
			control = isMultiple( field ) ? (
				<SelectControl
					{ ...common }
					id={ id }
					multiple
					value={ current }
					options={ options }
					onChange={ onChange }
					aria-describedby={ describedBy }
				/>
			) : (
				<SelectControl
					{ ...common }
					id={ id }
					value={ String( current ) }
					options={
						Number( field.allow_null ) === 1 ||
						! options.some( ( o ) => o.value === String( current ) )
							? [
									{
										value: '',
										label: __(
											'- Select -',
											'normalized-fields'
										),
									},
									...options,
								]
							: options
					}
					onChange={ onChange }
					aria-describedby={ describedBy }
				/>
			);
			break;
		}
		case 'checkbox':
			control = (
				<fieldset className="nfields-edit-field__set">
					<legend className="nfields-edit-field__label">
						{ label }
					</legend>
					{ choiceOptions( field ).map( ( option ) => (
						<CheckboxControl
							key={ option.value }
							__nextHasNoMarginBottom
							label={ option.label }
							checked={ current.includes( option.value ) }
							onChange={ ( on ) =>
								onChange(
									on
										? [ ...current, option.value ]
										: current.filter(
												( v ) => v !== option.value
											)
								)
							}
						/>
					) ) }
					{ help && <p className="description">{ help }</p> }
				</fieldset>
			);
			break;
		case 'radio':
		case 'button_group':
			control = (
				<RadioControl
					label={ label }
					help={ help }
					selected={ String( current ) }
					options={ choiceOptions( field ) }
					onChange={ onChange }
				/>
			);
			break;
		case 'true_false':
			control = (
				<ToggleControl
					__nextHasNoMarginBottom
					label={
						field.message ? (
							<FieldText text={ field.message } />
						) : (
							label
						)
					}
					help={ help }
					checked={ current === 1 }
					onChange={ ( on ) => onChange( on ? 1 : 0 ) }
				/>
			);
			break;
		case 'range':
			control = (
				<RangeControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ label }
					help={ help }
					value={ current === '' ? undefined : Number( current ) }
					min={ field.min === '' ? 0 : Number( field.min ?? 0 ) }
					max={ field.max === '' ? 100 : Number( field.max ?? 100 ) }
					step={ Number( field.step ) || 1 }
					allowReset
					onChange={ ( n ) => onChange( n === undefined ? '' : n ) }
				/>
			);
			break;
		case 'date_picker':
			control = (
				<TextControl
					{ ...common }
					id={ id }
					type="date"
					value={ dateToInput( current ) }
					onChange={ ( v ) => onChange( inputToDate( v ) ) }
					aria-describedby={ describedBy }
				/>
			);
			break;
		case 'date_time_picker':
			control = (
				<TextControl
					{ ...common }
					id={ id }
					type="datetime-local"
					value={ dateTimeToInput( current ) }
					onChange={ ( v ) => onChange( inputToDateTime( v ) ) }
					aria-describedby={ describedBy }
				/>
			);
			break;
		case 'time_picker':
			control = (
				<TextControl
					{ ...common }
					id={ id }
					type="time"
					value={ timeToInput( current ) }
					onChange={ ( v ) => onChange( inputToTime( v ) ) }
					aria-describedby={ describedBy }
				/>
			);
			break;
		default:
			control = (
				<TextControl
					{ ...common }
					id={ id }
					type={ INPUT_TYPES[ field.type ] ?? 'text' }
					value={ String( current ) }
					placeholder={ field.placeholder || undefined }
					min={
						field.type === 'number'
							? field.min || undefined
							: undefined
					}
					max={
						field.type === 'number'
							? field.max || undefined
							: undefined
					}
					step={
						field.type === 'number'
							? field.step || undefined
							: undefined
					}
					maxLength={ Number( field.maxlength ) || undefined }
					prefix={ field.prepend || undefined }
					suffix={ field.append || undefined }
					onChange={ onChange }
					aria-describedby={ describedBy }
				/>
			);
	}

	return (
		<div
			className={ `nfields-edit-field nfields-type--${ typeFamily( field.type ) }${
				filled ? ' nfields-edit-field--filled' : ''
			}` }
		>
			{ isLocked( field ) ? (
				<fieldset className="nfields-edit-field__locked" disabled>
					{ control }
				</fieldset>
			) : (
				control
			) }
			{ filled && (
				<p className="nfields-edit-field__filled">
					{ __(
						'Filled by AI. Check it before saving.',
						'normalized-fields'
					) }
				</p>
			) }
			{ error && (
				<p
					id={ errorId }
					className="nfields-edit-field__error"
					role="alert"
				>
					{ error }
				</p>
			) }
		</div>
	);
}
