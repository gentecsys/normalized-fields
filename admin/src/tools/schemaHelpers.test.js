/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './schemaHelpers.js';

test( 'badges for plan actions', () => {
	assert.equal( h.actionBadge( 'refused' )[ 0 ], 'warning' );
	assert.equal( h.actionBadge( 'created' )[ 0 ], 'success' );
	assert.deepEqual( h.actionBadge( 'odd' ), [ 'neutral', 'odd' ] );
} );

test( 'chosen keys and whether an import may start', () => {
	const collections = [ { key: 'a' }, { key: 'b' } ];
	assert.deepEqual( h.chosenKeys( collections, { b: true } ), [ 'a' ] );
	assert.deepEqual( h.chosenKeys( undefined, {} ), [] );
	assert.equal( h.canImport( { errors: [] }, [ 'a' ] ), true );
	assert.equal( h.canImport( { errors: [] }, [] ), false );
	assert.equal(
		h.canImport( { errors: [ { message: 'x' } ] }, [ 'a' ] ),
		false
	);
	assert.equal( h.canImport( null, [ 'a' ] ), false );
} );

test( 'data moves, plan rows and problem text', () => {
	assert.equal( h.movesData( { diff: { totals: { moves: 2 } } } ), true );
	assert.equal( h.movesData( {} ), false );
	assert.equal( h.planFor( [ { key: 'a', action: 'x' } ], 'a' ).action, 'x' );
	assert.equal( h.planFor( null, 'a' ), undefined );
	assert.equal( h.problemText( { path: 'p', message: 'm' } ), 'p: m' );
	assert.equal( h.problemText( { path: '', message: 'm' } ), 'm' );
} );
