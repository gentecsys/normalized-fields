/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { formatDate } from './formatDate.js';

const date = new Date( 2026, 11, 5, 15, 7, 9 );

test( 'formats common date tokens', () => {
	assert.equal( formatDate( 'd/m/Y', date ), '05/12/2026' );
	assert.equal( formatDate( 'F j, Y', date ), 'December 5, 2026' );
	assert.equal( formatDate( 'D, M j', date ), 'Sat, Dec 5' );
} );

test( 'formats times in 12 and 24 hour clocks', () => {
	assert.equal( formatDate( 'g:i a', date ), '3:07 pm' );
	assert.equal( formatDate( 'H:i:s', date ), '15:07:09' );
	assert.equal(
		formatDate( 'h:i A', new Date( 2026, 0, 1, 0, 5 ) ),
		'12:05 AM'
	);
} );

test( 'honours backslash escapes and leaves unknown letters', () => {
	assert.equal( formatDate( '\\Y: Y', date ), 'Y: 2026' );
	assert.equal( formatDate( 'Y-m-d q', date ), '2026-12-05 q' );
} );

test( 'formats ordinal suffixes', () => {
	assert.equal( formatDate( 'jS', new Date( 2026, 0, 1 ) ), '1st' );
	assert.equal( formatDate( 'jS', new Date( 2026, 0, 2 ) ), '2nd' );
	assert.equal( formatDate( 'jS', new Date( 2026, 0, 11 ) ), '11th' );
	assert.equal( formatDate( 'jS', new Date( 2026, 0, 23 ) ), '23rd' );
} );
