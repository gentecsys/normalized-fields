/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './aiSettingsHelpers.js';

test( 'password, user and email fields are always excluded', () => {
	for ( const type of [ 'password', 'user', 'email' ] ) {
		assert.deepEqual( h.aiProfile( { type } ), {
			blocked: true,
			excluded: true,
		} );
	}
} );

test( 'the flag excludes a field', () => {
	assert.equal(
		h.aiProfile( { type: 'text', nfields_ai_exclude: 1 } ).excluded,
		true
	);
	assert.equal(
		h.aiProfile( { type: 'text', nfields_ai_exclude: '0' } ).excluded,
		false
	);
	assert.equal( h.aiProfile( { type: 'text' } ).excluded, false );
} );

test( 'applyAiExclude sets or clears the key', () => {
	assert.deepEqual( h.applyAiExclude( true ), { nfields_ai_exclude: 1 } );
	assert.deepEqual( h.applyAiExclude( false ), {
		nfields_ai_exclude: undefined,
	} );
} );

test( 'toggleIn keeps each value once', () => {
	assert.deepEqual( h.toggleIn( [ 'a' ], 'b', true ), [ 'a', 'b' ] );
	assert.deepEqual( h.toggleIn( [ 'a', 'b' ], 'b', true ), [ 'a', 'b' ] );
	assert.deepEqual( h.toggleIn( [ 'a', 'b' ], 'a', false ), [ 'b' ] );
} );

test( 'parseNames splits lines and commas', () => {
	assert.deepEqual( h.parseNames( 'a, b\n c\n\na' ), [ 'a', 'b', 'c' ] );
	assert.deepEqual( h.parseNames( '' ), [] );
} );
