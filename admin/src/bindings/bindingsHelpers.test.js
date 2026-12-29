const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );

test( 'binding helpers', async () => {
	const h = await import( './bindingsHelpers.js' );
	const args = h.bindingArgs( { args: { key: 'price' } } );
	assert.deepEqual( args, {
		key: 'price',
		object: 'current',
		row: null,
		sub: '',
	} );
	assert.equal( h.readBinding( { price: 12 }, args, 'content' ), '12' );
	assert.equal( h.readBinding( {}, args, 'content' ), undefined );
	assert.equal( h.attributeText( [ 'a', 'b' ], 'content' ), 'a, b' );
	assert.equal( h.attributeText( { url: 'u', alt: 'x' }, 'url' ), 'u' );
	assert.equal( h.attributeText( { url: 'u' }, 'alt' ), undefined );
	assert.equal( h.attributeText( null, 'content' ), undefined );

	const rowArgs = h.bindingArgs( {
		args: { key: 'sessions', row: 1, sub: 'title' },
	} );
	const nfields = { sessions: [ { title: 'A' }, { title: 'B' } ] };
	assert.equal( h.readBinding( nfields, rowArgs, 'content' ), 'B' );
	assert.deepEqual( h.editedValue( nfields, rowArgs, 'C' ).sessions, [
		{ title: 'A' },
		{ title: 'C' },
	] );
	assert.deepEqual( nfields.sessions[ 1 ], { title: 'B' } );

	assert.equal( h.isEditable( args, { type: 'text' } ), true );
	assert.equal( h.isEditable( args, { type: 'image' } ), false );
	assert.equal(
		h.isEditable( { ...args, object: 'user:3' }, { type: 'text' } ),
		false
	);
	assert.equal(
		h.isEditable( rowArgs, {
			type: 'repeater',
			sub_fields: [ { name: 'title', type: 'text' } ],
		} ),
		true
	);
	assert.equal( h.isEditable( rowArgs, { type: 'repeater' } ), false );
	assert.equal( h.isEditable( args, undefined ), false );
	assert.deepEqual(
		h.fieldsList( [ { name: 'n', label: 'N', type: 'number' } ] ),
		[
			{
				label: 'N',
				type: 'number',
				args: { key: 'n', object: 'current' },
			},
		]
	);

	// WordPress 7.x passes the text inside each binding; rich text turns into its HTML.
	const rich = { toString: () => 'Hi <b>there</b>' };
	assert.deepEqual(
		h.newValues( {
			content: { args: { key: 'make' }, newValue: rich },
			url: { args: { key: 'link' }, newValue: null },
			alt: { args: { key: 'x' } },
		} ),
		{ content: 'Hi <b>there</b>', url: '' }
	);
	assert.deepEqual(
		h.newValues( { content: { args: {} } }, { content: 'old shape' } ),
		{ content: 'old shape' }
	);
	assert.deepEqual( h.newValues( undefined ), {} );

	const panel = [
		{ key: 'field_a', name: 'make', type: 'text' },
		{ key: 'field_b', name: 'photo', type: 'image' },
		{ key: 'field_c', name: 'price', type: 'number' },
	];
	assert.deepEqual(
		h.liveValues( panel, { field_a: 'Kia', field_b: 9, field_c: 3 } ),
		{ make: 'Kia', price: 3 }
	);
	assert.deepEqual( h.liveValues( panel, undefined ), {} );
	assert.deepEqual(
		h.fromBlockEdits( panel, { make: 'Mazda', photo: 4 }, undefined ),
		{ field_a: 'Mazda' }
	);
	// A later panel change is not undone by an older block edit.
	assert.deepEqual(
		h.fromBlockEdits( panel, { make: 'Mazda' }, { make: 'Mazda' } ),
		{}
	);
	assert.deepEqual( h.fromBlockEdits( panel, undefined, {} ), {} );

	// An undone (or saved) block edit is reported once, with the value it had.
	assert.deepEqual(
		h.goneBlockEdits( panel, undefined, { make: 'Mazda', photo: 4 } ),
		{ field_a: 'Mazda' }
	);
	assert.deepEqual(
		h.goneBlockEdits( panel, { make: 'Mazda' }, { make: 'Kia', price: 3 } ),
		{ field_c: 3 }
	);
	assert.deepEqual( h.goneBlockEdits( panel, undefined, undefined ), {} );
} );
