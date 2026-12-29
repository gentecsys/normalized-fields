const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );

test( 'query loop helpers', async () => {
	const h = await import( './queryLoopHelpers.js' );
	assert.equal( h.buildNf( [], '' ), undefined );
	assert.equal( h.buildNf( [ h.newCondition( 'price' ) ] ), undefined );
	const nfields = h.buildNf(
		[
			{ field: 'price', op: 'gte', value: ' 10 ' },
			{ field: 'price', op: 'lt', value: '50' },
			{ field: 'city', op: 'bogus', value: 'Varna' },
			{ field: '', op: 'eq', value: 'x' },
		],
		'price',
		'desc'
	);
	assert.deepEqual( nfields, {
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
	const state = h.parseNf( nfields );
	assert.equal( state.conditions.length, 3 );
	assert.equal( state.orderby, 'price' );
	assert.equal( state.order, 'desc' );
	assert.deepEqual( h.parseNf( undefined ), {
		conditions: [],
		orderby: '',
		order: 'asc',
	} );
	// "Starts with" is saved as the prefix grammar ("abc%") and read back as typed.
	const like = h.buildNf( [
		{ field: 'city', op: 'like', value: 'Var' },
		{ field: 'code', op: 'like', value: '50%' },
		{ field: 'name', op: 'like', value: '%' },
	] );
	assert.deepEqual( like, {
		where: { city: { like: 'Var%' }, code: { like: '50%' } },
	} );
	assert.deepEqual(
		h.parseNf( like ).conditions.map( ( c ) => c.value ),
		[ 'Var', '50' ]
	);
	assert.deepEqual(
		h.withoutNf( {
			postType: 'post',
			perPage: 3,
			nfields: { orderby: 'price' },
		} ),
		{ postType: 'post', perPage: 3 }
	);
	assert.deepEqual( h.withoutNf( undefined ), {} );
	assert.equal( h.typeEntry( [ { name: 'event' } ], 'event' ).name, 'event' );
	assert.equal( h.typeEntry( [], 'event' ), null );
	assert.equal(
		h.variationFor( { name: 'event' } ).namespace,
		'nfields/query-event'
	);
} );
