/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { applyFill, fillTextOk, MAX_FILL_TEXT } from './fillHelpers.js';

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
