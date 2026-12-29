/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as helpers from './aiHelpers.js';

test( 'a pending draft stays until cleared', () => {
	helpers.setPendingDraft( { collection: { title: 'x' } } );
	assert.equal( helpers.peekPendingDraft().collection.title, 'x' );
	assert.equal( helpers.peekPendingDraft().collection.title, 'x' );
	helpers.clearPendingDraft();
	assert.equal( helpers.peekPendingDraft(), null );
} );

test( 'a generated collection loses its key and gets array defaults', () => {
	const draft = helpers.toDraft( { key: 'group_a', title: 'T' } );
	assert.equal( draft.key, '' );
	assert.deepEqual( draft.fields, [] );
	assert.deepEqual( draft.location, [] );
	assert.equal( helpers.toDraft( { key: 'group_a' }, true ).key, 'group_a' );
} );

test( 'prompt limits', () => {
	assert.equal( helpers.promptOk( '   ' ), false );
	assert.equal( helpers.promptOk( 'event' ), true );
	assert.equal( helpers.promptOk( 'x'.repeat( 2001 ) ), false );
	assert.equal( helpers.promptOk( 'x'.repeat( 2000 ) ), true );
} );

test( 'errors: off and unavailable are worded by the screen, nfields_ messages pass', () => {
	assert.equal(
		helpers.describeError( { code: 'nfields_ai_off', message: 'a' } )
			.message,
		''
	);
	assert.equal(
		helpers.describeError( {
			code: 'nfields_ai_invalid_output',
			message: 'Bad',
		} ).message,
		'Bad'
	);
	assert.equal(
		helpers.describeError( { code: 'fetch_error', message: 'Bad' } )
			.message,
		''
	);
} );

test( 'change groups skip empty kinds', () => {
	assert.deepEqual(
		helpers.changeGroups( {
			added: [ 'price' ],
			removed: [],
			changed: [ 'a', 'b' ],
		} ),
		[
			{ kind: 'added', paths: [ 'price' ] },
			{ kind: 'changed', paths: [ 'a', 'b' ] },
		]
	);
	assert.deepEqual( helpers.changeGroups( null ), [] );
} );
