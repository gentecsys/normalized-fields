/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import { MENU_ICONS, filterIcons, isListedIcon } from './menuIcons.js';

test( 'empty search lists every icon', () => {
	assert.equal( filterIcons( '  ' ).length, MENU_ICONS.length );
} );

test( 'search matches class and label, case-insensitively', () => {
	assert.ok( filterIcons( 'CALENDAR' ).length >= 2 );
	assert.deepEqual( filterIcons( 'megaphone' ), [
		[ 'dashicons-megaphone', 'Megaphone' ],
	] );
	assert.equal( filterIcons( 'zzzz' ).length, 0 );
} );

test( 'listed icons are recognised, custom values are not', () => {
	assert.equal( isListedIcon( 'dashicons-calendar' ), true );
	assert.equal( isListedIcon( 'dashicons-custom-x' ), false );
	assert.equal( isListedIcon( '' ), false );
} );
