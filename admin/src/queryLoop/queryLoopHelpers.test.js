const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );

test( 'query loop helpers', async () => {
	const h = await import( './queryLoopHelpers.js' );
	assert.equal( h.buildNf( [], '' ), undefined );
	assert.equal( h.buildNf( [ h.newCondition( 'price' ) ] ), undefined );
	const nf = h.buildNf(
		[
			{ field: 'price', op: 'gte', value: ' 10 ' },
			{ field: 'price', op: 'lt', value: '50' },
			{ field: 'city', op: 'bogus', value: 'Varna' },
			{ field: '', op: 'eq', value: 'x' },
		],
		'price',
		'desc'
	);
	assert.deepEqual( nf, {
		where: {
			price: { gte: '10', lt: '50' },
			city: { eq: 'Varna' },
		},
		orderby: 'price',
		order: 'desc',
	} );
	assert.deepEqual( h.buildNf( [], 'date', 'sideways' ), {
		orderby: 'date',
		order: 'asc',
	} );
	const state = h.parseNf( nf );
	assert.equal( state.conditions.length, 3 );
	assert.equal( state.orderby, 'price' );
	assert.equal( state.order, 'desc' );
	assert.deepEqual( h.parseNf( undefined ), {
		conditions: [],
		orderby: '',
		order: 'asc',
	} );
	assert.equal( h.typeEntry( [ { name: 'event' } ], 'event' ).name, 'event' );
	assert.equal( h.typeEntry( [], 'event' ), null );
	assert.equal(
		h.variationFor( { name: 'event' } ).namespace,
		'nf/query-event'
	);
} );
