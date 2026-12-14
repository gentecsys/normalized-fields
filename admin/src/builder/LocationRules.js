import { Button, ComboboxControl, SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import {
	OPERATORS,
	PARAMS,
	addGroup,
	addRule,
	locationProblems,
	removeRule,
	updateRule,
} from './locationHelpers';

const site = () =>
	( typeof window !== 'undefined' && window.nfAdmin?.site ) || {};

const PARAM_LABELS = {
	post_type: __( 'Post type', 'normalized-fields' ),
	page_template: __( 'Page template', 'normalized-fields' ),
	post_status: __( 'Post status', 'normalized-fields' ),
	taxonomy: __( 'Taxonomy', 'normalized-fields' ),
	user_role: __( 'User role', 'normalized-fields' ),
	current_user_role: __( 'Current user role', 'normalized-fields' ),
};

const OPERATOR_LABELS = {
	'==': __( 'is equal to', 'normalized-fields' ),
	'!=': __( 'is not equal to', 'normalized-fields' ),
};

/**
 * Location rules editor: groups are alternatives (OR), rules in a group all apply (AND).
 *
 * @param {Object}                  props          Props.
 * @param {Array}                   props.groups   Rule groups in ACF's location format.
 * @param {(groups: Array) => void} props.onChange Receives the new groups.
 */
export default function LocationRules( { groups, onChange } ) {
	const choices = site();
	const problems = locationProblems( groups );
	return (
		<div className="nf-location">
			{ groups.length === 0 && (
				<p className="nf-muted">
					{ __(
						'No location rules. The collection is not shown on any edit screen.',
						'normalized-fields'
					) }
				</p>
			) }
			{ groups.map( ( group, g ) => (
				<fieldset className="nf-location__group" key={ g }>
					<legend className="nf-location__legend">
						{ g === 0
							? __(
									'Show this collection if',
									'normalized-fields'
								)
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
						const param = PARAMS.find(
							( p ) => p.value === rule.param
						);
						const options = (
							param?.source === 'templates'
								? [
										{
											value: 'default',
											label: __(
												'Default template',
												'normalized-fields'
											),
										},
										...( choices.templates ?? [] ),
									]
								: ( choices[ param?.source ] ?? [] )
						).map( ( c ) => ( {
							value: c.value,
							label: c.label,
						} ) );
						if (
							param?.source === 'roles' ||
							param?.source === 'taxonomies'
						) {
							options.unshift( {
								value: 'all',
								label: __( 'All', 'normalized-fields' ),
							} );
						}
						// Keep a stored value that is not in the site's list selectable.
						if (
							rule.value !== '' &&
							! options.some( ( o ) => o.value === rule.value )
						) {
							options.push( {
								value: rule.value,
								label: rule.value,
							} );
						}
						const where = sprintf(
							/* translators: 1: rule group number, 2: rule number. */
							__( 'group %1$d, rule %2$d', 'normalized-fields' ),
							g + 1,
							r + 1
						);
						return (
							<div className="nf-location__rule" key={ r }>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ sprintf(
										/* translators: %s: rule position. */
										__(
											'Parameter (%s)',
											'normalized-fields'
										),
										where
									) }
									value={ rule.param }
									options={ [
										...( param
											? []
											: [
													{
														value: rule.param,
														label: rule.param,
													},
												] ),
										...PARAMS.map( ( p ) => ( {
											value: p.value,
											label: PARAM_LABELS[ p.value ],
										} ) ),
									] }
									onChange={ ( v ) =>
										onChange(
											updateRule( groups, g, r, {
												param: v,
											} )
										)
									}
								/>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ sprintf(
										/* translators: %s: rule position. */
										__(
											'Operator (%s)',
											'normalized-fields'
										),
										where
									) }
									value={ rule.operator }
									options={ OPERATORS.map( ( o ) => ( {
										value: o.value,
										label: OPERATOR_LABELS[ o.value ],
									} ) ) }
									onChange={ ( v ) =>
										onChange(
											updateRule( groups, g, r, {
												operator: v,
											} )
										)
									}
								/>
								<ComboboxControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									label={ sprintf(
										/* translators: %s: rule position. */
										__( 'Value (%s)', 'normalized-fields' ),
										where
									) }
									value={ rule.value || null }
									options={ options }
									onChange={ ( v ) =>
										onChange(
											updateRule( groups, g, r, {
												value: v ?? '',
											} )
										)
									}
								/>
								<Button
									variant="tertiary"
									isDestructive
									onClick={ () =>
										onChange( removeRule( groups, g, r ) )
									}
								>
									{ sprintf(
										/* translators: %s: rule position. */
										__(
											'Remove rule (%s)',
											'normalized-fields'
										),
										where
									) }
								</Button>
							</div>
						);
					} ) }
					<Button
						variant="secondary"
						onClick={ () => onChange( addRule( groups, g ) ) }
					>
						{ sprintf(
							/* translators: %d: rule group number. */
							__(
								'Add rule to group %d (and)',
								'normalized-fields'
							),
							g + 1
						) }
					</Button>
				</fieldset>
			) ) }
			{ problems.length > 0 && (
				<p className="nf-location__problem" role="status">
					{ __(
						'Some rules have no value and are left out when you save.',
						'normalized-fields'
					) }
				</p>
			) }
			<Button
				variant="secondary"
				onClick={ () => onChange( addGroup( groups ) ) }
			>
				{ groups.length === 0
					? __( 'Add a rule group', 'normalized-fields' )
					: __( 'Add a rule group (or)', 'normalized-fields' ) }
			</Button>
		</div>
	);
}
