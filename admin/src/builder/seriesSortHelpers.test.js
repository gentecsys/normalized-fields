const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

test( 'series sort helpers', async ( t ) => {
	const { sortKeys, sortSetting, applySort, sortKeyMissing } =
		await import( './seriesSortHelpers.js' );

	const subs = [
		{ name: 'title', label: 'Title', type: 'text' },
		{ name: 'price', label: 'Price', type: 'number' },
		{ name: 'when', label: 'When', type: 'date_picker' },
		{ name: 'speaker', label: 'Speaker', type: 'post_object' },
		{ name: 'photo', label: 'Photo', type: 'image' },
		{ name: '', label: 'Unnamed', type: 'text' },
	];

	await t.test( 'keys by sub-field type, then registered sorters', () => {
		const keys = sortKeys( subs, { price_title: 'Price, then title' } );
		assert.deepEqual(
			keys.map( ( k ) => [ k.value, k.kind ] ),
			[
				[ 'sub_field:title', 'text' ],
				[ 'sub_field:price', 'number' ],
				[ 'sub_field:when', 'date' ],
				[ 'post_date:speaker', 'date' ],
				[ 'callback:price_title', 'custom' ],
			]
		);
	} );

	await t.test( 'setting defaults and validation', () => {
		assert.equal( sortSetting( {} ), null );
		assert.equal( sortSetting( { nfields_sort: { by: '' } } ), null );
		assert.deepEqual(
			sortSetting( {
				nfields_sort: { by: 'sub_field:title', order: 'x' },
			} ),
			{
				mode: 'manual',
				by: 'sub_field:title',
				order: 'asc',
				compare: 'locale',
				empty: 'last',
			}
		);
	} );

	await t.test( 'choosing a key starts on save; clearing removes it', () => {
		const set = applySort( {}, { by: 'sub_field:title' } );
		assert.equal( set.nfields_sort.mode, 'on_save' );
		assert.equal( set.nfields_sort.by, 'sub_field:title' );
		const field = { nfields_sort: set.nfields_sort };
		assert.equal(
			applySort( field, { order: 'desc' } ).nfields_sort.order,
			'desc'
		);
		assert.deepEqual( applySort( field, { by: '' } ), {
			nfields_sort: undefined,
		} );
	} );

	await t.test( 'a renamed sub-field is reported missing', () => {
		const field = {
			sub_fields: subs,
			nfields_sort: { by: 'sub_field:gone' },
		};
		assert.equal( sortKeyMissing( field ), true );
		assert.equal(
			sortKeyMissing( {
				sub_fields: subs,
				nfields_sort: { by: 'sub_field:title' },
			} ),
			false
		);
	} );

	await t.test( 'sort keys follow a renamed sub-field', async () => {
		const { followRenames } = await import( './seriesSortHelpers.js' );
		const prev = [
			{
				key: 's',
				nfields_sort: { by: 'sub_field:field', order: 'asc' },
				sub_fields: [ { key: 'a', name: 'field' } ],
			},
		];
		const next = [
			{
				key: 's',
				nfields_sort: { by: 'sub_field:field', order: 'asc' },
				sub_fields: [ { key: 'a', name: 'first' } ],
			},
		];
		assert.equal(
			followRenames( prev, next )[ 0 ].nfields_sort.by,
			'sub_field:first'
		);
		assert.equal( followRenames( next, next ), next );
	} );
} );
