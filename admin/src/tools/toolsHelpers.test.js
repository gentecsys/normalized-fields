/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './toolsHelpers.js';

const phase = ( job, unchanged, misses ) =>
	h.jobView( job, unchanged, misses ).phase;

test( 'the phase of a job', () => {
	assert.equal( phase( null ), 'running' );
	assert.equal( phase( { status: 'queued', state: {} }, 4 ), 'running' );
	assert.equal( phase( { status: 'queued', state: {} }, 5 ), 'stalled' );
	assert.equal( phase( { status: 'queued', state: {} }, 9, 5 ), 'lost' );
	assert.equal( phase( { status: 'done', state: {} }, 9, 5 ), 'done' );
	assert.equal( phase( { status: 'failed', state: {} } ), 'failed' );
	// An error with status done is a failure; a step that will be tried again is not.
	assert.equal(
		phase( { status: 'done', error: 'acf_unavailable' } ),
		'failed'
	);
	assert.equal( phase( { status: 'queued', error: 'Timeout' } ), 'running' );
	assert.deepEqual( h.jobView( { state: { list: 'x' } } ).list, [] );
	assert.deepEqual(
		[ 'running', 'stalled', 'lost', 'done', 'failed' ].map( h.isActive ),
		[ true, true, false, false, false ]
	);
} );

test( 'a new status answer', () => {
	const job = { id: 'a', data: null, unchanged: 4, misses: 3 };
	const same = h.advance( job, { state: { posts: 0 } } );
	assert.deepEqual( [ same.unchanged, same.misses ], [ 5, 0 ] );
	assert.equal( h.advance( same, { state: { posts: 50 } } ).unchanged, 0 );
} );

test( 'collections and post types', () => {
	assert.equal( h.collectionStatus( { status: 'skipped' } ), 'skipped' );
	assert.equal(
		h.collectionStatus( { status: 'portable', unknown: [ 'x' ] } ),
		'unknown'
	);
	assert.equal( h.collectionStatus( { status: 'portable' } ), 'ready' );
	assert.deepEqual(
		h.portableTypes( [ { value: 'post' }, { value: 'acf-field-group' } ] ),
		[ { value: 'post' } ]
	);
} );
