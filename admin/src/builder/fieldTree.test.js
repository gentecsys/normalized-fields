/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	addField,
	nameFollowingLabel,
	countFields,
	collectKeys,
	duplicateField,
	generateKey,
	indentField,
	isAutoName,
	manualNameKeys,
	moveField,
	nameFromLabel,
	outdentField,
	pathToField,
	removeField,
	updateField,
	uniqueName,
	validateTree,
} from './fieldTree.js';

/**
 * Small `expect` over node:assert, so the tests read the same as Jest's and need no extra package.
 *
 * @param {unknown} actual Value under test.
 * @return {Object} Matchers.
 */
const expect = ( actual ) => ( {
	toBe: ( v ) => assert.strictEqual( actual, v ),
	toEqual: ( v ) => assert.deepStrictEqual( actual, v ),
	toHaveLength: ( n ) => assert.strictEqual( actual.length, n ),
	toBeNull: () => assert.strictEqual( actual, null ),
	toMatch: ( re ) => assert.match( actual, re ),
	not: { toBeNull: () => assert.notStrictEqual( actual, null ) },
} );

// Deterministic random source.
const seq = () => {
	let n = 0;
	return () => ( ( n++ * 7 + 3 ) % 36 ) / 36;
};

const build = () => {
	const r = seq();
	let t = [];
	t = addField(
		t,
		{ type: 'text', label: 'Title' },
		[],
		undefined,
		r
	).fields;
	t = addField(
		t,
		{ type: 'group', label: 'Venue' },
		[],
		undefined,
		r
	).fields;
	t = addField(
		t,
		{ type: 'text', label: 'City' },
		[ 1 ],
		undefined,
		r
	).fields;
	return t;
};

describe( 'names and keys', () => {
	it( 'makes a name from a label', () => {
		expect( nameFromLabel( 'Événement  Date!' ) ).toBe( 'evenement_date' );
		expect( nameFromLabel( '***' ) ).toBe( '' );
	} );
	it( 'makes names unique among siblings', () => {
		expect( uniqueName( 'price', [ 'price', 'price_2' ] ) ).toBe(
			'price_3'
		);
		expect( uniqueName( '', [] ) ).toBe( 'field' );
	} );
	it( 'generates a valid key that is not in use', () => {
		const key = generateKey( [ { key: 'field_aaaaaaaaaaaaa' } ], seq() );
		expect( key ).toMatch( /^field_[a-z0-9]{13}$/ );
	} );
} );

describe( 'add', () => {
	it( 'adds with generated key and name, and nests', () => {
		const t = build();
		expect( t ).toHaveLength( 2 );
		expect( t[ 0 ].name ).toBe( 'title' );
		expect( t[ 1 ].sub_fields[ 0 ].name ).toBe( 'city' );
		expect( new Set( collectKeys( t ) ).size ).toBe( 3 );
	} );
	it( 'refuses to nest into a non-container', () => {
		expect( addField( build(), { type: 'text' }, [ 0 ] ) ).toBeNull();
	} );
	it( 'numbers a repeated name', () => {
		const t = addField(
			build(),
			{ type: 'text', label: 'Title' },
			[]
		).fields;
		expect( t[ 2 ].name ).toBe( 'title_2' );
	} );
	it( 'does not change its input', () => {
		const t = build();
		const copy = JSON.parse( JSON.stringify( t ) );
		addField( t, { type: 'text', label: 'x' }, [ 1 ] );
		expect( t ).toEqual( copy );
	} );
	it( 'stops at the depth limit', () => {
		let t = [];
		let path = [];
		for ( let i = 0; i < 8; i++ ) {
			const res = addField( t, { type: 'group', label: 'g' }, path );
			expect( res ).not.toBeNull();
			t = res.fields;
			path = res.path;
		}
		expect( addField( t, { type: 'text' }, path ) ).toBeNull();
	} );
} );

describe( 'update and remove', () => {
	it( 'changes settings but never the key', () => {
		const t = build();
		const key = t[ 0 ].key;
		const next = updateField( t, [ 0 ], {
			label: 'Name',
			key: 'field_hacked',
		} );
		expect( next[ 0 ].label ).toBe( 'Name' );
		expect( next[ 0 ].key ).toBe( key );
	} );
	it( 'removes a field with its sub-fields', () => {
		expect( countFields( removeField( build(), [ 1 ] ) ) ).toBe( 1 );
		expect( removeField( build(), [ 9 ] ) ).toHaveLength( 2 );
	} );
} );

