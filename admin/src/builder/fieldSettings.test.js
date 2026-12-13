/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	choicesToText,
	hasTypeSettings,
	isMultiple,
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

	it( 'type settings exist for text, number, choice and boolean types only', () => {
		[ 'text', 'number', 'select', 'true_false', 'radio' ].forEach( ( t ) =>
			assert.equal( hasTypeSettings( t ), true )
		);
		[ 'image', 'group', 'repeater', 'link' ].forEach( ( t ) =>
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
} );
