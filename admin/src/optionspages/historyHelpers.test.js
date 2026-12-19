/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { summarize, canRestore } from './historyHelpers.js';

test( 'summarize names an empty value', () => {
	assert.equal( summarize( '' ), '(empty)' );
	assert.equal( summarize( null ), '(empty)' );
} );

test( 'summarize shortens long text and encodes arrays', () => {
	assert.equal( summarize( 'a'.repeat( 300 ) ).length, 120 );
	assert.equal( summarize( [ 1, 2 ] ), '[1,2]' );
} );

test( 'canRestore needs an old value', () => {
	assert.equal( canRestore( { fields: [ { old: null } ] } ), false );
	assert.equal( canRestore( { fields: [ { old: 'x' } ] } ), true );
} );