describe( 'duplicate', () => {
	it( 'copies with new keys and a free name, right after the source', () => {
		const t = build();
		const res = duplicateField( t, [ 1 ], seq() );
		expect( res.path ).toEqual( [ 2 ] );
		expect( res.fields[ 2 ].name ).toBe( 'venue_2' );
		expect( res.fields[ 2 ].sub_fields[ 0 ].name ).toBe( 'city' );
		const keys = collectKeys( res.fields );
		expect( new Set( keys ).size ).toBe( keys.length );
		expect( validateTree( res.fields ) ).toEqual( [] );
	} );
	it( 'points rules and the collapsed title inside the copy at the copied sub-fields', () => {
		const rule = ( field ) => [ [ { field, operator: '==', value: '1' } ] ];
		const t = [
			{ key: 'field_on', name: 'on', label: 'On', type: 'true_false' },
			{
				key: 'field_s',
				name: 's',
				label: 'S',
				type: 'repeater',
				collapsed: 'field_b',
				conditional_logic: rule( 'field_on' ),
				sub_fields: [
					{ key: 'field_a', name: 'a', label: 'A', type: 'text' },
					{
						key: 'field_b',
						name: 'b',
						label: 'B',
						type: 'text',
						conditional_logic: rule( 'field_a' ),
					},
				],
			},
		];
		const { fields } = duplicateField( t, [ 1 ], seq() );
		const [ a, b ] = fields[ 2 ].sub_fields;
		expect( b.conditional_logic ).toEqual( rule( a.key ) );
		expect( fields[ 2 ].collapsed ).toBe( b.key );
		expect( fields[ 2 ].conditional_logic ).toEqual( rule( 'field_on' ) );
		expect( fields[ 1 ] ).toEqual( t[ 1 ] );
	} );
} );

describe( 'move, indent, outdent', () => {
	it( 'moves up and down and stops at the ends', () => {
		const t = build();
		const down = moveField( t, [ 0 ], 1 );
		expect( down.path ).toEqual( [ 1 ] );
		expect( down.fields[ 1 ].name ).toBe( 'title' );
		expect( moveField( t, [ 0 ], -1 ).fields ).toBe( t );
		expect( moveField( t, [ 1, 0 ], 1 ).path ).toEqual( [ 1, 0 ] );
	} );
	it( 'indents into the container above, as its last sub-field', () => {
		let t = build();
		t = addField( t, { type: 'text', label: 'Capacity' }, [] ).fields;
		const res = indentField( t, [ 2 ] );
		expect( res.path ).toEqual( [ 1, 1 ] );
		expect( res.fields[ 1 ].sub_fields.map( ( f ) => f.name ) ).toEqual( [
			'city',
			'capacity',
		] );
		expect( indentField( t, [ 1 ] ) ).toBeNull(); // Above is a text field.
		expect( indentField( t, [ 0 ] ) ).toBeNull();
	} );
	it( 'outdents after its container and keeps names unique', () => {
		let t = build();
		t = addField( t, { type: 'text', label: 'City' }, [] ).fields; // top-level "city".
		const res = outdentField( t, [ 1, 0 ] );
		expect( res.path ).toEqual( [ 2 ] );
		expect( res.fields[ 2 ].name ).toBe( 'city_2' );
		expect( outdentField( t, [ 0 ] ) ).toBeNull();
	} );
	it( 'keeps every key when moving', () => {
		const t = build();
		const before = collectKeys( t ).sort();
		const res = outdentField( moveField( t, [ 0 ], 1 ).fields, [ 0, 0 ] );
		expect( collectKeys( res.fields ).sort() ).toEqual( before );
		expect( pathToField( res.fields, res.path ).name ).toBe( 'city' );
	} );
} );

