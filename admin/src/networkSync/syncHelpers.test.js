/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './syncHelpers.js';

test( 'selectionFrom groups ids by kind and leaves empty kinds out', () => {
	assert.deepEqual(
		h.selectionFrom(
			new Set( [ 'post_types:car', 'post_types:bus', 'taxonomies:make' ] )
		),
		{ post_types: [ 'car', 'bus' ], taxonomies: [ 'make' ] }
	);
	assert.deepEqual( h.selectionFrom( new Set() ), {} );
	assert.deepEqual( h.selectionFrom( [ 'nocolon' ] ), {} );
} );

test( 'itemsOfKind filters', () => {
	const items = [
		{ kind: 'post_types', key: 'a' },
		{ kind: 'taxonomies', key: 'b' },
	];
	assert.equal( h.itemsOfKind( items, 'taxonomies' ).length, 1 );
	assert.deepEqual( h.itemsOfKind( undefined, 'taxonomies' ), [] );
} );

test( 'canSend needs items and sites', () => {
	assert.equal( h.canSend( new Set(), [ 2 ] ), false );
	assert.equal( h.canSend( new Set( [ 'a:b' ] ), [] ), false );
	assert.equal( h.canSend( new Set( [ 'a:b' ] ), [ 2 ] ), true );
} );

test( 'describeReport: preview counts statuses and flags invalid items', () => {
	const ok = h.describeReport( {
		status: 'dry_run',
		result: {
			valid: true,
			items: [
				{ status: 'new' },
				{ status: 'new' },
				{ status: 'changed' },
			],
		},
	} );
	assert.equal( ok.tone, 'success' );
	assert.deepEqual( ok.details, [ 'new: 2', 'changed: 1' ] );
	const bad = h.describeReport( {
		status: 'dry_run',
		result: {
			valid: false,
			items: [
				{
					kind: 'post_types',
					key: 'car',
					status: 'invalid',
					errors: [ 'Taken' ],
				},
			],
		},
	} );
	assert.equal( bad.tone, 'error' );
	assert.ok( bad.details.includes( 'post_types:car: Taken' ) );
} );

test( 'describeReport: pushed, skipped and failed sites', () => {
	const pushed = h.describeReport( {
		status: 'ok',
		result: { saved: [ 'a' ], skipped: [ 'b', 'c' ], errors: {} },
	} );
	assert.equal( pushed.tone, 'success' );
	assert.equal( pushed.details.length, 2 );
	const skipped = h.describeReport( {
		status: 'skipped',
		message: 'Update the database first.',
	} );
	assert.equal( skipped.tone, 'warning' );
	assert.deepEqual( skipped.details, [ 'Update the database first.' ] );
	const failed = h.describeReport( {
		status: 'failed',
		result: { errors: { 'post_types:car': [ 'Bad key' ] } },
	} );
	assert.equal( failed.tone, 'error' );
	assert.deepEqual( failed.details, [ 'post_types:car: Bad key' ] );
} );

test( 'summarize counts sites that can take the items', () => {
	const reports = [
		{ status: 'ok' },
		{ status: 'failed' },
		{ status: 'skipped' },
	];
	assert.equal( h.summarize( reports, false ), 'Pushed to 1 of 3 sites.' );
	assert.equal(
		h.summarize(
			[ { status: 'dry_run', result: { valid: false } } ],
			true
		),
		'Preview: 0 of 1 sites can take the items.'
	);
} );
