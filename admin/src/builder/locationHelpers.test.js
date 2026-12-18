const test = require( 'node:test' );
const assert = require( 'node:assert' );

let h;
test.before( async () => {
	h = await import( './locationHelpers.js' );
} );

test( 'toGroups tolerates odd input', () => {
	assert.deepStrictEqual( h.toGroups( null ), [] );
	assert.deepStrictEqual(
		h.toGroups( [ 'x', [ { param: 'a', value: 1 } ] ] ),
		[ [ { param: 'a', operator: '==', value: '1' } ] ]
	);
} );

test( 'add and remove groups and rules', () => {
	let g = h.addGroup( [] );
	assert.strictEqual( g.length, 1 );
	g = h.addRule( g, 0 );
	assert.strictEqual( g[ 0 ].length, 2 );
	g = h.removeRule( g, 0, 0 );
	assert.strictEqual( g[ 0 ].length, 1 );
	g = h.removeRule( g, 0, 0 );
	assert.deepStrictEqual( g, [] );
	assert.deepStrictEqual( h.removeGroup( [ [ 1 ], [ 2 ] ], 0 ), [ [ 2 ] ] );
} );

test( 'changing the param clears the value', () => {
	let g = [ [ { param: 'post_type', operator: '==', value: 'page' } ] ];
	g = h.updateRule( g, 0, 0, { operator: '!=' } );
	assert.strictEqual( g[ 0 ][ 0 ].value, 'page' );
	g = h.updateRule( g, 0, 0, { param: 'user_role' } );
	assert.strictEqual( g[ 0 ][ 0 ].value, '' );
	assert.strictEqual( g[ 0 ][ 0 ].operator, '!=' );
} );

test( 'problems and cleaning', () => {
	const g = [
		[
			{ param: 'post_type', operator: '==', value: 'page' },
			{ param: 'post_type', operator: '==', value: '' },
		],
		[ { param: 'user_role', operator: '==', value: '' } ],
	];
	assert.strictEqual( h.locationProblems( g ).length, 2 );
	assert.deepStrictEqual( h.cleanLocation( g ), [ [ g[ 0 ][ 0 ] ] ] );
} );

test( 'object screen params are offered', () => {
	const values = h.PARAMS.map( ( p ) => p.value );
	[
		'comment',
		'options_page',
		'user_form',
		'nav_menu',
		'nav_menu_item',
	].forEach( ( v ) => assert.ok( values.includes( v ) ) );
	assert.strictEqual(
		h.PARAMS.find( ( p ) => p.value === 'options_page' ).source,
		'optionsPages'
	);
	const g = h.updateRule( [ [ h.blankRule( 'options_page' ) ] ], 0, 0, {
		value: 'acf-options',
	} );
	assert.deepStrictEqual( h.cleanLocation( g ), g );
} );
