/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	applyFill,
	fillBody,
	fillSourceOk,
	fillTextOk,
	pickedPdf,
	MAX_FILL_TEXT,
} from './fillHelpers.js';

const fields = [
	{ key: 'field_a', name: 'title', type: 'text' },
	{ key: 'field_b', name: 'price', type: 'number' },
	{ key: 'field_c', name: 'flag', type: 'true_false' },
];

test( 'text limits', () => {
	assert.equal( fillTextOk( '  ' ), false );
	assert.equal( fillTextOk( 'a' ), true );
	assert.equal( fillTextOk( 'a'.repeat( MAX_FILL_TEXT + 1 ) ), false );
} );

test( 'returned values replace only the fields named and are reported as filled', () => {
	const result = applyFill(
		fields,
		{ field_a: 'old', field_b: '', field_c: 0 },
		{ values: { field_a: 'New', field_c: 1 }, dropped: [ 'price' ] }
	);
	assert.equal( result.values.field_a, 'New' );
	assert.equal( result.values.field_b, '' );
	assert.deepEqual( result.filled, [ 'field_a', 'field_c' ] );
	assert.deepEqual( result.dropped, [ 'price' ] );
} );

test( 'unknown keys are ignored and an empty or odd response changes nothing', () => {
	const current = { field_a: 'keep' };
	const result = applyFill( fields, current, {
		values: { field_zzz: 'x' },
	} );
	assert.deepEqual( result.values, current );
	assert.deepEqual( result.filled, [] );
	assert.deepEqual( applyFill( fields, current, null ).filled, [] );
	assert.deepEqual( applyFill( fields, current, { values: [] } ).filled, [] );
} );

test( 'a chosen PDF or text is a source; the PDF wins in the body', () => {
	assert.equal( fillSourceOk( '', null ), false );
	assert.equal( fillSourceOk( '', 12 ), true );
	assert.equal( fillSourceOk( ' hi ', null ), true );
	assert.deepEqual( fillBody( 'text', 12 ), { attachment_id: 12 } );
	assert.deepEqual( fillBody( ' text ', null ), { text: 'text' } );
} );

test( 'only a PDF with an id is picked', () => {
	assert.deepEqual(
		pickedPdf( { id: 5, mime: 'application/pdf', filename: 'a.pdf' } ),
		{ id: 5, name: 'a.pdf' }
	);
	assert.deepEqual(
		pickedPdf( { id: 6, mime: 'application/pdf', title: 'Sheet' } ),
		{ id: 6, name: 'Sheet' }
	);
	assert.equal( pickedPdf( { id: 7, mime: 'image/png' } ), null );
	assert.equal( pickedPdf( { id: 0, mime: 'application/pdf' } ), null );
	assert.equal( pickedPdf( null ), null );
} );
