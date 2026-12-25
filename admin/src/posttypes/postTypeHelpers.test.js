/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	keyFromLabel,
	listItems,
	pluralFromSingular,
	runtimeState,
	totalPosts,
} from './postTypeHelpers.js';

test( 'keyFromLabel makes a safe key', () => {
	assert.equal( keyFromLabel( 'Café Event!' ), 'cafe_event' );
	assert.equal( keyFromLabel( '  Staff  member ' ), 'staff_member' );
	assert.equal( keyFromLabel( '' ), '' );
} );

test( 'keyFromLabel keeps at most 20 characters and no trailing underscore', () => {
	const key = keyFromLabel( 'An extraordinarily long label' );
	assert.ok( key.length <= 20 );
	assert.equal( key.endsWith( '_' ), false );
} );

test( 'pluralFromSingular guesses a plural', () => {
	assert.equal( pluralFromSingular( 'Event' ), 'Events' );
	assert.equal( pluralFromSingular( 'Story' ), 'Stories' );
	assert.equal( pluralFromSingular( 'Box' ), 'Boxes' );
	assert.equal( pluralFromSingular( 'Day' ), 'Days' );
	assert.equal( pluralFromSingular( '' ), '' );
} );

test( 'totalPosts adds counts', () => {
	assert.equal( totalPosts( { publish: 2, draft: 1 } ), 3 );
	assert.equal( totalPosts( undefined ), 0 );
} );

test( 'runtimeState reads the state', () => {
	assert.equal( runtimeState( { source: 'code' } ), 'code-only' );
	assert.equal(
		runtimeState( { source: 'nf', runtime: { state: 'nf' } } ),
		'nf'
	);
	assert.equal( runtimeState( { source: 'nf' } ), 'none' );
} );

test( 'listItems lists stored types, then code types', () => {
	const items = listItems( {
		post_types: [ { key: 'a', active: false, counts: { publish: 4 } } ],
		code_types: [ { key: 'b', source: 'code', counts: {} } ],
	} );
	assert.deepEqual(
		items.map( ( i ) => i.key ),
		[ 'a', 'b' ]
	);
	assert.equal( items[ 0 ].status, 'inactive' );
	assert.equal( items[ 0 ].total, 4 );
	assert.equal( items[ 1 ].status, 'active' );
} );
