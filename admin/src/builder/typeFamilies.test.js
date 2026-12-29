/* eslint-disable vitest/no-import-node-test -- plain node:test, no extra dev dependency. */
import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { TYPE_FAMILIES, typeFamily } from './typeFamilies.js';

const source = readFileSync(
	new URL( '../CollectionBuilder.js', import.meta.url ),
	'utf8'
);
const block = source.match( /const TYPE_OPTIONS = \[([\s\S]*?)\]\.map/ )[ 1 ];
const builderTypes = [ ...block.matchAll( /\[ '([a-z_]+)',/g ) ].map(
	( m ) => m[ 1 ]
);

const css = readFileSync( new URL( '../style.css', import.meta.url ), 'utf8' );

function luminance( hex ) {
	const [ r, g, b ] = [ 1, 3, 5 ].map( ( i ) => {
		const c = parseInt( hex.slice( i, i + 2 ), 16 ) / 255;
		return c <= 0.03928 ? c / 12.92 : ( ( c + 0.055 ) / 1.055 ) ** 2.4;
	} );
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

describe( 'typeFamily', () => {
	it( 'lists every builder type', () => {
		assert.ok( builderTypes.length > 25 );
	} );

	it( 'gives every builder type a family with a badge style', () => {
		for ( const type of builderTypes ) {
			const family = typeFamily( type );
			assert.ok( family, type );
			assert.ok(
				css.includes( `.nfields-type-badge--${ family } {` ),
				`${ type } -> ${ family }`
			);
		}
	} );

	it( 'puts no type in two families', () => {
		const all = Object.values( TYPE_FAMILIES ).flat();
		assert.equal( new Set( all ).size, all.length );
	} );

	it( 'falls back to other', () => {
		assert.equal( typeFamily( 'google_map' ), 'other' );
		assert.equal( typeFamily( 'nope' ), 'other' );
	} );

	it( 'keeps every badge colour pair at 4.5:1 or better', () => {
		const rules = [
			...css.matchAll(
				/\.nfields-type-badge--(\w+) \{\s*color: (#[0-9a-f]{6});\s*background: (#[0-9a-f]{6});/g
			),
		];
		assert.equal( rules.length, 9 );
		for ( const [ , name, fg, bg ] of rules ) {
			const [ a, b ] = [ luminance( fg ), luminance( bg ) ].sort(
				( x, y ) => y - x
			);
			assert.ok( ( a + 0.05 ) / ( b + 0.05 ) >= 4.5, name );
		}
	} );
} );
