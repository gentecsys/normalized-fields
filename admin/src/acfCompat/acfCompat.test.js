/* eslint-disable no-console -- the test silences the expected error log. */
/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { createAcfCompat, installAcfCompat } from './acfCompat.js';

const FIELDS = [
	{ key: 'field_a', name: 'intro', label: 'Intro', type: 'text' },
	{ key: 'field_b', name: 'body', label: 'Body', type: 'wysiwyg' },
];

describe( 'acf compat object', () => {
	it( 'lists fields with their values', () => {
		const { acf, controller } = createAcfCompat();
		controller.set( FIELDS, { field_a: 'Hi', field_b: '<p>x</p>' } );
		const all = acf.getFields();
		assert.deepEqual(
			all.map( ( f ) => [ f.get( 'name' ), f.val() ] ),
			[
				[ 'intro', 'Hi' ],
				[ 'body', '<p>x</p>' ],
			]
		);
		assert.equal( acf.getFields( { type: 'wysiwyg' } ).length, 1 );
		assert.equal( acf.getField( 'intro' ).get( 'key' ), 'field_a' );
		assert.equal( acf.getField( 'nope' ), false );
	} );

	it( 'fires append once and change only for changed values', () => {
		const { acf, controller } = createAcfCompat();
		const log = [];
		acf.addAction( 'append', ( f ) => log.push( 'append:' + f.key ) );
		acf.addAction( 'change', ( f ) => log.push( 'change:' + f.key ) );
		controller.set( FIELDS, { field_a: 'a', field_b: 'b' } );
		controller.set( FIELDS, { field_a: 'a', field_b: 'c' } );
		assert.deepEqual( log, [
			'append:field_a',
			'append:field_b',
			'change:field_b',
		] );
	} );

	it( 'applies filters in priority order and removes actions', () => {
		const { acf, controller } = createAcfCompat();
		acf.addFilter( 'f', ( v ) => v + 'b', 20 );
		acf.addFilter( 'f', ( v ) => v + 'a', 10 );
		assert.equal( acf.applyFilters( 'f', '' ), 'ab' );
		let n = 0;
		const cb = () => n++;
		acf.addAction( 'remove', cb );
		controller.set( FIELDS, {} );
		controller.clear();
		assert.equal( n, 2 );
		acf.removeAction( 'remove', cb );
		controller.set( FIELDS, {} );
		controller.clear();
		assert.equal( n, 2 );
	} );

	it( 'keeps going when a handler throws, and fires ready once', () => {
		const { acf, controller } = createAcfCompat();
		const log = [];
		const err = console.error;
		console.error = () => {};
		acf.addAction( 'append', () => {
			throw new Error( 'x' );
		} );
		acf.addAction( 'append', ( f ) => log.push( f.key ) );
		acf.addAction( 'ready', () => log.push( 'ready' ) );
		controller.set( FIELDS, {} );
		controller.set( FIELDS, {} );
		console.error = err;
		assert.deepEqual( log, [ 'field_a', 'field_b', 'ready' ] );
	} );

	it( 'compares array values by content and reports dropped fields', () => {
		const { acf, controller } = createAcfCompat();
		const log = [];
		acf.addAction( 'change', ( f ) => log.push( 'change:' + f.key ) );
		acf.addAction( 'remove', ( f ) => log.push( 'remove:' + f.key ) );
		controller.set( FIELDS, { field_a: [ { x: 1 } ] } );
		controller.set( FIELDS, { field_a: [ { x: 1 } ] } );
		controller.set( FIELDS.slice( 0, 1 ), { field_a: [ { x: 2 } ] } );
		assert.deepEqual( log, [ 'remove:field_b', 'change:field_a' ] );
	} );

	it( "keeps each form's fields apart", () => {
		const { acf, controller } = createAcfCompat();
		const log = [];
		acf.addAction( 'append', ( f ) => log.push( 'append:' + f.key ) );
		acf.addAction( 'remove', ( f ) =>
			log.push( 'remove:' + f.key + '=' + f.val() )
		);
		controller.set( FIELDS.slice( 0, 1 ), { field_a: 'one' }, 'item:1' );
		controller.set( FIELDS.slice( 1 ), { field_b: 'two' }, 'item:2' );
		controller.set( FIELDS.slice( 0, 1 ), { field_a: 'one' }, 'item:1' );
		assert.equal( acf.getFields().length, 2 );
		assert.equal( acf.getField( 'body' ).val(), 'two' );
		controller.clear( 'item:1' );
		assert.deepEqual( log, [
			'append:field_a',
			'append:field_b',
			'remove:field_a=one',
		] );
		assert.deepEqual(
			acf.getFields().map( ( f ) => f.key ),
			[ 'field_b' ]
		);
	} );

	it( 'does not replace the real ACF object', () => {
		const real = { fake: true };
		const win = { acf: real };
		assert.equal( installAcfCompat( win ), null );
		assert.equal( win.acf, real );
		const empty = {};
		assert.ok( installAcfCompat( empty ) );
		assert.equal( empty.acf.compat, 'nfields' );
		assert.equal( installAcfCompat( empty ), empty.nfieldsAcfCompat );
	} );
} );
