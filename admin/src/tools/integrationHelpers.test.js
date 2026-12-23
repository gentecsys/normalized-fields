/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as h from './integrationHelpers.js';

const plugin = ( extra ) => ( {
	key: 'x',
	label: 'X',
	area: 'search',
	cover: [ 'meta' ],
	adapter: '',
	available: false,
	enabled: false,
	...extra,
} );

test( 'status follows the adapter state', () => {
	assert.equal(
		h.pluginStatus( plugin( { available: true, enabled: true } ) ),
		'on'
	);
	assert.equal( h.pluginStatus( plugin( { available: true } ) ), 'off' );
	assert.equal(
		h.pluginStatus( plugin( { cover: [ 'meta', 'adapter' ] } ) ),
		'missing'
	);
	assert.equal( h.pluginStatus( plugin() ), 'covered' );
} );

test( 'text names the mirror and the ACF functions where they apply', () => {
	assert.match(
		h.pluginText( plugin( { cover: [ 'meta', 'mirror' ] } ) ),
		/postmeta mirror/
	);
	assert.match(
		h.pluginText( plugin( { cover: [ 'meta', 'shim' ] } ) ),
		/ACF's functions/
	);
	assert.match(
		h.pluginText( plugin( { available: true } ) ),
		/switched off/
	);
} );

test( 'plugins are grouped by area in a fixed order', () => {
	const groups = h.byArea( [
		plugin( { key: 'a', area: 'search' } ),
		plugin( { key: 'b', area: 'seo' } ),
		plugin( { key: 'c', area: 'search' } ),
		plugin( { key: 'd', area: 'other' } ),
	] );
	assert.deepEqual(
		groups.map( ( [ area, list ] ) => [
			area,
			list.map( ( p ) => p.key ),
		] ),
		[
			[ 'seo', [ 'b' ] ],
			[ 'search', [ 'a', 'c' ] ],
			[ 'other', [ 'd' ] ],
		]
	);
} );
