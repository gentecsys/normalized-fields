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
	assert.equal(
		h.movesData( {
			diff: {
				collections: [ { type_changes: [ { moves_data: true } ] } ],
			},
		} ),
		true
	);
	assert.equal( h.movesData( {} ), false );
	assert.equal( h.planFor( [ { key: 'a', action: 'x' } ], 'a' ).action, 'x' );
	assert.equal( h.planFor( null, 'a' ), undefined );
	assert.equal( h.problemText( { path: 'p', message: 'm' } ), 'p: m' );
	assert.equal( h.problemText( { path: '', message: 'm' } ), 'm' );
} );

test( 'reasons in words, and which changes the checkbox can allow', () => {
	assert.match(
		h.reasonText( 'type_change: field_a, field_b' ),
		/field_a, field_b$/
	);
	assert.notEqual( h.reasonText( 'exists' ), 'exists' );
	assert.equal(
		h.reasonText( 'Some server message' ),
		'Some server message'
	);
	const moved = {
		diff: {
			totals: { moves: 1 },
			collections: [ { moved: [ { key: 'f' } ], type_changes: [] } ],
		},
	};
	const retyped = {
		diff: {
			collections: [
				{ type_changes: [ { key: 'f', moves_data: true } ] },
			],
		},
	};
	assert.equal( h.movesData( moved ), false );
	assert.equal( h.movesData( retyped ), true );
	assert.equal( h.movesData( null ), false );
} );

test( 'change summary lists only what differs', () => {
	assert.deepEqual( h.changeSummary( { status: 'unchanged' } ), [] );
	assert.deepEqual(
		h.changeSummary( {
			status: 'changed',
			added: [],
			removed: [],
			changed: [],
			type_changes: [ {} ],
		} ),
		[]
	);
	assert.deepEqual(
		h.changeSummary( {
			status: 'changed',
			added: [ 'a', 'b' ],
			removed: [ 'c' ],
			changed: [ {} ],
			renamed: [],
			group: [ 'title' ],
		} ),
		[
			'2 fields added',
			'1 field not in the file',
			'1 field changed',
			'collection settings changed',
		]
	);
} );

test( 'export keys and download labels', () => {
	const all = [ { key: 'a' }, { key: 'b' }, { key: 'c' } ];
	assert.deepEqual( h.exportKeys( all, {} ), [] );
	assert.deepEqual( h.exportKeys( all, { b: true } ), [ 'a', 'c' ] );
	assert.deepEqual( h.exportKeys( all, { a: true, b: true, c: true } ), [] );
	assert.equal(
		h.downloadLabel( 'collections', all, {} ),
		'Download all collections'
	);
	assert.equal(
		h.downloadLabel( 'collections', all, { a: true, b: true } ),
		'Download 1 collection'
	);
	assert.equal(
		h.downloadLabel( 'content', all, { a: true } ),
		'Download content of 2 collections'
	);
	assert.equal(
		h.downloadLabel( 'content', all, {} ),
		'Download content package'
	);
	assert.equal(
		h.downloadLabel( 'content', all, { a: true, b: true, c: true } ),
		'Choose at least one collection'
	);
} );
