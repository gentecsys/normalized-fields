/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	choiceOptions,
	dateTimeToInput,
	dateToInput,
	dirtyValues,
	errorFor,
	hasTags,
	hostForm,
	initialValue,
	inputToDate,
	inputToDateTime,
	inputToTime,
	isDisabled,
	isLocked,
	isMultiple,
	isSupported,
	sameValue,
	saveJustFinished,
	timeToInput,
	valuesToSend,
} from './formHelpers.js';

describe( 'field kinds', () => {
	it( 'knows the supported types', () => {
		assert.equal( isSupported( 'text' ), true );
		assert.equal( isSupported( 'repeater' ), true );
		assert.equal( isSupported( 'oembed' ), false );
		assert.equal( isSupported( 'icon_picker' ), false );
	} );
	it( 'detects multi-valued fields', () => {
		assert.equal( isMultiple( { type: 'checkbox' } ), true );
		assert.equal( isMultiple( { type: 'select', multiple: 1 } ), true );
		assert.equal( isMultiple( { type: 'select', multiple: 0 } ), false );
		assert.equal( isMultiple( { type: 'radio' } ), false );
	} );
	it( 'lists choices in order', () => {
		assert.deepEqual(
			choiceOptions( { choices: { a: 'Alpha', 2: 'Two' } } ),
			[
				{ value: '2', label: 'Two' },
				{ value: 'a', label: 'Alpha' },
			]
		);
		assert.deepEqual( choiceOptions( {} ), [] );
	} );
} );

describe( 'initialValue', () => {
	it( 'gives an empty value of the right shape', () => {
		assert.deepEqual( initialValue( { type: 'checkbox' }, null ), [] );
		assert.deepEqual( initialValue( { type: 'checkbox' }, [ 1, 'b' ] ), [
			'1',
			'b',
		] );
		assert.equal( initialValue( { type: 'text' }, null ), '' );
		assert.equal( initialValue( { type: 'text' }, 'hi' ), 'hi' );
	} );
	it( 'normalises true/false to 0 or 1', () => {
		assert.equal( initialValue( { type: 'true_false' }, '1' ), 1 );
		assert.equal( initialValue( { type: 'true_false' }, 1 ), 1 );
		assert.equal( initialValue( { type: 'true_false' }, '' ), 0 );
	} );
} );

describe( 'date conversions', () => {
	it( 'round-trips a date', () => {
		assert.equal( dateToInput( '20261215' ), '2026-12-15' );
		assert.equal( inputToDate( '2026-12-15' ), '20261215' );
		assert.equal( dateToInput( '' ), '' );
		assert.equal( inputToDate( '' ), '' );
	} );
	it( 'round-trips a date-time', () => {
		assert.equal(
			dateTimeToInput( '2026-12-15 08:30:00' ),
			'2026-12-15T08:30'
		);
		assert.equal(
			inputToDateTime( '2026-12-15T08:30' ),
			'2026-12-15 08:30:00'
		);
		assert.equal( inputToDateTime( '' ), '' );
	} );
	it( 'round-trips a time', () => {
		assert.equal( timeToInput( '08:30:00' ), '08:30' );
		assert.equal( inputToTime( '08:30' ), '08:30:00' );
		assert.equal( inputToTime( '' ), '' );
	} );
} );

describe( 'dirty tracking', () => {
	const fields = [
		{ key: 'f_a', type: 'text' },
		{ key: 'f_b', type: 'checkbox' },
		{ key: 'f_c', type: 'oembed' },
	];
	it( 'compares arrays in order and scalars as strings', () => {
		assert.equal( sameValue( [ '1', '2' ], [ 1, 2 ] ), true );
		assert.equal( sameValue( [ '1', '2' ], [ '2', '1' ] ), false );
		assert.equal( sameValue( 5, '5' ), true );
		assert.equal( sameValue( null, '' ), true );
	} );
	it( 'sends only changed supported fields', () => {
		const initial = { f_a: 'x', f_b: [ 'a' ], f_c: [ 1, 2 ] };
		const current = { f_a: 'y', f_b: [ 'a' ], f_c: [] };
		assert.deepEqual( dirtyValues( fields, initial, current ), {
			f_a: 'y',
		} );
	} );
	it( 'sends nothing when nothing changed', () => {
		const v = { f_a: 'x', f_b: [] };
		assert.deepEqual( dirtyValues( fields, v, { ...v } ), {} );
	} );
} );

