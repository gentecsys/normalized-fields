/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './toolsHelpers.js';

test( 'tools helpers', () => {
	assert.equal(
		h.jobView( { status: 'running', state: { posts: 3 } } ).phase,
		'running'
	);
	assert.equal(
		h.jobView( { status: 'running', state: {} }, 10 ).phase,
		'stalled'
	);
	assert.equal(
		h.jobView( { status: 'done', state: { posts: 9 } } ).phase,
		'done'
	);
	// An error with status done is a failure.
	assert.equal(
		h.jobView( { status: 'done', error: 'acf_unavailable', state: {} } )
			.phase,
		'failed'
	);
	assert.equal(
		h.jobView( { status: 'failed', state: {} } ).phase,
		'failed'
	);
	assert.equal( h.jobView( null ).posts, 0 );
	assert.deepEqual(
		h.jobView( { status: 'done', state: { list: 'x' } } ).list,
		[]
	);

	assert.equal( h.isActive( 'running' ), true );
	assert.equal( h.isActive( 'stalled' ), true );
	assert.equal( h.isActive( 'done' ), false );
	assert.equal( h.isActive( 'failed' ), false );

	assert.equal( h.errorText( 'no_post_type' ), 'No post type was given.' );
	assert.equal( h.errorText( 'odd' ), 'It failed.' );
	assert.equal( h.shouldGiveUp( 1, 0 ), false );
	assert.equal( h.shouldGiveUp( 3, 0 ), true );
	assert.equal( h.shouldGiveUp( 1, 404 ), true );
	assert.equal( h.shouldGiveUp( 1, 503 ), false );
	assert.equal( h.mismatchPaths( { paths: [ 'a', 'b' ] } ), 'a, b' );
	assert.equal( h.mismatchPaths( {} ), '' );
	assert.equal( h.listIsCut( 250, 100 ), true );
	assert.equal( h.listIsCut( 3, 3 ), false );

	assert.equal( h.collectionBadge( { status: 'skipped' } ).tone, 'warning' );
	assert.equal(
		h.collectionBadge( { status: 'portable', unknown: [ 'x' ] } ).label,
		'Unknown field types'
	);
	assert.equal(
		h.collectionBadge( { status: 'portable', unknown: [] } ).tone,
		'success'
	);
} );
