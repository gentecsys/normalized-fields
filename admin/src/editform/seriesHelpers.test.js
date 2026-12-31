/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	ROW_ID,
	blankRow,
	canAdd,
	canRemove,
	copyRow,
	insertRow,
	moveRow,
	pageBounds,
	prepare,
	removeRow,
	rowSummary,
	rowsOf,
	setCell,
	stripIds,
} from './seriesHelpers.js';
import { dirtyValues, sameValue, startValue } from './formHelpers.js';

const series = {
	key: 'field_s',
	type: 'repeater',
	min: 1,
	max: 3,
	collapsed: 'field_b',
	sub_fields: [
		{ key: 'field_a', type: 'text' },
		{ key: 'field_b', type: 'text' },
		{ key: 'field_img', type: 'image' },
		{
			key: 'field_inner',
			type: 'repeater',
			sub_fields: [ { key: 'field_c', type: 'true_false' } ],
		},
	],
};

describe( 'Series values', () => {
	it( 'reads no rows from false, null and empty values', () => {
		assert.deepEqual( rowsOf( false ), [] );
		assert.deepEqual( rowsOf( null ), [] );
		assert.deepEqual( rowsOf( '' ), [] );
	} );

	it( 'prepares rows with ids, starting values and untouched raw values', () => {
		const rows = startValue( series, [
			{ field_a: 'x', field_img: 42, field_inner: [ { field_c: '1' } ] },
		] );
		assert.equal( typeof rows[ 0 ][ ROW_ID ], 'string' );
		assert.equal( rows[ 0 ].field_b, '' );
		assert.equal( rows[ 0 ].field_img, 42 );
		assert.equal( rows[ 0 ].field_inner[ 0 ].field_c, 1 );
		assert.deepEqual( stripIds( rows ), [
			{
				field_a: 'x',
				field_b: '',
				field_img: 42,
				field_inner: [ { field_c: 1 } ],
			},
		] );
	} );

	it( 'prepares a Group as one row without an id', () => {
		const group = {
			type: 'group',
			sub_fields: [ { key: 'field_a', type: 'text' } ],
		};
		assert.deepEqual( startValue( group, null ), { field_a: '' } );
	} );

	it( 'adds, copies, moves and removes rows', () => {
		let rows = prepare( series, [ { field_a: '1' } ], startValue );
		rows = insertRow( rows, blankRow( series, startValue ) );
		assert.equal( rows.length, 2 );
		assert.notEqual( rows[ 0 ][ ROW_ID ], rows[ 1 ][ ROW_ID ] );
		const copy = copyRow( rows[ 0 ] );
		assert.notEqual( copy[ ROW_ID ], rows[ 0 ][ ROW_ID ] );
		assert.equal( copy.field_a, '1' );
		rows = insertRow( rows, copy, 1 );
		rows = setCell( rows, 1, 'field_a', 'copy' );
		rows = moveRow( rows, 1, -1 );
		assert.deepEqual(
			rows.map( ( r ) => r.field_a ),
			[ 'copy', '1', '' ]
		);
		assert.equal( moveRow( rows, 0, -1 ), rows );
		rows = removeRow( rows, 0 );
		assert.deepEqual(
			rows.map( ( r ) => r.field_a ),
			[ '1', '' ]
		);
	} );

	it( 'enforces minimum and maximum rows', () => {
		assert.equal( canAdd( series, 2 ), true );
		assert.equal( canAdd( series, 3 ), false );
		assert.equal( canAdd( { max: '' }, 99 ), true );
		assert.equal( canRemove( series, 1 ), false );
		assert.equal( canRemove( series, 2 ), true );
	} );

	it( 'summarises a row by its collapsed-title sub-field', () => {
		assert.equal(
			rowSummary( series, { field_a: 'A', field_b: '<b>Bee</b>' } ),
			'Bee'
		);
		assert.equal(
			rowSummary( { sub_fields: series.sub_fields }, { field_a: 'A' } ),
			'A'
		);
		assert.equal( rowSummary( series, {} ), '' );
	} );

	it( 'shows dates and times in the display format', () => {
		const title = ( type, format, value ) =>
			rowSummary(
				{ sub_fields: [ { key: 'd', type, display_format: format } ] },
				{ d: value }
			);
		assert.equal(
			title( 'date_picker', 'd M Y', '20270417' ),
			'17 Apr 2027'
		);
		assert.equal( title( 'date_picker', '', '20270417' ), '17/04/2027' );
		assert.equal(
			title( 'date_time_picker', 'd M Y H:i', '2027-04-17 18:30:00' ),
			'17 Apr 2027 18:30'
		);
		assert.equal( title( 'time_picker', 'H:i', '18:30:00' ), '18:30' );
		assert.equal( title( 'date_picker', 'd M Y', 'soon' ), 'soon' );
		assert.equal( title( 'text', '', '20270417' ), '20270417' );
	} );

	it( 'pages long Series', () => {
		assert.deepEqual( pageBounds( 45, 1, 20 ), {
			pages: 3,
			page: 1,
			start: 20,
			end: 40,
		} );
		assert.equal( pageBounds( 45, 9, 20 ).page, 2 );
		assert.equal( pageBounds( 0, 0, 20 ).pages, 1 );
	} );

	it( 'compares and sends rows without ids', () => {
		const a = startValue( series, [ { field_a: 'x' } ] );
		const b = startValue( series, [ { field_a: 'x' } ] );
		assert.equal( sameValue( a, b ), true );
		const edited = setCell( b, 0, 'field_a', 'y' );
		assert.equal( sameValue( a, edited ), false );
		const out = dirtyValues(
			[ series ],
			{ field_s: a },
			{ field_s: edited }
		);
		assert.equal( out.field_s[ 0 ].field_a, 'y' );
		assert.equal( ROW_ID in out.field_s[ 0 ], false );
	} );
} );
