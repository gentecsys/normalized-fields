import { Button, SelectControl, TextControl } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';
import {
	OPERATORS,
	addGroup,
	addRule,
	conditionalProblems,
	needsValue,
	removeRule,
	targetChoices,
	toGroups,
	updateRule,
} from './conditionalHelpers';

const OPERATOR_LABELS = {
	'==': __( 'is equal to', 'normalized-fields' ),
	'!=': __( 'is not equal to', 'normalized-fields' ),
	'==empty': __( 'has no value', 'normalized-fields' ),
	'!=empty': __( 'has any value', 'normalized-fields' ),
	'==contains': __( 'contains', 'normalized-fields' ),
	'==pattern': __( 'matches the pattern', 'normalized-fields' ),
	'>': __( 'is greater than', 'normalized-fields' ),
	'<': __( 'is less than', 'normalized-fields' ),
};

/**
 * Conditional logic editor for one field: groups are alternatives (OR), rules in a group all
 * apply (AND). A rule tests another field at the same level.
 *
 * @param {Object}                  props          Props.
 * @param {Object}                  props.field    The field being edited.
 * @param {Object[]}                props.siblings Fields at the same level (including this one).
 * @param {(groups: Array) => void} props.onChange Receives the new groups (an empty array means off).
 */
export default function ConditionalLogic( { field, siblings, onChange } ) {
	const groups = toGroups( field.conditional_logic );
	const targets = targetChoices( siblings, field.key );
	const keys = targets.map( ( f ) => f.key );
	const problems = conditionalProblems( groups, keys );
	const root = useRef( null );
	const focusNext = useRef( null );
	useEffect( () => {
		if ( focusNext.current && root.current ) {
			root.current.querySelector( focusNext.current )?.focus();
			focusNext.current = null;
		}
	} );
	const change = ( next, selector ) => {
		focusNext.current = selector;
		onChange( next );
	};
	const ruleSelector = ( g, r ) =>
		`[data-nfields-cond="${ g }-${ r }"] select`;
	const afterRemove = ( g, r ) => {
		if ( groups[ g ].length > 1 ) {
			return ruleSelector( g, Math.min( r, groups[ g ].length - 2 ) );
		}
		return groups.length > 1
			? ruleSelector( Math.min( g, groups.length - 2 ), 0 )
			: '.nfields-cond__addgroup';
	};
	const label = ( f ) => f.label || f.name || f.key;
	const fieldOptions = ( rule ) => {
		const options = targets.map( ( f ) => ( {
			value: f.key,
			label: label( f ),
		} ) );
		if ( rule.field === '' ) {
			options.unshift( {
				value: '',
				label: __( 'Choose a field', 'normalized-fields' ),
			} );
		} else if ( ! keys.includes( rule.field ) ) {
			options.push( {
				value: rule.field,
				label: sprintf(
					/* translators: %s: field key that no longer exists. */
					__( '%s (missing)', 'normalized-fields' ),
					rule.field
				),
			} );
		}
		return options;
	};

	return (
		<div className="nfields-cond" ref={ root }>
			{ groups.length === 0 && (
				<p className="nfields-muted">
					{ __(
						'Always shown. Add a rule to show this field only when another field has a given value.',
						'normalized-fields'
					) }
				</p>
			) }
			{ groups.map( ( group, g ) => (
				<fieldset className="nfields-cond__group" key={ g }>
					<legend className="nfields-cond__legend">
						{ g === 0
							? __( 'Show this field if', 'normalized-fields' )
							: __( 'or', 'normalized-fields' ) }
						<span className="screen-reader-text">
							{ ' ' }
							{ sprintf(
								/* translators: %d: rule group number. */
								__( '(group %d)', 'normalized-fields' ),
								g + 1
							) }
						</span>
					</legend>
					{ group.map( ( rule, r ) => {
						const where = sprintf(
							/* translators: 1: rule group number, 2: rule number. */
							__( 'group %1$d, rule %2$d', 'normalized-fields' ),
							g + 1,
							r + 1
						);
						const set = ( changes ) =>
							onChange( updateRule( groups, g, r, changes ) );
						return (
							<div
								className="nfields-cond__rule"
								key={ r }
								data-nfields-cond={ `${ g }-${ r }` }
							>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={
										<>
											{ __(
												'Field',
												'normalized-fields'
											) }
											<span className="screen-reader-text">
												{ ' (' + where + ')' }
											</span>
										</>
									}
									value={ rule.field }
									options={ fieldOptions( rule ) }
									onChange={ ( v ) => set( { field: v } ) }
								/>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={
										<>
											{ __(
												'Operator',
												'normalized-fields'
											) }
											<span className="screen-reader-text">
												{ ' (' + where + ')' }
											</span>
										</>
									}
									value={ rule.operator }
									options={ OPERATORS.map( ( o ) => ( {
										value: o.value,
										label: OPERATOR_LABELS[ o.value ],
									} ) ) }
									onChange={ ( v ) => set( { operator: v } ) }
								/>
								{ needsValue( rule.operator ) && (
									<TextControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										label={
											<>
												{ __(
													'Value',
													'normalized-fields'
												) }
												<span className="screen-reader-text">
													{ ' (' + where + ')' }
												</span>
											</>
										}
										value={ rule.value }
										onChange={ ( v ) =>
											set( { value: v } )
										}
									/>
								) }
								<Button
									className="nfields-cond__remove"
									size="small"
									icon="trash"
									isDestructive
									label={ sprintf(
										/* translators: %s: position of the rule. */
										__(
											'Remove rule (%s)',
											'normalized-fields'
										),
										where
									) }
									onClick={ () =>
										change(
											removeRule( groups, g, r ),
											afterRemove( g, r )
										)
									}
								/>
							</div>
						);
					} ) }
					<Button
						className="nfields-cond__add"
						size="compact"
						variant="secondary"
						icon={ plus }
						disabled={ targets.length === 0 }
						accessibleWhenDisabled
						onClick={ () =>
							change(
								addRule( groups, g, targets[ 0 ]?.key ),
								ruleSelector( g, group.length )
							)
						}
					>
						{ __( 'Add a rule', 'normalized-fields' ) }
					</Button>
				</fieldset>
			) ) }
			{ problems.length > 0 && (
				<p className="nfields-field__problem" role="note">
					{ __(
						'Rules that test a missing field or lack a value are dropped when you save.',
						'normalized-fields'
					) }
				</p>
			) }
			<Button
				className="nfields-cond__addgroup"
				size="compact"
				variant="secondary"
				icon={ plus }
				disabled={ targets.length === 0 }
				accessibleWhenDisabled
				onClick={ () =>
					change(
						addGroup( groups, targets[ 0 ]?.key ),
						ruleSelector( groups.length, 0 )
					)
				}
			>
				{ groups.length === 0
					? __( 'Add a rule', 'normalized-fields' )
					: __( 'Add a rule group', 'normalized-fields' ) }
			</Button>
			{ targets.length === 0 && (
				<p className="nfields-muted">
					{ __(
						'Add another field at this level to use it in a rule.',
						'normalized-fields'
					) }
				</p>
			) }
		</div>
	);
}
