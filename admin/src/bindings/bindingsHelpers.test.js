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
	const nf = { sessions: [ { title: 'A' }, { title: 'B' } ] };
	assert.equal( h.readBinding( nf, rowArgs, 'content' ), 'B' );
	assert.deepEqual( h.editedValue( nf, rowArgs, 'C' ).sessions, [
		{ title: 'A' },
		{ title: 'C' },
	] );
	assert.deepEqual( nf.sessions[ 1 ], { title: 'B' } );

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
} );
