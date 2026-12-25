/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	MENU_ICONS,
	filterIcons,
	isListedIcon,
	isSvgDataUri,
} from './menuIcons.js';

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

test( 'only base64 SVG data URIs count as image icons', () => {
	assert.equal(
		isSvgDataUri( 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=' ),
		true
	);
	assert.equal( isSvgDataUri( 'data:image/svg+xml;utf8,<svg/>' ), false );
	assert.equal( isSvgDataUri( 'https://example.test/icon.svg' ), false );
	assert.equal( isSvgDataUri( 'dashicons-book' ), false );
} );
