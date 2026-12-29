const test = require( 'node:test' );
const assert = require( 'node:assert' );

let h;
test.before( async () => {
	h = await import( './restProfileHelpers.js' );
} );

test( 'restProfile reads defaults as off', () => {
	assert.deepStrictEqual( h.restProfile( {} ), {
		exposed: false,
		filterable: false,
	} );
	assert.deepStrictEqual( h.restProfile( undefined ), {
		exposed: false,
		filterable: false,
	} );
} );

test( 'filterable counts only while exposed', () => {
	assert.strictEqual(
		h.restProfile( { nfields: { rest_filterable: 1 } } ).filterable,
		false
	);
	assert.strictEqual(
		h.restProfile( { show_in_rest: 1, nfields: { rest_filterable: 1 } } )
			.filterable,
		true
	);
	assert.strictEqual( h.restProfile( { show_in_rest: '1' } ).exposed, true );
} );

test( 'exposing a field keeps other nfields keys', () => {
	assert.deepStrictEqual(
		h.applyRestProfile( { nfields: { slot: 's1' } }, { exposed: true } ),
		{
			show_in_rest: 1,
			nfields: { slot: 's1' },
		}
	);
} );

test( 'turning exposure off clears filterable', () => {
	const field = {
		show_in_rest: 1,
		nfields: { rest_filterable: 1, slot: 's1' },
	};
	assert.deepStrictEqual( h.applyRestProfile( field, { exposed: false } ), {
		show_in_rest: 0,
		nfields: { slot: 's1' },
	} );
} );

test( 'filterable cannot be set on a hidden field', () => {
	assert.deepStrictEqual( h.applyRestProfile( {}, { filterable: true } ), {
		show_in_rest: 0,
	} );
} );

test( 'setting filterable on an exposed field', () => {
	assert.deepStrictEqual(
		h.applyRestProfile( { show_in_rest: 1 }, { filterable: true } ),
		{
			show_in_rest: 1,
			nfields: { rest_filterable: 1 },
		}
	);
} );

test( 'emptied nfields is removed', () => {
	const r = h.applyRestProfile(
		{ show_in_rest: 1, nfields: { rest_filterable: 1 } },
		{ filterable: false }
	);
	assert.strictEqual( r.show_in_rest, 1 );
	assert.strictEqual( r.nfields, undefined );
	assert.ok( 'nfields' in r );
} );

test( 'message fields have no REST profile', () => {
	assert.strictEqual( h.hasRestProfile( 'message' ), false );
	assert.strictEqual( h.hasRestProfile( 'text' ), true );
} );
