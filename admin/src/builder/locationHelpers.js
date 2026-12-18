// Pure helpers for the location rules editor. Rules use ACF's location format: an array of groups
// (OR), each an array of rules (AND) shaped `{ param, operator, value }`.

export const PARAMS = [
	{ value: 'post_type', label: 'Post type', source: 'postTypes' },
	{ value: 'page_template', label: 'Page template', source: 'templates' },
	{ value: 'post_status', label: 'Post status', source: 'statuses' },
	{ value: 'taxonomy', label: 'Taxonomy', source: 'taxonomies' },
	{ value: 'user_role', label: 'User role', source: 'roles' },
	{ value: 'comment', label: 'Comment', source: 'comments' },
	{ value: 'options_page', label: 'Options page', source: 'optionsPages' },
	{ value: 'user_form', label: 'User form', source: 'userForms' },
	{ value: 'nav_menu', label: 'Menu', source: 'menus' },
	{ value: 'nav_menu_item', label: 'Menu item', source: 'menus' },
	{ value: 'current_user_role', label: 'Current user role', source: 'roles' },
];

export const OPERATORS = [
	{ value: '==', label: 'is equal to' },
	{ value: '!=', label: 'is not equal to' },
];

export const blankRule = ( param = 'post_type' ) => ( {
	param,
	operator: '==',
	value: '',
} );

// ACF location rules only use == and !=; anything else is read as ==.
const normalize = ( rule ) => ( {
	...rule,
	param: String( rule?.param ?? '' ),
	operator: rule?.operator === '!=' ? '!=' : '==',
	value: String( rule?.value ?? '' ),
} );

// Coerce stored location data into an array of rule groups (never throws on odd input).
// @param location

export const toGroups = ( location ) =>
	Array.isArray( location )
		? location
				.filter( Array.isArray )
				.map( ( group ) => group.map( normalize ) )
		: [];

export const addGroup = ( groups ) => [ ...groups, [ blankRule() ] ];

export const removeGroup = ( groups, g ) =>
	groups.filter( ( _, i ) => i !== g );

export const addRule = ( groups, g ) =>
	groups.map( ( group, i ) =>
		i === g ? [ ...group, blankRule( group[ 0 ]?.param ) ] : group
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

// Changing the param clears the value, as it no longer belongs to the old list.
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
					return 'param' in changes && changes.param !== rule.param
						? { ...next, value: '' }
						: next;
				} )
			: group
	);

// Rules with no value cannot match anything; the builder reports them.
// @param groups

export const locationProblems = ( groups ) => {
	const problems = [];
	groups.forEach( ( group, g ) =>
		group.forEach( ( rule, r ) => {
			if ( ! rule.param ) {
				problems.push( { group: g, rule: r, code: 'param' } );
			} else if ( rule.value === '' ) {
				problems.push( { group: g, rule: r, code: 'value' } );
			}
		} )
	);
	return problems;
};

// Drop empty rules and groups before saving.
// @param groups

export const cleanLocation = ( groups ) =>
	groups
		.map( ( group ) =>
			group.filter( ( rule ) => rule.param && rule.value !== '' )
		)
		.filter( ( group ) => group.length > 0 );
