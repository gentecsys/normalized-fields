/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	choicesToText,
	hasTypeSettings,
	isMultiple,
	returnFormats,
	slugToken,
	toList,
	tokensToSlugs,
	repeatedChoices,
	settingsForType,
	textToChoices,
	validateSettings,
} from './fieldSettings.js';

describe( 'field settings', () => {
	it( 'choices parse value, value : label and skip blank lines', () => {
		assert.deepEqual(
			textToChoices( 'red : Red\n\nblue\r\n green : Green : x ' ),
			{
				red: 'Red',
				blue: 'blue',
				green: 'Green : x',
			}
		);
		assert.deepEqual( textToChoices( '' ), {} );
		assert.deepEqual( textToChoices( ' : no value' ), {} );
	} );

	it( 'choices round-trip through text', () => {
		const choices = { a: 'A', b: 'b', 1: 'One' };
		assert.deepEqual( textToChoices( choicesToText( choices ) ), choices );
		assert.equal( choicesToText( null ), '' );
	} );

	it( 'repeated choice values are found', () => {
		assert.deepEqual( repeatedChoices( 'a\nb : B\na : Again' ), [ 'a' ] );
		assert.deepEqual( repeatedChoices( 'a\nb' ), [] );
	} );

	it( 'type settings exist for the types with controls only', () => {
		[ 'text', 'number', 'select', 'true_false', 'radio' ].forEach( ( t ) =>
			assert.equal( hasTypeSettings( t ), true )
		);
		[ 'group', 'repeater', 'link' ].forEach( ( t ) =>
			assert.equal( hasTypeSettings( t ), false )
		);
	} );

	it( 'multiple values for checkbox and multi select', () => {
		assert.equal( isMultiple( { type: 'checkbox' } ), true );
		assert.equal( isMultiple( { type: 'select', multiple: 1 } ), true );
		assert.equal( isMultiple( { type: 'select', multiple: 0 } ), false );
		assert.equal( isMultiple( { type: 'radio', multiple: 1 } ), false );
	} );

	it( 'changing type adds choices and clears multiple', () => {
		assert.deepEqual( settingsForType( { type: 'text' }, 'select' ), {
			choices: {},
		} );
		assert.deepEqual(
			settingsForType(
				{ type: 'select', multiple: 1, choices: { a: 'A' } },
				'radio'
			),
			{ multiple: 0 }
		);
		assert.deepEqual( settingsForType( { type: 'text' }, 'number' ), {} );
	} );

	it( 'validation: min above max and choice types without choices', () => {
		assert.deepEqual(
			validateSettings( { type: 'number', min: '5', max: '2' } ),
			[ 'min_max' ]
		);
		assert.deepEqual(
			validateSettings( { type: 'number', min: '', max: 2 } ),
			[]
		);
		assert.deepEqual( validateSettings( { type: 'select', choices: {} } ), [
			'choices_empty',
		] );
		assert.deepEqual(
			validateSettings( { type: 'radio', choices: { a: 'A' } } ),
			[]
		);
		assert.deepEqual( validateSettings( { type: 'text' } ), [] );
	} );

	it( 'relation and media types have settings and the right multiplicity', () => {
		[ 'post_object', 'taxonomy', 'user', 'image', 'gallery' ].forEach(
			( type ) => assert.equal( hasTypeSettings( type ), true )
		);
		assert.equal( isMultiple( { type: 'relationship' } ), true );
		assert.equal( isMultiple( { type: 'post_object' } ), false );
		assert.equal( isMultiple( { type: 'user', multiple: 1 } ), true );
		assert.equal(
			isMultiple( { type: 'taxonomy', field_type: 'multi_select' } ),
			true
		);
		assert.equal(
			isMultiple( { type: 'taxonomy', field_type: 'select' } ),
			false
		);
	} );

	it( 'toList keeps non-empty strings only', () => {
		assert.deepEqual( toList( [ 'post', '', 3, 'page' ] ), [
			'post',
			'page',
		] );
		assert.deepEqual( toList( 'post' ), [ 'post' ] );
		assert.deepEqual( toList( '' ), [] );
		assert.deepEqual( toList( undefined ), [] );
	} );

	it( 'return formats per type; a type change replaces an unsupported one', () => {
		assert.deepEqual( returnFormats( 'page_link' ), [ 'permalink', 'id' ] );
		assert.deepEqual( returnFormats( 'text' ), [] );
		assert.equal(
			settingsForType( { return_format: 'url' }, 'post_object' )
				.return_format,
			'object'
		);
		assert.equal(
			'return_format' in
				settingsForType( { return_format: 'id' }, 'post_object' ),
			false
		);
		assert.deepEqual( settingsForType( {}, 'taxonomy' ), {
			taxonomy: 'category',
			field_type: 'checkbox',
			return_format: 'id',
		} );
		assert.equal(
			settingsForType( { multiple: 1 }, 'user' ).multiple,
			undefined
		);
		assert.equal( settingsForType( { multiple: 1 }, 'text' ).multiple, 0 );
	} );

	it( 'validates relation and media settings', () => {
		assert.deepEqual(
			validateSettings( { type: 'relationship', min: '5', max: '2' } ),
			[ 'min_max' ]
		);
		assert.deepEqual(
			validateSettings( { type: 'gallery', min: '1', max: '' } ),
			[]
		);
		assert.deepEqual(
			validateSettings( { type: 'image', min_size: '3', max_size: '1' } ),
			[ 'size_min_max' ]
		);
		assert.deepEqual(
			validateSettings( { type: 'taxonomy', taxonomy: '' } ),
			[ 'taxonomy_empty' ]
		);
		assert.deepEqual(
			validateSettings( { type: 'taxonomy', taxonomy: 'category' } ),
			[]
		);
	} );

	it( 'post type tokens keep unknown stored slugs and ignore unknown typed text', () => {
		const choices = [
			{ value: 'post', label: 'Post' },
			{ value: 'item_a', label: 'Item' },
			{ value: 'item_b', label: 'Item' },
		];
		assert.equal( slugToken( choices, 'item_b' ), 'Item (item_b)' );
		assert.equal( slugToken( choices, 'gone' ), 'gone' );
		assert.deepEqual(
			tokensToSlugs(
				choices,
				[ 'gone', 'post' ],
				[ 'gone', 'Item (item_b)' ]
			),
			[ 'gone', 'item_b' ]
		);
		assert.deepEqual(
			tokensToSlugs(
				choices,
				[],
				[ 'Post (post)', 'typo', 'Post (post)' ]
			),
			[ 'post' ]
		);
	} );
} );
