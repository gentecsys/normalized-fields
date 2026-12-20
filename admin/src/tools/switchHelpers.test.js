/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './switchHelpers.js';

test( 'pending fields are the ones without a known decision', () => {
	assert.equal( h.pendingCount( null ), 0 );
	assert.equal(
		h.pendingCount( {
			fields: [
				{ decision: 'mirror' },
				{ decision: '' },
				{},
				{ decision: 'bogus' },
			],
		} ),
		3
	);
} );

test( 'status follows the blockers and the stage', () => {
	assert.equal( h.switchStatus( { blockers: [ 'undecided' ] } ), 'blocked' );
	assert.equal( h.switchStatus( { blockers: [] } ), 'ready' );
	assert.equal(
		h.switchStatus( { stage: 'standalone', blockers: [] } ),
		'standalone'
	);
} );

test( 'blocked collections come first', () => {
	const sorted = h.sortCollections( [
		{ key: 'a', stage: 'standalone', blockers: [] },
		{ key: 'b', blockers: [] },
		{ key: 'c', blockers: [ 'flexible' ] },
	] );
	assert.deepEqual(
		sorted.map( ( c ) => c.key ),
		[ 'c', 'b', 'a' ]
	);
} );

test( 'a new document replaces the old one only when it has collections', () => {
	const old = { collections: [] };
	assert.equal(
		h.applyReport( old, { collections: [ 1 ] } ).collections.length,
		1
	);
	assert.equal( h.applyReport( old, {} ), old );
} );

test( 'places split into file and line', () => {
	assert.deepEqual( h.splitPlace( 'a/b.php:12' ), {
		file: 'a/b.php',
		line: '12',
	} );
	assert.deepEqual( h.splitPlace( 'a/b.php' ), {
		file: 'a/b.php',
		line: '',
	} );
	assert.deepEqual( h.splitPlace( null ), { file: '', line: '' } );
} );
