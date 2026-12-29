/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	attachmentChanges,
	formFromTaxonomy,
	keyFromLabel,
	labelOverrides,
	listItems,
	payloadFromForm,
	runtimeState,
	toggleType,
	validateForm,
} from './taxonomyHelpers.js';

test( 'keyFromLabel makes a key of at most 32 characters', () => {
	assert.equal( keyFromLabel( 'Événement Type' ), 'evenement_type' );
	assert.equal( keyFromLabel( 'a'.repeat( 40 ) ).length, 32 );
	assert.equal( keyFromLabel( '  !! ' ), '' );
} );

test( 'validateForm checks key, singular label and post types', () => {
	assert.deepEqual(
		validateForm( {
			key: 'genre',
			singular: 'Genre',
			object_types: [ 'post' ],
		} ),
		{}
	);
	assert.equal(
		validateForm( { key: 'Bad Key', singular: 'x', object_types: [ 'a' ] } )
			.key,
		'format'
	);
	assert.equal(
		validateForm( {
			key: 'a'.repeat( 33 ),
			singular: 'x',
			object_types: [ 'a' ],
		} ).key,
		'length'
	);
	const errors = validateForm( {
		key: 'genre',
		singular: ' ',
		object_types: [],
	} );
	assert.equal( errors.singular, 'required' );
	assert.equal( errors.object_types, 'required' );
} );

test( 'labelOverrides keeps only text that differs from the generated text', () => {
	const out = labelOverrides(
		{
			all_items: 'All Genres',
			edit_item: 'Change genre',
			bogus: 'x',
			menu_name: '',
		},
		'Genre',
		'Genres'
	);
	assert.deepEqual( out, { edit_item: 'Change genre' } );
} );

test( 'payloadFromForm sends label overrides only', () => {
	const form = formFromTaxonomy( {
		key: 'genre',
		singular: 'Genre',
		plural: 'Genres',
		labels: { name: 'Genres', view_item: 'See' },
	} );
	assert.deepEqual( payloadFromForm( form ).labels, { view_item: 'See' } );
} );

test( 'formFromTaxonomy has defaults for a new taxonomy', () => {
	const form = formFromTaxonomy();
	assert.deepEqual( form.object_types, [ 'post' ] );
	assert.equal( form.meta_box, 'default' );
	assert.equal( form.show_in_rest, true );
	assert.equal( form.hierarchical, false );
} );

test( 'listItems puts stored taxonomies before code ones', () => {
	const items = listItems( {
		taxonomies: [
			{ key: 'a', active: false, terms: 3, registered: false },
		],
		code: [ { key: 'b', source: 'code' } ],
	} );
	assert.equal( items[ 0 ].status, 'inactive' );
	assert.equal( items[ 0 ].total, 3 );
	assert.equal( items[ 1 ].status, 'active' );
	assert.equal( runtimeState( items[ 0 ] ), 'none' );
	assert.equal( runtimeState( { registered: true } ), 'nfields' );
	assert.equal( runtimeState( items[ 1 ] ), 'code-only' );
} );

test( 'toggleType adds and removes once', () => {
	assert.deepEqual( toggleType( [ 'post' ], 'page', true ), [
		'post',
		'page',
	] );
	assert.deepEqual( toggleType( [ 'post', 'page' ], 'page', false ), [
		'post',
	] );
	assert.deepEqual( toggleType( [ 'post' ], 'post', true ), [ 'post' ] );
} );

test( 'attachmentChanges lists only taxonomies whose attachment changes', () => {
	const taxonomies = [
		{ key: 'genre', object_types: [ 'post', 'event' ] },
		{ key: 'topic', object_types: [ 'post' ] },
		{ key: 'tag2', object_types: [ 'event' ] },
	];
	assert.deepEqual(
		attachmentChanges( taxonomies, 'event', [ 'genre', 'topic' ] ),
		[
			{ key: 'topic', object_types: [ 'post', 'event' ] },
			{ key: 'tag2', object_types: [] },
		]
	);
	assert.deepEqual(
		attachmentChanges( taxonomies, 'event', [ 'genre', 'tag2' ] ),
		[]
	);
} );