describe( 'values to send', () => {
	it( 'leaves out filled required fields that did not change', () => {
		const fields = [
			{ key: 'f_a', type: 'text', required: 1 },
			{ key: 'f_n', type: 'number', required: 1 },
			{
				key: 'f_g',
				type: 'group',
				sub_fields: [ { key: 'f_h', type: 'text', required: 1 } ],
			},
			{ key: 'f_c', type: 'text' },
		];
		const v = { f_a: 'x', f_n: 0, f_g: { f_h: 'y' }, f_c: '' };
		assert.deepEqual( valuesToSend( fields, v, { ...v, f_c: 'z' } ), {
			f_c: 'z',
		} );
	} );
	it( 'sends a value PHP code filled in, but nothing of a disabled field', () => {
		const fields = [
			{ key: 'f_a', type: 'text' },
			{ key: 'f_b', type: 'text', disabled: 1, required: 1 },
		];
		assert.deepEqual(
			valuesToSend(
				fields,
				{ f_a: '', f_b: '' },
				{ f_a: 'filled', f_b: 'filled' }
			),
			{ f_a: 'filled' }
		);
	} );
	it( 'locks read-only and disabled fields, not single disabled choices', () => {
		assert.equal( isLocked( { readonly: 1 } ), true );
		assert.equal( isLocked( { readonly: '0' } ), false );
		assert.equal( isLocked( { disabled: true } ), true );
		assert.equal( isDisabled( { disabled: [ 'red' ] } ), false );
		assert.equal( isLocked( {} ), false );
	} );
	it( 'sends Series rows with a required value missing', () => {
		const fields = [
			{
				key: 'f_s',
				type: 'repeater',
				sub_fields: [
					{ key: 'f_r', type: 'text', required: 1 },
					{ key: 'f_x', type: 'oembed', required: 1 },
				],
			},
		];
		const full = { f_s: [ { f_r: 'a' } ] };
		const blank = { f_s: [ { f_r: 'a' }, { f_r: '' } ] };
		assert.deepEqual( valuesToSend( fields, full, full ), {} );
		assert.deepEqual( valuesToSend( fields, blank, blank ), blank );
		assert.deepEqual(
			valuesToSend( fields, { f_s: [] }, { f_s: [] } ),
			{}
		);
	} );

	it( 'sends filled fields, and required ones even when empty', () => {
		const fields = [
			{ key: 'f_a', type: 'text', required: 1 },
			{ key: 'f_b', type: 'text', required: 0 },
			{ key: 'f_c', type: 'text' },
			{ key: 'f_d', type: 'oembed', required: 1 },
			{ key: 'f_e', type: 'link', required: 1 },
			{
				key: 'f_g',
				type: 'group',
				sub_fields: [ { key: 'f_h', type: 'text', required: 1 } ],
			},
		];
		const link = { title: '', url: '', target: '' };
		const initial = {
			f_a: '',
			f_b: '',
			f_c: '',
			f_d: '',
			f_e: link,
			f_g: { f_h: '' },
		};
		assert.deepEqual(
			valuesToSend( fields, initial, { ...initial, f_c: 'x' } ),
			{ f_a: '', f_c: 'x', f_e: '', f_g: { f_h: '' } }
		);
	} );
} );

describe( 'errors and save detection', () => {
	it( 'reads a field message', () => {
		assert.equal( errorFor( { f_a: 'Too short' }, 'f_a' ), 'Too short' );
		assert.equal( errorFor( { f_a: 'Too short' }, 'f_b' ), '' );
		assert.equal( errorFor( undefined, 'f_a' ), '' );
	} );
	it( 'fires once when a post save completes', () => {
		assert.equal(
			saveJustFinished(
				{ saving: true },
				{ saving: false, succeeded: true }
			),
			true
		);
		assert.equal(
			saveJustFinished(
				{ saving: true },
				{ saving: false, succeeded: false }
			),
			false
		);
		assert.equal(
			saveJustFinished(
				{ saving: false },
				{ saving: false, succeeded: true }
			),
			false
		);
	} );
} );

describe( 'hostForm', () => {
	const form = { id: 'edittag' };
	const mount = {
		el: { closest: ( sel ) => ( sel === 'form' ? form : null ) },
	};

	it( 'finds the form enclosing the first mount, not only #post', () => {
		assert.equal( hostForm( [ mount ], false ), form );
	} );

	it( 'is null in the block editor', () => {
		assert.equal( hostForm( [ mount ], true ), null );
	} );

	it( 'is null without a mount or outside a form', () => {
		assert.equal( hostForm( [], false ), null );
		assert.equal( hostForm( undefined, false ), null );
		assert.equal(
			hostForm( [ { el: { closest: () => null } } ], false ),
			null
		);
	} );
} );

describe( 'hasTags', () => {
	it( 'tells markup from plain text', () => {
		assert.equal( hasTags( 'See <a href="#">docs</a>' ), true );
		assert.equal( hasTags( 'Bed & breakfast, 5 < 10' ), false );
		assert.equal( hasTags( undefined ), false );
	} );
} );
