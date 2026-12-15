/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	DISMISS_AFTER,
	MAX_TOASTS,
	dismissDelay,
	makeToast,
	normalizeKind,
	reducer,
} from './toastHelpers.js';

test( 'unknown kinds become info', () => {
	assert.equal( normalizeKind( 'nope' ), 'info' );
	assert.equal( normalizeKind( 'error' ), 'error' );
} );

test( 'errors stay until closed, others dismiss after about 4 s', () => {
	assert.equal( dismissDelay( 'error' ), 0 );
	assert.equal( dismissDelay( 'success' ), DISMISS_AFTER );
	assert.equal( DISMISS_AFTER, 4000 );
} );

test( 'add appends and remove drops by id', () => {
	let state = reducer( undefined, {} );
	state = reducer( state, {
		type: 'ADD',
		toast: makeToast( 1, 'success', 'a' ),
	} );
	state = reducer( state, {
		type: 'ADD',
		toast: makeToast( 2, 'error', 'b' ),
	} );
	assert.deepEqual(
		state.map( ( t ) => t.id ),
		[ 1, 2 ]
	);
	state = reducer( state, { type: 'REMOVE', id: 1 } );
	assert.deepEqual(
		state.map( ( t ) => t.id ),
		[ 2 ]
	);
} );

test( 'the stack keeps only the newest toasts', () => {
	let state = [];
	for ( let i = 1; i <= MAX_TOASTS + 2; i++ ) {
		state = reducer( state, {
			type: 'ADD',
			toast: makeToast( i, 'info', 'x' ),
		} );
	}
	assert.equal( state.length, MAX_TOASTS );
	assert.equal( state[ 0 ].id, 3 );
} );