describe( 'limits', () => {
	it( 'indents up to depth 8 and refuses depth 9', () => {
		const chain = ( levels ) => {
			let t = [];
			let path = [];
			for ( let i = 0; i < levels; i++ ) {
				const r = addField( t, { type: 'group', label: 'g' }, path );
				t = r.fields;
				path = r.path;
			}
			return { t, parent: path.slice( 0, -1 ) };
		};
		// 7 nested groups (depth 7) then a text sibling after the deepest group.
		let { t, parent } = chain( 7 );
		const deepest = [ ...parent, 0 ].length; // sanity: path length 7.
		expect( deepest ).toBe( 7 );
		let r = addField( t, { type: 'text', label: 't' }, parent );
		t = r.fields;
		// text now sits at depth 7 beside the last group: indenting it makes depth 8.
		expect( indentField( t, r.path ) ).not.toBeNull();
		// A group with a child cannot be indented into depth 8 (child would be 9).
		r = addField( t, { type: 'group', label: 'x' }, parent );
		t = addField( r.fields, { type: 'text', label: 'c' }, r.path ).fields;
		expect( indentField( t, r.path ) ).toBeNull();
	} );
	it( 'keeps keys on indent and outdent, and clamps a negative index', () => {
		let t = build();
		t = addField( t, { type: 'text', label: 'Capacity' }, [] ).fields;
		const key = t[ 2 ].key;
		const inn = indentField( t, [ 2 ] );
		expect( pathToField( inn.fields, inn.path ).key ).toBe( key );
		const out = outdentField( inn.fields, inn.path );
		expect( pathToField( out.fields, out.path ).key ).toBe( key );
		expect(
			addField( [], { type: 'text', label: 'a' }, [], -1 ).path
		).toEqual( [ 0 ] );
		expect( nameFromLabel( 'abc '.repeat( 20 ) ).endsWith( '_' ) ).toBe(
			false
		);
	} );
} );

describe( 'validateTree', () => {
	it( 'passes a good tree and reports the problems the server would refuse', () => {
		expect( validateTree( build() ) ).toEqual( [] );
		const bad = [
			{ key: 'Bad', name: 'a', type: 'text', label: 'A' },
			{ key: 'field_dup', name: 'a', type: 'text', label: 'A' },
			{ key: 'field_dup', name: '', type: '', label: '  ' },
		];
		const codes = validateTree( bad ).map( ( p ) => p.code );
		expect( codes ).toEqual( [
			'key',
			'name_duplicate',
			'type',
			'label',
			'key',
			'name',
		] );
	} );
} );

describe( 'nameFollowingLabel', () => {
	it( 'derives the name from the label', () => {
		const t = addField( [], { type: 'text', label: '' }, [] ).fields;
		assert.equal( t[ 0 ].name, 'field' );
		assert.equal(
			nameFollowingLabel( t, [ 0 ], 'Hero title' ),
			'hero_title'
		);
	} );
	it( 'keeps names unique among siblings, ignoring the field itself', () => {
		let t = addField( [], { type: 'text', label: 'Title' }, [] ).fields;
		t = addField( t, { type: 'text', label: '' }, [] ).fields;
		assert.equal( nameFollowingLabel( t, [ 1 ], 'Title' ), 'title_2' );
		assert.equal( nameFollowingLabel( t, [ 0 ], 'Title' ), 'title' );
	} );
} );

describe( 'isAutoName and manualNameKeys', () => {
	it( 'treats label-made and fallback names as following the label', () => {
		assert.equal( isAutoName( 'first', 'First' ), true );
		assert.equal( isAutoName( 'first_2', 'First' ), true );
		assert.equal( isAutoName( 'field', 'First' ), true );
		assert.equal( isAutoName( 'field_2', 'Last' ), true );
		assert.equal( isAutoName( '', 'Any' ), true );
		assert.equal( isAutoName( 'surname', 'Last' ), false );
	} );
	it( 'lists the keys of typed names, through sub-fields', () => {
		assert.deepEqual(
			manualNameKeys( [
				{ key: 'a', name: 'field', label: 'First' },
				{
					key: 'b',
					name: 'custom',
					label: 'Group',
					sub_fields: [ { key: 'c', name: 'x', label: 'Y' } ],
				},
			] ),
			[ 'b', 'c' ]
		);
	} );
} );

describe( 'names with capitals and fields without a name', () => {
	const field = ( key, name, type = 'text' ) => ( {
		key,
		name,
		type,
		label: 'L',
	} );
	it( 'accepts capitals and refuses names that differ only by case', () => {
		assert.deepEqual(
			validateTree( [ field( 'field_a', 'heroTitle' ) ] ),
			[]
		);
		assert.deepEqual(
			validateTree( [
				field( 'field_a', 'heroTitle' ),
				field( 'field_b', 'herotitle' ),
			] ).map( ( p ) => p.code ),
			[ 'name_duplicate' ]
		);
		assert.equal( uniqueName( 'title', [ 'Title' ] ), 'title_2' );
	} );
	it( 'lets a tab, accordion or message go without a name', () => {
		assert.deepEqual(
			validateTree( [
				field( 'field_a', '', 'tab' ),
				field( 'field_b', '', 'message' ),
				field( 'field_c', '', 'accordion' ),
			] ),
			[]
		);
	} );
} );
