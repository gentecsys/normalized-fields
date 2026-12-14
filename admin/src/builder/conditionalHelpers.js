// Pure helpers for the conditional logic editor. Rules use ACF's format: `conditional_logic` is 0
// (off) or an array of groups (OR), each an array of rules (AND) shaped `{ field, operator, value }`,
// where `field` is the key of another field at the same level.

export const OPERATORS = [
	{ value: '==', label: 'is equal to', needsValue: true },
	{ value: '!=', label: 'is not equal to', needsValue: true },
	{ value: '==empty', label: 'has no value', needsValue: false },
	{ value: '!=empty', label: 'has any value', needsValue: false },
	{ value: '==contains', label: 'contains', needsValue: true },
	{ value: '==pattern', label: 'matches the pattern', needsValue: true },
	{ value: '>', label: 'is greater than', needsValue: true },
	{ value: '<', label: 'is less than', needsValue: true },
];

export const needsValue = ( operator ) =>
	OPERATORS.find( ( o ) => o.value === operator )?.needsValue ?? true;

export const blankRule = ( field = '' ) => ( {
	field,
	operator: '==',
	value: '',
} );

// Coerce stored data into rule groups; 0, false and odd input mean "off".
// @param logic
export const toGroups = ( logic ) =>
	Array.isArray( logic )
		? logic
				.filter( Array.isArray )
				.map( ( group ) =>
					group.map( ( rule ) => ( {
						field: String( rule?.field ?? '' ),
						operator: String( rule?.operator ?? '==' ),
						value: String( rule?.value ?? '' ),
					} ) )
				)
				.filter( ( group ) => group.length > 0 )
		: [];

// Fields a rule may test: the field's siblings, minus itself.
// @param siblings
// @param key
export const targetChoices = ( siblings, key ) =>
	( siblings ?? [] ).filter( ( f ) => f.key && f.key !== key );

export const addGroup = ( groups, field = '' ) => [
	...groups,
	[ blankRule( field ) ],
];

export const addRule = ( groups, g, field = '' ) =>
	groups.map( ( group, i ) =>
		i === g ? [ ...group, blankRule( field ) ] : group
	);

// Removing a group's last rule removes the group.
// @param groups
// @param g
// @param r
export const removeRule = ( groups, g, r ) =>
	groups
		.map( ( group, i ) =>
			i === g ? group.filter( ( _, j ) => j !== r ) : group
		)
		.filter( ( group ) => group.length > 0 );

// Choosing an operator that takes no value clears the value.
// @param groups
// @param g
// @param r
// @param changes
export const updateRule = ( groups, g, r, changes ) =>
	groups.map( ( group, i ) =>
		i === g
			? group.map( ( rule, j ) => {
					if ( j !== r ) {
						return rule;
					}
					const next = { ...rule, ...changes };
					return ! needsValue( next.operator )
						? { ...next, value: '' }
						: next;
				} )
			: group
	);

// Value to store: 0 when there are no rules (ACF's "off"), else the cleaned groups.
// Rules with no target, an unknown target, or a missing required value are dropped.
// @param groups
// @param validKeys Keys of the fields a rule may target.
export const toStored = ( groups, validKeys ) => {
	const clean = groups
		.map( ( group ) =>
			group.filter(
				( rule ) =>
					validKeys.includes( rule.field ) &&
					( ! needsValue( rule.operator ) || rule.value !== '' )
			)
		)
		.filter( ( group ) => group.length > 0 );
	return clean.length > 0 ? clean : 0;
};

// Problems to report: a rule whose target no longer exists, or that lacks its value.
// @param groups
// @param validKeys
export const conditionalProblems = ( groups, validKeys ) => {
	const problems = [];
	groups.forEach( ( group, g ) =>
		group.forEach( ( rule, r ) => {
			if ( ! validKeys.includes( rule.field ) ) {
				problems.push( { group: g, rule: r, code: 'field' } );
			} else if ( needsValue( rule.operator ) && rule.value === '' ) {
				problems.push( { group: g, rule: r, code: 'value' } );
			}
		} )
	);
	return problems;
};

// Clean every field's `conditional_logic` before saving: each field may only test its siblings.
// Fields with no usable rules get 0. Fields that never had logic are left as they are.
// @param fields
export const cleanConditions = ( fields ) =>
	fields.map( ( field ) => {
		const next = { ...field };
		if ( 'conditional_logic' in field ) {
			const keys = targetChoices( fields, field.key ).map(
				( f ) => f.key
			);
			next.conditional_logic = toStored(
				toGroups( field.conditional_logic ),
				keys
			);
		}
		if ( Array.isArray( field.sub_fields ) ) {
			next.sub_fields = cleanConditions( field.sub_fields );
		}
		return next;
	} );
