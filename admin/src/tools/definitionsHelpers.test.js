/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './definitionsHelpers.js';

test( 'lists bundle items with labels', () => {
	const items = h.bundleItems( {
		post_types: [ { key: 'car', plural: 'Cars' } ],
		options_pages: [ { slug: 'site', title: 'Site' } ],
	} );
	assert.deepEqual( items, [
		{ id: 'post_types:car', kind: 'post_types', key: 'car', label: 'Cars' },
		{
			id: 'options_pages:site',
			kind: 'options_pages',
			key: 'site',
			label: 'Site',
		},
	] );
	assert.deepEqual( h.bundleItems( null ), [] );
} );

test( 'builds a selection by kind', () => {
	assert.deepEqual(
		h.selectionFrom( [
			'post_types:car',
			'post_types:bike',
			'taxonomies:type',
		] ),
		{ post_types: [ 'car', 'bike' ], taxonomies: [ 'type' ] }
	);
	assert.deepEqual( h.selectionFrom( [] ), {} );
} );

test( 'keeps only items with a pick; new_key carries the key', () => {
	assert.deepEqual(
		h.choicesFrom( {
			'post_types:car': { action: 'replace' },
			'post_types:bike': { action: 'new_key', key: 'bike2' },
			'taxonomies:t': {},
		} ),
		{
			'post_types:car': { action: 'replace' },
			'post_types:bike': { action: 'new_key', key: 'bike2' },
		}
	);
} );

test( 'allows an import only with something to write and new keys filled in', () => {
	const rows = [
		{ kind: 'post_types', key: 'car', status: 'changed' },
		{ kind: 'post_types', key: 'bike', status: 'new' },
	];
	assert.equal( h.canApply( rows, {} ), true );
	assert.equal( h.canApply( [ rows[ 0 ] ], {} ), false );
	assert.equal(
		h.canApply( rows, { 'post_types:car': { action: 'new_key' } } ),
		false
	);
	assert.equal(
		h.canApply( [ rows[ 0 ] ], {
			'post_types:car': { action: 'new_key', key: 'car2' },
		} ),
		true
	);
	assert.equal( h.statusLabel( 'new' ), 'New' );
} );

test( 'labels the statuses the server sends', () => {
	for ( const status of [ 'confirmed', 'missing', 'unknown' ] ) {
		assert.notEqual( h.codeStatusLabel( status ), status );
	}
	assert.equal( h.sourceLabel( 'cptui' ), 'CPT UI' );
} );
