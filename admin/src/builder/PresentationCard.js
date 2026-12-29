import { __ } from '@wordpress/i18n';
import { useInstanceId } from '@wordpress/compose';
import { CheckboxControl, TextControl } from '@wordpress/components';
import {
	HIDE_ITEMS,
	presentationOf,
	toggleHidden,
} from './presentationHelpers';

/**
 * Labels of the screen elements a collection can hide.
 *
 * @return {Object<string,string>} Label by item.
 */
function hideLabels() {
	return {
		permalink: __( 'Permalink', 'normalized-fields' ),
		the_content: __( 'Content editor', 'normalized-fields' ),
		excerpt: __( 'Excerpt', 'normalized-fields' ),
		discussion: __( 'Discussion', 'normalized-fields' ),
		comments: __( 'Comments', 'normalized-fields' ),
		revisions: __( 'Revisions', 'normalized-fields' ),
		slug: __( 'Slug', 'normalized-fields' ),
		author: __( 'Author', 'normalized-fields' ),
		format: __( 'Format', 'normalized-fields' ),
		page_attributes: __( 'Page attributes', 'normalized-fields' ),
		featured_image: __( 'Featured image', 'normalized-fields' ),
		categories: __( 'Categories', 'normalized-fields' ),
		tags: __( 'Tags', 'normalized-fields' ),
		'send-trackbacks': __( 'Send trackbacks', 'normalized-fields' ),
	};
}

/**
 * A row of mutually exclusive choices drawn as a segmented control (native radio buttons, so arrow keys work).
 *
 * @param {Object}                                props          Props.
 * @param {string}                                props.label    Legend.
 * @param {string}                                props.name     Radio group name.
 * @param {string}                                props.value    Selected value.
 * @param {Array<{value: string, label: string}>} props.options  Choices.
 * @param {(value: string) => void}               props.onChange Called with the chosen value.
 * @return {Element} The control.
 */
function Segmented( { label, name, value, options, onChange } ) {
	return (
		<fieldset className="nfields-segmented">
			<legend className="nfields-segmented__legend">{ label }</legend>
			<div className="nfields-segmented__track">
				{ options.map( ( o ) => (
					<label
						key={ o.value }
						htmlFor={ `${ name }-${ o.value }` }
						className={ `nfields-segmented__option${
							o.value === value ? ' is-selected' : ''
						}` }
					>
						<input
							id={ `${ name }-${ o.value }` }
							type="radio"
							name={ name }
							value={ o.value }
							checked={ o.value === value }
							onChange={ () => onChange( o.value ) }
						/>
						<span>{ o.label }</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}

/**
 * Miniature edit screen showing where the collection's box appears.
 *
 * @param {Object} props          Props.
 * @param {string} props.position Position key.
 * @param {string} props.style    Style key.
 * @return {Element} The preview (decorative).
 */
function Preview( { position, style } ) {
	const at = ( slot ) =>
		`nfields-place__slot${ slot === position ? ' is-here' : '' }${
			slot === position && style === 'seamless' ? ' is-seamless' : ''
		}`;
	return (
		<div className="nfields-place" aria-hidden="true">
			<div className="nfields-place__main">
				<div className="nfields-place__title" />
				<div className={ at( 'acf_after_title' ) } />
				<div className="nfields-place__content" />
				<div className={ at( 'normal' ) } />
			</div>
			<div className="nfields-place__side">
				<div className="nfields-place__panel" />
				<div className={ at( 'side' ) } />
			</div>
		</div>
	);
}

/**
 * Presentation card of the builder's side column: where and how the collection shows on edit screens.
 *
 * @param {Object}                    props            Props.
 * @param {Object}                    props.collection Collection draft.
 * @param {(changes: Object) => void} props.onChange   Called with changed collection keys.
 * @return {Element} The card body.
 */
export default function PresentationCard( { collection, onChange } ) {
	const id = useInstanceId( PresentationCard, 'nfields-present' );
	const p = presentationOf( collection );
	const labels = hideLabels();
	return (
		<div className="nfields-present">
			<Preview position={ p.position } style={ p.style } />
			<Segmented
				label={ __( 'Position', 'normalized-fields' ) }
				name={ `${ id }-position` }
				value={ p.position }
				options={ [
					{
						value: 'acf_after_title',
						label: __( 'After title', 'normalized-fields' ),
					},
					{
						value: 'normal',
						label: __( 'Main', 'normalized-fields' ),
					},
					{
						value: 'side',
						label: __( 'Sidebar', 'normalized-fields' ),
					},
				] }
				onChange={ ( position ) => onChange( { position } ) }
			/>
			<Segmented
				label={ __( 'Style', 'normalized-fields' ) }
				name={ `${ id }-style` }
				value={ p.style }
				options={ [
					{
						value: 'default',
						label: __( 'Box', 'normalized-fields' ),
					},
					{
						value: 'seamless',
						label: __( 'Seamless', 'normalized-fields' ),
					},
				] }
				onChange={ ( style ) => onChange( { style } ) }
			/>
			<Segmented
				label={ __( 'Labels', 'normalized-fields' ) }
				name={ `${ id }-labels` }
				value={ p.label_placement }
				options={ [
					{ value: 'top', label: __( 'Above', 'normalized-fields' ) },
					{
						value: 'left',
						label: __( 'Beside', 'normalized-fields' ),
					},
				] }
				onChange={ ( v ) => onChange( { label_placement: v } ) }
			/>
			<Segmented
				label={ __( 'Instructions', 'normalized-fields' ) }
				name={ `${ id }-instructions` }
				value={ p.instruction_placement }
				options={ [
					{
						value: 'label',
						label: __( 'Under label', 'normalized-fields' ),
					},
					{
						value: 'field',
						label: __( 'Under field', 'normalized-fields' ),
					},
				] }
				onChange={ ( v ) => onChange( { instruction_placement: v } ) }
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="number"
				label={ __( 'Order', 'normalized-fields' ) }
				help={ __(
					'Boxes in the same place show lowest number first.',
					'normalized-fields'
				) }
				value={ String( p.menu_order ) }
				onChange={ ( v ) =>
					onChange( { menu_order: Math.trunc( Number( v ) || 0 ) } )
				}
			/>
			<details className="nfields-present__hide">
				<summary>
					{ __( 'Hide on screen', 'normalized-fields' ) }
					{ p.hide_on_screen.length > 0 && (
						<span className="nfields-present__badge">
							{ p.hide_on_screen.length }
						</span>
					) }
				</summary>
				<p className="nfields-muted">
					{ __(
						'Hides these parts of the classic editor where this collection shows. The block editor has its own panels and ignores this.',
						'normalized-fields'
					) }
				</p>
				<div className="nfields-present__hide-grid">
					{ HIDE_ITEMS.map( ( item ) => (
						<CheckboxControl
							key={ item }
							__nextHasNoMarginBottom
							label={ labels[ item ] }
							checked={ p.hide_on_screen.includes( item ) }
							onChange={ ( on ) =>
								onChange( {
									hide_on_screen: toggleHidden(
										p.hide_on_screen,
										item,
										on
									),
								} )
							}
						/>
					) ) }
				</div>
			</details>
		</div>
	);
}
