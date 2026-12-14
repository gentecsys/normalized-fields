const test = require( 'node:test' );
const assert = require( 'node:assert' );

let h;
test.before( async () => {
	h = await import( './conditionalHelpers.js' );
} );

test( 'toGroups reads 0, false and odd input as off', () => {
	assert.deepStrictEqual( h.toGroups( 0 ), [] );
	assert.deepStrictEqual( h.toGroups( false ), [] );
	assert.deepStrictEqual( h.toGroups( [ 'x', [] ] ), [] );
	assert.deepStrictEqual(
		h.toGroups( [ [ { field: 'field_a', value: 1 } ] ] ),
		[ [ { field: 'field_a', operator: '==', value: '1' } ] ]
	);
} );

test( 'targetChoices excludes the field itself', () => {
	const s = [ { key: 'a' }, { key: 'b' }, { label: 'x' } ];
	assert.deepStrictEqual( h.targetChoices( s, 'a' ), [ { key: 'b' } ] );
	assert.deepStrictEqual( h.targetChoices( null, 'a' ), [] );
} );

test( 'add and remove groups and rules', () => {
	let g = h.addGroup( [], 'a' );
	g = h.addRule( g, 0, 'a' );
	assert.strictEqual( g[ 0 ].length, 2 );
	g = h.removeRule( g, 0, 0 );
	g = h.removeRule( g, 0, 0 );
	assert.deepStrictEqual( g, [] );
} );

test( 'an operator without a value clears the value', () => {
	let g = [ [ { field: 'a', operator: '==', value: 'x' } ] ];
	g = h.updateRule( g, 0, 0, { operator: '!=empty' } );
	assert.strictEqual( g[ 0 ][ 0 ].value, '' );
	g = h.updateRule( g, 0, 0, { operator: '==' } );
	assert.strictEqual( g[ 0 ][ 0 ].operator, '==' );
} );

test( 'toStored drops bad rules and returns 0 when none remain', () => {
	const keys = [ 'a' ];
	assert.strictEqual(
		h.toStored(
			[ [ { field: 'gone', operator: '==', value: '1' } ] ],
			keys
		),
		0
	);
	assert.strictEqual(
		h.toStored( [ [ { field: 'a', operator: '==', value: '' } ] ], keys ),
		0
	);
	assert.deepStrictEqual(
		h.toStored(
			[
				[
					{ field: 'a', operator: '==empty', value: '' },
					{ field: 'b', operator: '==', value: '1' },
				],
			],
			keys
		),
		[ [ { field: 'a', operator: '==empty', value: '' } ] ]
	);
} );

test( 'conditionalProblems reports missing target and value', () => {
	const p = h.conditionalProblems(
		[
			[
				{ field: 'gone', operator: '==', value: '1' },
				{ field: 'a', operator: '==', value: '' },
				{ field: 'a', operator: '!=empty', value: '' },
			],
		],
		[ 'a' ]
	);
	assert.deepStrictEqual(
		p.map( ( x ) => x.code ),
		[ 'field', 'value' ]
	);
} );

test( 'cleanConditions works per level and keeps fields without logic', () => {
	const out = h.cleanConditions( [
		{ key: 'a', conditional_logic: 0 },
		{
			key: 'b',
			conditional_logic: [
				[ { field: 'a', operator: '==', value: '1' } ],
			],
		},
		{
			key: 'c',
			type: 'group',
			sub_fields: [
				{
					key: 'd',
					conditional_logic: [
						[ { field: 'a', operator: '==', value: '1' } ],
					],
				},
				{ key: 'e' },
			],
		},
	] );
	assert.strictEqual( out[ 0 ].conditional_logic, 0 );
	assert.strictEqual( out[ 1 ].conditional_logic[ 0 ].length, 1 );
	assert.strictEqual( out[ 2 ].sub_fields[ 0 ].conditional_logic, 0 );
	assert.ok( ! ( 'conditional_logic' in out[ 2 ].sub_fields[ 1 ] ) );
} );
