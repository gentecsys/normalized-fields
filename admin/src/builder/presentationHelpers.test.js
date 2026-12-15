/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
	DEFAULTS,
	presentationOf,
	toggleHidden,
} from './presentationHelpers.js';

describe( 'presentationOf', () => {
	it( 'fills defaults for a new collection', () => {
		assert.deepEqual( presentationOf( {} ), DEFAULTS );
	} );
	it( 'keeps valid values and drops unknown ones', () => {
		const p = presentationOf( {
			position: 'side',
			style: 'seamless',
			label_placement: 'sideways',
			menu_order: '3',
			hide_on_screen: [ 'tags', 'nope', 'the_content' ],
		} );
		assert.equal( p.position, 'side' );
		assert.equal( p.style, 'seamless' );
		assert.equal( p.label_placement, 'top' );
		assert.equal( p.menu_order, 3 );
		assert.deepEqual( p.hide_on_screen, [ 'the_content', 'tags' ] );
	} );
} );

describe( 'toggleHidden', () => {
	it( 'adds and removes in a stable order', () => {
		let list = toggleHidden( [], 'tags', true );
		list = toggleHidden( list, 'permalink', true );
		assert.deepEqual( list, [ 'permalink', 'tags' ] );
		assert.deepEqual( toggleHidden( list, 'tags', false ), [
			'permalink',
		] );
	} );
} );
