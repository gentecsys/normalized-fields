/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	LABEL_FIELDS,
	errorText,
	formFromType,
	generatedLabels,
	keyChanged,
	labelOverrides,
	payloadFromForm,
	toggleRole,
	validateForm,
	keyFromLabel,
	linkPayload,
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
		runtimeState( { source: 'nfields', runtime: { state: 'nfields' } } ),
		'nfields'
	);
	assert.equal( runtimeState( { source: 'nfields' } ), 'none' );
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

test( 'errorText shows the reason for each field, then the message, then the fallback', () => {
	assert.equal(
		errorText(
			{
				message: 'The post type is not valid.',
				data: { errors: { key: 'This key is reserved by WordPress.' } },
			},
			'Fallback.'
		),
		'This key is reserved by WordPress.'
	);
	assert.equal(
		errorText(
			{ data: { errors: { key: 'Too long.', plural: 'Required.' } } },
			'Fallback.'
		),
		'Too long. Required.'
	);
	assert.equal(
		errorText(
			{ message: 'Server said no.', data: { errors: [] } },
			'Fallback.'
		),
		'Server said no.'
	);
	assert.equal( errorText( undefined, 'Fallback.' ), 'Fallback.' );
} );

test( 'generated labels follow the singular and plural labels', () => {
	const labels = generatedLabels( 'Event', 'Events' );
	assert.equal( labels.add_new_item, 'Add new Event' );
	assert.equal( labels.search_items, 'Search Events' );
	assert.equal( labels.not_found_in_trash, 'No Events found in the trash' );
	assert.deepEqual(
		LABEL_FIELDS.map( ( f ) => f.key ).sort(),
		Object.keys( labels ).sort()
	);
} );

test( 'only labels that differ from the generated text are stored', () => {
	const labels = {
		...generatedLabels( 'Event', 'Events' ),
		add_new_item: 'Create an event',
		edit_item: '  ',
		bogus: 'x',
	};
	assert.deepEqual( labelOverrides( labels, 'Event', 'Events' ), {
		add_new_item: 'Create an event',
	} );
	// A text that matches the text generated for the new labels is not an override.
	assert.deepEqual(
		labelOverrides( { name: 'Shows' }, 'Show', 'Shows' ),
		{}
	);
} );

test( 'a form round-trips a definition and sends null for an empty position', () => {
	const form = formFromType( {
		key: 'event',
		singular: 'Event',
		plural: 'Events',
		menu_position: null,
	} );
	assert.equal( form.menu_position, '' );
	assert.equal( form.public, true );
	const body = payloadFromForm( form );
	assert.equal( body.menu_position, null );
	assert.deepEqual( body.labels, {} );
	assert.equal( formFromType( { menu_position: 5 } ).menu_position, '5' );
} );

test( 'validateForm reports the key, label and position problems', () => {
	assert.deepEqual(
		validateForm( formFromType( { key: 'event', singular: 'Event' } ) ),
		{}
	);
	assert.equal(
		validateForm( formFromType( { key: 'Event', singular: 'E' } ) ).key,
		'format'
	);
	assert.equal(
		validateForm( formFromType( { key: 'a'.repeat( 21 ), singular: 'E' } ) )
			.key,
		'length'
	);
	assert.equal(
		validateForm( formFromType( { key: 'event', singular: ' ' } ) )
			.singular,
		'required'
	);
	assert.equal(
		validateForm( {
			...formFromType( { key: 'event', singular: 'E' } ),
			menu_position: 'x',
		} ).menu_position,
		'number'
	);
} );

test( 'a changed key of a stored type is flagged', () => {
	assert.equal( keyChanged( 'event', 'events' ), true );
	assert.equal( keyChanged( 'event', 'event' ), false );
	assert.equal( keyChanged( '', 'event' ), false );
} );

test( 'roles: Administrator is always kept and listed first', () => {
	assert.deepEqual( toggleRole( [], 'editor', true ), [
		'administrator',
		'editor',
	] );
	assert.deepEqual(
		toggleRole( [ 'administrator', 'editor' ], 'administrator', false ),
		[ 'administrator', 'editor' ]
	);
	assert.deepEqual(
		toggleRole( [ 'administrator', 'editor' ], 'editor', false ),
		[ 'administrator' ]
	);
	assert.deepEqual( toggleRole( undefined, 'x', false ), [
		'administrator',
	] );
} );

test( 'form: own capabilities detected from the stored capability type', () => {
	assert.equal(
		formFromType( { capability_type: 'book' } ).capability_own,
		true
	);
	assert.equal(
		formFromType( { capability_type: 'page' } ).capability_own,
		false
	);
	assert.equal( formFromType().capability_own, false );
} );

test( 'linkPayload builds create and attach bodies and ignores incomplete choices', () => {
	assert.equal( linkPayload( null ), null );
	assert.equal( linkPayload( { action: 'none' } ), null );
	assert.equal( linkPayload( { action: 'create', template: '' } ), null );
	assert.equal( linkPayload( { action: 'attach', collection: '' } ), null );
	assert.deepEqual(
		linkPayload( { action: 'create', template: 'details', title: ' ' } ),
		{ action: 'create', template: 'details' }
	);
	assert.deepEqual(
		linkPayload( { action: 'create', template: 'link', title: ' Hi ' } ),
		{ action: 'create', template: 'link', title: 'Hi' }
	);
	assert.deepEqual(
		linkPayload( { action: 'attach', collection: 'group_a' } ),
		{
			action: 'attach',
			collection: 'group_a',
		}
	);
} );
