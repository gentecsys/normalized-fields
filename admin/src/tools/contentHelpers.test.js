/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './contentHelpers.js';

const dry = {
	dry_run: true,
	written: 4,
	matched: { post: 3, term: 0, user: 1, comment: 0 },
	unmatched: { post: 1, term: 0, user: 0, comment: 0 },
	unresolved_total: 2,
};

test( 'match rows list only types with objects', () => {
	assert.deepEqual(
		h.matchRows( dry ).map( ( r ) => [ r.type, r.matched, r.unmatched ] ),
		[
			[ 'post', 3, 1 ],
			[ 'user', 1, 0 ],
		]
	);
	assert.deepEqual( h.matchRows( null ), [] );
} );

test( 'summary tiles', () => {
	const tiles = h.summaryTiles( dry );
	assert.deepEqual(
		tiles.map( ( t ) => [ t.key, t.value ] ),
		[
			[ 'written', 4 ],
			[ 'post', 3 ],
			[ 'user', 1 ],
			[ 'missing', 1 ],
			[ 'unresolved', 2 ],
		]
	);
	assert.equal( tiles[ 0 ].label, 'Values to write' );
	assert.equal( tiles[ 1 ].label, 'Posts found here' );
	const done = h.summaryTiles( {
		...dry,
		dry_run: false,
		unmatched: {},
		unresolved_total: 0,
	} );
	assert.equal( done[ 0 ].label, 'Values written' );
	assert.deepEqual(
		done.map( ( t ) => t.key ),
		[ 'written', 'post', 'user' ]
	);
	assert.deepEqual( h.summaryTiles( null ), [] );
} );

test( 'summary sentence', () => {
	assert.match( h.summaryText( dry ), /^4 values would be written/ );
	assert.match(
		h.summaryText( { ...dry, written: 1 } ),
		/^1 value would be written/
	);
	assert.match(
		h.summaryText( { ...dry, written: 0 } ),
		/nothing to import/
	);
	assert.equal(
		h.summaryText( { dry_run: false, written: 1 } ),
		'1 value written.'
	);
} );

test( 'import needs a dry run with values to write', () => {
	assert.equal( h.canRunImport( dry ), true );
	assert.equal( h.canRunImport( { dry_run: true, written: 0 } ), false );
	assert.equal( h.canRunImport( { dry_run: false, written: 4 } ), false );
	assert.equal( h.canRunImport( null ), false );
} );

const full = {
	dry_run: true,
	written: 0,
	collections: { created: 2, updated: 1 },
	definitions: { created: 1, replaced: 1 },
};

test( 'definitions changes and tiles', () => {
	assert.equal( h.definitionsChanges( full ), 5 );
	assert.equal( h.definitionsChanges( dry ), 0 );
	assert.deepEqual(
		h.definitionTiles( full ).map( ( t ) => [ t.key, t.value ] ),
		[
			[ 'collections', 3 ],
			[ 'definitions', 2 ],
		]
	);
	assert.deepEqual( h.definitionTiles( dry ), [] );
} );

test( 'a full file with no values can still be imported', () => {
	assert.equal( h.canRunImport( full ), true );
	assert.equal( h.canRunImport( { ...full, dry_run: false } ), false );
	assert.equal(
		h.canRunImport( { dry_run: true, written: 0, collections: {} } ),
		false
	);
	assert.match( h.summaryText( full ), /5 collections and definitions/ );
} );

test( 'summary after a real full-file import without values', () => {
	assert.match(
		h.summaryText( { ...full, dry_run: false } ),
		/5 collections and definitions created or changed/
	);
} );
