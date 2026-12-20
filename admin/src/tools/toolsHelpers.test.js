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
	const at = ( after, kind = 0 ) => ( {
		state: { kind, after, objects: 50 },
	} );
	const first = h.advance(
		{ id: 'a', data: null, unchanged: 0, misses: 3 },
		at( 70 )
	);
	assert.deepEqual( [ first.unchanged, first.misses ], [ 0, 0 ] );
	const same = h.advance( first, at( 70 ) );
	assert.equal( same.unchanged, 1 );
	assert.equal( h.advance( same, at( 90 ) ).unchanged, 0 );
	assert.equal( h.advance( same, at( 70, 1 ) ).unchanged, 0 );
} );

test( 'whether a collection can be ported', () => {
	assert.equal( h.collectionStatus( { status: 'skipped' } ), 'skipped' );
	assert.equal(
		h.collectionStatus( { status: 'portable', unknown: [ 'x' ] } ),
		'unknown'
	);
	assert.equal( h.collectionStatus( { status: 'portable' } ), 'ready' );
} );

test( 'field groups to offer', () => {
	const group = ( key, title, status = 'portable' ) => ( {
		key,
		title,
		status,
	} );
	assert.deepEqual(
		h.groupOptions( [
			group( 'group_a', 'Hours' ),
			group( 'group_b', 'Sections', 'skipped' ),
			group( 'group_c', 'Hero' ),
			group( 'group_d', 'Hours' ),
			group( 'group_e', '' ),
		] ),
		[
			{ value: 'group_a', label: 'Hours (group_a)' },
			{ value: 'group_c', label: 'Hero' },
			{ value: 'group_d', label: 'Hours (group_d)' },
			{ value: 'group_e', label: 'group_e' },
		]
	);
} );

test( 'objects a verify lists', () => {
	assert.deepEqual( h.objectLink( 12 ), {
		kind: 'post',
		id: '12',
		href: 'post.php?action=edit&post=12',
	} );
	assert.equal( h.objectLink( 'term_5' ).href, 'term.php?tag_ID=5' );
	assert.equal( h.objectLink( 'user_3' ).href, 'user-edit.php?user_id=3' );
	assert.equal( h.objectLink( 'comment_7' ).kind, 'comment' );
	assert.deepEqual( h.objectLink( 'options' ), {
		kind: 'option',
		id: 'options',
		href: '',
	} );
} );
